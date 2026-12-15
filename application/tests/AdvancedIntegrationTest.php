<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Finance\SettlementQueue;
use App\Identity\GuestSecret;
use App\Inventory\Inventory;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\Zone;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class AdvancedIntegrationTest extends OrderTestCase
{
    /** @var list<int> */
    private array $campaigns = [];

    /** @var array<string,string> */
    private array $shopJar = [];

    private string $shopToken = '';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'commerce.advanced_promotions' => true,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
            'app.index_shop' => true,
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

    /** @param array<string,mixed> $extra
     * @return array<string,mixed> */
    private function command(string $ref, string $action, array $extra = []): array
    {
        $order = $this->order($ref);

        return ['reference' => $ref, 'action' => $action, 'version' => $order->version, 'revision' => $order->revision] + $extra;
    }

    /** @return TestResponse<Response> */
    private function shop(string $path, ?string $bytes = null, string $origin = 'https://shop.inverno.test'): TestResponse
    {
        $response = $this->call($bytes === null ? 'GET' : 'POST', 'https://shop.inverno.test'.$path, [], $this->shopJar, [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_X_CSRF_TOKEN' => $this->shopToken,
            'HTTP_X_FORWARDED_FOR' => '198.51.100.'.random_int(1, 250),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => $bytes === null ? 'text/html' : 'application/json',
        ], $bytes);
        $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        foreach ($response->headers->getCookies() as $cookie) {
            $this->shopJar[$cookie->getName()] = (string) $cookie->getValue();
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $m)) {
            $this->shopToken = $m[1];
        }

        return $response;
    }

    public function test_nonuniform_advanced_partial_acceptance_noncontiguous_returns_replacement_fractional_money_and_redx_isolation(): void
    {
        $sku = $this->piece(120000, 10);
        $replacementSku = $this->piece(150000, 5);
        $items = [['sku' => $sku, 'quantity' => 5]];

        $bxgy = $this->publishAdvanced([
            'name' => 'BOGO 80% max 2',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 1);
        $delivery = $this->publishAdvanced([
            'name' => 'Free Inside Delivery',
            'type' => 'delivery',
            'value' => 8000,
            'skus' => [$sku],
        ], $items, 1);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$bxgy['campaign'], $delivery['campaign']]]);

        // Independent exact math:
        // 5 x BDT 1,200 = 600,000 poisha gross.
        // Ordinals 1..5 net prices: [120000 (qual), 120000 (qual), 24000 (reward), 24000 (reward), 120000 (unused)].
        // Merchandise net = 408,000; delivery = 0; agreed total = 408,000.
        $quote = $this->orders->quote($this->web, $items, Zone::Inside);
        self::assertInstanceOf(AdvancedPrice::class, $quote->price);
        self::assertSame(408000, $quote->terms['total_max']);
        $receipt = $this->orders->submit($this->web, random_bytes(32), $this->body($quote, ['items' => $items]), Zone::Inside);
        $ref = $receipt->reference;
        $orderId = $this->order($ref)->id;
        $lineId = DB::table('order_lines')
            ->where('revision_id', DB::table('order_revisions')->where('order_id', $orderId)->sole()->id)
            ->sole()->id;
        $session = (new GuestAccess(new GuestSecret($this->copy)))->redeem($ref.'.'.$receipt->privateToken());

        $flow = new Lifecycle;
        $finance = 0;
        $send = function (array $cmd) use ($flow, $ref, &$finance): array {
            $res = $flow->perform($this->manual, random_bytes(32), $this->command($ref, $cmd['action'], array_diff_key($cmd, ['action' => true]) + ['finance' => $finance]));
            $finance = $res['finance'] ?? $finance;

            return $res;
        };

        // Fractional verified advance receipt: BDT 1,000.01 (100,001 poisha).
        $send(['action' => 'receipt', 'amount' => 100001, 'method' => 'bank', 'verified' => true]);
        $send(['action' => 'confirm']);
        $send(['action' => 'pack', 'checked' => true]);
        // Exact COD due at handover = 408,000 - 100,001 = 307,999 poisha.
        $send(['action' => 'dispatch', 'tracking' => 'ORIG-V3', 'handed_over' => true, 'exact_agreed' => true]);
        self::assertSame(307999, DB::table('parcels')->where('order_id', $orderId)->value('cod'));

        // Partial acceptance under D4 safeguarded retained-basket recalculation:
        // 3 accepted out of 5 identical BDT 1,200 units under BOGO 80% max 2 => 1 rep (120,000 + 24,000) + 1 unused (120,000) = 264,000.
        // Revised obligation = 264,000 + 8,000 = 272,000 (NOT averaged 3 * 81,600 + 8,000 = 252,800).
        // Server preview fingerprint is mandatory for promotional partial acceptance.
        $today = now('Asia/Dhaka')->toDateString();
        $outcomeCmd = [
            'action' => 'outcome',
            'verified' => true,
            'agreed' => true,
            'day' => $today,
            'fee' => 8000,
            'lines' => [['line' => $lineId, 'accepted' => 3, 'returning' => 2, 'missing' => 0]],
        ];
        $this->denied(409, fn () => $send($outcomeCmd));
        $outcomePreview = $flow->preview($this->manual, $this->command($ref, 'outcome', array_diff_key($outcomeCmd, ['action' => true]) + ['finance' => $finance]));
        self::assertTrue($outcomePreview['fingerprint_required']);
        self::assertSame(264000, $outcomePreview['merchandise']);
        self::assertSame(272000, $outcomePreview['total']);
        self::assertSame('retained_basket', $outcomePreview['promotion_adjustment']['mode']);
        self::assertFalse($outcomePreview['promotion_adjustment']['would_increase_liability']);

        $send($outcomeCmd + ['fingerprint' => $outcomePreview['fingerprint']]);
        $summaryAfterOutcome = Ledger::read($this->order($ref))->summary();
        self::assertSame(272000, $summaryAfterOutcome['total']);
        self::assertNotSame(3 * intdiv(408000, 5) + 8000, $summaryAfterOutcome['total']);

        // Verified courier gross collection on original parcel: 171,999 (100,001 + 171,999 = 272,000 exact).
        $send(['action' => 'collection', 'verified' => true, 'amount' => 171999]);
        self::assertSame(['total' => 272000, 'paid' => 272000, 'returned' => 0, 'net' => 272000, 'due' => 0, 'refund' => 0], Ledger::read($this->order($ref))->summary());

        // Non-contiguous return ranges on D4 accepted ordinals [0=>120k (qual), 1=>24k (reward), 2=>120k (unused)]:
        // Case 1 claims [0, 1] (120,000), Case 2 claims [1, 1] (24,000),
        // decline Case 1 -> frees hole [0, 1] without moving Case 2!
        // Case 3 requests 2 accepted units -> claims NON-CONTIGUOUS [[0, 1], [2, 1]] (120,000 + 120,000 = 240,000 original_net).
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $caseStep = fn (?int $no, string $step, array $payload = []): array => $send([
            'action' => 'case',
            'case_no' => $no,
            'step' => $step,
            'verified' => true,
            'payload' => $payload,
        ]);
        $previewApprove = function (int $no, array $payload = []) use ($flow, $ref, &$finance): array {
            return $flow->preview(
                $this->manual,
                $this->command($ref, 'case', ['step' => 'approve', 'case_no' => $no, 'payload' => $payload, 'finance' => $finance])
            );
        };

        $c1 = $caseStep(null, 'request', ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lineId, 'quantity' => 1]]])['entry'];
        $c2 = $caseStep(null, 'request', ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lineId, 'quantity' => 1]]])['entry'];
        $caseStep($c1, 'decline');
        $c3 = $caseStep(null, 'request', ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $when, 'requested_at' => $when, 'items' => [['line' => $lineId, 'quantity' => 2]]])['entry'];

        $studioCases = array_column(Ledger::read($this->order($ref))->studio()['cases'], null, 'number');
        self::assertSame(24000, $studioCases[$c2]['credit']);
        self::assertSame([[1, 1]], $studioCases[$c2]['items'][0]['ranges']);
        self::assertSame(240000, $studioCases[$c3]['credit']);
        self::assertSame([[0, 1], [2, 1]], $studioCases[$c3]['items'][0]['ranges']);
        self::assertSame([
            ['from' => 1, 'qty' => 1, 'unit_net' => 120000, 'unit_discount' => 0, 'role' => 'qualifier', 'campaign' => $bxgy['campaign'], 'version' => $bxgy['version']],
            ['from' => 3, 'qty' => 1, 'unit_net' => 120000, 'unit_discount' => 0, 'role' => 'unused', 'campaign' => null, 'version' => null],
        ], $studioCases[$c3]['items'][0]['unit_details']);

        // Private guest status must never expose internal unit_details, promotion_adjustment, or segments.
        $guestStatus = GuestAccess::status($session);
        $guestJson = json_encode($guestStatus, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('unit_details', $guestJson);
        self::assertStringNotContainsString('promotion_adjustment', $guestJson);
        self::assertStringNotContainsString('promotion_options', $guestJson);
        self::assertStringNotContainsString('segments', $guestJson);
        self::assertStringNotContainsString('exact_discount_bps', $guestJson);

        // Lawful owner choice & server consent check: missing treatment fails (422), missing fingerprint fails (409).
        $exchangePayload = ['sku' => $replacementSku, 'quantity' => 1, 'price' => 150000, 'fee' => 8000, 'agreed' => true];
        $this->denied(422, fn () => $caseStep($c3, 'approve', $exchangePayload));
        $this->denied(409, fn () => $caseStep($c3, 'approve', $exchangePayload + ['treatment' => 'retained_basket']));

        // Preview Case 3 (returning 2 of 3 accepted units voluntarily):
        // retained_basket leaves 1 unit (R(1) = 120,000) => credit = 264,000 - 120,000 = 144,000!
        $c3Preview = $previewApprove($c3, ['sku' => $replacementSku, 'quantity' => 1, 'price' => 150000, 'fee' => 8000]);
        self::assertSame(240000, $c3Preview['options']['original_net']['credit']);
        self::assertSame(144000, $c3Preview['options']['retained_basket']['credit']);
        self::assertSame(120000, $c3Preview['options']['retained_basket']['remaining_merchandise_liability']);
        $caseStep($c3, 'approve', $exchangePayload + [
            'treatment' => 'retained_basket',
            'fingerprint' => $c3Preview['options']['retained_basket']['fingerprint'],
        ]);

        // Inspect 2 returned units as sellable -> restock & finalize Case 3.
        // Original liability: 272,000 - 144,000 = 128,000; Replacement: 158,000; Total = 286,000.
        // Customer paid 272,000 -> Replacement COD = 14,000 (no duplicate advance allocation!).
        $caseStep($c3, 'inspect', ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 2, 'damaged' => 0, 'lost' => 0]]]);
        $afterC3 = Ledger::read($this->order($ref))->studio();
        self::assertSame(286000, $afterC3['total']);
        self::assertSame(14000, $afterC3['due']);
        self::assertSame(0, $afterC3['refund']);

        $caseStep($c3, 'pack');
        $caseStep($c3, 'dispatch', ['handed_over' => true, 'cod' => 14000, 'tracking' => 'REPL-V3']);
        $c3Shipment = array_column(Ledger::read($this->order($ref))->studio()['cases'], null, 'number')[$c3]['shipment'];
        $caseStep($c3, 'outcome', ['day' => $today, 'fee' => 8000, 'agreed' => true, 'lines' => [['line' => $c3Shipment, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
        $caseStep($c3, 'collection', ['amount' => 14000]);
        $caseStep($c3, 'resolve');

        // Approve & inspect Case 2 (remaining 1 unit, re-anchored to 120,000 -> complete return extinguishes remaining liability!).
        $c2Preview = $previewApprove($c2, ['fee' => 0]);
        self::assertTrue($c2Preview['is_complete_return']);
        self::assertSame(120000, $c2Preview['options']['original_net']['credit']);
        self::assertSame(0, $c2Preview['options']['original_net']['remaining_merchandise_liability']);
        self::assertSame(120000, $c2Preview['options']['retained_basket']['credit']);
        $caseStep($c2, 'approve', [
            'fee' => 0,
            'agreed' => true,
            'treatment' => 'original_net',
            'fingerprint' => $c2Preview['options']['original_net']['fingerprint'],
        ]);
        $caseStep($c2, 'inspect', ['approved' => true, 'received' => true, 'items' => [['line' => $lineId, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        self::assertSame(120000, Ledger::read($this->order($ref))->summary()['refund']);

        // Partial & fractional actual refunds (59,999 + 60,001 = 120,000 exact poisha conservation).
        $send(['action' => 'refund', 'method' => 'bank', 'amount' => 59999, 'exact_agreed' => true, 'verified' => true, 'case_no' => $c2]);
        self::assertSame(60001, Ledger::read($this->order($ref))->summary()['refund']);
        $send(['action' => 'refund', 'method' => 'bank', 'amount' => 60001, 'exact_agreed' => true, 'verified' => true, 'case_no' => $c2]);
        self::assertSame(0, Ledger::read($this->order($ref))->summary()['refund']);
        $caseStep($c2, 'resolve');

        // REDX bank settlement remains strictly separate from customer balances across both parcels (original 171,999 + replacement 14,000).
        $beforeSettle = Ledger::read($this->order($ref))->summary();
        $queue = SettlementQueue::page()['shipments'];
        $ourShipments = array_values(array_filter($queue, static fn (array $s): bool => $s['order'] === $orderId));
        self::assertCount(2, $ourShipments);
        $amounts = array_column($ourShipments, 'remaining');
        sort($amounts);
        self::assertSame([14000, 171999], $amounts);

        $batchLines = array_map(static fn (array $s): array => ['key' => $s['key'], 'finance' => $s['finance'], 'amount' => $s['remaining']], $ourShipments);
        Settlement::record($this->manual, random_bytes(32), [
            'kind' => 'batch',
            'version' => RedxBook::read()->version,
            'net' => 185999,
            'lines' => $batchLines,
        ]);
        // Customer ledger summary MUST be completely unaffected by REDX bank settlement.
        self::assertSame(['total' => 166000, 'paid' => 286000, 'returned' => 120000, 'net' => 166000, 'due' => 0, 'refund' => 0], $beforeSettle);
        self::assertSame($beforeSettle, Ledger::read($this->order($ref))->summary());

        // Post-dispatch partial acceptance and returns NEVER restore campaign redemption capacity.
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $bxgy['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $delivery['campaign'])['used']);

        // Negative control: altering persisted pricing causes replay to fail closed (409), never silently serving tampered totals.
        $rev = DB::table('order_revisions')->where('order_id', $orderId)->sole();
        $orderLines = DB::table('order_lines')->where('revision_id', $rev->id)->orderBy('id')->get()->map(fn ($l) => (array) $l)->values()->all();
        $tamperedRev = clone $rev;
        $tamperedJson = json_decode($rev->pricing, true, flags: JSON_THROW_ON_ERROR);
        $tamperedJson['scenarios'][0]['lines'][0]['segments'][1]['unit_net'] = 10000;
        $tamperedRev->pricing = json_encode($tamperedJson, JSON_THROW_ON_ERROR);
        $this->denied(409, fn () => Agreement::replay($tamperedRev, $orderLines));
    }

    public function test_material_amendments_preserve_unaffected_fail_closed_on_conflict_and_support_committed_retry(): void
    {
        $skuA = $this->piece(100000, 10);
        $skuB = $this->piece(200000, 10);
        $skuC = $this->piece(50000, 10);

        $c1 = $this->publishAdvanced(['name' => '10% off A', 'type' => 'percent', 'value' => 1000, 'skus' => [$skuA]], [['sku' => $skuA, 'quantity' => 1]], 5);
        $c2 = $this->publishAdvanced([
            'name' => 'BOGO 50% B',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$skuB]],
            'reward' => ['skus' => [$skuB]],
        ], [['sku' => $skuB, 'quantity' => 2]], 5);
        $compat1 = Offers::setCompatibility($this->manual, random_bytes(32), [[$c1['campaign'], $c2['campaign']]]);

        $itemsAB = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 2]];
        $q = $this->orders->quote($this->manual, $itemsAB, Zone::Inside);
        // Gross: 1000 + 4000 = 5000; C1 = 100 off, C2 = 1000 off, delivery = 80 -> total 3980 (398000).
        self::assertSame(398000, $q->terms['total_max']);
        $ref = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($q, ['items' => $itemsAB]), Zone::Inside)->reference;
        $flow = new Lifecycle;

        // 1. Safe partial recalculation while BOTH C1 and C2 remain live & compatible:
        // Edit SKU B from 2 -> 4 (touches C2 only; C1 on SKU A is untouched!).
        // Expected: C1 keeps exact 100 off on SKU A, C2 recalculates to 2 reps (2000 off on SKU B) -> gross 9000 - 2100 + 80 = 6980 (698000).
        $itemsAB4 = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 4]];
        $edit1 = $this->command($ref, 'edit', ['items' => $itemsAB4]);
        $prop1 = $flow->preview($this->manual, $edit1)['proposal'];
        self::assertSame(698000, $prop1['terms']['total_max']);
        // Renewed customer agreement is mandatory (missing agreed or wrong fingerprint rejected 409).
        $this->denied(409, fn () => $flow->perform($this->manual, random_bytes(32), $edit1 + ['agreed' => false, 'fingerprint' => $prop1['fingerprint']]));
        $editKey = random_bytes(32);
        $editCommitted = $flow->perform($this->manual, $editKey, $edit1 + ['agreed' => true, 'fingerprint' => $prop1['fingerprint']]);
        // Exact committed retry returns identical result without double revision or double stock reservation.
        self::assertSame($editCommitted, $flow->perform($this->manual, $editKey, $edit1 + ['agreed' => true, 'fingerprint' => $prop1['fingerprint']]));
        self::assertSame(2, $this->order($ref)->revision);
        self::assertSame(4, Inventory::balances([$skuB])[$skuB]->reserved);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $c1['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $c2['campaign'])['used']);

        // 2. Unaffected edit after C1 is paused: adding unrelated SKU C preserves C1 AND C2 exact allocations & compatibility snapshot!
        Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'pause'] + $c1);
        $itemsABC = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 4], ['sku' => $skuC, 'quantity' => 1]];
        $edit2 = $this->command($ref, 'edit', ['items' => $itemsABC]);
        $prop2 = $flow->preview($this->manual, $edit2)['proposal'];
        // Previous 6980 + SKU C 500 = 7480 (748000).
        self::assertSame(748000, $prop2['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $edit2 + ['agreed' => true, 'fingerprint' => $prop2['fingerprint']]);
        $rev3 = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->where('revision', 3)->sole();
        self::assertSame($compat1['version'], json_decode($rev3->pricing, true, flags: JSON_THROW_ON_ERROR)['compatibility']['version']);

        // 3. Fail-closed partial recalculation: C1 is paused (untouched!) while C2 is live (touched by editing SKU B 4 -> 2).
        // Without explicit reprice: MUST fail closed (409) rather than silently dropping C1 or inventing prices!
        $itemsBack = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 2], ['sku' => $skuC, 'quantity' => 1]];
        $edit3 = $this->command($ref, 'edit', ['items' => $itemsBack]);
        $this->denied(409, fn () => $flow->preview($this->manual, $edit3));

        // Explicit reprice=true + renewed customer agreement succeeds and atomically releases C1's D2 usage while keeping C2!
        $edit3Reprice = $edit3 + ['reprice' => true];
        $prop3 = $flow->preview($this->manual, $edit3Reprice)['proposal'];
        // Gross: 1000 + 4000 + 500 = 5500; C1 paused (dropped), C2 = 1000 off, delivery = 80 -> 4580 (458000).
        self::assertSame(458000, $prop3['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $edit3Reprice + ['agreed' => true, 'fingerprint' => $prop3['fingerprint']]);
        self::assertSame(0, collect(Offers::listing())->firstWhere('campaign', $c1['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $c2['campaign'])['used']);
        self::assertSame(2, Inventory::balances([$skuB])[$skuB]->reserved);

        // Old immutable revisions 1..4 all replay cleanly via Ledger::read().
        self::assertSame(458000, Ledger::read($this->order($ref))->summary()['total']);
        self::assertSame(4, DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->count());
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

    public function test_synthetic_http_checkout_status_studio_compatibility_and_inactive_public_activation(): void
    {
        $sku = $this->piece(120000, 8);
        $items = [['sku' => $sku, 'quantity' => 2]];

        // 1. Default-disabled guard: when commerce.advanced_promotions is false,
        //    Studio HTTP /desk/offer MUST reject advanced rule types and /desk/compatibility MUST refuse (403).
        $this->loginWith($this->device);
        $this->desk('/desk/offer', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'action' => 'draft',
                'rule' => [
                    'name' => 'HTTP Blocked BxGy',
                    'type' => 'bxgy',
                    'reward_type' => 'percent',
                    'value' => 5000,
                    'buy_quantity' => 1,
                    'get_quantity' => 1,
                    'max_repetitions' => 1,
                    'qualifier' => ['skus' => [$sku]],
                    'reward' => ['skus' => [$sku]],
                ],
            ],
        ], JSON_THROW_ON_ERROR), advanced: false)->assertStatus(422);
        $this->desk('/desk/compatibility', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => ['pairs' => []],
        ], JSON_THROW_ON_ERROR), advanced: false)->assertStatus(403);
        config(['commerce.advanced_promotions' => true]);

        // 2. Publish advanced offers through isolated domain path, then test real guest & Studio HTTP paths.
        $bxgy = $this->publishAdvanced([
            'name' => 'HTTP BOGO 50%',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'coupon' => 'SECRET-VIP',
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items, 5);
        $deliv = $this->publishAdvanced([
            'name' => 'HTTP Free Outside Delivery',
            'type' => 'delivery',
            'value' => 12000,
            'skus' => [$sku],
        ], $items, 5);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$bxgy['campaign'], $deliv['campaign']]]);

        // Verify default inactive public flag blocks public advanced quote via HTTP (409).
        config(['commerce.advanced_promotions' => false]);
        $this->shop('/checkout')->assertOk();
        $this->shop('/checkout/quote', json_encode(['items' => $items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR))
            ->assertStatus(409);

        // Enable isolated test gate for synthetic HTTP verification.
        config(['commerce.advanced_promotions' => true]);

        // Guest HTTP quote — Zone::Unknown (2 scenarios) & Zone::Inside (1 scenario) with private coupon.
        $unknownQuote = $this->shop('/checkout/quote', json_encode([
            'items' => $items,
            'coupon' => 'SECRET-VIP',
            'district' => 'Unknown District',
            'area' => 'Unknown Area',
        ], JSON_THROW_ON_ERROR))->assertOk();
        self::assertCount(2, $unknownQuote->json('price'));
        self::assertSame(180000, $unknownQuote->json('terms.total_min'));
        self::assertSame(180000, $unknownQuote->json('terms.total_max'));

        $knownQuote = $this->shop('/checkout/quote', json_encode([
            'items' => $items,
            'coupon' => 'SECRET-VIP',
            'district' => 'Sample',
            'area' => 'Example',
        ], JSON_THROW_ON_ERROR))->assertOk();
        $quoteBody = (string) $knownQuote->getContent();
        self::assertStringNotContainsString('segments', $quoteBody);
        self::assertStringNotContainsString('exact_discount_bps', $quoteBody);
        self::assertStringNotContainsString('SECRET-VIP', $quoteBody);
        self::assertSame(180000, $knownQuote->json('terms.total_max'));
        self::assertSame([$bxgy['campaign'], $deliv['campaign']], $knownQuote->json('price.0.campaigns'));

        // Guest HTTP checkout submit + receipt + private status page.
        $this->shop('/checkout', json_encode([
            'items' => $items,
            'coupon' => 'SECRET-VIP',
            'fingerprint' => $knownQuote->json('fingerprint'),
            'agreed' => true,
            'contact' => [
                'name' => 'HTTP Guest',
                'phone' => '01711000000',
                'district' => 'Sample',
                'area' => 'Example',
                'address' => 'House 1 Road 2',
                'note' => '',
            ],
        ], JSON_THROW_ON_ERROR))->assertNoContent();

        $receiptHtml = (string) $this->shop('/receipt')->assertOk()->getContent();
        self::assertStringContainsString('1,800', $receiptHtml);
        self::assertStringNotContainsString('segments', $receiptHtml);
        self::assertStringNotContainsString('SECRET-VIP', $receiptHtml);
        self::assertSame(1, preg_match('/\/order#([a-f0-9]{32}\.[a-zA-Z0-9_-]{43})/', $receiptHtml, $match));
        $code = $match[1];
        $reference = explode('.', $code)[0];

        $this->shop('/order')->assertOk();
        $this->shop('/order', json_encode(['code' => $code], JSON_THROW_ON_ERROR))->assertNoContent();
        $statusHtml = (string) $this->shop('/order/status')->assertOk()->getContent();
        self::assertStringContainsString('1,800', $statusHtml);
        self::assertStringNotContainsString('segments', $statusHtml);
        self::assertStringNotContainsString('exact_discount_bps', $statusHtml);
        self::assertStringNotContainsString('SECRET-VIP', $statusHtml);

        // Studio HTTP read, quote, direct, confirm, pack, dispatch on v3 orders.
        $orderId = (int) $this->order($reference)->id;
        $studioOrder = $this->desk('/desk/read', json_encode(['data' => ['screen' => 'order', 'id' => $orderId]], JSON_THROW_ON_ERROR))->assertOk();
        $studioBody = (string) $studioOrder->getContent();
        self::assertStringNotContainsString('exact_benefit_bps', $studioBody);
        self::assertStringNotContainsString('segments', $studioBody);
        self::assertSame(180000, $studioOrder->json('order.terms.total_max'));
        self::assertCount(2, $studioOrder->json('order.price.0.selected'));

        $this->desk('/desk/read', json_encode(['data' => ['screen' => 'offers']], JSON_THROW_ON_ERROR))->assertOk();

        $studioQuote = $this->desk('/desk/quote', json_encode([
            'zone' => 'inside',
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'items' => $items,
                'coupon' => 'SECRET-VIP',
                'contact' => [
                    'name' => 'Studio Direct Guest',
                    'phone' => '01722000000',
                    'district' => 'Sample',
                    'area' => 'Example',
                    'address' => 'House 9 Road 4',
                    'note' => '',
                ],
            ],
        ], JSON_THROW_ON_ERROR))->assertOk();
        self::assertSame(180000, $studioQuote->json('terms.total_max'));

        $this->desk('/desk/direct', json_encode([
            'zone' => 'inside',
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'items' => $items,
                'coupon' => 'SECRET-VIP',
                'fingerprint' => $studioQuote->json('fingerprint'),
                'agreed' => true,
                'contact' => [
                    'name' => 'Studio Direct Guest',
                    'phone' => '01722000000',
                    'district' => 'Sample',
                    'area' => 'Example',
                    'address' => 'House 9 Road 4',
                    'note' => '',
                ],
            ],
        ], JSON_THROW_ON_ERROR))->assertOk()->assertJsonStructure(['id']);

        $this->desk('/desk/change', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => ['action' => 'confirm', 'reference' => $reference, 'version' => 1, 'revision' => 1, 'agreed' => true],
        ], JSON_THROW_ON_ERROR))->assertOk()->assertJsonPath('status', 'confirmed');

        $this->desk('/desk/change', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => ['action' => 'pack', 'reference' => $reference, 'version' => 2, 'revision' => 1, 'checked' => true],
        ], JSON_THROW_ON_ERROR))->assertOk()->assertJsonPath('status', 'packed');

        $this->desk('/desk/change', json_encode([
            'key' => bin2hex(random_bytes(32)),
            'data' => ['action' => 'dispatch', 'reference' => $reference, 'version' => 3, 'revision' => 1, 'handed_over' => true, 'tracking' => 'HTTP-V3'],
        ], JSON_THROW_ON_ERROR))->assertOk()->assertJsonPath('status', 'dispatched');
    }
}
