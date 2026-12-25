<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\CaseBook;
use App\Finance\CaseOrigin;
use App\Finance\CaseStock;
use App\Finance\Delivery;
use App\Finance\Funds;
use App\Finance\Ledger;
use App\Orders\Lifecycle;
use App\Orders\Selection;
use App\Orders\Zone;
use App\Pricing\Offers;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ReplacementReturnFoundationTest extends OrderTestCase
{
    private int $orderId;

    private int $origLine;

    private int $version = 0;

    private int $repSku;

    private string $ref;

    private function today(): string
    {
        return now('Asia/Dhaka')->toDateString();
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function send(array $data): array
    {
        $command = array_filter(
            $data + ['version' => 4, 'revision' => 1, 'reference' => $this->ref, 'finance' => $this->version, 'verified' => true],
            static fn ($v): bool => $v !== null,
        );
        $result = (new Lifecycle)->perform($this->manual, random_bytes(32), $command);
        $this->version = $result['finance'] ?? $this->version;

        return $result;
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    private function step(int $no, string $step, array $payload = []): array
    {
        return $this->send(['action' => 'case', 'case_no' => $no ?: null, 'step' => $step, 'payload' => $payload]);
    }

    /**
     * Create a delivered original order (BDT 1,200 x $qty + BDT 80 delivery).
     *
     * @return array{order_id:int,line:int,sku:int,rep_sku:int}
     */
    private function seedDeliveredOrder(int $qty = 1, int $repPrice = 100000, int $repStock = 5): array
    {
        $this->sku = $this->piece(120000, 10);
        $this->repSku = $this->piece($repPrice, $repStock);
        $this->items = [['sku' => $this->sku, 'quantity' => $qty]];
        $this->version = 0;
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $receipt = $this->orders->submit($this->web, random_bytes(32), $this->body($quote), Zone::Inside);
        $this->ref = $receipt->reference;
        $this->orderId = (int) DB::table('orders')->where('reference', $this->ref)->sole()->id;
        $revId = (int) DB::table('order_revisions')->where('order_id', $this->orderId)->sole()->id;
        $this->origLine = (int) DB::table('order_lines')->where('revision_id', $revId)->sole()->id;

        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
        $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'ORIG-1', 'handed_over' => true, 'exact_agreed' => true, 'verified' => null]);
        $this->send([
            'action' => 'outcome',
            'day' => $this->today(),
            'fee' => 8000,
            'agreed' => true,
            'lines' => [['line' => $this->origLine, 'accepted' => $qty, 'returning' => 0, 'missing' => 0]],
        ]);
        $this->send(['action' => 'collection', 'amount' => 120000 * $qty + 8000]);

        return ['order_id' => $this->orderId, 'line' => $this->origLine, 'sku' => $this->sku, 'rep_sku' => $this->repSku];
    }

    /**
     * Build a standalone CaseBook + Funds fixture with one accepted original parcel
     * and one delivered/accepted replacement shipment for pure domain verification.
     *
     * @return array{book:CaseBook,funds:Funds,delivery:Delivery,parent_case:int,shipment:int,outcome:int,rep_line:array<string,mixed>,day:string,now:string}
     */
    private function buildStandaloneExchangeFixture(int $origQty = 1, int $repQty = 1, int $repAccepted = 1, int $repPrice = 100000, int $repFee = 8000, bool $resolveParent = true, bool $verifyParentGross = true): array
    {
        $this->seedDeliveredOrder($origQty, $repPrice, max(5, $repQty + 2));
        $day = $this->today();
        $stamp = $day.'T10:00';
        $t0 = CarbonImmutable::parse($day.' 10:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');
        $t1 = CarbonImmutable::parse($day.' 11:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');

        $delivery = new Delivery($this->orderId, 2);
        $origTotal = $delivery->outcome([
            'day' => $day,
            'fee' => 8000,
            'agreed' => true,
            'lines' => [['line' => $this->origLine, 'accepted' => $origQty, 'returning' => 0, 'missing' => 0]],
        ], 3, $t0);
        $funds = new Funds;
        $delivery->collect([], 4, $origTotal, $funds, $t0);
        $book = new CaseBook($this->orderId, $delivery, $origTotal);

        $repLine = DB::transaction(fn () => Selection::lock([$this->repSku])->sale($this->repSku, $repQty));

        // Parent Case 5: exchange 1 original unit (120,000) for $repQty x $repPrice + $repFee.
        $book->apply([
            'step' => 'request',
            'case_no' => null,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'fit',
                'items' => [['line' => $this->origLine, 'quantity' => 1]],
                'received_at' => $stamp,
                'requested_at' => $stamp,
            ],
        ], 5, $t0, $funds);
        $book->apply([
            'step' => 'approve',
            'case_no' => 5,
            'payload' => ['agreed' => true, 'fee' => $repFee, 'line' => $repLine],
        ], 6, $t0, $funds);
        $book->apply([
            'step' => 'inspect',
            'case_no' => 5,
            'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ], 7, $t0, $funds);
        $funds->release();
        $book->allocate($funds);
        $refundDue = max(0, $funds->net() - $book->total());
        $book->reconcile($refundDue, 7, 'case', ['case_no' => 5, 'step' => 'inspect'], null, $t0);
        if ($refundDue > 0) {
            $funds->refund(8, $refundDue, $refundDue);
            $book->reconcile(0, 8, 'refund', ['case_no' => 5], null, $t0);
        }
        $book->apply(['step' => 'pack', 'case_no' => 5, 'payload' => []], 9, $t0, $funds);
        $cod = $book->cases[5]['due'];
        $book->apply([
            'step' => 'dispatch',
            'case_no' => 5,
            'payload' => ['tracking' => Crypt::encryptString('REP-1'), 'handed_over' => true, 'cod' => $cod],
        ], 10, $t0, $funds);
        $book->apply([
            'step' => 'outcome',
            'case_no' => 5,
            'payload' => [
                'day' => $day,
                'fee' => $repFee,
                'agreed' => true,
                'lines' => [['line' => 10, 'accepted' => $repAccepted, 'returning' => $repQty - $repAccepted, 'missing' => 0]],
            ],
        ], 11, $t1, $funds);
        $funds->release();
        $book->allocate($funds);
        $book->reconcile(max(0, $funds->net() - $book->total()), 11, 'case', ['case_no' => 5, 'step' => 'outcome'], null, $t1);

        if ($verifyParentGross) {
            $book->apply([
                'step' => 'collection',
                'case_no' => 5,
                'payload' => ['amount' => $cod],
            ], 12, $t1, $funds);
            $funds->release();
            $book->allocate($funds);
            $book->reconcile(max(0, $funds->net() - $book->total()), 12, 'case', ['case_no' => 5, 'step' => 'collection'], null, $t1);
        }

        if ($resolveParent && $verifyParentGross && $repAccepted === $repQty) {
            $book->apply(['step' => 'resolve', 'case_no' => 5, 'payload' => []], 13, $t1, $funds);
        }

        return [
            'book' => $book,
            'funds' => $funds,
            'delivery' => $delivery,
            'parent_case' => 5,
            'shipment' => 10,
            'outcome' => 11,
            'rep_line' => $repLine,
            'day' => $day,
            'now' => $t1,
        ];
    }

    public function test_case_origin_validation_and_rejection_of_cross_order_future_cycle_forged_and_depth_limit(): void
    {
        $f = $this->buildStandaloneExchangeFixture();
        $book = $f['book'];
        $repLine = $f['rep_line'];
        $validInput = [
            'kind' => 'replacement',
            'order_id' => $this->orderId,
            'parent_case' => 5,
            'shipment' => 10,
            'outcome' => 11,
            'sku_id' => $repLine['sku_id'],
            'edition_id' => $repLine['edition_id'],
        ];

        $canonical = $book->canonicalOrigin($validInput);
        self::assertSame([
            'version' => 1,
            'order_id' => $this->orderId,
            'kind' => 'replacement',
            'parent_case' => 5,
            'shipment' => 10,
            'outcome' => 11,
            'line' => 10,
            'sku_id' => $repLine['sku_id'],
            'edition_id' => $repLine['edition_id'],
            'unit_price' => 100000,
            'accepted_quantity' => 1,
            'source_day' => $f['day'],
            'depth' => 1,
        ], $canonical);

        // Cross-order reference rejected.
        $this->denied(409, fn () => CaseOrigin::validateInput(['order_id' => $this->orderId + 999] + $validInput, $this->orderId));
        // Wrong kind, missing/extra keys, non-positive ids rejected.
        $this->denied(422, fn () => CaseOrigin::validateInput(['kind' => 'original'] + $validInput, $this->orderId));
        $this->denied(422, fn () => CaseOrigin::validateInput($validInput + ['extra' => 1], $this->orderId));
        $this->denied(422, fn () => CaseOrigin::validateInput(array_diff_key($validInput, ['edition_id' => true]), $this->orderId));
        // Cycle / self-reference / backwards entry order rejected.
        $this->denied(422, fn () => CaseOrigin::validateInput(['parent_case' => 10, 'shipment' => 10] + $validInput, $this->orderId));
        $this->denied(422, fn () => CaseOrigin::validateInput(['shipment' => 11, 'outcome' => 11] + $validInput, $this->orderId));
        $this->denied(422, fn () => CaseOrigin::validateInput(['parent_case' => 12, 'shipment' => 10, 'outcome' => 11] + $validInput, $this->orderId));
        // Nonexistent parent / forged shipment / forged outcome / forged SKU / forged edition rejected.
        $this->denied(409, fn () => $book->canonicalOrigin(['parent_case' => 99, 'shipment' => 100, 'outcome' => 101] + $validInput));
        $this->denied(409, fn () => $book->canonicalOrigin(['shipment' => 9, 'outcome' => 11] + $validInput));
        $this->denied(409, fn () => $book->canonicalOrigin(['outcome' => 12] + $validInput));
        $this->denied(409, fn () => $book->canonicalOrigin(['sku_id' => $this->sku] + $validInput));
        $this->denied(409, fn () => $book->canonicalOrigin(['edition_id' => $repLine['edition_id'] + 999] + $validInput));
        // Future source outcome (>= child entry) rejected.
        $this->denied(409, fn () => CaseOrigin::resolve($this->orderId, $book->cases[5], new Delivery($this->orderId, 10, $book->cases[5]), $validInput, 11));

        // Canonical replay verification rejects any single-field tampering.
        $this->denied(409, fn () => CaseOrigin::verifyCanonical(['unit_price' => 120000] + $canonical, $canonical));
        $this->denied(409, fn () => CaseOrigin::verifyCanonical(['depth' => 2] + $canonical, $canonical));

        // Failed replacement (0 accepted) rejected with 422 No accepted replacement units.
        $failed = $this->buildStandaloneExchangeFixture(1, 1, 0, 100000, 0, false, true);
        $failedInput = [
            'kind' => 'replacement',
            'order_id' => $this->orderId,
            'parent_case' => 5,
            'shipment' => 10,
            'outcome' => 11,
            'sku_id' => $failed['rep_line']['sku_id'],
            'edition_id' => $failed['rep_line']['edition_id'],
        ];
        $this->denied(422, fn () => $failed['book']->canonicalOrigin($failedInput));
        self::assertSame([], $failed['book']->eligibleReplacements());

        // Depth bound (MAX_DEPTH = 16) enforced.
        $deepParent = $book->cases[5];
        $deepParent['origin'] = ['depth' => CaseOrigin::MAX_DEPTH];
        $repParcel = new Delivery($this->orderId, 10, $book->cases[5]);
        $repParcel->outcome(['day' => $f['day'], 'fee' => 8000, 'agreed' => true, 'lines' => [['line' => 10, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]], 11, $f['now']);
        $this->denied(422, fn () => CaseOrigin::resolve($this->orderId, $deepParent, $repParcel, $validInput, 20));
    }

    public function test_mandatory_golden_financial_example_and_subsequent_exchange_conservation(): void
    {
        // Golden Example 1 (Section 6):
        // Original merch 1,200 + delivery 80 = 1,280 (verified receipt 1,280).
        // First exchange: credit original 1,200 once; replacement #1 = 1,000 + delivery 80.
        // Obligation = 1,160; refund 120 recorded -> verified net receipts = 1,160.
        // Parent Case 5 resolved.
        $f = $this->buildStandaloneExchangeFixture(1, 1, 1, 100000, 8000, resolveParent: true);
        $book = $f['book'];
        $funds = $f['funds'];
        self::assertSame('resolved', $book->cases[5]['stage']);
        self::assertSame(116000, $book->total());
        self::assertSame(116000, $funds->net());
        self::assertSame([
            0 => ['total' => 8000, 'merchandise' => 0],
            5 => ['total' => 108000, 'merchandise' => 100000],
        ], $book->sourceLiabilities());

        $origin = $book->canonicalOrigin([
            'kind' => 'replacement',
            'order_id' => $this->orderId,
            'parent_case' => 5,
            'shipment' => 10,
            'outcome' => 11,
            'sku_id' => $f['rep_line']['sku_id'],
            'edition_id' => $f['rep_line']['edition_id'],
        ]);
        $stamp = $f['day'].'T12:00';
        $t2 = CarbonImmutable::parse($f['day'].' 12:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');

        // Child Case 14: merchant-fault defect return of accepted BDT 1,000 replacement, no replacement, fee = 0.
        $book->apply([
            'step' => 'request',
            'case_no' => null,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'defect',
                'origin' => $origin,
                'items' => [['line' => 10, 'quantity' => 1]],
                'received_at' => $stamp,
                'requested_at' => $stamp,
            ],
        ], 14, $t2, $funds);
        // Merchant-fault fee > 0 rejected.
        $this->denied(422, fn () => $book->apply(['step' => 'approve', 'case_no' => 14, 'payload' => ['agreed' => true, 'fee' => 8000]], 15, $t2, $funds));
        // Preview shows exact source merchandise remaining 100,000 -> 0, projected order total 16,000, refund due 100,000.
        $preview = $book->previewApproval(14, ['fee' => 0], $book->total(), $funds->net());
        self::assertFalse($preview['advanced_promotional']);
        self::assertNull($preview['default_treatment']);
        self::assertSame(100000, $preview['merchandise_liability_before']);
        self::assertSame(100000, $preview['options']['original_net']['credit']);
        self::assertSame(0, $preview['options']['original_net']['remaining_merchandise_liability']);
        self::assertSame(16000, $preview['options']['original_net']['projected_total']);
        self::assertSame(100000, $preview['options']['original_net']['projected_refund']);
        self::assertNull($preview['options']['retained_basket']);

        // Approval alone does NOT restock or adjust total yet.
        $book->apply(['step' => 'approve', 'case_no' => 14, 'payload' => ['agreed' => true, 'fee' => 0]], 15, $t2, $funds);
        self::assertSame([], $book->restock);
        self::assertSame(116000, $book->total());

        // Inspect (damaged -> 0 restock) + finalize.
        $book->apply([
            'step' => 'inspect',
            'case_no' => 14,
            'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 10, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]],
        ], 16, $t2, $funds);
        self::assertSame([], $book->restock);
        $funds->release();
        $book->allocate($funds);
        $refundDue = max(0, $funds->net() - $book->total());
        $book->reconcile($refundDue, 16, 'case', ['case_no' => 14, 'step' => 'inspect'], null, $t2);

        // Independently calculated assertions:
        // Original bucket 0 stays 8,000 (not credited twice!); parent bucket 5 becomes 8,000 (0 merch + 8,000 delivery fee).
        // Total obligation = 16,000 (BDT 160); verified receipts still 116,000 (no refund assumed transferred); refund due = 100,000 (BDT 1,000).
        self::assertSame([
            0 => ['total' => 8000, 'merchandise' => 0],
            5 => ['total' => 8000, 'merchandise' => 0],
            14 => ['total' => 0, 'merchandise' => 0],
        ], $book->sourceLiabilities());
        self::assertSame(16000, $book->total());
        self::assertSame(116000, $funds->net());
        self::assertSame(100000, $book->refundLimit(14));
        self::assertSame(0, $book->cases[5]['due']);
        self::assertSame('resolved', $book->cases[5]['stage']);

        // Equivalent subsequent exchange example with second replacement at different agreed price (BDT 1,350 = 135,000) + third-gen return.
        $f2 = $this->buildStandaloneExchangeFixture(1, 1, 1, 100000, 8000, resolveParent: true);
        $book2 = $f2['book'];
        $funds2 = $f2['funds'];
        $secondSku = $this->piece(135000, 3);
        $secondLine = DB::transaction(fn () => Selection::lock([$secondSku])->sale($secondSku, 1));
        $origin2 = $book2->canonicalOrigin([
            'kind' => 'replacement',
            'order_id' => $this->orderId,
            'parent_case' => 5,
            'shipment' => 10,
            'outcome' => 11,
            'sku_id' => $f2['rep_line']['sku_id'],
            'edition_id' => $f2['rep_line']['edition_id'],
        ]);
        $book2->apply([
            'step' => 'request',
            'case_no' => null,
            'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin2, 'items' => [['line' => 10, 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp],
        ], 14, $t2, $funds2);
        $book2->apply([
            'step' => 'approve',
            'case_no' => 14,
            'payload' => ['agreed' => true, 'fee' => 0, 'line' => $secondLine],
        ], 15, $t2, $funds2);
        $book2->apply([
            'step' => 'inspect',
            'case_no' => 14,
            'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 10, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ], 16, $t2, $funds2);
        self::assertSame([$f2['rep_line']['sku_id'] => 1], $book2->restock);
        $funds2->release();
        $book2->allocate($funds2);
        $book2->reconcile(max(0, $funds2->net() - $book2->total()), 16, 'case', ['case_no' => 14, 'step' => 'inspect'], null, $t2);

        // Obligation = 8,000 (orig fee) + 8,000 (rep1 fee) + 135,000 (rep2) = 151,000.
        // Verified receipts = 116,000 -> customer owes 35,000 COD on replacement #2.
        self::assertSame(151000, $book2->total());
        self::assertSame(35000, $book2->cases[14]['due']);
        self::assertSame(0, $book2->cases[5]['due']);
        $book2->apply(['step' => 'pack', 'case_no' => 14, 'payload' => []], 17, $t2, $funds2);
        $book2->apply(['step' => 'dispatch', 'case_no' => 14, 'payload' => ['tracking' => Crypt::encryptString('REP-2'), 'handed_over' => true, 'cod' => 35000]], 18, $t2, $funds2);
        $book2->apply(['step' => 'outcome', 'case_no' => 14, 'payload' => ['day' => $f2['day'], 'fee' => 0, 'agreed' => true, 'lines' => [['line' => 18, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]], 19, $t2, $funds2);
        $book2->apply(['step' => 'collection', 'case_no' => 14, 'payload' => ['amount' => 35000]], 20, $t2, $funds2);
        $funds2->release();
        $book2->allocate($funds2);
        $book2->reconcile(0, 20, 'case', ['case_no' => 14, 'step' => 'collection'], null, $t2);
        $book2->apply(['step' => 'resolve', 'case_no' => 14, 'payload' => []], 21, $t2, $funds2);
        self::assertSame(151000, $funds2->net());

        // Grandchild Case 22 (depth = 2) returning Replacement #2 (135,000):
        $origin3 = $book2->canonicalOrigin([
            'kind' => 'replacement',
            'order_id' => $this->orderId,
            'parent_case' => 14,
            'shipment' => 18,
            'outcome' => 19,
            'sku_id' => $secondSku,
            'edition_id' => $secondLine['edition_id'],
        ]);
        self::assertSame(2, $origin3['depth']);
        $book2->apply([
            'step' => 'request',
            'case_no' => null,
            'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin3, 'items' => [['line' => 18, 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp],
        ], 22, $t2, $funds2);
        $book2->apply(['step' => 'approve', 'case_no' => 22, 'payload' => ['agreed' => true, 'fee' => 0]], 23, $t2, $funds2);
        $book2->apply(['step' => 'inspect', 'case_no' => 22, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 18, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]]], 24, $t2, $funds2);
        $funds2->release();
        $book2->allocate($funds2);
        $book2->reconcile(max(0, $funds2->net() - $book2->total()), 24, 'case', ['case_no' => 22, 'step' => 'inspect'], null, $t2);

        self::assertSame([
            0 => ['total' => 8000, 'merchandise' => 0],
            5 => ['total' => 8000, 'merchandise' => 0],
            14 => ['total' => 0, 'merchandise' => 0],
            22 => ['total' => 0, 'merchandise' => 0],
        ], $book2->sourceLiabilities());
        self::assertSame(16000, $book2->total());
        self::assertSame(135000, $book2->refundLimit(22));
    }

    public function test_same_sku_distinction_partial_acceptance_disjoint_ordinals_and_replacement_receipt_window(): void
    {
        // Original order: 2 x SKU A @ 120,000.
        $this->seedDeliveredOrder(2, 100000, 5);
        $day0 = $this->today();
        $day1 = CarbonImmutable::parse($day0, 'Asia/Dhaka')->addDay()->toDateString();
        $day2 = CarbonImmutable::parse($day0, 'Asia/Dhaka')->addDays(2)->toDateString();
        $t0 = CarbonImmutable::parse($day0.' 10:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');
        $t1 = CarbonImmutable::parse($day1.' 10:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');
        $t2 = CarbonImmutable::parse($day2.' 10:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');
        $future = CarbonImmutable::parse($day2.' 10:00:00', 'Asia/Dhaka')->addDays(5)->utc()->format('Y-m-d H:i:s.u');

        $delivery = new Delivery($this->orderId, 2);
        $origTotal = $delivery->outcome([
            'day' => $day0,
            'fee' => 8000,
            'agreed' => true,
            'lines' => [['line' => $this->origLine, 'accepted' => 2, 'returning' => 0, 'missing' => 0]],
        ], 3, $future);
        $funds = new Funds;
        $delivery->collect([], 4, $origTotal, $funds, $t0);
        $book = new CaseBook($this->orderId, $delivery, $origTotal);

        // Two distinct replacement shipments BOTH containing the EXACT SAME SKU ($this->sku) at different historical editions/prices!
        $skuRow = DB::table('skus')->find($this->sku);
        $origEdition = DB::table('editions')->where('product_id', $skuRow->product_id)->first();
        $content = json_decode($origEdition->content, true, flags: JSON_THROW_ON_ERROR);
        $ed1Id = DB::table('editions')->insertGetId([
            'product_id' => $skuRow->product_id, 'revision' => 2, 'price' => 130000,
            'content' => json_encode(['price' => 130000] + $content, JSON_THROW_ON_ERROR),
            'created_at' => $t0,
        ]);
        $ed2Id = DB::table('editions')->insertGetId([
            'product_id' => $skuRow->product_id, 'revision' => 3, 'price' => 140000,
            'content' => json_encode(['price' => 140000] + $content, JSON_THROW_ON_ERROR),
            'created_at' => $t1,
        ]);
        // Publish a higher live price (200,000) to prove live catalogue prices are never used.
        $edLiveId = DB::table('editions')->insertGetId([
            'product_id' => $skuRow->product_id, 'revision' => 4, 'price' => 200000,
            'content' => json_encode(['price' => 200000] + $content, JSON_THROW_ON_ERROR),
            'created_at' => $t2,
        ]);
        DB::table('products')->where('id', $skuRow->product_id)->update(['published' => $edLiveId, 'revision' => 4]);

        $repLine1 = ['sku_id' => $this->sku, 'edition_id' => $ed1Id, 'name' => $content['name'], 'kind' => $content['kind'], 'colour' => $content['variants'][0]['colour'] ?? null, 'size' => $content['variants'][0]['size'] ?? null, 'quantity' => 2, 'unit_price' => 130000, 'line_total' => 260000];
        $repLine2 = ['sku_id' => $this->sku, 'edition_id' => $ed2Id, 'name' => $content['name'], 'kind' => $content['kind'], 'colour' => $content['variants'][0]['colour'] ?? null, 'size' => $content['variants'][0]['size'] ?? null, 'quantity' => 2, 'unit_price' => 140000, 'line_total' => 280000];

        // Case 5: exchange 1 original SKU A -> Replacement #1 = 2 x SKU A @ 130,000; partial acceptance: 1 accepted, 1 returning on day1!
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'fit', 'items' => [['line' => $this->origLine, 'quantity' => 1]], 'received_at' => $day0.'T10:00', 'requested_at' => $day0.'T10:00']], 5, $t0, $funds);
        $book->apply(['step' => 'approve', 'case_no' => 5, 'payload' => ['agreed' => true, 'fee' => 8000, 'line' => $repLine1]], 6, $t0, $funds);
        $book->apply(['step' => 'inspect', 'case_no' => 5, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]], 7, $t0, $funds);
        $funds->release();
        $book->allocate($funds);
        $book->apply(['step' => 'pack', 'case_no' => 5, 'payload' => []], 8, $t0, $funds);
        $book->apply(['step' => 'dispatch', 'case_no' => 5, 'payload' => ['tracking' => Crypt::encryptString('SAMESKU-1'), 'handed_over' => true, 'cod' => $book->cases[5]['due']]], 9, $t0, $funds);
        $book->apply(['step' => 'outcome', 'case_no' => 5, 'payload' => ['day' => $day1, 'fee' => 8000, 'agreed' => true, 'lines' => [['line' => 9, 'accepted' => 1, 'returning' => 1, 'missing' => 0]]]], 10, $t1, $funds);
        $book->apply(['step' => 'collection', 'case_no' => 5, 'payload' => ['amount' => 18000]], 11, $t1, $funds);
        $funds->release();
        $book->allocate($funds);

        // Case 12: exchange 2nd original SKU A -> Replacement #2 = 2 x SKU A @ 140,000; all 2 accepted on day2!
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'fit', 'items' => [['line' => $this->origLine, 'quantity' => 1]], 'received_at' => $day0.'T11:00', 'requested_at' => $day0.'T11:00']], 12, $t1, $funds);
        $book->apply(['step' => 'approve', 'case_no' => 12, 'payload' => ['agreed' => true, 'fee' => 8000, 'line' => $repLine2]], 13, $t1, $funds);
        $book->apply(['step' => 'inspect', 'case_no' => 12, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]], 14, $t1, $funds);
        $funds->release();
        $book->allocate($funds);
        $book->apply(['step' => 'pack', 'case_no' => 12, 'payload' => []], 15, $t1, $funds);
        $book->apply(['step' => 'dispatch', 'case_no' => 12, 'payload' => ['tracking' => Crypt::encryptString('SAMESKU-2'), 'handed_over' => true, 'cod' => $book->cases[12]['due']]], 16, $t1, $funds);
        $book->apply(['step' => 'outcome', 'case_no' => 12, 'payload' => ['day' => $day2, 'fee' => 8000, 'agreed' => true, 'lines' => [['line' => 16, 'accepted' => 2, 'returning' => 0, 'missing' => 0]]]], 17, $t2, $funds);
        $book->apply(['step' => 'collection', 'case_no' => 12, 'payload' => ['amount' => $book->cases[12]['cod']]], 18, $t2, $funds);
        $funds->release();
        $book->allocate($funds);
        $book->apply(['step' => 'resolve', 'case_no' => 12, 'payload' => []], 19, $t2, $funds);

        $elig = $book->eligibleReplacements();
        self::assertSame([5, 12], array_keys($elig));
        self::assertSame(['First replacement', 1, 130000, $day1], [$elig[5]['label'], $elig[5]['remaining'], $elig[5]['unit_price'], $elig[5]['day']]);
        self::assertSame(['Later replacement', 2, 140000, $day2], [$elig[12]['label'], $elig[12]['remaining'], $elig[12]['unit_price'], $elig[12]['day']]);
        // Original parcel has 0 eligible remaining while both replacements are independently eligible!
        self::assertSame(['accepted' => 0, 'returning' => 0, 'missing' => 0], $book->eligible()[$this->origLine]);

        // Replacement #1: unaccepted returning unit cannot be claimed via accepted-replacement path; only 1 accepted unit is claimable.
        $origin1 = $book->canonicalOrigin($elig[5]['origin']);
        $this->denied(422, fn () => $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'returning', 'reason' => 'transit', 'origin' => $origin1, 'items' => [['line' => 9, 'quantity' => 1]], 'received_at' => $day1.'T12:00', 'requested_at' => $day1.'T12:00']], 20, $future, $funds));
        $this->denied(409, fn () => $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin1, 'items' => [['line' => 9, 'quantity' => 2]], 'received_at' => $day1.'T12:00', 'requested_at' => $day1.'T12:00']], 20, $future, $funds));
        // Receipt date MUST match Replacement #1's outcome day (day1), NOT original delivery day (day0)!
        $this->denied(422, fn () => $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin1, 'items' => [['line' => 9, 'quantity' => 1]], 'received_at' => $day0.'T12:00', 'requested_at' => $day1.'T12:00']], 20, $future, $funds));

        // 72h window measured from Replacement #1's receipt (day1 12:00): 4321 minutes later is late, requires explicit exception (never auto-denied!).
        $lateReqAt = CarbonImmutable::parse($day1.' 12:00', 'Asia/Dhaka')->addMinutes(4321)->format('Y-m-d\TH:i');
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin1, 'items' => [['line' => 9, 'quantity' => 1]], 'received_at' => $day1.'T12:00', 'requested_at' => $lateReqAt]], 20, $future, $funds);
        self::assertTrue($book->cases[20]['late']);
        self::assertSame(130000, $book->cases[20]['credit']); // Historical edition 1 price, NOT 200,000 live price!
        $this->denied(422, fn () => $book->apply(['step' => 'approve', 'case_no' => 20, 'payload' => ['agreed' => true, 'fee' => 0]], 21, $future, $funds));
        $book->apply(['step' => 'approve', 'case_no' => 20, 'payload' => ['agreed' => true, 'fee' => 0, 'exception' => true]], 21, $future, $funds);
        self::assertTrue($book->cases[20]['exception']);
        // Unaccepted returning unit on Replacement #1 still completes cleanly via existing receive_back / inspect_back without overlap!
        $book->apply(['step' => 'inspect_back', 'case_no' => 5, 'payload' => ['received' => true, 'items' => [['line' => 9, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]], 22, $future, $funds);
        self::assertSame([$this->sku => 1], $book->restock);

        // Replacement #2 (2 accepted units @ 140,000): deterministic disjoint ordinals preserved across cancellation.
        $origin2 = $book->canonicalOrigin($elig[12]['origin']);
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin2, 'items' => [['line' => 16, 'quantity' => 1]], 'received_at' => $day2.'T12:00', 'requested_at' => $day2.'T12:00']], 23, $future, $funds);
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'fit', 'origin' => $origin2, 'items' => [['line' => 16, 'quantity' => 1]], 'received_at' => $day2.'T12:00', 'requested_at' => $day2.'T12:00']], 24, $future, $funds);
        self::assertSame([[0, 1]], $book->cases[23]['items'][16]['ranges']);
        self::assertSame([[1, 1]], $book->cases[24]['items'][16]['ranges']);
        self::assertSame(140000, $book->cases[23]['credit']);
        self::assertSame(140000, $book->cases[24]['credit']);
        // Duplicate 3rd claim oversubscribing Replacement #2 rejected.
        $this->denied(409, fn () => $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin2, 'items' => [['line' => 16, 'quantity' => 1]], 'received_at' => $day2.'T12:00', 'requested_at' => $day2.'T12:00']], 25, $future, $funds));

        // Cancel Case 23 -> frees [0, 1] without moving Case 24 ([1, 1])!
        $book->apply(['step' => 'cancel', 'case_no' => 23, 'payload' => []], 25, $future, $funds);
        self::assertSame(1, $book->eligibleReplacements()[12]['remaining']);
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin2, 'items' => [['line' => 16, 'quantity' => 1]], 'received_at' => $day2.'T12:00', 'requested_at' => $day2.'T12:00']], 26, $future, $funds);
        self::assertSame([[0, 1]], $book->cases[26]['items'][16]['ranges']);
        self::assertSame([[1, 1]], $book->cases[24]['items'][16]['ranges']);

        // Finalize both Case 24 (fit, fee 8,000) and Case 26 (defect, fee 0) -> Replacement #2 merchandise reaches exact 0, fee 8,000 preserved!
        $book->apply(['step' => 'approve', 'case_no' => 24, 'payload' => ['agreed' => true, 'fee' => 8000]], 27, $future, $funds);
        $book->apply(['step' => 'inspect', 'case_no' => 24, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 16, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]], 28, $future, $funds);
        $book->apply(['step' => 'approve', 'case_no' => 26, 'payload' => ['agreed' => true, 'fee' => 0]], 29, $future, $funds);
        $book->apply(['step' => 'inspect', 'case_no' => 26, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 16, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]]], 30, $future, $funds);

        $liab = $book->sourceLiabilities();
        self::assertSame(['total' => 8000, 'merchandise' => 0], $liab[12]);
        self::assertSame(['total' => 8000, 'merchandise' => 0], $liab[24]);
        self::assertSame(['total' => 0, 'merchandise' => 0], $liab[26]);
        self::assertSame(0, $book->eligibleReplacements()[12]['remaining']);
    }

    public function test_d4_original_promotional_order_untouched_and_existing_refund_deadline_preserved(): void
    {
        config(['commerce.advanced_promotions' => true]);
        $published = null;
        try {
            $this->sku = $this->piece(120000, 10);
            $this->repSku = $this->piece(100000, 5);
            Offers::setCompatibility($this->manual, random_bytes(32), []);
            $draft = Offers::changeAdvanced($this->manual, random_bytes(32), [
                'action' => 'draft',
                'rule' => [
                    'name' => 'BOGO 80%',
                    'type' => 'bxgy',
                    'reward_type' => 'percent',
                    'value' => 8000,
                    'buy_quantity' => 1,
                    'get_quantity' => 1,
                    'max_repetitions' => 1,
                    'qualifier' => ['skus' => [$this->sku]],
                    'reward' => ['skus' => [$this->sku]],
                ],
            ]);
            $items = [['sku' => $this->sku, 'quantity' => 2]];
            $prev = Offers::preview($this->manual, ['items' => $items, 'zone' => 'inside'] + $draft);
            $published = Offers::changeAdvanced($this->manual, random_bytes(32), [
                'action' => 'publish', 'reviewed' => true, 'fingerprint' => $prev['fingerprint'], 'items' => $items, 'zone' => 'inside',
            ] + $draft);

            $quote = $this->orders->quote($this->web, $items, Zone::Inside);
            $receipt = $this->orders->submit($this->web, random_bytes(32), $this->body($quote, ['items' => $items]), Zone::Inside);
            $this->ref = $receipt->reference;
            $this->orderId = (int) DB::table('orders')->where('reference', $this->ref)->sole()->id;
            $revId = (int) DB::table('order_revisions')->where('order_id', $this->orderId)->sole()->id;
            $this->origLine = (int) DB::table('order_lines')->where('revision_id', $revId)->sole()->id;
            $this->version = 0;

            $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
            $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
            $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'D4-ORIG', 'handed_over' => true, 'exact_agreed' => true, 'verified' => null]);

            $day = $this->today();
            $t1 = CarbonImmutable::parse($day.' 10:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');
            $t2 = CarbonImmutable::parse($day.' 14:00:00', 'Asia/Dhaka')->utc()->format('Y-m-d H:i:s.u');
            $delivery = new Delivery($this->orderId, 2);
            // Full acceptance: 144,000 merch + 8,000 delivery = 152,000.
            $origTotal = $delivery->outcome([
                'day' => $day, 'fee' => 8000, 'agreed' => true, 'adjustment_version' => 1,
                'lines' => [['line' => $this->origLine, 'accepted' => 2, 'returning' => 0, 'missing' => 0]],
            ], 3, $t1);
            self::assertSame(152000, $origTotal);
            $funds = new Funds;
            $delivery->collect([], 4, 152000, $funds, $t1);
            $book = new CaseBook($this->orderId, $delivery, 152000);

            $repLine = DB::transaction(fn () => Selection::lock([$this->repSku])->sale($this->repSku, 1));
            // Parent Case 5: defect return of unit 0 (120,000 original_net), exchanged for BDT 1,000 (100,000), fee 0 -> 20,000 refund due at t1+48h!
            $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'items' => [['line' => $this->origLine, 'quantity' => 1]], 'received_at' => $day.'T10:00', 'requested_at' => $day.'T10:00']], 5, $t1, $funds);
            $book->apply(['step' => 'approve', 'case_no' => 5, 'payload' => ['agreed' => true, 'fee' => 0, 'treatment' => 'original_net', 'adjustment_version' => 1, 'line' => $repLine]], 6, $t1, $funds);
            $book->apply(['step' => 'inspect', 'case_no' => 5, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]]], 7, $t1, $funds);
            $funds->release();
            $book->allocate($funds);
            $book->reconcile(max(0, $funds->net() - $book->total()), 7, 'case', ['case_no' => 5, 'step' => 'inspect'], null, $t1);
            $firstDeadline = $book->deadline();
            self::assertSame(CarbonImmutable::parse($t1, 'UTC')->addHours(48)->format('Y-m-d H:i:s.u'), $firstDeadline);
            self::assertSame(24000, $book->merchandiseRemaining());

            // Dispatch & deliver Replacement #1 (leaving Case 5's 20,000 refund unpaid to test deadline preservation!).
            $book->apply(['step' => 'pack', 'case_no' => 5, 'payload' => []], 8, $t1, $funds);
            $book->apply(['step' => 'dispatch', 'case_no' => 5, 'payload' => ['tracking' => Crypt::encryptString('D4-REP'), 'handed_over' => true, 'cod' => 0]], 9, $t1, $funds);
            $book->apply(['step' => 'outcome', 'case_no' => 5, 'payload' => ['day' => $day, 'fee' => 0, 'agreed' => true, 'lines' => [['line' => 9, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]], 10, $t1, $funds);
            $book->apply(['step' => 'collection', 'case_no' => 5, 'payload' => ['amount' => 0]], 11, $t1, $funds);

            // Child Case 12: voluntary change-of-mind return of Replacement #1 (100,000) at later time t2!
            $origin = $book->canonicalOrigin($book->eligibleReplacements()[5]['origin']);
            $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'mind', 'origin' => $origin, 'items' => [['line' => 9, 'quantity' => 1]], 'received_at' => $day.'T10:00', 'requested_at' => $day.'T14:00']], 12, $t2, $funds);

            // Studio display must NOT run original D4 evaluateAcceptedCase on Child Case 12.
            $display = array_column($book->display(false), null, 'number');
            self::assertArrayNotHasKey('promotion_options', $display[12]);
            self::assertSame(100000, $display[12]['credit']);

            // Reject promotional treatment or D4 adjustment_version on replacement return.
            $this->denied(422, fn () => $book->apply(['step' => 'approve', 'case_no' => 12, 'payload' => ['agreed' => true, 'fee' => 0, 'treatment' => 'retained_basket']], 13, $t2, $funds));
            $this->denied(422, fn () => $book->apply(['step' => 'approve', 'case_no' => 12, 'payload' => ['agreed' => true, 'fee' => 0, 'treatment' => 'original_net']], 13, $t2, $funds));

            $book->apply(['step' => 'approve', 'case_no' => 12, 'payload' => ['agreed' => true, 'fee' => 8000]], 13, $t2, $funds);
            $book->apply(['step' => 'inspect', 'case_no' => 12, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 9, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]], 14, $t2, $funds);
            $funds->release();
            $book->allocate($funds);
            $book->reconcile(max(0, $funds->net() - $book->total()), 14, 'case', ['case_no' => 12, 'step' => 'inspect'], null, $t2);

            // Original D4 remaining merchandise (24,000 for remaining reward unit) is UNTOUCHED!
            self::assertSame(24000, $book->merchandiseRemaining());
            // Existing earlier refund deadline D1 (t1 + 48h) is PRESERVED (not reset to t2 + 48h)!
            self::assertSame($firstDeadline, $book->deadline());
            self::assertSame(20000, $book->refundLimit(5));
            self::assertSame(92000, $book->refundLimit(12)); // 100,000 credit - 8,000 agreed return delivery fee = 92,000!
            // Remaining obligation = 24,000 (orig unit 1) + 8,000 (orig delivery) + 0 (rep1) + 8,000 (child fee) = 40,000; 152,000 - 40,000 = 112,000 = 20,000 + 92,000.
            self::assertSame(40000, $book->total());
        } finally {
            if ($published !== null) {
                Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'end'] + $published);
            }
            config(['commerce.advanced_promotions' => false]);
        }
    }

    public function test_parent_outcome_and_collection_dependency_guards(): void
    {
        // Parent Case 5 shipped & delivered, gross NOT yet verified.
        $f = $this->buildStandaloneExchangeFixture(1, 1, 1, 100000, 8000, resolveParent: false, verifyParentGross: false);
        $book = $f['book'];
        $funds = $f['funds'];
        $origin = $book->canonicalOrigin($book->eligibleReplacements()[5]['origin']);
        $stamp = $f['day'].'T11:00';

        // Open child Case 12 on Parent Case 5.
        $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $origin, 'items' => [['line' => 10, 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp]], 12, $f['now'], $funds);
        // Parent outcome correction MUST be blocked while committed child exists.
        $this->denied(409, fn () => $book->apply(['step' => 'outcome', 'case_no' => 5, 'payload' => ['day' => $f['day'], 'fee' => 0, 'agreed' => true, 'previous' => 11, 'reason' => 'correction', 'lines' => [['line' => 10, 'accepted' => 0, 'returning' => 1, 'missing' => 0]]]], 13, $f['now'], $funds));

        // First verification of Parent Case 5 collection is still allowed.
        $book->apply(['step' => 'collection', 'case_no' => 5, 'payload' => ['amount' => 0]], 13, $f['now'], $funds);
        // Direct non-review correction of Parent Case 5 collection is blocked while committed child exists.
        $this->denied(409, fn () => $book->apply(['step' => 'collection', 'case_no' => 5, 'payload' => ['amount' => 5000, 'previous' => 13, 'reason' => 'correction']], 14, $f['now'], $funds, false));
        // Settlement-reviewed withdrawal to unknown is blocked with 'Outstanding case work'.
        $this->denied(409, fn () => $book->apply(['step' => 'collection', 'case_no' => 5, 'payload' => ['amount' => null, 'withdraw' => true, 'previous' => 13, 'reason' => 'correction']], 14, $f['now'], $funds, true));

        // Child Case 12 declined -> parent outcome correction is now safely allowed again!
        $book->apply(['step' => 'decline', 'case_no' => 12, 'payload' => []], 14, $f['now'], $funds);
        $book->apply(['step' => 'outcome', 'case_no' => 5, 'payload' => ['day' => $f['day'], 'fee' => 0, 'agreed' => true, 'previous' => 11, 'reason' => 'correction', 'lines' => [['line' => 10, 'accepted' => 0, 'returning' => 1, 'missing' => 0]]]], 15, $f['now'], $funds);
        self::assertSame('failed', $book->display(false)[0]['delivery']['state']);

        // Also prove child case cannot dispatch or resolve while parent replacement collection is unverified.
        $f2 = $this->buildStandaloneExchangeFixture(1, 1, 1, 100000, 8000, resolveParent: false, verifyParentGross: false);
        $b2 = $f2['book'];
        $fu2 = $f2['funds'];
        $o2 = $b2->canonicalOrigin($b2->eligibleReplacements()[5]['origin']);
        $b2->apply(['step' => 'request', 'case_no' => null, 'payload' => ['source' => 'accepted', 'reason' => 'defect', 'origin' => $o2, 'items' => [['line' => 10, 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp]], 12, $f2['now'], $fu2);
        $b2->apply(['step' => 'approve', 'case_no' => 12, 'payload' => ['agreed' => true, 'fee' => 0]], 13, $f2['now'], $fu2);
        $b2->apply(['step' => 'inspect', 'case_no' => 12, 'payload' => ['received' => true, 'approved' => true, 'items' => [['line' => 10, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]], 14, $f2['now'], $fu2);
        $fu2->release();
        $b2->allocate($fu2);
        $refundDue2 = max(0, $fu2->net() - $b2->total());
        $b2->reconcile($refundDue2, 14, 'case', ['case_no' => 12, 'step' => 'inspect'], null, $f2['now']);
        $fu2->refund(15, $refundDue2, $refundDue2);
        $b2->reconcile(0, 15, 'refund', ['case_no' => 12], null, $f2['now']);
        // Parent gross is still null -> child resolve MUST fail closed!
        $this->denied(409, fn () => $b2->apply(['step' => 'resolve', 'case_no' => 12, 'payload' => []], 16, $f2['now'], $fu2));
        // Once parent gross is verified, child resolve succeeds!
        $b2->apply(['step' => 'collection', 'case_no' => 5, 'payload' => ['amount' => 0]], 16, $f2['now'], $fu2);
        $b2->apply(['step' => 'resolve', 'case_no' => 12, 'payload' => []], 17, $f2['now'], $fu2);
        self::assertSame('resolved', $b2->cases[12]['stage']);
    }

    public function test_version_5_immutable_persistence_replay_and_mariadb_sql_php_tampering_controls(): void
    {
        // Build a real persisted order + resolved parent exchange via existing Lifecycle.
        $this->seedDeliveredOrder(1, 100000, 5);
        $today = $this->today();
        $stamp = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $parentCase = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'fit', 'items' => [['line' => $this->origLine, 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        $this->step($parentCase, 'approve', ['sku' => $this->repSku, 'quantity' => 1, 'price' => 100000, 'fee' => 8000, 'agreed' => true]);
        $this->step($parentCase, 'inspect', ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $this->send(['action' => 'refund', 'case_no' => $parentCase, 'amount' => 12000, 'method' => 'cash']);
        $this->step($parentCase, 'pack');
        $shipmentEntry = $this->step($parentCase, 'dispatch', ['tracking' => 'SQL-REP-1', 'handed_over' => true, 'cod' => 0])['entry'];
        $outcomeEntry = $this->step($parentCase, 'outcome', ['day' => $today, 'fee' => 8000, 'lines' => [['line' => $shipmentEntry, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]])['entry'];
        $this->step($parentCase, 'collection', ['amount' => 0]);
        $this->step($parentCase, 'resolve');

        $order = DB::table('orders')->find($this->orderId);
        $studio = Ledger::read($order)->studio();
        self::assertCount(1, $studio['eligible_replacements']);
        $repElig = $studio['eligible_replacements'][0];

        // Checkpoint 2 transactional preparation: CaseStock::prepare() accepts valid origin and rejects forged/cross-order origin.
        DB::transaction(function () use ($repElig, $stamp): void {
            $input = [
                'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
                'finance' => $this->version, 'step' => 'request', 'case_no' => null, 'verified' => true,
                'payload' => [
                    'source' => 'accepted', 'reason' => 'defect', 'origin' => $repElig['origin'],
                    'items' => [['line' => $repElig['line'], 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp,
                ],
            ];
            $stock = CaseStock::lock($input);
            $prepared = $stock->prepare($input);
            self::assertSame($repElig['origin'], $prepared['payload']['origin']);
            $crossOrder = $input;
            $crossOrder['payload']['origin']['order_id'] = $this->orderId + 999;
            $this->denied(409, fn () => $stock->prepare($crossOrder));
            $unaccepted = $input;
            $unaccepted['payload']['source'] = 'returning';
            $this->denied(422, fn () => $stock->prepare($unaccepted));
        });

        // Persist an authentic version-5 child replacement request directly to prove MariaDB triggers + Ledger::read() replay!
        $parcelOp = (string) DB::table('parcels')->where('order_id', $this->orderId)->value('operation_id');
        $lastEvent = DB::table('financial_events')->where('order_id', $this->orderId)->orderByDesc('entry')->first();
        $childEntry = (int) $lastEvent->entry + 1;

        $canonicalOrigin = [
            'version' => 1,
            'order_id' => $this->orderId,
            'kind' => 'replacement',
            'parent_case' => $parentCase,
            'shipment' => $shipmentEntry,
            'outcome' => $outcomeEntry,
            'line' => $shipmentEntry,
            'sku_id' => $repElig['sku_id'],
            'edition_id' => $repElig['edition_id'],
            'unit_price' => 100000,
            'accepted_quantity' => 1,
            'source_day' => $today,
            'depth' => 1,
        ];
        $reqDetails = [
            'step' => 'request',
            'case_no' => null,
            'payload' => [
                'source' => 'accepted',
                'reason' => 'defect',
                'origin' => $canonicalOrigin,
                'items' => [['line' => $shipmentEntry, 'quantity' => 1]],
                'received_at' => $stamp,
                'requested_at' => $stamp,
            ],
        ];
        $reqDetailsJson = json_encode($reqDetails, JSON_THROW_ON_ERROR);

        // Helper to test MariaDB SQL trigger rejections inside rolled-back savepoints.
        $assertSqlRejects = static function (callable $fn, string $expectedMessage): void {
            DB::beginTransaction();
            try {
                $fn();
                self::fail("Expected SQL rejection containing '{$expectedMessage}'");
            } catch (QueryException $e) {
                self::assertStringContainsString($expectedMessage, $e->getMessage());
            } finally {
                DB::rollBack();
            }
        };

        $makeOp = static function (): string {
            $op = hash('sha256', random_bytes(32));
            DB::table('operations')->insert(['id' => $op, 'request_digest' => hash('sha256', $op), 'action' => 'order.change', 'result' => null]);

            return $op;
        };

        // SQL Negative Control 1: case_origin_guard rejects child request financial_event missing case_origins row.
        $assertSqlRejects(function () use ($makeOp, $parcelOp, $childEntry, $reqDetailsJson): void {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            DB::table('parcel_reports')->insert([
                'order_id' => $this->orderId, 'entry' => $childEntry, 'parcel' => $parcelOp, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'details' => $reqDetailsJson, 'state' => 'delivered',
                'returning_units' => 0, 'missing_units' => 0, 'gross' => 128000, 'expected' => 128000, 'due' => 0, 'created_at' => $now,
            ]);
            DB::table('financial_events')->insert([
                'order_id' => $this->orderId, 'entry' => $childEntry, 'revision' => 1, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'allocation' => json_encode(['version' => 5], JSON_THROW_ON_ERROR),
                'original' => null, 'method' => null, 'proof' => null, 'actor' => 'owner:1', 'epoch' => 1,
                'exact_agreed' => 0, 'refund_due' => 0, 'due_since' => null, 'created_at' => $now,
            ]);
        }, 'Missing sealed case origin');

        // SQL Negative Control 2: origin_INSERT rejects forged unit_price / origin_seal / depth.
        $assertSqlRejects(function () use ($makeOp, $parcelOp, $childEntry, $reqDetailsJson, $canonicalOrigin): void {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            DB::table('parcel_reports')->insert([
                'order_id' => $this->orderId, 'entry' => $childEntry, 'parcel' => $parcelOp, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'details' => $reqDetailsJson, 'state' => 'delivered',
                'returning_units' => 0, 'missing_units' => 0, 'gross' => 128000, 'expected' => 128000, 'due' => 0, 'created_at' => $now,
            ]);
            $badOrigin = CaseOrigin::record($canonicalOrigin, $childEntry, 1, $op, $reqDetailsJson);
            $badOrigin['origin_seal'] = str_repeat('0', 64);
            DB::table('case_origins')->insert($badOrigin);
        }, 'Invalid case origin payload');

        $assertSqlRejects(function () use ($makeOp, $parcelOp, $childEntry, $canonicalOrigin, $reqDetails): void {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $badCanonical = ['depth' => 2] + $canonicalOrigin;
            $badDetails = $reqDetails;
            $badDetails['payload']['origin'] = $badCanonical;
            $badJson = json_encode($badDetails, JSON_THROW_ON_ERROR);
            DB::table('parcel_reports')->insert([
                'order_id' => $this->orderId, 'entry' => $childEntry, 'parcel' => $parcelOp, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'details' => $badJson, 'state' => 'delivered',
                'returning_units' => 0, 'missing_units' => 0, 'gross' => 128000, 'expected' => 128000, 'due' => 0, 'created_at' => $now,
            ]);
            DB::table('case_origins')->insert(CaseOrigin::record($badCanonical, $childEntry, 1, $op, $badJson));
        }, 'Invalid case origin depth');

        // SQL Negative Control 3: case_origin_guard rejects wrong allocation version (3 instead of 5) or promotion_adjustment on child request.
        $assertSqlRejects(function () use ($makeOp, $parcelOp, $childEntry, $reqDetailsJson, $canonicalOrigin): void {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            DB::table('parcel_reports')->insert([
                'order_id' => $this->orderId, 'entry' => $childEntry, 'parcel' => $parcelOp, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'details' => $reqDetailsJson, 'state' => 'delivered',
                'returning_units' => 0, 'missing_units' => 0, 'gross' => 128000, 'expected' => 128000, 'due' => 0, 'created_at' => $now,
            ]);
            DB::table('case_origins')->insert(CaseOrigin::record($canonicalOrigin, $childEntry, 1, $op, $reqDetailsJson));
            DB::table('financial_events')->insert([
                'order_id' => $this->orderId, 'entry' => $childEntry, 'revision' => 1, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'allocation' => json_encode(['version' => 3], JSON_THROW_ON_ERROR),
                'original' => null, 'method' => null, 'proof' => null, 'actor' => 'owner:1', 'epoch' => 1,
                'exact_agreed' => 0, 'refund_due' => 0, 'due_since' => null, 'created_at' => $now,
            ]);
        }, 'Invalid replacement return allocation');

        // Persist one valid version-5 child request through authentic replayable structures!
        $committedOp = DB::transaction(function () use ($order, $makeOp, $reqDetails, $canonicalOrigin, $childEntry): string {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $ledger = Ledger::read($order, true);
            $refPost = new \ReflectionMethod($ledger, 'post');
            $refPost->setAccessible(true);
            [$event, $report] = $refPost->invoke($ledger, [
                'kind' => 'case', 'amount' => null, 'operation_id' => $op, 'original' => null, 'method' => null,
                'actor' => 'owner:1', 'epoch' => 1, 'proof' => null, 'exact_agreed' => false, 'created_at' => $now,
            ], $reqDetails);
            $alloc = json_decode($event['allocation'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(5, $alloc['version']);
            self::assertSame($canonicalOrigin, $alloc['origin']);
            self::assertSame([
                0 => ['total' => 8000, 'merchandise' => 0],
                $canonicalOrigin['parent_case'] => ['total' => 108000, 'merchandise' => 100000],
            ], $alloc['source_liabilities']);

            DB::table('parcel_reports')->insert($report);
            DB::table('case_origins')->insert(CaseOrigin::record($canonicalOrigin, $childEntry, 1, $op, $report['details']));
            DB::table('financial_events')->insert($event);
            DB::table('case_tasks')->insert($alloc['tasks']);
            DB::table('operations')->where('id', $op)->update(['result' => '"ok"']);

            return $op;
        });

        // Deterministic Ledger::read() replays both legacy parent events (v3) and new child event (v5) cleanly!
        $replayed = Ledger::read($order)->studio();
        self::assertCount(2, $replayed['cases']);
        self::assertSame('replacement', $replayed['cases'][1]['source_kind']);
        self::assertSame($parentCase, $replayed['cases'][1]['parent_case']);
        self::assertSame('First replacement', $replayed['cases'][1]['source_label']);
        self::assertSame(0, $replayed['eligible_replacements'][0]['remaining']);
        // Customer-safe read leaks zero internal origin/shipment/parent_case IDs.
        $guestDelivery = Ledger::read($order)->customerDelivery();
        self::assertTrue($guestDelivery['cases'][1]['for_replacement']);
        self::assertArrayNotHasKey('origin', $guestDelivery['cases'][1]);
        self::assertArrayNotHasKey('parent_case', $guestDelivery['cases'][1]);
        self::assertArrayNotHasKey('shipment', $guestDelivery['cases'][1]);

        // SQL Negative Control 4: origin_UPDATE and origin_DELETE enforce immutability!
        $assertSqlRejects(fn () => DB::table('case_origins')->where('order_id', $this->orderId)->where('case_no', $childEntry)->update(['claimed_quantity' => 1]), 'Immutable case origin history');
        $assertSqlRejects(fn () => DB::table('case_origins')->where('order_id', $this->orderId)->where('case_no', $childEntry)->delete(), 'Immutable case origin history');

        // SQL Negative Control 5: case_origin_guard blocks oversubscribed 2nd child claim directly in MariaDB!
        $assertSqlRejects(function () use ($makeOp, $parcelOp, $childEntry, $reqDetailsJson, $canonicalOrigin): void {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $entry2 = $childEntry + 1;
            DB::table('parcel_reports')->insert([
                'order_id' => $this->orderId, 'entry' => $entry2, 'parcel' => $parcelOp, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'details' => $reqDetailsJson, 'state' => 'delivered',
                'returning_units' => 0, 'missing_units' => 0, 'gross' => 128000, 'expected' => 128000, 'due' => 0, 'created_at' => $now,
            ]);
            DB::table('case_origins')->insert(CaseOrigin::record($canonicalOrigin, $entry2, 1, $op, $reqDetailsJson));
            DB::table('financial_events')->insert([
                'order_id' => $this->orderId, 'entry' => $entry2, 'revision' => 1, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 116000, 'allocation' => json_encode(['version' => 5], JSON_THROW_ON_ERROR),
                'original' => null, 'method' => null, 'proof' => null, 'actor' => 'owner:1', 'epoch' => 1,
                'exact_agreed' => 0, 'refund_due' => 0, 'due_since' => null, 'created_at' => $now,
            ]);
        }, 'Replacement quantity oversubscribed');

        // SQL Negative Control 6: case_origin_guard blocks parent outcome correction in MariaDB while committed child exists!
        $assertSqlRejects(function () use ($makeOp, $parcelOp, $childEntry, $parentCase, $shipmentEntry, $outcomeEntry, $today): void {
            $op = $makeOp();
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $entry2 = $childEntry + 1;
            $outDetails = json_encode([
                'step' => 'outcome', 'case_no' => $parentCase,
                'payload' => ['day' => $today, 'fee' => 0, 'agreed' => true, 'previous' => $outcomeEntry, 'reason' => 'correction', 'lines' => [['line' => $shipmentEntry, 'accepted' => 0, 'returning' => 1, 'missing' => 0]]],
            ], JSON_THROW_ON_ERROR);
            DB::table('parcel_reports')->insert([
                'order_id' => $this->orderId, 'entry' => $entry2, 'parcel' => $parcelOp, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 8000, 'details' => $outDetails, 'state' => 'delivered',
                'returning_units' => 0, 'missing_units' => 0, 'gross' => 128000, 'expected' => 128000, 'due' => 0, 'created_at' => $now,
            ]);
            DB::table('financial_events')->insert([
                'order_id' => $this->orderId, 'entry' => $entry2, 'revision' => 1, 'operation_id' => $op,
                'kind' => 'case', 'amount' => 8000, 'allocation' => json_encode(['version' => 3], JSON_THROW_ON_ERROR),
                'original' => null, 'method' => null, 'proof' => null, 'actor' => 'owner:1', 'epoch' => 1,
                'exact_agreed' => 0, 'refund_due' => 0, 'due_since' => null, 'created_at' => $now,
            ]);
        }, 'Child case depends on replacement outcome');

        // Migration 022 downgrade MUST refuse when replacement return history exists!
        $migration022 = require database_path('migrations/2026_12_16_000022_replacement_returns.php');
        try {
            $migration022->down();
            self::fail('Destructive migration 022 downgrade accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Preserve replacement return history', $e->getMessage());
        }

        // PHP Ledger::read() tampering control: even if SQL trigger were bypassed to mutate case_origins.origin_seal, PHP replay fails closed!
        DB::statement('DROP TRIGGER origin_UPDATE');
        try {
            $origSeal = (string) DB::table('case_origins')->where('order_id', $this->orderId)->where('case_no', $childEntry)->value('origin_seal');
            DB::table('case_origins')->where('order_id', $this->orderId)->where('case_no', $childEntry)->update(['origin_seal' => str_repeat('f', 64)]);
            $this->denied(409, fn () => Ledger::read($order));
            DB::table('case_origins')->where('order_id', $this->orderId)->where('case_no', $childEntry)->update(['origin_seal' => $origSeal]);
            self::assertSame($committedOp, DB::table('case_origins')->where('order_id', $this->orderId)->where('case_no', $childEntry)->value('operation_id'));
        } finally {
            $migration022->up();
        }
    }
}
