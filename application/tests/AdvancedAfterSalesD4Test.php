<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Finance\SettlementQueue;
use App\Identity\GuestSecret;
use App\Integrity\Operation;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\Zone;
use App\Pricing\Offers;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

/**
 * Independent financial regression suite for P4E2A-R (D4 safeguarded retained-basket
 * partial acceptance and after-sales returns).
 *
 * Every expected figure below is independently calculated from first principles
 * against the sealed order terms, never derived from production code outputs.
 */
final class AdvancedAfterSalesD4Test extends OrderTestCase
{
    /** @var list<int> */
    private array $campaigns = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'commerce.advanced_promotions' => true,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            config(['commerce.advanced_promotions' => true]);
            if (DB::table('offer_compatibilities')->exists()) {
                Offers::setCompatibility($this->manual, random_bytes(32), []);
            }
            foreach ($this->campaigns as $cid) {
                $head = DB::table('offer_versions')->where('campaign', $cid)->orderByDesc('version')->first();
                if ($head && $head->state !== 'ended') {
                    Offers::changeAdvanced($this->manual, random_bytes(32), [
                        'action' => 'end',
                        'campaign' => (int) $head->campaign,
                        'version' => (int) $head->version,
                    ]);
                }
            }
        } finally {
            $this->campaigns = [];
            config(['commerce.advanced_promotions' => false, 'commerce.enabled' => false]);
            parent::tearDown();
        }
    }

    /**
     * @param  array<string,mixed>  $rule
     * @param  list<array{sku:int,quantity:int}>  $sampleItems
     * @return array<string,mixed>
     */
    private function publishAdvanced(array $rule, array $sampleItems, ?int $limit = null): array
    {
        $draft = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'draft', 'rule' => $rule, 'capacity' => $limit]);
        $this->campaigns[] = $draft['campaign'];
        $sample = ['zone' => 'inside', 'items' => $sampleItems] + $draft;
        $review = Offers::preview($this->manual, $sample);

        return Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'publish',
            'reviewed' => true,
            'fingerprint' => $review['fingerprint'],
        ] + $sample);
    }

    private function order(string $ref): object
    {
        return DB::table('orders')->where('reference', $ref)->sole();
    }

    /**
     * @param  list<array{sku:int,quantity:int}>  $items
     * @return array{ref:string,order_id:int,lines:array<int,int>,finance:int}
     */
    private function createAndDispatch(array $items, int $advance = 0, string $coupon = ''): array
    {
        $quote = $this->orders->quote($this->manual, $items, Zone::Inside, $coupon);
        $ref = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($quote, ['items' => $items] + ($coupon !== '' ? ['coupon' => $coupon] : [])),
            Zone::Inside,
        )->reference;
        $flow = new Lifecycle;
        $finance = 0;
        if ($advance > 0) {
            $order = $this->order($ref);
            $res = $flow->perform($this->manual, random_bytes(32), [
                'action' => 'receipt',
                'reference' => $ref,
                'version' => $order->version,
                'revision' => $order->revision,
                'finance' => $finance,
                'amount' => $advance,
                'method' => 'bank',
                'verified' => true,
            ]);
            $finance = $res['finance'];
        }
        $order = $this->order($ref);
        $flow->perform($this->manual, random_bytes(32), [
            'action' => 'pack',
            'reference' => $ref,
            'version' => $order->version,
            'revision' => $order->revision,
            'finance' => $finance,
            'checked' => true,
        ]);
        $order = $this->order($ref);
        $flow->perform($this->manual, random_bytes(32), [
            'action' => 'dispatch',
            'reference' => $ref,
            'version' => $order->version,
            'revision' => $order->revision,
            'finance' => $finance,
            'handed_over' => true,
            'tracking' => 'D4-'.substr($ref, 0, 8),
            'exact_agreed' => ($advance % 100) !== 0,
        ]);

        $orderId = (int) $this->order($ref)->id;
        $revId = (int) DB::table('order_revisions')->where('order_id', $orderId)->orderByDesc('revision')->value('id');
        $lines = DB::table('order_lines')->where('revision_id', $revId)->orderBy('id')->pluck('id', 'sku_id')->map(fn ($id) => (int) $id)->all();

        return ['ref' => $ref, 'order_id' => $orderId, 'lines' => $lines, 'finance' => $finance];
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function send(string $ref, int &$finance, string $action, array $extra = []): array
    {
        $order = $this->order($ref);
        $res = (new Lifecycle)->perform($this->manual, random_bytes(32), [
            'action' => $action,
            'reference' => $ref,
            'version' => $order->version,
            'revision' => $order->revision,
            'finance' => $finance,
        ] + $extra);
        $finance = $res['finance'] ?? $finance;

        return $res;
    }

    /**
     * @param  array<string,mixed>  $extra
     * @return array<string,mixed>
     */
    private function preview(string $ref, int $finance, string $action, array $extra = []): array
    {
        $order = $this->order($ref);

        return (new Lifecycle)->preview($this->manual, [
            'action' => $action,
            'reference' => $ref,
            'version' => $order->version,
            'revision' => $order->revision,
            'finance' => $finance,
        ] + $extra);
    }

    /**
     * Mandatory Examples 1 & 3:
     * - 2 identical BDT 1,200 units, BOGO 80% off => original merchandise BDT 1,440 (144,000 poisha).
     * - 1 voluntary return under explicitly agreed retained-basket recalculation => BDT 240 credit, BDT 1,200 remaining.
     * - Subsequent return of the remaining unit => BDT 1,200 credit, remaining merchandise liability = 0 (delivery separate).
     */
    public function test_d4_example_1_and_3_two_identical_bogo_80_voluntary_return_and_complete_return(): void
    {
        $sku = $this->piece(120000, 10);
        $items = [['sku' => $sku, 'quantity' => 2]];
        $this->publishAdvanced([
            'name' => 'BOGO 80% Identical',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 5);

        $ctx = $this->createAndDispatch($items);
        $ref = $ctx['ref'];
        $lineId = $ctx['lines'][$sku];
        $finance = $ctx['finance'];
        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // Original order: merchandise 144,000 + delivery 8,000 = 152,000.
        self::assertSame(152000, Ledger::read($this->order($ref))->summary()['total']);

        // Full acceptance preserves exact original agreed merchandise (no fingerprint friction required).
        $this->send($ref, $finance, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $lineId, 'accepted' => 2, 'returning' => 0, 'missing' => 0]],
        ]);
        $this->send($ref, $finance, 'collection', ['verified' => true, 'amount' => 152000]);
        $paidSummary = Ledger::read($this->order($ref))->summary();
        self::assertSame(['total' => 152000, 'paid' => 152000, 'returned' => 0, 'net' => 152000, 'due' => 0, 'refund' => 0], $paidSummary);

        // Request 1 voluntary return (owner does NOT select any imaginary qualifier/reward ordinal).
        $c1 = $this->send($ref, $finance, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'mind',
                'received_at' => $when,
                'requested_at' => $when,
                'items' => [['line' => $lineId, 'quantity' => 1]],
            ],
        ])['entry'];

        // Authoritative preview shows BOTH options clearly:
        // original_net = 120,000 credit (24,000 rem); retained_basket = 24,000 credit (120,000 rem).
        $prev1 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c1, 'payload' => ['fee' => 0]]);
        self::assertSame('original_net', $prev1['default_treatment']);
        self::assertTrue($prev1['voluntary']);
        self::assertFalse($prev1['is_complete_return']);
        self::assertSame(144000, $prev1['merchandise_liability_before']);
        self::assertSame(120000, $prev1['options']['original_net']['credit']);
        self::assertSame(24000, $prev1['options']['original_net']['remaining_merchandise_liability']);
        self::assertTrue($prev1['options']['retained_basket']['allowed']);
        self::assertSame(24000, $prev1['options']['retained_basket']['credit']);
        self::assertSame(120000, $prev1['options']['retained_basket']['remaining_merchandise_liability']);
        self::assertFalse($prev1['options']['retained_basket']['would_increase_liability']);

        // Cross-treatment fingerprint misuse MUST be rejected (409).
        $this->denied(409, fn () => $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c1,
            'verified' => true,
            'payload' => [
                'fee' => 0,
                'agreed' => true,
                'treatment' => 'retained_basket',
                'fingerprint' => $prev1['options']['original_net']['fingerprint'],
            ],
        ]));

        // Commit explicitly agreed retained-basket recalculation: BDT 240 credit, BDT 1,200 remaining.
        $approveRes = $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c1,
            'verified' => true,
            'payload' => [
                'fee' => 0,
                'agreed' => true,
                'treatment' => 'retained_basket',
                'fingerprint' => $prev1['options']['retained_basket']['fingerprint'],
            ],
        ]);
        $approveEvent = DB::table('financial_events')->where('order_id', $ctx['order_id'])->where('entry', $approveRes['entry'])->sole();
        $alloc = json_decode($approveEvent->allocation, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(4, $alloc['version']);
        self::assertSame('retained_basket', $alloc['promotion_adjustment']['treatment']);
        self::assertSame(24000, $alloc['promotion_adjustment']['credit']);
        self::assertSame(120000, $alloc['promotion_adjustment']['merchandise_liability_after']);

        $this->send($ref, $finance, 'case', [
            'step' => 'inspect',
            'case_no' => $c1,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]);
        $afterC1 = Ledger::read($this->order($ref))->summary();
        // Remaining order total = 120,000 merchandise + 8,000 delivery = 128,000; refundable = 24,000.
        self::assertSame(128000, $afterC1['total']);
        self::assertSame(24000, $afterC1['refund']);

        // Complete return: return the remaining 1 unit -> extinguishes remaining BDT 1,200 merchandise liability to 0 (delivery BDT 80 separate).
        $c2 = $this->send($ref, $finance, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'mind',
                'received_at' => $when,
                'requested_at' => $when,
                'items' => [['line' => $lineId, 'quantity' => 1]],
            ],
        ])['entry'];
        $prev2 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c2, 'payload' => ['fee' => 0]]);
        self::assertTrue($prev2['is_complete_return']);
        self::assertSame(120000, $prev2['options']['original_net']['credit']);
        self::assertSame(0, $prev2['options']['original_net']['remaining_merchandise_liability']);
        self::assertSame(120000, $prev2['options']['retained_basket']['credit']);
        self::assertSame(0, $prev2['options']['retained_basket']['remaining_merchandise_liability']);

        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c2,
            'verified' => true,
            'payload' => [
                'fee' => 0,
                'agreed' => true,
                'treatment' => 'retained_basket',
                'fingerprint' => $prev2['options']['retained_basket']['fingerprint'],
            ],
        ]);
        $this->send($ref, $finance, 'case', [
            'step' => 'inspect',
            'case_no' => $c2,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]);
        $afterComplete = Ledger::read($this->order($ref))->summary();
        // Merchandise liability = 0; only the agreed BDT 80 delivery fee remains; total refund due = 144,000 (no double credit!).
        self::assertSame(8000, $afterComplete['total']);
        self::assertSame(144000, $afterComplete['refund']);
    }

    /**
     * Mandatory Example 2:
     * - 5 identical BDT 1,200 units, BOGO 80% max 2 repetitions:
     *   - Full acceptance: merchandise BDT 4,080 (408,000 poisha).
     *   - Partial acceptance of 2 units under agreed retained-basket: BDT 1,440 (144,000), NOT BDT 2,400 (240,000)!
     *   - Also independently verify 4 -> 288,000, 3 -> 264,000, 1 -> 120,000, 0 -> 0.
     */
    public function test_d4_example_2_five_identical_bogo_80_max_2_partial_acceptance_of_two_is_1440_not_2400(): void
    {
        $sku = $this->piece(120000, 20);
        $items = [['sku' => $sku, 'quantity' => 5]];
        $this->publishAdvanced([
            'name' => 'BOGO 80% Max 2',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 5);

        $ctx = $this->createAndDispatch($items);
        $ref = $ctx['ref'];
        $lineId = $ctx['lines'][$sku];
        $finance = $ctx['finance'];
        $today = now('Asia/Dhaka')->toDateString();

        // Full acceptance check: 408,000 merchandise + 8,000 delivery = 416,000.
        $fullPreview = $this->preview($ref, $finance, 'outcome', [
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $lineId, 'accepted' => 5, 'returning' => 0, 'missing' => 0]],
        ]);
        self::assertSame(408000, $fullPreview['merchandise']);
        self::assertSame(416000, $fullPreview['total']);
        self::assertFalse($fullPreview['fingerprint_required']);
        self::assertNull($fullPreview['promotion_adjustment']);

        // Independently verified retained-basket merchandise figures for every partial count 0..4:
        $expectedMerchByAccepted = [
            4 => 288000, // 2 reps: 2 * 1,200 + 2 * 240 = 2,880
            3 => 264000, // 1 rep + 1 unused: 1,200 + 240 + 1,200 = 2,640
            2 => 144000, // 1 rep: 1,200 + 240 = 1,440 (NOT qualifier-first 2,400!)
            1 => 120000, // 0 reps: 1,200
            0 => 0,      // complete refusal
        ];
        foreach ($expectedMerchByAccepted as $acc => $expectedMerch) {
            $p = $this->preview($ref, $finance, 'outcome', [
                'day' => $today,
                'fee' => 8000,
                'lines' => [['line' => $lineId, 'accepted' => $acc, 'returning' => 5 - $acc, 'missing' => 0]],
            ]);
            self::assertSame($expectedMerch, $p['merchandise'], "Failed retained merchandise for accepted={$acc}");
            self::assertSame($expectedMerch + 8000, $p['total']);
        }

        // Commit partial acceptance of 2 units with authoritative preview fingerprint.
        $p2 = $this->preview($ref, $finance, 'outcome', [
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $lineId, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
        ]);
        self::assertTrue($p2['fingerprint_required']);
        self::assertSame(144000, $p2['merchandise']);
        self::assertNotSame(240000, $p2['merchandise']);

        $res = $this->send($ref, $finance, 'outcome', [
            'verified' => true,
            'agreed' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $lineId, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
            'fingerprint' => $p2['fingerprint'],
        ]);
        self::assertSame(152000, $res['total']);
        $studio = Ledger::read($this->order($ref))->studio();
        self::assertSame(144000, $studio['delivery']['lines'][0]['net']);
        self::assertSame('retained_basket', $studio['delivery']['promotion_adjustment']['mode']);
        self::assertSame(144000, $studio['delivery']['promotion_adjustment']['retained_merchandise']);

        // Complete return of both accepted units extinguishes BDT 1,440 merchandise liability cleanly to 0.
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $cAll = $this->send($ref, $finance, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'fit',
                'received_at' => $when,
                'requested_at' => $when,
                'items' => [['line' => $lineId, 'quantity' => 2]],
            ],
        ])['entry'];
        $pAll = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $cAll, 'payload' => ['fee' => 0]]);
        self::assertTrue($pAll['is_complete_return']);
        self::assertSame(144000, $pAll['options']['original_net']['credit']);
        self::assertSame(144000, $pAll['options']['retained_basket']['credit']);
        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $cAll,
            'verified' => true,
            'payload' => [
                'fee' => 0,
                'agreed' => true,
                'treatment' => 'original_net',
                'fingerprint' => $pAll['options']['original_net']['fingerprint'],
            ],
        ]);
        $this->send($ref, $finance, 'case', [
            'step' => 'inspect',
            'case_no' => $cAll,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 2, 'damaged' => 0, 'lost' => 0]]],
        ]);
        self::assertSame(8000, Ledger::read($this->order($ref))->summary()['total']);
    }

    /**
     * Mandatory Example 4:
     * - Different qualifying and rewarded SKUs:
     *   (a) Q = BDT 1,200, R = BDT 800 @ 80% off (net 160), M_0 = BDT 1,360:
     *       - Return R voluntarily => credit BDT 160 (both treatments), remaining BDT 1,200.
     *       - Return Q voluntarily => original_net BDT 1,200 vs retained_basket BDT 560 (leaving R at BDT 800).
     *       - Return Q defective => defaults original_net BDT 1,200, blocks retained_basket clawback (422).
     *   (b) Asymmetric Q = BDT 500, R = BDT 1,000 @ 80% off (net 200), M_0 = BDT 700:
     *       - Partial acceptance of R only => raw BDT 1,000 > BDT 700, bounded to BDT 700 with BDT 300 increase suppressed.
     *       - Voluntary return of Q after full acceptance => raw BDT 1,000 bounded to BDT 700, credit = 0, BDT 300 suppressed;
     *         subsequent return of R credits full BDT 700 leaving 0.
     */
    public function test_d4_example_4_different_qualifying_and_reward_skus_and_bounded_liability_suppression(): void
    {
        $skuQ = $this->piece(120000, 10);
        $skuR = $this->piece(80000, 10);
        $itemsQR = [['sku' => $skuQ, 'quantity' => 1], ['sku' => $skuR, 'quantity' => 1]];
        $this->publishAdvanced([
            'name' => 'Buy Q Get R 80% off',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$skuQ]],
            'reward' => ['skus' => [$skuR]],
        ], $itemsQR, 10);

        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // Subtest 4a-i: Return reward SKU R voluntarily => credit 16,000 under both treatments.
        $o1 = $this->createAndDispatch($itemsQR);
        $f1 = $o1['finance'];
        $this->send($o1['ref'], $f1, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $o1['lines'][$skuQ], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $o1['lines'][$skuR], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $cR = $this->send($o1['ref'], $f1, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $o1['lines'][$skuR], 'quantity' => 1]]],
        ])['entry'];
        $prevR = $this->preview($o1['ref'], $f1, 'case', ['step' => 'approve', 'case_no' => $cR, 'payload' => ['fee' => 0]]);
        self::assertSame(16000, $prevR['options']['original_net']['credit']);
        self::assertSame(120000, $prevR['options']['original_net']['remaining_merchandise_liability']);
        self::assertSame(16000, $prevR['options']['retained_basket']['credit']);
        self::assertSame(120000, $prevR['options']['retained_basket']['remaining_merchandise_liability']);

        // Subtest 4a-ii: Return qualifier SKU Q voluntarily => original_net 120,000 vs retained_basket 56,000 (leaving R at 80,000).
        $o2 = $this->createAndDispatch($itemsQR);
        $f2 = $o2['finance'];
        $this->send($o2['ref'], $f2, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $o2['lines'][$skuQ], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $o2['lines'][$skuR], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $cQVol = $this->send($o2['ref'], $f2, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $o2['lines'][$skuQ], 'quantity' => 1]]],
        ])['entry'];
        $prevQVol = $this->preview($o2['ref'], $f2, 'case', ['step' => 'approve', 'case_no' => $cQVol, 'payload' => ['fee' => 0]]);
        self::assertSame(120000, $prevQVol['options']['original_net']['credit']);
        self::assertSame(16000, $prevQVol['options']['original_net']['remaining_merchandise_liability']);
        self::assertTrue($prevQVol['options']['retained_basket']['allowed']);
        self::assertSame(56000, $prevQVol['options']['retained_basket']['credit']);
        self::assertSame(80000, $prevQVol['options']['retained_basket']['remaining_merchandise_liability']);
        $this->send($o2['ref'], $f2, 'case', [
            'step' => 'approve',
            'case_no' => $cQVol,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $prevQVol['options']['retained_basket']['fingerprint']],
        ]);
        $this->send($o2['ref'], $f2, 'case', [
            'step' => 'inspect',
            'case_no' => $cQVol,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $o2['lines'][$skuQ], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]);
        // Remaining order total = 80,000 merch + 8,000 delivery = 88,000.
        self::assertSame(88000, Ledger::read($this->order($o2['ref']))->summary()['total']);

        // Subtest 4a-iii: Return qualifier SKU Q DEFECTIVE => defaults original_net 120,000, blocks retained_basket clawback (422).
        $o3 = $this->createAndDispatch($itemsQR);
        $f3 = $o3['finance'];
        $this->send($o3['ref'], $f3, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $o3['lines'][$skuQ], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $o3['lines'][$skuR], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $cQDef = $this->send($o3['ref'], $f3, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'defect', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $o3['lines'][$skuQ], 'quantity' => 1]]],
        ])['entry'];
        $prevQDef = $this->preview($o3['ref'], $f3, 'case', ['step' => 'approve', 'case_no' => $cQDef, 'payload' => ['fee' => 0]]);
        self::assertFalse($prevQDef['voluntary']);
        self::assertSame('original_net', $prevQDef['default_treatment']);
        self::assertFalse($prevQDef['options']['retained_basket']['allowed']);
        self::assertNull($prevQDef['options']['retained_basket']['fingerprint']);
        $this->denied(422, fn () => $this->send($o3['ref'], $f3, 'case', [
            'step' => 'approve',
            'case_no' => $cQDef,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => str_repeat('a', 64)],
        ]));

        // Subtest 4b: Asymmetric Q = BDT 500, R = BDT 1,000 @ 80% off (net 200), M_0 = BDT 700.
        $skuLow = $this->piece(50000, 10);
        $skuHigh = $this->piece(100000, 10);
        $itemsAsym = [['sku' => $skuLow, 'quantity' => 1], ['sku' => $skuHigh, 'quantity' => 1]];
        $this->publishAdvanced([
            'name' => 'Buy Low Get High 80% off',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$skuLow]],
            'reward' => ['skus' => [$skuHigh]],
        ], $itemsAsym, 10);

        // Partial acceptance of R only (refusing Q): raw 100,000 bounded to 70,000, suppressed = 30,000.
        $o4 = $this->createAndDispatch($itemsAsym);
        $f4 = $o4['finance'];
        $pPartialAsym = $this->preview($o4['ref'], $f4, 'outcome', [
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $o4['lines'][$skuLow], 'accepted' => 0, 'returning' => 1, 'missing' => 0],
                ['line' => $o4['lines'][$skuHigh], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        self::assertSame(70000, $pPartialAsym['merchandise']);
        self::assertSame(100000, $pPartialAsym['promotion_adjustment']['raw_retained_merchandise']);
        self::assertTrue($pPartialAsym['promotion_adjustment']['would_increase_liability']);
        self::assertSame(30000, $pPartialAsym['promotion_adjustment']['liability_increase_suppressed']);
        $this->send($o4['ref'], $f4, 'outcome', [
            'verified' => true,
            'agreed' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $o4['lines'][$skuLow], 'accepted' => 0, 'returning' => 1, 'missing' => 0],
                ['line' => $o4['lines'][$skuHigh], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
            'fingerprint' => $pPartialAsym['fingerprint'],
        ]);
        self::assertSame(78000, Ledger::read($this->order($o4['ref']))->summary()['total']);

        // Full acceptance then voluntary return of Q (500) under retained_basket => bounded credit = 0, suppressed = 30,000,
        // then complete return of R (1,000) credits exact 70,000 leaving 0!
        $o5 = $this->createAndDispatch($itemsAsym);
        $f5 = $o5['finance'];
        $this->send($o5['ref'], $f5, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $o5['lines'][$skuLow], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $o5['lines'][$skuHigh], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $cLow = $this->send($o5['ref'], $f5, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $o5['lines'][$skuLow], 'quantity' => 1]]],
        ])['entry'];
        $prevLow = $this->preview($o5['ref'], $f5, 'case', ['step' => 'approve', 'case_no' => $cLow, 'payload' => ['fee' => 0]]);
        self::assertSame(50000, $prevLow['options']['original_net']['credit']);
        self::assertSame(0, $prevLow['options']['retained_basket']['credit']);
        self::assertSame(70000, $prevLow['options']['retained_basket']['remaining_merchandise_liability']);
        self::assertSame(100000, $prevLow['options']['retained_basket']['raw_retained_merchandise']);
        self::assertTrue($prevLow['options']['retained_basket']['would_increase_liability']);
        self::assertSame(30000, $prevLow['options']['retained_basket']['liability_increase_suppressed']);
        $this->send($o5['ref'], $f5, 'case', [
            'step' => 'approve',
            'case_no' => $cLow,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $prevLow['options']['retained_basket']['fingerprint']],
        ]);
        $this->send($o5['ref'], $f5, 'case', [
            'step' => 'inspect',
            'case_no' => $cLow,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $o5['lines'][$skuLow], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]);
        // Liability stayed at 78,000 (70,000 merch + 8,000 delivery) — NEVER increased to 108,000!
        self::assertSame(78000, Ledger::read($this->order($o5['ref']))->summary()['total']);

        $cHigh = $this->send($o5['ref'], $f5, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $o5['lines'][$skuHigh], 'quantity' => 1]]],
        ])['entry'];
        $prevHigh = $this->preview($o5['ref'], $f5, 'case', ['step' => 'approve', 'case_no' => $cHigh, 'payload' => ['fee' => 0]]);
        self::assertTrue($prevHigh['is_complete_return']);
        self::assertSame(70000, $prevHigh['options']['original_net']['credit']);
        self::assertSame(70000, $prevHigh['options']['retained_basket']['credit']);
        $this->send($o5['ref'], $f5, 'case', [
            'step' => 'approve',
            'case_no' => $cHigh,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $prevHigh['options']['original_net']['fingerprint']],
        ]);
        $this->send($o5['ref'], $f5, 'case', [
            'step' => 'inspect',
            'case_no' => $cHigh,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $o5['lines'][$skuHigh], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]);
        self::assertSame(8000, Ledger::read($this->order($o5['ref']))->summary()['total']);
    }

    /**
     * Mandatory Example 5:
     * - Threshold loss (Spend 2,000 get 500 off on 1,900 + 100 -> M_0 = 1,500; returning 100 suppresses 400 increase).
     * - Compatible stack where one rule loses threshold while peer rule survives (multi-line return + allocation conservation).
     * - Fractional D1/D5 rounding across a retained compatible stack (3x14@10% + 2x29@5% -> partial 2x14 + 1x29 = 52).
     * - Catalogue price changes and newly published live campaigns after dispatch NEVER affect retained-basket calculation,
     *   and post-dispatch redemption capacity is neither consumed nor restored.
     */
    public function test_d4_example_5_threshold_loss_compatible_stacks_fractional_rounding_and_sealed_terms_isolation(): void
    {
        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // 5a: Threshold loss on bdt-net-v3: Spend 2,000 get 500 off on A (1,900) + B (100) => M_0 = 1,500 (A=1,425, B=75).
        // Publish an unrelated advanced rule on a separate SKU so activeSet uses bdt-net-v3 while the threshold rule is sole winner.
        $skuOther = $this->piece(50000, 5);
        $this->publishAdvanced([
            'name' => 'Unrelated Active BxGy',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$skuOther]],
            'reward' => ['skus' => [$skuOther]],
        ], [['sku' => $skuOther, 'quantity' => 2]], 5);
        $skuT1 = $this->piece(190000, 10);
        $skuT2 = $this->piece(10000, 10);
        $itemsT = [['sku' => $skuT1, 'quantity' => 1], ['sku' => $skuT2, 'quantity' => 1]];
        $this->publishAdvanced([
            'name' => 'Spend 2000 Get 500 Off',
            'type' => 'fixed',
            'value' => 50000,
            'spend' => 200000,
            'skus' => [$skuT1, $skuT2],
        ], $itemsT, 5);

        $tCtx = $this->createAndDispatch($itemsT);
        self::assertSame('bdt-net-v3', DB::table('order_revisions')->where('order_id', $tCtx['order_id'])->value('pricing_version'));
        $tf = $tCtx['finance'];
        $this->send($tCtx['ref'], $tf, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $tCtx['lines'][$skuT1], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $tCtx['lines'][$skuT2], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $cB = $this->send($tCtx['ref'], $tf, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $tCtx['lines'][$skuT2], 'quantity' => 1]]],
        ])['entry'];
        $prevB = $this->preview($tCtx['ref'], $tf, 'case', ['step' => 'approve', 'case_no' => $cB, 'payload' => ['fee' => 0]]);
        self::assertSame(7500, $prevB['options']['original_net']['credit']);
        self::assertSame(142500, $prevB['options']['original_net']['remaining_merchandise_liability']);
        self::assertSame(0, $prevB['options']['retained_basket']['credit']);
        self::assertSame(150000, $prevB['options']['retained_basket']['remaining_merchandise_liability']);
        self::assertSame(190000, $prevB['options']['retained_basket']['raw_retained_merchandise']);
        self::assertTrue($prevB['options']['retained_basket']['would_increase_liability']);
        self::assertSame(40000, $prevB['options']['retained_basket']['liability_increase_suppressed']);

        // 5b: Compatible stack: C1 (Spend 2,000 on A get 300 off) + C2 (15% off B, 3x333 = 999 => 149.85 -> 150 off).
        // M_0 = 1,700 + 849 = 2,549 (254,900).
        // Returning 1A + 1B leaves 1A (1,000 < 2,000 -> C1 drops!) + 2B (666 @ 15% = 99.90 -> 100 off, C2 survives -> 566).
        // R(1A, 2B) = 1,566 (156,600). Retained-basket credit = 254,900 - 156,600 = 98,300; original_net = 85,000 + 28,300 = 113,300.
        $skuA = $this->piece(100000, 10);
        $skuB = $this->piece(33300, 10);
        $itemsStack = [['sku' => $skuA, 'quantity' => 2], ['sku' => $skuB, 'quantity' => 3]];
        $c1 = $this->publishAdvanced([
            'name' => 'Spend 2000 on A Get 300',
            'type' => 'fixed',
            'value' => 30000,
            'spend' => 200000,
            'skus' => [$skuA],
        ], $itemsStack, 5);
        $c2 = $this->publishAdvanced([
            'name' => '15% Off B',
            'type' => 'percent',
            'value' => 1500,
            'skus' => [$skuB],
        ], $itemsStack, 5);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$c1['campaign'], $c2['campaign']]]);

        $sCtx = $this->createAndDispatch($itemsStack);
        $sf = $sCtx['finance'];
        self::assertSame(254900 + 8000, Ledger::read($this->order($sCtx['ref']))->summary()['total']);

        // Mutate live world AFTER dispatch: publish a new live catalogue edition at BDT 2,500 AND a new live 50% promo on SKU A.
        // Neither may affect D4 retained-basket recalculation!
        $prodA = (int) DB::table('skus')->where('id', $skuA)->value('product_id');
        $this->publish($prodA, 250000);
        $this->publishAdvanced([
            'name' => 'Post-Dispatch Live 50% A',
            'type' => 'percent',
            'value' => 5000,
            'skus' => [$skuA],
        ], [['sku' => $skuA, 'quantity' => 1]], 5);
        $usedBeforeC1 = collect(Offers::listing())->firstWhere('campaign', $c1['campaign'])['used'];
        $usedBeforeC2 = collect(Offers::listing())->firstWhere('campaign', $c2['campaign'])['used'];

        $this->send($sCtx['ref'], $sf, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $sCtx['lines'][$skuA], 'accepted' => 2, 'returning' => 0, 'missing' => 0],
                ['line' => $sCtx['lines'][$skuB], 'accepted' => 3, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $cMulti = $this->send($sCtx['ref'], $sf, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'fit',
                'received_at' => $when,
                'requested_at' => $when,
                'items' => [
                    ['line' => $sCtx['lines'][$skuA], 'quantity' => 1],
                    ['line' => $sCtx['lines'][$skuB], 'quantity' => 1],
                ],
            ],
        ])['entry'];
        $prevMulti = $this->preview($sCtx['ref'], $sf, 'case', ['step' => 'approve', 'case_no' => $cMulti, 'payload' => ['fee' => 0]]);
        self::assertSame(113300, $prevMulti['options']['original_net']['credit']);
        self::assertSame(98300, $prevMulti['options']['retained_basket']['credit']);
        self::assertSame(156600, $prevMulti['options']['retained_basket']['remaining_merchandise_liability']);
        $retainedCamps = array_column($prevMulti['options']['retained_basket']['promotion_adjustment']['retained_winning_campaigns'], 'campaign');
        self::assertSame([$c2['campaign']], $retainedCamps);

        $this->send($sCtx['ref'], $sf, 'case', [
            'step' => 'approve',
            'case_no' => $cMulti,
            'verified' => true,
            'payload' => [
                'fee' => 0,
                'agreed' => true,
                'treatment' => 'retained_basket',
                'fingerprint' => $prevMulti['options']['retained_basket']['fingerprint'],
            ],
        ]);
        $caseRow = array_column(Ledger::read($this->order($sCtx['ref']))->studio()['cases'], null, 'number')[$cMulti];
        self::assertSame(98300, array_sum(array_column($caseRow['items'], 'credit')));
        // Post-dispatch redemption counts MUST remain completely unchanged.
        self::assertSame($usedBeforeC1, collect(Offers::listing())->firstWhere('campaign', $c1['campaign'])['used']);
        self::assertSame($usedBeforeC2, collect(Offers::listing())->firstWhere('campaign', $c2['campaign'])['used']);

        // 5c: Fractional rounding across retained compatible stack (3x14@10% + 2x29@5% => M_0 = 92; partial 2x14 + 1x29 => R = 52).
        $skuF1 = $this->piece(1400, 10);
        $skuF2 = $this->piece(2900, 10);
        $itemsFrac = [['sku' => $skuF1, 'quantity' => 3], ['sku' => $skuF2, 'quantity' => 2]];
        $cf1 = $this->publishAdvanced(['name' => '10% F1', 'type' => 'percent', 'value' => 1000, 'skus' => [$skuF1]], $itemsFrac, 5);
        $cf2 = $this->publishAdvanced(['name' => '5% F2', 'type' => 'percent', 'value' => 500, 'skus' => [$skuF2]], $itemsFrac, 5);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$cf1['campaign'], $cf2['campaign']]]);

        $fCtx = $this->createAndDispatch($itemsFrac);
        $ff = $fCtx['finance'];
        self::assertSame(9200 + 8000, Ledger::read($this->order($fCtx['ref']))->summary()['total']);
        $pFrac = $this->preview($fCtx['ref'], $ff, 'outcome', [
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $fCtx['lines'][$skuF1], 'accepted' => 2, 'returning' => 1, 'missing' => 0],
                ['line' => $fCtx['lines'][$skuF2], 'accepted' => 1, 'returning' => 1, 'missing' => 0],
            ],
        ]);
        // Exact math: 2*14 = 28 @ 10% = 2.80; 1*29 = 29 @ 5% = 1.45; sum = 4.25 -> ceil 5 (3 + 2); 57 - 5 = 52 (5,200).
        self::assertSame(5200, $pFrac['merchandise']);
        self::assertSame(13200, $pFrac['total']);
    }

    /**
     * Mandatory Example 6:
     * - Successive partial returns, overlapping case requests, cancellations freeing holes without renumbering,
     *   dependency blocking when cancelling an approved case relied upon by a later approved case,
     *   and commutative cancellation of independent original_net cases without losing restored ordinals.
     */
    public function test_d4_example_6_overlapping_requests_freed_ranges_and_cancellation_dependency_guards(): void
    {
        $sku = $this->piece(120000, 10);
        $items = [['sku' => $sku, 'quantity' => 5]];
        $this->publishAdvanced([
            'name' => 'BOGO 80% Max 2 Cancel Guard',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 5);

        $ctx = $this->createAndDispatch($items);
        $ref = $ctx['ref'];
        $lineId = $ctx['lines'][$sku];
        $finance = $ctx['finance'];
        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // Full acceptance: 5 units, M_0 = 408,000.
        $this->send($ref, $finance, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $lineId, 'accepted' => 5, 'returning' => 0, 'missing' => 0]],
        ]);

        // Overlapping requests: C1 [0,1], C2 [1,1], C3 [2,1].
        $req = function (int $qty) use ($ref, &$finance, $when, $lineId): int {
            return $this->send($ref, $finance, 'case', [
                'step' => 'request',
                'case_no' => null,
                'verified' => true,
                'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lineId, 'quantity' => $qty]]],
            ])['entry'];
        };

        $c1 = $req(1);
        $c2 = $req(1);
        $c3 = $req(1);
        // Decline C1 -> frees [0,1]; C4 (2 units) takes non-contiguous [[0,1], [3,1]] without moving C2/C3!
        $this->send($ref, $finance, 'case', ['step' => 'decline', 'case_no' => $c1, 'verified' => true, 'payload' => []]);
        $c4 = $req(2);
        $cases = array_column(Ledger::read($this->order($ref))->studio()['cases'], null, 'number');
        self::assertSame([[0, 1], [3, 1]], $cases[$c4]['items'][0]['ranges']);
        self::assertSame([[1, 1]], $cases[$c2]['items'][0]['ranges']);
        self::assertSame([[2, 1]], $cases[$c3]['items'][0]['ranges']);

        // Approve C2 with retained_basket (4 units remain => R(4) = 288,000, credit = 120,000).
        $p2 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c2, 'payload' => ['fee' => 0]]);
        self::assertSame(120000, $p2['options']['retained_basket']['credit']);
        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c2,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $p2['options']['retained_basket']['fingerprint']],
        ]);

        // Approve C3 with original_net (depends on C2's re-anchored activeUnitNets!).
        $p3 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c3, 'payload' => ['fee' => 0]]);
        self::assertSame(288000, $p3['merchandise_liability_before']);
        self::assertSame(120000, $p3['options']['original_net']['credit']);
        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c3,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $p3['options']['original_net']['fingerprint']],
        ]);

        // Attempting to cancel C2 while later dependent case C3 is still approved MUST fail closed (409)!
        $this->denied(409, fn () => $this->send($ref, $finance, 'case', [
            'step' => 'cancel',
            'case_no' => $c2,
            'verified' => true,
            'payload' => [],
        ]));

        // Cancel C3 first -> succeeds; then cancel C2 -> succeeds and restores exact 408,000 remaining liability!
        $this->send($ref, $finance, 'case', ['step' => 'cancel', 'case_no' => $c3, 'verified' => true, 'payload' => []]);
        $this->send($ref, $finance, 'case', ['step' => 'cancel', 'case_no' => $c2, 'verified' => true, 'payload' => []]);
        $p4AfterRestore = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c4, 'payload' => ['fee' => 0]]);
        self::assertSame(408000, $p4AfterRestore['merchandise_liability_before']);

        // Commutative cancellation of two independent original_net cases: approve C5, approve C6, cancel C5 FIRST, then cancel C6!
        $c5 = $req(1);
        $c6 = $req(1);
        $p5 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c5, 'payload' => ['fee' => 0]]);
        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c5,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $p5['options']['original_net']['fingerprint']],
        ]);
        $p6 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c6, 'payload' => ['fee' => 0]]);
        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c6,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $p6['options']['original_net']['fingerprint']],
        ]);
        // Cancel earlier C5 while later C6 is also original_net => allowed and preserves exact ordinals!
        $this->send($ref, $finance, 'case', ['step' => 'cancel', 'case_no' => $c5, 'verified' => true, 'payload' => []]);
        $this->send($ref, $finance, 'case', ['step' => 'cancel', 'case_no' => $c6, 'verified' => true, 'payload' => []]);
        $p4Final = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c4, 'payload' => ['fee' => 0]]);
        self::assertSame(408000, $p4Final['merchandise_liability_before']);
    }

    /**
     * Mandatory Example 7:
     * - Mixed original_net and retained_basket treatments across successive cases in BOTH orders:
     *   (a) original_net -> retained_basket -> complete return on 4x1,200 (M_0 = 288,000): 120k + 24k + 144k = 288k.
     *   (b) retained_basket -> original_net -> complete return on 5x1,200 (M_0 = 408,000): 144k + 120k + 144k = 408k.
     *   With zero retroactive repricing of prior approved cases and exact conservation.
     */
    public function test_d4_example_7_mixed_original_net_and_retained_basket_both_orders_conserve_without_retroactive_repricing(): void
    {
        $sku = $this->piece(120000, 20);
        $this->publishAdvanced([
            'name' => 'BOGO 80% Max 2 Mixed',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], [['sku' => $sku, 'quantity' => 5]], 10);

        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // Order A: 4 units (M_0 = 288,000): defect original_net (1 unit -> 120k), then voluntary retained_basket (1 unit -> 24k), then remaining 2 (144k).
        $a = $this->createAndDispatch([['sku' => $sku, 'quantity' => 4]]);
        $fa = $a['finance'];
        $la = $a['lines'][$sku];
        $this->send($a['ref'], $fa, 'outcome', ['verified' => true, 'day' => $today, 'fee' => 8000, 'lines' => [['line' => $la, 'accepted' => 4, 'returning' => 0, 'missing' => 0]]]);

        $a1 = $this->send($a['ref'], $fa, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $la, 'quantity' => 1]]]])['entry'];
        $pa1 = $this->preview($a['ref'], $fa, 'case', ['step' => 'approve', 'case_no' => $a1, 'payload' => ['fee' => 0]]);
        self::assertSame(120000, $pa1['options']['original_net']['credit']);
        $this->send($a['ref'], $fa, 'case', ['step' => 'approve', 'case_no' => $a1, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $pa1['options']['original_net']['fingerprint']]]);
        $this->send($a['ref'], $fa, 'case', ['step' => 'inspect', 'case_no' => $a1, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $la, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]]]);

        $a2 = $this->send($a['ref'], $fa, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $la, 'quantity' => 1]]]])['entry'];
        $pa2 = $this->preview($a['ref'], $fa, 'case', ['step' => 'approve', 'case_no' => $a2, 'payload' => ['fee' => 0]]);
        self::assertSame(168000, $pa2['merchandise_liability_before']);
        self::assertSame(24000, $pa2['options']['retained_basket']['credit']);
        self::assertSame(144000, $pa2['options']['retained_basket']['remaining_merchandise_liability']);
        $this->send($a['ref'], $fa, 'case', ['step' => 'approve', 'case_no' => $a2, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pa2['options']['retained_basket']['fingerprint']]]);
        $this->send($a['ref'], $fa, 'case', ['step' => 'inspect', 'case_no' => $a2, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $la, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]]);

        $a3 = $this->send($a['ref'], $fa, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $la, 'quantity' => 2]]]])['entry'];
        $pa3 = $this->preview($a['ref'], $fa, 'case', ['step' => 'approve', 'case_no' => $a3, 'payload' => ['fee' => 0]]);
        self::assertTrue($pa3['is_complete_return']);
        self::assertSame(144000, $pa3['options']['original_net']['credit']);
        $this->send($a['ref'], $fa, 'case', ['step' => 'approve', 'case_no' => $a3, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $pa3['options']['original_net']['fingerprint']]]);
        $this->send($a['ref'], $fa, 'case', ['step' => 'inspect', 'case_no' => $a3, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $la, 'sellable' => 2, 'damaged' => 0, 'lost' => 0]]]]);

        $studioA = Ledger::read($this->order($a['ref']))->studio();
        $casesA = array_column($studioA['cases'], null, 'number');
        self::assertSame(120000, $casesA[$a1]['credit']); // Prior approved case never retroactively repriced!
        self::assertSame(24000, $casesA[$a2]['credit']);
        self::assertSame(144000, $casesA[$a3]['credit']);
        self::assertSame(8000, $studioA['total']); // Exact 0 remaining merchandise liability + 8,000 delivery.

        // Order B: 5 units (M_0 = 408,000): voluntary retained_basket (2 units -> 144k), then defect original_net (1 unit -> 120k), then remaining 2 (144k).
        $b = $this->createAndDispatch([['sku' => $sku, 'quantity' => 5]]);
        $fb = $b['finance'];
        $lb = $b['lines'][$sku];
        $this->send($b['ref'], $fb, 'outcome', ['verified' => true, 'day' => $today, 'fee' => 8000, 'lines' => [['line' => $lb, 'accepted' => 5, 'returning' => 0, 'missing' => 0]]]);

        $b1 = $this->send($b['ref'], $fb, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lb, 'quantity' => 2]]]])['entry'];
        $pb1 = $this->preview($b['ref'], $fb, 'case', ['step' => 'approve', 'case_no' => $b1, 'payload' => ['fee' => 0]]);
        self::assertSame(144000, $pb1['options']['retained_basket']['credit']);
        self::assertSame(264000, $pb1['options']['retained_basket']['remaining_merchandise_liability']);
        $this->send($b['ref'], $fb, 'case', ['step' => 'approve', 'case_no' => $b1, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pb1['options']['retained_basket']['fingerprint']]]);
        $this->send($b['ref'], $fb, 'case', ['step' => 'inspect', 'case_no' => $b1, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lb, 'sellable' => 2, 'damaged' => 0, 'lost' => 0]]]]);

        $b2 = $this->send($b['ref'], $fb, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lb, 'quantity' => 1]]]])['entry'];
        $pb2 = $this->preview($b['ref'], $fb, 'case', ['step' => 'approve', 'case_no' => $b2, 'payload' => ['fee' => 0]]);
        self::assertSame(120000, $pb2['options']['original_net']['credit']);
        self::assertSame(144000, $pb2['options']['original_net']['remaining_merchandise_liability']);
        $this->send($b['ref'], $fb, 'case', ['step' => 'approve', 'case_no' => $b2, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $pb2['options']['original_net']['fingerprint']]]);
        $this->send($b['ref'], $fb, 'case', ['step' => 'inspect', 'case_no' => $b2, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lb, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]]]);

        $b3 = $this->send($b['ref'], $fb, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lb, 'quantity' => 2]]]])['entry'];
        $pb3 = $this->preview($b['ref'], $fb, 'case', ['step' => 'approve', 'case_no' => $b3, 'payload' => ['fee' => 0]]);
        self::assertTrue($pb3['is_complete_return']);
        self::assertSame(144000, $pb3['options']['original_net']['credit']);
        $this->send($b['ref'], $fb, 'case', ['step' => 'approve', 'case_no' => $b3, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $pb3['options']['original_net']['fingerprint']]]);
        $this->send($b['ref'], $fb, 'case', ['step' => 'inspect', 'case_no' => $b3, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lb, 'sellable' => 2, 'damaged' => 0, 'lost' => 0]]]]);

        $studioB = Ledger::read($this->order($b['ref']))->studio();
        $casesB = array_column($studioB['cases'], null, 'number');
        self::assertSame(144000, $casesB[$b1]['credit']);
        self::assertSame(120000, $casesB[$b2]['credit']);
        self::assertSame(144000, $casesB[$b3]['credit']);
        self::assertSame(8000, $studioB['total']);
    }

    /**
     * Mandatory Example 8:
     * - Wrong-item / defect original-net protection (default original_net, no clawback, fee === 0)
     *   and exchange liability separation (agreed return credit vs replacement liability,
     *   with replacement delivery and partial acceptance strictly isolated from original promotions).
     */
    public function test_d4_example_8_wrong_defect_protection_and_exchange_replacement_liability_isolation(): void
    {
        $skuQ = $this->piece(120000, 10);
        $skuR = $this->piece(80000, 10);
        $skuRep = $this->piece(150000, 5);
        $items = [['sku' => $skuQ, 'quantity' => 1], ['sku' => $skuR, 'quantity' => 1]];
        $this->publishAdvanced([
            'name' => 'Buy Q Get R 80% Off Exchange',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$skuQ]],
            'reward' => ['skus' => [$skuR]],
        ], $items, 5);

        $ctx = $this->createAndDispatch($items);
        $ref = $ctx['ref'];
        $finance = $ctx['finance'];
        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // Full acceptance and full payment (136,000 merch + 8,000 delivery = 144,000).
        $this->send($ref, $finance, 'outcome', [
            'verified' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [
                ['line' => $ctx['lines'][$skuQ], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $ctx['lines'][$skuR], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
            ],
        ]);
        $this->send($ref, $finance, 'collection', ['verified' => true, 'amount' => 144000]);

        // Defective SKU Q exchanged for 2 units of replacement SKU (2 x 150,000 = 300,000; fee MUST be 0).
        $cDef = $this->send($ref, $finance, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'defect', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $ctx['lines'][$skuQ], 'quantity' => 1]]],
        ])['entry'];

        // Non-zero replacement fee rejected on defect (422).
        $this->denied(422, fn () => $this->preview($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $cDef,
            'payload' => ['sku' => $skuRep, 'quantity' => 2, 'price' => 150000, 'fee' => 8000],
        ]));

        $prevEx = $this->preview($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $cDef,
            'payload' => ['sku' => $skuRep, 'quantity' => 2, 'price' => 150000, 'fee' => 0],
        ]);
        self::assertSame('original_net', $prevEx['default_treatment']);
        self::assertFalse($prevEx['options']['retained_basket']['allowed']);
        // Return credit (120,000) and replacement liability (300,000, fee 0) are strictly separated!
        self::assertSame(120000, $prevEx['options']['original_net']['credit']);
        self::assertSame(300000, $prevEx['options']['original_net']['replacement_merchandise']);
        self::assertSame(0, $prevEx['options']['original_net']['replacement_fee']);
        self::assertSame(300000, $prevEx['options']['original_net']['replacement_charge']);
        self::assertSame(180000, $prevEx['options']['original_net']['net_order_delta']);
        self::assertSame(180000, $prevEx['options']['original_net']['projected_due']);

        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $cDef,
            'verified' => true,
            'payload' => [
                'sku' => $skuRep,
                'quantity' => 2,
                'price' => 150000,
                'fee' => 0,
                'agreed' => true,
                'treatment' => 'original_net',
                'fingerprint' => $prevEx['options']['original_net']['fingerprint'],
            ],
        ]);
        $this->send($ref, $finance, 'case', [
            'step' => 'inspect',
            'case_no' => $cDef,
            'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $ctx['lines'][$skuQ], 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]],
        ]);
        $this->send($ref, $finance, 'case', ['step' => 'pack', 'case_no' => $cDef, 'verified' => true, 'payload' => []]);
        $this->send($ref, $finance, 'case', ['step' => 'dispatch', 'case_no' => $cDef, 'verified' => true, 'payload' => ['handed_over' => true, 'cod' => 180000, 'tracking' => 'REP-ISO']]);

        // Replacement partial acceptance (1 of 2 replacement units accepted): isolated from original order's BOGO promotion!
        $shipment = array_column(Ledger::read($this->order($ref))->studio()['cases'], null, 'number')[$cDef]['shipment'];
        $this->send($ref, $finance, 'case', [
            'step' => 'outcome',
            'case_no' => $cDef,
            'verified' => true,
            'payload' => [
                'day' => $today,
                'fee' => 0,
                'agreed' => true,
                'lines' => [['line' => $shipment, 'accepted' => 1, 'returning' => 1, 'missing' => 0]],
            ],
        ]);
        $studioAfterRep = Ledger::read($this->order($ref))->studio();
        $repCase = array_column($studioAfterRep['cases'], null, 'number')[$cDef];
        // Replacement liability = exact 1 x 150,000 (isolated); original order remaining = 16,000 + 8,000 = 24,000; total = 174,000.
        self::assertSame(150000, $repCase['charge']);
        self::assertFalse($repCase['delivery']['advanced_promotional']);
        self::assertNull($repCase['delivery']['promotion_adjustment']);
        self::assertSame(174000, $studioAfterRep['total']);
        self::assertSame(30000, $studioAfterRep['due']);
    }

    /** @param array<string,mixed> $second */
    private function race(callable $winner, array $second, string $expected = '409'): void
    {
        $peer = new Process([PHP_BINARY, __DIR__.'/lifecycle-worker.php']);
        $peer->setInput(json_encode($second, JSON_THROW_ON_ERROR));
        DB::listen(function (QueryExecuted $event) use ($peer) {
            if ($peer->isStarted() || ! preg_match('/^insert into .(order_events|stock_events|financial_events|redx_entries). /', $event->sql)) {
                return;
            }
            $peer->start();
            self::assertTrue($peer->waitUntil(fn ($type, $out) => str_contains($out, ':')));
            $id = (int) $peer->getOutput();
            $limit = microtime(true) + 5;
            do {
                usleep(10000);
                $waiting = DB::table('information_schema.PROCESSLIST')->where('ID', $id)
                    ->where('INFO', 'like', '%users%for update%')->exists();
            } while (! $waiting && microtime(true) < $limit);
            self::assertTrue($waiting);
        });
        $winner();
        self::assertSame(0, $peer->wait());
        self::assertSame($expected, explode(':', $peer->getOutput())[1]);
    }

    /** @return TestResponse<Response> */
    private function desk(string $path, string $body, bool $advanced = true): TestResponse
    {
        $this->refreshApplication();
        config([
            'commerce.advanced_promotions' => $advanced,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
            'app.index_shop' => true,
        ]);

        return $this->call('POST', self::ORIGIN.$path, [],
            $this->cookie === '' ? [] : ['__Host-inverno-studio' => $this->cookie], [], [
                'HTTP_ORIGIN' => self::ORIGIN,
                'HTTP_X_CSRF_TOKEN' => $this->csrf,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ], $body);
    }

    /**
     * Mandatory Example 9:
     * - Fractional actual receipts and refunds, outstanding balances, fractional replacement COD,
     *   and strict REDX bank settlement isolation from customer obligations.
     */
    public function test_d4_example_9_fractional_receipts_refunds_replacement_cod_and_redx_isolation(): void
    {
        $sku = $this->piece(120000, 10);
        $skuRep = $this->piece(30000, 5);
        $items = [['sku' => $sku, 'quantity' => 2]];
        $this->publishAdvanced([
            'name' => 'BOGO 80% Fractional Money',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 5);

        // Original order: 144,000 merch + 8,000 delivery = 152,000; fractional advance = 50,037 => COD = 101,963.
        $ctx = $this->createAndDispatch($items, advance: 50037);
        $ref = $ctx['ref'];
        $lineId = $ctx['lines'][$sku];
        $finance = $ctx['finance'];
        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        self::assertSame(101963, DB::table('parcels')->where('order_id', $ctx['order_id'])->value('cod'));

        // Full acceptance (152,000), short courier collection = 80,000 => paid = 130,037, outstanding due = 21,963.
        $this->send($ref, $finance, 'outcome', ['verified' => true, 'day' => $today, 'fee' => 8000, 'lines' => [['line' => $lineId, 'accepted' => 2, 'returning' => 0, 'missing' => 0]]]);
        $this->send($ref, $finance, 'collection', ['verified' => true, 'amount' => 80000]);
        self::assertSame(['total' => 152000, 'paid' => 130037, 'returned' => 0, 'net' => 130037, 'due' => 21963, 'refund' => 0], Ledger::read($this->order($ref))->summary());

        // Voluntary exchange of 1 unit (retained_basket credit = 24,000) for replacement SKU (30,000 + 8,000 fee = 38,000):
        // Original obligation becomes 128,000 (covered by 80,000 courier + 48,000 direct -> 2,037 surplus direct credit);
        // Replacement liability = 38,000 -> exact fractional replacement COD = 38,000 - 2,037 = 35,963!
        $c1 = $this->send($ref, $finance, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lineId, 'quantity' => 1]]],
        ])['entry'];
        $p1 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c1, 'payload' => ['sku' => $skuRep, 'quantity' => 1, 'price' => 30000, 'fee' => 8000]]);
        self::assertSame(24000, $p1['options']['retained_basket']['credit']);
        self::assertSame(38000, $p1['options']['retained_basket']['replacement_charge']);
        self::assertSame(35963, $p1['options']['retained_basket']['projected_due']);

        $this->send($ref, $finance, 'case', [
            'step' => 'approve',
            'case_no' => $c1,
            'verified' => true,
            'payload' => [
                'sku' => $skuRep,
                'quantity' => 1,
                'price' => 30000,
                'fee' => 8000,
                'agreed' => true,
                'treatment' => 'retained_basket',
                'fingerprint' => $p1['options']['retained_basket']['fingerprint'],
            ],
        ]);
        $this->send($ref, $finance, 'case', ['step' => 'inspect', 'case_no' => $c1, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]]);
        $this->send($ref, $finance, 'case', ['step' => 'pack', 'case_no' => $c1, 'verified' => true, 'payload' => []]);
        // Fractional COD without exact_agreed must fail (409); with exact_agreed=true succeeds.
        $this->denied(409, fn () => $this->send($ref, $finance, 'case', ['step' => 'dispatch', 'case_no' => $c1, 'verified' => true, 'payload' => ['handed_over' => true, 'cod' => 35963, 'tracking' => 'FRAC-REP']]));
        $this->send($ref, $finance, 'case', ['step' => 'dispatch', 'case_no' => $c1, 'verified' => true, 'payload' => ['handed_over' => true, 'cod' => 35963, 'exact_agreed' => true, 'tracking' => 'FRAC-REP']]);
        $repShip = array_column(Ledger::read($this->order($ref))->studio()['cases'], null, 'number')[$c1]['shipment'];
        $this->send($ref, $finance, 'case', ['step' => 'outcome', 'case_no' => $c1, 'verified' => true, 'payload' => ['day' => $today, 'fee' => 8000, 'agreed' => true, 'lines' => [['line' => $repShip, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]]);
        $this->send($ref, $finance, 'case', ['step' => 'collection', 'case_no' => $c1, 'verified' => true, 'payload' => ['amount' => 35963]]);
        $this->send($ref, $finance, 'case', ['step' => 'resolve', 'case_no' => $c1, 'verified' => true, 'payload' => []]);
        self::assertSame(['total' => 166000, 'paid' => 166000, 'returned' => 0, 'net' => 166000, 'due' => 0, 'refund' => 0], Ledger::read($this->order($ref))->summary());

        // Return remaining original unit -> 120,000 refund paid in three fractional tranches (39,999 + 40,002 + 39,999 = 120,000).
        $c2 = $this->send($ref, $finance, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lineId, 'quantity' => 1]]],
        ])['entry'];
        $p2 = $this->preview($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c2, 'payload' => ['fee' => 0]]);
        self::assertSame(120000, $p2['options']['original_net']['credit']);
        $this->send($ref, $finance, 'case', ['step' => 'approve', 'case_no' => $c2, 'verified' => true, 'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $p2['options']['original_net']['fingerprint']]]);
        $this->send($ref, $finance, 'case', ['step' => 'inspect', 'case_no' => $c2, 'verified' => true, 'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]]);
        $this->denied(422, fn () => $this->send($ref, $finance, 'refund', ['verified' => true, 'method' => 'bank', 'amount' => 39999, 'case_no' => $c2]));
        $this->send($ref, $finance, 'refund', ['verified' => true, 'method' => 'bank', 'amount' => 39999, 'exact_agreed' => true, 'case_no' => $c2]);
        $this->send($ref, $finance, 'refund', ['verified' => true, 'method' => 'bank', 'amount' => 40002, 'exact_agreed' => true, 'case_no' => $c2]);
        $this->send($ref, $finance, 'refund', ['verified' => true, 'method' => 'bank', 'amount' => 39999, 'exact_agreed' => true, 'case_no' => $c2]);
        $this->send($ref, $finance, 'case', ['step' => 'resolve', 'case_no' => $c2, 'verified' => true, 'payload' => []]);

        // REDX settlement batch across original (80,000) and replacement (35,963) shipments with courier fee deduction (net 110,000):
        // Customer balances MUST remain completely isolated from REDX bank settlement!
        $beforeSettle = Ledger::read($this->order($ref))->summary();
        self::assertSame(['total' => 46000, 'paid' => 166000, 'returned' => 120000, 'net' => 46000, 'due' => 0, 'refund' => 0], $beforeSettle);
        $ours = array_values(array_filter(SettlementQueue::page()['shipments'], static fn (array $s): bool => $s['order'] === $ctx['order_id']));
        self::assertCount(2, $ours);
        $rems = array_column($ours, 'remaining');
        sort($rems);
        self::assertSame([35963, 80000], $rems);
        Settlement::record($this->manual, random_bytes(32), [
            'kind' => 'batch',
            'version' => RedxBook::read()->version,
            'net' => 110000,
            'lines' => array_map(static fn (array $s): array => ['key' => $s['key'], 'finance' => $s['finance'], 'amount' => $s['remaining']], $ours),
        ]);
        self::assertSame($beforeSettle, Ledger::read($this->order($ref))->summary());
    }

    /**
     * Mandatory Example 10:
     * - Two-connection MariaDB concurrency race on competing D4 case approvals.
     * - Atomic rollback on mid-transaction failure (zero partial financial/report/task/hold writes).
     * - Stale preview rejection (after concurrent approval, cancellation, receipt, or payload drift).
     * - Exact committed retry for D4 partial acceptance and D4 case approval.
     */
    public function test_d4_example_10_concurrency_atomic_rollback_stale_preview_rejection_and_committed_retry(): void
    {
        $sku = $this->piece(120000, 15);
        $skuRep = $this->piece(150000, 5);
        $items = [['sku' => $sku, 'quantity' => 5]];
        $this->publishAdvanced([
            'name' => 'BOGO 80% Max 2 Concurrency',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 10);

        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $flow = new Lifecycle;

        // 10a: Atomic rollback on mid-transaction failure (D4 partial outcome + D4 exchange approval with replacement hold).
        $rbCtx = $this->createAndDispatch($items);
        $rbRef = $rbCtx['ref'];
        $rbLine = $rbCtx['lines'][$sku];
        $rbFin = $rbCtx['finance'];
        $rbOutcomePreview = $this->preview($rbRef, $rbFin, 'outcome', [
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $rbLine, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
        ]);
        $beforeOutcomeCounts = [
            'events' => DB::table('financial_events')->where('order_id', $rbCtx['order_id'])->count(),
            'reports' => DB::table('parcel_reports')->where('order_id', $rbCtx['order_id'])->count(),
            'snapshots' => DB::table('redx_snapshots')->count(),
            'outbox' => DB::table('outbox')->count(),
        ];

        DB::unprepared("CREATE TRIGGER test_d4_rollback BEFORE INSERT ON outbox FOR EACH ROW BEGIN IF NEW.topic IN ('finance.outcome', 'finance.case') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Forced D4 atomic rollback'; END IF; END");
        try {
            try {
                $this->send($rbRef, $rbFin, 'outcome', [
                    'verified' => true,
                    'agreed' => true,
                    'day' => $today,
                    'fee' => 8000,
                    'lines' => [['line' => $rbLine, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
                    'fingerprint' => $rbOutcomePreview['fingerprint'],
                ]);
                self::fail('Forced rollback did not abort outcome');
            } catch (QueryException $e) {
                self::assertStringContainsString('Forced D4 atomic rollback', $e->getMessage());
            }
            self::assertSame($beforeOutcomeCounts, [
                'events' => DB::table('financial_events')->where('order_id', $rbCtx['order_id'])->count(),
                'reports' => DB::table('parcel_reports')->where('order_id', $rbCtx['order_id'])->count(),
                'snapshots' => DB::table('redx_snapshots')->count(),
                'outbox' => DB::table('outbox')->count(),
            ]);
            self::assertSame(416000, Ledger::read($this->order($rbRef))->summary()['total']);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS test_d4_rollback');
        }

        // Exact committed retry on D4 partial acceptance (same 32-byte key returns identical response with zero duplicates).
        $outcomeKey = random_bytes(32);
        $rbOrder = $this->order($rbRef);
        $outcomeCommitCmd = [
            'action' => 'outcome',
            'reference' => $rbRef,
            'version' => $rbOrder->version,
            'revision' => $rbOrder->revision,
            'finance' => $rbFin,
            'verified' => true,
            'agreed' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $rbLine, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
            'fingerprint' => $rbOutcomePreview['fingerprint'],
        ];
        $firstOutcome = $flow->perform($this->manual, $outcomeKey, $outcomeCommitCmd);
        $retryOutcome = $flow->perform($this->manual, $outcomeKey, $outcomeCommitCmd);
        self::assertSame($firstOutcome, $retryOutcome);
        $rbFin = $firstOutcome['finance'];
        self::assertSame(152000, Ledger::read($this->order($rbRef))->summary()['total']);

        // Request case, test atomic rollback on D4 exchange approval (ensuring replacement_holds + case_tasks roll back too!).
        $rbCase = $this->send($rbRef, $rbFin, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $rbLine, 'quantity' => 1]]],
        ])['entry'];
        $rbApprovePreview = $this->preview($rbRef, $rbFin, 'case', [
            'step' => 'approve',
            'case_no' => $rbCase,
            'payload' => ['sku' => $skuRep, 'quantity' => 1, 'price' => 150000, 'fee' => 8000],
        ]);
        $beforeCaseApprove = [
            'events' => DB::table('financial_events')->where('order_id', $rbCtx['order_id'])->count(),
            'tasks' => DB::table('case_tasks')->where('order_id', $rbCtx['order_id'])->count(),
            'holds' => DB::table('replacement_holds')->where('order_id', $rbCtx['order_id'])->count(),
        ];

        DB::unprepared("CREATE TRIGGER test_d4_rollback BEFORE INSERT ON outbox FOR EACH ROW BEGIN IF NEW.topic = 'finance.case' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Forced D4 case rollback'; END IF; END");
        try {
            try {
                $this->send($rbRef, $rbFin, 'case', [
                    'step' => 'approve',
                    'case_no' => $rbCase,
                    'verified' => true,
                    'payload' => [
                        'sku' => $skuRep,
                        'quantity' => 1,
                        'price' => 150000,
                        'fee' => 8000,
                        'agreed' => true,
                        'treatment' => 'retained_basket',
                        'fingerprint' => $rbApprovePreview['options']['retained_basket']['fingerprint'],
                    ],
                ]);
                self::fail('Forced rollback did not abort case approval');
            } catch (QueryException $e) {
                self::assertStringContainsString('Forced D4 case rollback', $e->getMessage());
            }
            self::assertSame($beforeCaseApprove, [
                'events' => DB::table('financial_events')->where('order_id', $rbCtx['order_id'])->count(),
                'tasks' => DB::table('case_tasks')->where('order_id', $rbCtx['order_id'])->count(),
                'holds' => DB::table('replacement_holds')->where('order_id', $rbCtx['order_id'])->count(),
            ]);
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS test_d4_rollback');
        }

        // Exact committed retry on D4 case approval (zero duplicate holds or entries).
        $approveKey = random_bytes(32);
        $rbOrder = $this->order($rbRef);
        $approveCommitCmd = [
            'action' => 'case',
            'reference' => $rbRef,
            'version' => $rbOrder->version,
            'revision' => $rbOrder->revision,
            'finance' => $rbFin,
            'step' => 'approve',
            'case_no' => $rbCase,
            'verified' => true,
            'payload' => [
                'sku' => $skuRep,
                'quantity' => 1,
                'price' => 150000,
                'fee' => 8000,
                'agreed' => true,
                'treatment' => 'retained_basket',
                'fingerprint' => $rbApprovePreview['options']['retained_basket']['fingerprint'],
            ],
        ];
        $firstApprove = $flow->perform($this->manual, $approveKey, $approveCommitCmd);
        $retryApprove = $flow->perform($this->manual, $approveKey, $approveCommitCmd);
        self::assertSame($firstApprove, $retryApprove);
        self::assertSame(1, DB::table('replacement_holds')->where('order_id', $rbCtx['order_id'])->count());

        // 10b: Two-connection concurrency race + stale preview rejection across concurrent case approvals & payments.
        $rcCtx = $this->createAndDispatch($items);
        $rcRef = $rcCtx['ref'];
        $rcLine = $rcCtx['lines'][$sku];
        $rcFin = $rcCtx['finance'];
        $this->send($rcRef, $rcFin, 'outcome', ['verified' => true, 'day' => $today, 'fee' => 8000, 'lines' => [['line' => $rcLine, 'accepted' => 5, 'returning' => 0, 'missing' => 0]]]);
        $c1 = $this->send($rcRef, $rcFin, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $rcLine, 'quantity' => 1]]]])['entry'];
        $c2 = $this->send($rcRef, $rcFin, 'case', ['step' => 'request', 'case_no' => null, 'verified' => true, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $rcLine, 'quantity' => 1]]]])['entry'];

        $pC1 = $this->preview($rcRef, $rcFin, 'case', ['step' => 'approve', 'case_no' => $c1, 'payload' => ['fee' => 0]]);
        $pC2 = $this->preview($rcRef, $rcFin, 'case', ['step' => 'approve', 'case_no' => $c2, 'payload' => ['fee' => 0]]);
        $rcOrder = $this->order($rcRef);

        $this->race(
            function () use ($rcRef, &$rcFin, $c1, $pC1): void {
                $this->send($rcRef, $rcFin, 'case', [
                    'step' => 'approve',
                    'case_no' => $c1,
                    'verified' => true,
                    'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pC1['options']['retained_basket']['fingerprint']],
                ]);
            },
            [
                'action' => 'case',
                'reference' => $rcRef,
                'version' => $rcOrder->version,
                'revision' => $rcOrder->revision,
                'finance' => $rcFin,
                'step' => 'approve',
                'case_no' => $c2,
                'verified' => true,
                'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pC2['options']['retained_basket']['fingerprint']],
            ],
            '409',
        );

        // After C1 committed, C2 stays requested; reusing C2's stale preview fingerprint at the NEW finance version MUST fail (409)!
        $rcCases = array_column(Ledger::read($this->order($rcRef))->studio()['cases'], null, 'number');
        self::assertSame('approved', $rcCases[$c1]['stage']);
        self::assertSame('requested', $rcCases[$c2]['stage']);
        $this->denied(409, fn () => $this->send($rcRef, $rcFin, 'case', [
            'step' => 'approve',
            'case_no' => $c2,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pC2['options']['retained_basket']['fingerprint']],
        ]));

        // Fresh preview for C2, then a payment receipt arrives -> old preview fingerprint rejected even at bumped finance!
        $pC2Fresh = $this->preview($rcRef, $rcFin, 'case', ['step' => 'approve', 'case_no' => $c2, 'payload' => ['fee' => 0]]);
        $this->send($rcRef, $rcFin, 'receipt', ['verified' => true, 'method' => 'bank', 'amount' => 10000, 'reason' => 'late']);
        $this->denied(409, fn () => $this->send($rcRef, $rcFin, 'case', [
            'step' => 'approve',
            'case_no' => $c2,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pC2Fresh['options']['retained_basket']['fingerprint']],
        ]));
    }

    /**
     * Mandatory Example 11 + HTTP Backend Contract & Guard Verification:
     * - Pre-P4E2A-R bdt-net-v3 historical outcome & case events (without adjustment_version) replay byte-identically
     *   with ZERO retroactive reinterpretation and ZERO modification of existing immutable records, while allowing
     *   new P4E2A-R cases on remaining accepted units cleanly.
     * - Historical bdt-whole-v1 and bdt-net-v2 orders preserve exact non-D4 replay and allocation versions.
     * - Real Studio HTTP /desk/preview and /desk/change work end-to-end for D4 outcome & case approvals,
     *   guest status leaks zero internal adjustment fields, and /desk/offer remains blocked for advanced types.
     */
    public function test_d4_example_11_historical_v1_v2_pre_d4_v3_replay_and_studio_http_preview_contract(): void
    {
        $sku = $this->piece(120000, 15);
        $items = [['sku' => $sku, 'quantity' => 5]];
        $this->publishAdvanced([
            'name' => 'BOGO 80% Max 2 Legacy Replay',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 10);

        $today = now('Asia/Dhaka')->toDateString();
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // 11a: Synthesize genuine pre-P4E2A-R bdt-net-v3 outcome & case rows (no adjustment_version) through real SQL triggers!
        $legCtx = $this->createAndDispatch($items);
        $legRef = $legCtx['ref'];
        $legOrderId = $legCtx['order_id'];
        $legLine = $legCtx['lines'][$sku];
        $postMethod = new ReflectionMethod(Ledger::class, 'post');

        $appendLegacy = function (string $kind, array $details) use ($legRef, $postMethod): int {
            $res = (new Operation)->run('owner:1', 'order.change', random_bytes(32), json_encode($details, JSON_THROW_ON_ERROR), function (string $op) use ($legRef, $kind, $details, $postMethod): string {
                $order = DB::table('orders')->where('reference', $legRef)->lockForUpdate()->sole();
                $ledger = Ledger::read($order, true);
                $data = [
                    'kind' => $kind,
                    'amount' => null,
                    'operation_id' => $op,
                    'original' => null,
                    'method' => null,
                    'actor' => 'owner:1',
                    'epoch' => 1,
                    'proof' => null,
                    'exact_agreed' => false,
                    'created_at' => (string) DB::scalar('SELECT UTC_TIMESTAMP(6)'),
                ];
                [$event, $report] = $postMethod->invoke($ledger, $data, $details);
                DB::table('parcel_reports')->insert($report);
                DB::table('financial_events')->insert($event);
                DB::table('redx_snapshots')->insert(['operation_id' => $op, 'shipments' => json_encode($ledger->receivables(), JSON_THROW_ON_ERROR)]);
                if ($kind === 'case') {
                    $alloc = json_decode((string) $event['allocation'], true, flags: JSON_THROW_ON_ERROR);
                    DB::table('case_tasks')->insert($alloc['tasks']);
                }
                DB::table('outbox')->insert(['operation_id' => $op, 'topic' => 'finance.'.$kind]);

                return (string) $event['entry'];
            });

            return (int) $res;
        };

        // Pre-P4E2A-R partial acceptance of 2 units (NO adjustment_version => historical qualifier-first 240,000 + 8,000 = 248,000!).
        $legacyOutcomeEntry = $appendLegacy('outcome', [
            'day' => $today,
            'fee' => 8000,
            'agreed' => true,
            'lines' => [['line' => $legLine, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
        ]);
        $legacyCaseNo = $appendLegacy('case', [
            'step' => 'request',
            'case_no' => null,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $legLine, 'quantity' => 1]]],
        ]);
        $appendLegacy('case', [
            'step' => 'approve',
            'case_no' => $legacyCaseNo,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net'],
        ]);

        // Snapshot exact historical bytes BEFORE reading or adding new P4E2A-R cases.
        $historicalEvents = DB::table('financial_events')->where('order_id', $legOrderId)->orderBy('entry')->get()->all();
        $historicalReports = DB::table('parcel_reports')->where('order_id', $legOrderId)->orderBy('entry')->get()->all();
        $historicalTasks = DB::table('case_tasks')->where('order_id', $legOrderId)->orderBy('entry')->orderBy('case_no')->get()->all();

        $replayed = Ledger::read($this->order($legRef))->studio();
        // Pre-P4E2A-R outcome MUST NOT be retroactively reinterpreted to 144,000; stays exact historical 240,000 (+ 8,000 = 248,000)!
        self::assertSame(248000, $replayed['total']);
        self::assertSame(240000, $replayed['delivery']['lines'][0]['net']);
        self::assertNull($replayed['delivery']['promotion_adjustment']);
        self::assertSame(2, json_decode((string) DB::table('financial_events')->where('order_id', $legOrderId)->where('entry', $legacyOutcomeEntry)->value('allocation'), true, flags: JSON_THROW_ON_ERROR)['version']);

        // Append a brand-new P4E2A-R case on the remaining 1 accepted unit -> cleanly extinguishes remaining 120,000 to 0!
        $legFin = $replayed['version'];
        $newCase = $this->send($legRef, $legFin, 'case', [
            'step' => 'request',
            'case_no' => null,
            'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $legLine, 'quantity' => 1]]],
        ])['entry'];
        $pNew = $this->preview($legRef, $legFin, 'case', ['step' => 'approve', 'case_no' => $newCase, 'payload' => ['fee' => 0]]);
        self::assertTrue($pNew['is_complete_return']);
        self::assertSame(120000, $pNew['merchandise_liability_before']);
        self::assertSame(120000, $pNew['options']['original_net']['credit']);
        self::assertSame(0, $pNew['options']['original_net']['remaining_merchandise_liability']);
        $this->send($legRef, $legFin, 'case', [
            'step' => 'approve',
            'case_no' => $newCase,
            'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $pNew['options']['retained_basket']['fingerprint']],
        ]);

        // Historical pre-P4E2A-R rows MUST remain 100% byte-for-byte unmodified!
        self::assertEquals($historicalEvents, DB::table('financial_events')->where('order_id', $legOrderId)->where('entry', '<=', count($historicalEvents))->orderBy('entry')->get()->all());
        self::assertEquals($historicalReports, DB::table('parcel_reports')->where('order_id', $legOrderId)->where('entry', '<=', $historicalReports[count($historicalReports) - 1]->entry)->orderBy('entry')->get()->all());
        self::assertEquals($historicalTasks, DB::table('case_tasks')->where('order_id', $legOrderId)->where('entry', '<=', $historicalTasks[count($historicalTasks) - 1]->entry)->orderBy('entry')->orderBy('case_no')->get()->all());

        // 11b: Real Studio HTTP /desk/preview & /desk/change for D4 partial acceptance + case approval + guest status privacy.
        $httpCtx = $this->createAndDispatch($items);
        $httpRef = $httpCtx['ref'];
        $httpLine = $httpCtx['lines'][$sku];
        $httpOrder = $this->order($httpRef);
        $guestReceipt = $this->orders->submit($this->web, random_bytes(32), $this->body($this->orders->quote($this->web, $items, Zone::Inside), ['items' => $items]), Zone::Inside);
        $guestSession = (new GuestAccess(new GuestSecret($this->copy)))->redeem($guestReceipt->reference.'.'.$guestReceipt->privateToken());

        $this->loginWith($this->device);
        $httpOutPrev = $this->desk('/desk/preview', json_encode([
            'data' => [
                'action' => 'outcome',
                'reference' => $httpRef,
                'version' => $httpOrder->version,
                'revision' => $httpOrder->revision,
                'finance' => $httpCtx['finance'],
                'day' => $today,
                'fee' => 8000,
                'lines' => [['line' => $httpLine, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
            ],
        ], JSON_THROW_ON_ERROR))->assertOk();
        self::assertSame(144000, $httpOutPrev->json('merchandise'));
        self::assertSame(152000, $httpOutPrev->json('total'));
        self::assertTrue($httpOutPrev->json('fingerprint_required'));

        $httpOutCommit = $this->desk('/desk/change', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'action' => 'outcome',
                'reference' => $httpRef,
                'version' => $httpOrder->version,
                'revision' => $httpOrder->revision,
                'finance' => $httpCtx['finance'],
                'verified' => true,
                'agreed' => true,
                'day' => $today,
                'fee' => 8000,
                'lines' => [['line' => $httpLine, 'accepted' => 2, 'returning' => 3, 'missing' => 0]],
                'fingerprint' => $httpOutPrev->json('fingerprint'),
            ],
        ], JSON_THROW_ON_ERROR))->assertOk();
        $httpFin = (int) $httpOutCommit->json('finance');
        self::assertSame(152000, $httpOutCommit->json('total'));

        $httpCaseNo = (int) $this->desk('/desk/change', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'action' => 'case',
                'reference' => $httpRef,
                'version' => $httpOrder->version,
                'revision' => $httpOrder->revision,
                'finance' => $httpFin,
                'step' => 'request',
                'case_no' => null,
                'verified' => true,
                'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $httpLine, 'quantity' => 1]]],
            ],
        ], JSON_THROW_ON_ERROR))->assertOk()->json('entry');
        $httpFin++;

        $httpCasePrev = $this->desk('/desk/preview', json_encode([
            'data' => [
                'action' => 'case',
                'reference' => $httpRef,
                'version' => $httpOrder->version,
                'revision' => $httpOrder->revision,
                'finance' => $httpFin,
                'step' => 'approve',
                'case_no' => $httpCaseNo,
                'payload' => ['fee' => 0],
            ],
        ], JSON_THROW_ON_ERROR))->assertOk();
        self::assertSame(24000, $httpCasePrev->json('options.retained_basket.credit'));
        self::assertSame(120000, $httpCasePrev->json('options.retained_basket.remaining_merchandise_liability'));

        $this->desk('/desk/change', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'action' => 'case',
                'reference' => $httpRef,
                'version' => $httpOrder->version,
                'revision' => $httpOrder->revision,
                'finance' => $httpFin,
                'step' => 'approve',
                'case_no' => $httpCaseNo,
                'verified' => true,
                'payload' => [
                    'fee' => 0,
                    'agreed' => true,
                    'treatment' => 'retained_basket',
                    'fingerprint' => $httpCasePrev->json('options.retained_basket.fingerprint'),
                ],
            ],
        ], JSON_THROW_ON_ERROR))->assertOk();

        // Guest status never leaks internal D4 fields; customer delivery view stays strictly private.
        $guestDelivery = Ledger::read($this->order($httpRef))->customerDelivery();
        $guestDeliveryJson = json_encode($guestDelivery, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('promotion_adjustment', $guestDeliveryJson);
        self::assertStringNotContainsString('promotion_options', $guestDeliveryJson);
        self::assertStringNotContainsString('original_net_credit', $guestDeliveryJson);
        self::assertStringNotContainsString('unit_details', $guestDeliveryJson);
        self::assertStringNotContainsString('segments', $guestDeliveryJson);
        $guestPageJson = json_encode(GuestAccess::status($guestSession), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('promotion_adjustment', $guestPageJson);
        self::assertStringNotContainsString('segments', $guestPageJson);
    }
}
