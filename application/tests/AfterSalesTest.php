<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\CaseBook;
use App\Finance\Delivery;
use App\Finance\Funds;
use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Finance\SettlementQueue;
use App\Identity\GuestSecret;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\StudioRead;
use App\Orders\Zone;
use App\Pricing\Offers;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class AfterSalesTest extends OrderTestCase
{
    private int $id;

    private int $line;

    private int $version = 0;

    private int $replacement;

    private string $ref;

    private string $session;

    private function shipped(int $quantity = 1, int $accepted = 1, int $gross = 128000, int $advance = 0, bool $promotion = false): void
    {
        $this->sku = $this->piece(120000, 5);
        if ($promotion) {
            OfferFixture::publish($this->manual, $this->sku, [], 1);
        }
        $this->replacement = $this->piece(100000, 3);
        $this->items = [['sku' => $this->sku, 'quantity' => $quantity]];
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $receipt = $this->orders->submit($this->web, random_bytes(32), $this->body($quote), Zone::Inside);
        $this->ref = $receipt->reference;
        $this->id = DB::table('orders')->where('reference', $this->ref)->sole()->id;
        $this->line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')->where('order_id', $this->id)->sole()->id)->sole()->id;
        $this->session = (new GuestAccess(new GuestSecret($this->copy)))->redeem($this->ref.'.'.$receipt->privateToken());
        if ($advance) {
            $this->send(['action' => 'receipt', 'version' => 1, 'amount' => $advance, 'method' => 'bank']);
        }
        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
        $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'ORIGINAL', 'handed_over' => true, 'exact_agreed' => true, 'verified' => null]);
        $this->send(['action' => 'outcome', 'day' => $this->today(), 'fee' => $accepted ? 8000 : 0, 'agreed' => true,
            'lines' => [['line' => $this->line, 'accepted' => $accepted, 'returning' => $quantity - $accepted, 'missing' => 0]]]);
        $this->send(['action' => 'collection', 'amount' => $gross]);
    }

    private function today(): string
    {
        return now('Asia/Dhaka')->toDateString();
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function send(array $data, ?string $key = null): array
    {
        $command = array_filter($data + ['version' => 4, 'revision' => 1, 'reference' => $this->ref, 'finance' => $this->version, 'verified' => true], fn ($v) => $v !== null);
        $result = (new Lifecycle)->perform($this->manual, $key ?? random_bytes(32), $command);
        $this->version = $result['finance'] ?? $this->version;

        return $result;
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    private function step(int $no, string $step, array $payload = []): array
    {
        return $this->send(['action' => 'case', 'case_no' => $no ?: null, 'step' => $step, 'payload' => $payload]);
    }

    /** @return array<string,mixed> */
    private function request(string $source = 'accepted', string $reason = 'fit', int $qty = 1): array
    {
        $date = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        return ['source' => $source, 'reason' => $reason, 'items' => [['line' => $this->line, 'quantity' => $qty]],
            'received_at' => $date, 'requested_at' => $date];
    }

    /** @return array<string,mixed> */
    private function exchange(int $fee = 8000): array
    {
        return ['sku' => $this->replacement, 'quantity' => 1, 'price' => 100000, 'fee' => $fee, 'agreed' => true];
    }

    /** @return array<string,mixed> */
    private function inspection(int $sellable = 1, int $damaged = 0, int $lost = 0): array
    {
        return ['approved' => true, 'received' => true, 'items' => [['line' => $this->line] + compact('sellable', 'damaged', 'lost')]];
    }

    /** @return array<string,mixed> */
    private function read(): array
    {
        return Ledger::read(DB::table('orders')->find($this->id))->studio();
    }

    /**
     * @phpstan-impure
     *
     * @return list<int>
     */
    private function counts(int $sku): array
    {
        $b = Inventory::balances([$sku])[$sku];

        return [$b->physical, $b->reserved, $b->available];
    }

    public function test_partial_discounted_acceptance_and_separate_return_ordinals(): void
    {
        $this->shipped(3, 2, 237899, 10001, true);
        self::assertSame(357899, DB::table('parcels')->where('order_id', $this->id)->value('cod'));
        self::assertSame(247900, $this->read()['total']);
        self::assertSame(239900, GuestAccess::status($this->session)['price'][0]['net'] - 120000);
        self::assertContains(237899, array_column(SettlementQueue::page()['shipments'], 'remaining'));
        $first = $this->step(0, 'request', $this->request())['entry'];
        $second = $this->step(0, 'request', $this->request())['entry'];
        $cases = array_column($this->read()['cases'], null, 'number');
        self::assertSame(119900, $cases[$first]['credit']);
        self::assertSame(120000, $cases[$second]['credit']);
        $this->step($first, 'decline');
        $again = $this->step(0, 'request', $this->request())['entry'];
        self::assertSame(119900, array_column($this->read()['cases'], null, 'number')[$again]['credit']);
        $approve = ['fee' => 0, 'agreed' => true];
        $this->denied(422, fn () => $this->step($again, 'approve', $approve));
        $this->step($again, 'approve', $approve + ['treatment' => 'original_net']);
        $result = $this->step($again, 'inspect', $this->inspection());
        self::assertSame(119900, $result['refund']);
        $this->send(['action' => 'refund', 'method' => 'bank', 'amount' => 119899, 'exact_agreed' => true, 'case_no' => $again]);
        self::assertSame(1, $this->read()['refund']);
        self::assertSame(1, Offers::listing()[0]['used']);
    }

    public function test_paid_exchange_real_handover_deadline_and_bounded_manual_refunds(): void
    {
        $this->shipped();
        $case = $this->step(0, 'request', $this->request())['entry'];
        $this->step($case, 'approve', $this->exchange());
        self::assertSame([3, 1, 2], $this->counts($this->replacement));
        self::assertSame([4, 0, 4], $this->counts($this->sku));
        $this->denied(409, fn () => $this->step($case, 'resolve'));
        $this->step($case, 'receive', ['items' => [['line' => $this->line, 'quantity' => 1]]]);
        self::assertSame([4, 0, 4], $this->counts($this->sku));
        $this->denied(409, fn () => $this->step($case, 'cancel'));
        $result = $this->step($case, 'inspect', ['received' => false] + $this->inspection());
        self::assertSame([116000, 128000, 12000], [$result['total'], $result['paid'], $result['refund']]);
        $record = $this->read()['cases'][0];
        $deadline = CarbonImmutable::parse($record['approved_at'], 'UTC')->addHours(48)->format('Y-m-d H:i:s.u');
        self::assertSame($deadline, $record['deadline']);
        self::assertSame([5, 0, 5], $this->counts($this->sku));
        $this->denied(409, fn () => $this->step($case, 'inspect', $this->inspection()));
        $refund = ['action' => 'refund', 'amount' => 11999, 'method' => 'cash', 'exact_agreed' => true];
        $this->denied(409, fn () => $this->send($refund));
        $this->send($refund + ['case_no' => $case]);
        self::assertSame($deadline, $this->read()['cases'][0]['deadline']);
        self::assertSame(1, $this->read()['refund']);
        $final = $this->send(['amount' => 1, 'case_no' => $case] + $refund);
        $this->denied(409, fn () => $this->send(['amount' => 1, 'case_no' => $case] + $refund));
        $this->denied(409, fn () => $this->send(['action' => 'reverse', 'original' => $final['entry'], 'amount' => 2, 'reason' => 'correction']));
        $this->step($case, 'pack');
        $dispatch = ['tracking' => 'NEW-ONE', 'cod' => 0, 'handed_over' => true];
        $parcel = $this->step($case, 'dispatch', $dispatch)['entry'];
        $this->denied(409, fn () => $this->step($case, 'dispatch', $dispatch));
        self::assertSame([2, 0, 2], $this->counts($this->replacement));
        $this->step($case, 'outcome', ['fee' => 8000, 'day' => $this->today(), 'lines' => [['line' => $parcel, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
        $this->denied(409, fn () => $this->step($case, 'resolve'));
        $this->step($case, 'collection', ['amount' => 0]);
        $this->step($case, 'resolve');
        $status = GuestAccess::status($this->session);
        self::assertSame(116000, $status['balance']['net']);
        self::assertSame('ORIGINAL', $status['tracking']);
        self::assertSame('NEW-ONE', $status['delivery']['cases'][0]['tracking']);
        self::assertSame('resolved', $status['delivery']['cases'][0]['stage']);
        $this->denied(409, fn () => $this->step(0, 'request', $this->request()));
    }

    public function test_refusal_partial_return_eligibility_loss_and_correction_barrier(): void
    {
        $this->shipped(3, 1, 128000);
        $request = $this->request('returning', 'refused', 2);
        $case = $this->step(0, 'request', $request)['entry'];
        $this->denied(409, fn () => $this->step(0, 'request', $request));
        $this->step($case, 'decline');
        $case = $this->step(0, 'request', $request)['entry'];
        $this->step($case, 'approve', ['fee' => 0, 'agreed' => true]);
        $result = $this->step($case, 'inspect', $this->inspection(1, 0, 1));
        self::assertSame(128000, $result['total']);
        self::assertSame([3, 0, 3], $this->counts($this->sku));
        self::assertSame(0, $this->read()['delivery']['returning_units']);
        $this->step($case, 'resolve');
        $accepted = $this->step(0, 'request', $this->request('accepted', 'mind'))['entry'];
        $this->step($accepted, 'approve', ['fee' => 8000, 'agreed' => true]);
        $this->denied(409, fn () => $this->step($accepted, 'inspect', ['received' => false] + $this->inspection()));
        $adjusted = $this->step($accepted, 'inspect', $this->inspection(0, 1));
        self::assertSame([16000, 112000], [$adjusted['total'], $adjusted['refund']]);
        $this->denied(409, fn () => $this->send(['action' => 'outcome', 'day' => $this->today(), 'previous' => 3, 'reason' => 'correction', 'fee' => 0, 'agreed' => true,
            'lines' => [['line' => $this->line, 'accepted' => 0, 'returning' => 3, 'missing' => 0]]]));
        $this->denied(409, fn () => $this->send(['action' => 'collection', 'amount' => 0, 'previous' => 4, 'reason' => 'correction']));
        self::assertSame([3, 0, 3], $this->counts($this->sku));
        self::assertSame(112000, $this->read()['refund']);
        $this->denied(409, fn () => $this->step($accepted, 'resolve'));
    }

    public function test_two_replacements_share_only_unspent_slices_and_separate_collections(): void
    {
        $this->shipped(2, 2, 100000, 40000);
        $numbers = [];
        for ($i = 0; $i < 2; $i++) {
            $number = $numbers[] = $this->step(0, 'request', $this->request())['entry'];
            $this->step($number, 'approve', $this->exchange());
            $this->step($number, 'inspect', $this->inspection());
            $this->step($number, 'pack');
        }
        $cases = $this->read()['cases'];
        self::assertSame([0, 84000], array_column($cases, 'due'));
        self::assertSame([3, 2, 1], $this->counts($this->replacement));
        foreach ($numbers as $i => $no) {
            $this->denied(409, fn () => $this->step($no, 'dispatch', ['tracking' => 'BAD', 'handed_over' => true, 'cod' => 1]));
            $cod = $i === 0 ? 0 : 84000;
            $shipment = $this->step($no, 'dispatch', ['tracking' => 'SHIP-'.$i, 'handed_over' => true, 'cod' => $cod])['entry'];
            $this->step($no, 'outcome', ['fee' => 8000, 'day' => $this->today(), 'lines' => [['line' => $shipment, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
            $this->step($no, 'collection', ['amount' => $cod]);
        }
        self::assertSame([1, 0, 1], $this->counts($this->replacement));
        $balance = $this->read();
        self::assertSame([224000, 224000, 0, 0], [$balance['paid'], $balance['total'], $balance['due'], $balance['refund']]);
        self::assertSame([0, 84000], array_column(array_column($balance['cases'], 'delivery'), 'gross'));
        self::assertSame(['SHIP-0', 'SHIP-1'], array_column($balance['cases'], 'tracking'));
        self::assertSame(208000, DB::table('parcels')->where('order_id', $this->id)->sole()->cod);
        $last = DB::table('financial_events')->where('order_id', $this->id)->orderByDesc('entry')->first();
        $parts = json_decode($last->allocation, true, flags: JSON_THROW_ON_ERROR)['assigned'];
        self::assertSame(224000, array_sum(array_map('array_sum', $parts)));
        self::assertSame(40000, array_sum(array_map(fn ($split) => $split[2] ?? 0, $parts)));
        $this->denied(409, fn () => $this->step(0, 'request', $this->request()));
    }

    public function test_settlement_replays_separate_resolved_shipments_and_reopens_only_with_review(): void
    {
        $this->shipped(2, 2, 100000, 40000);
        $numbers = [];
        for ($i = 0; $i < 2; $i++) {
            $no = $numbers[] = $this->step(0, 'request', $this->request())['entry'];
            $this->step($no, 'approve', $this->exchange());
            $this->step($no, 'inspect', $this->inspection());
            $this->step($no, 'pack');
        }
        foreach ($numbers as $i => $no) {
            $cod = $i === 0 ? 0 : 84000;
            $shipment = $this->step($no, 'dispatch', ['tracking' => 'TEST', 'handed_over' => true, 'cod' => $cod])['entry'];
            $this->step($no, 'outcome', ['fee' => 8000, 'day' => $this->today(),
                'lines' => [['line' => $shipment, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
            $this->step($no, 'collection', ['amount' => $cod]);
            $this->step($no, 'resolve');
        }
        $order = DB::table('orders')->find($this->id);
        $projection = fn () => Ledger::read($order)->receivables();
        $rows = $projection();
        self::assertSame([100000, 0, 84000], array_column($rows, 'gross'));
        self::assertSame([null, ...$numbers], array_column($rows, 'case_no'));
        self::assertSame([208000, 0, 84000], array_column($rows, 'booked'));
        $lines = [];
        foreach ($rows as $key => $row) {
            if ($row['gross']) {
                $lines[] = ['key' => $key, 'amount' => $row['gross'], 'finance' => $this->version];
            }
        }
        $id = Settlement::record($this->manual, random_bytes(32), ['kind' => 'batch', 'version' => RedxBook::read()->version,
            'net' => 180000, 'fee' => 4000, 'lines' => $lines])['seq'];
        self::assertSame(224000, $this->read()['paid']);
        $stock = DB::table('stock_events')->count();
        $key = array_key_last($rows);
        foreach ([83000, 85001, 84000] as $gross) {
            $previous = $projection()[$key]['collection'];
            $this->send(['action' => 'case', 'case_no' => $numbers[1], 'step' => 'collection', 'settlement' => RedxBook::read()->version,
                'payload' => ['previous' => $previous, 'reason' => 'correction', 'amount' => $gross]]);
            $row = $projection()[$key];
            self::assertSame($gross, array_sum(array_column($row['sources'], 'amount')));
            self::assertSame($previous, $row['previous']);
            self::assertSame(140000 + $gross, $this->read()['paid']);
        }
        $batch = RedxBook::read()->batches[$id];
        self::assertSame(['reopened', 180000, 0], [$batch['status'], $batch['net'], $batch['allocated']]);
        self::assertSame('shipped', $this->read()['cases'][1]['stage']);
        $this->step($numbers[1], 'resolve');
        $this->send(['action' => 'collection', 'amount' => 99999, 'previous' => 5, 'reason' => 'correction',
            'settlement' => RedxBook::read()->version]);
        self::assertSame(1, $this->read()['due']);
        self::assertSame([99999, 0, 84000], array_column($projection(), 'gross'));
        self::assertSame($stock, DB::table('stock_events')->count());
        self::assertSame(208000, DB::table('parcels')->where('order_id', $this->id)->sole()->cod);
    }

    public function test_paid_refund_does_not_consume_gross_or_allow_a_false_reversal(): void
    {
        $this->shipped();
        $no = $this->step(0, 'request', $this->request())['entry'];
        $this->step($no, 'approve', ['fee' => 0, 'agreed' => true]);
        $this->step($no, 'inspect', $this->inspection());
        $this->send(['action' => 'refund', 'case_no' => $no, 'amount' => 120000, 'method' => 'cash']);
        $this->step($no, 'resolve');
        $key = $this->id.'-2';
        $id = Settlement::record($this->manual, random_bytes(32), ['kind' => 'batch', 'version' => RedxBook::read()->version,
            'net' => 128000, 'lines' => [['key' => $key, 'finance' => $this->version, 'amount' => 128000]]])['seq'];
        $before = $this->read();
        $command = ['action' => 'collection', 'amount' => 1, 'previous' => 4, 'reason' => 'correction', 'settlement' => $id];
        $retry = random_bytes(32);
        $answer = $this->send($command, $retry);
        self::assertTrue($answer['blocked']);
        self::assertSame($answer, $this->send($command, $retry));
        self::assertSame($before, $this->read());
        $row = array_column(SettlementQueue::page()['shipments'], null, 'key')[$key];
        self::assertSame([1, 128000], [$row['blocked']['amount'], $row['remaining']]);
        self::assertSame(128000, RedxBook::read()->batches[$id]['net']);
        $this->send(['amount' => 127999, 'settlement' => $answer['seq']] + $command);
        self::assertArrayNotHasKey($key, RedxBook::read()->blocked);
        self::assertSame(120000, $this->read()['returned']);
        self::assertSame(1, $this->read()['due']);
    }

    public function test_wrong_item_defect_shortage_release_and_lawful_review(): void
    {
        $this->shipped();
        foreach (['wrong', 'defect'] as $reason) {
            $no = $this->step(0, 'request', $this->request('accepted', $reason))['entry'];
            $this->denied(422, fn () => $this->step($no, 'approve', $this->exchange()));
            $this->denied(409, fn () => $this->step($no, 'approve', ['quantity' => 4] + $this->exchange(0)));
            $this->step($no, 'approve', $this->exchange(0));
            self::assertSame([3, 1, 2], $this->counts($this->replacement));
            if ($reason === 'wrong') {
                $this->denied(422, fn () => $this->step($no, 'inspect', $this->inspection()));
            }
            $this->step($no, 'cancel');
            self::assertSame([3, 0, 3], $this->counts($this->replacement));
        }
        $case = $this->step(0, 'request', $this->request())['entry'];
        $this->step($case, 'approve', $this->exchange());
        $this->step($case, 'inspect', $this->inspection());
        $this->step($case, 'release', ['agreed' => true]);
        self::assertSame([3, 0, 3], $this->counts($this->replacement));
        self::assertSame(120000, $this->read()['refund']);
        $this->denied(409, fn () => $this->step(0, 'request', $this->request()));
    }

    public function test_refused_recovery_is_separately_agreed_and_paid(): void
    {
        $this->shipped(1, 0, 0);
        $no = $this->step(0, 'request', $this->request('returning', 'refused'))['entry'];
        $this->denied(422, fn () => $this->step($no, 'approve', ['fee' => 8000, 'agreed' => false]));
        $this->step($no, 'approve', ['fee' => 8000, 'agreed' => true]);
        $this->step($no, 'inspect', $this->inspection(0, 1));
        self::assertSame(8000, $this->read()['due']);
        $this->denied(409, fn () => $this->step($no, 'resolve'));
        $this->send(['action' => 'receipt', 'method' => 'cash', 'amount' => 8000, 'reason' => 'late']);
        $this->step($no, 'resolve');
        self::assertSame(0, $this->read()['due']);
    }

    public function test_refused_no_second_credit(): void
    {
        $this->shipped(1, 0, 0);
        $number = $this->step(0, 'request', $this->request('returning', 'refused'))['entry'];
        $this->step($number, 'approve', ['fee' => 0, 'agreed' => true]);
        $this->step($number, 'inspect', $this->inspection());
        self::assertSame([5, 0, 5], $this->counts($this->sku));
        self::assertSame(0, $this->read()['total']);
        self::assertSame(0, $this->read()['refund']);
        $this->step($number, 'resolve');
        self::assertTrue(DB::table('case_tasks')->where('order_id', $this->id)->where('stage', 'resolved')->exists());
    }

    public function test_in_flight_credit_stays_on_its_booked_parcel_when_an_earlier_request_is_approved_later(): void
    {
        $this->shipped(2, 2, 220000);
        $first = $this->step(0, 'request', $this->request())['entry'];
        $second = $this->step(0, 'request', $this->request())['entry'];
        $this->step($second, 'approve', $this->exchange());
        $this->step($second, 'inspect', $this->inspection());
        $this->step($second, 'pack');
        $this->step($second, 'dispatch', ['tracking' => 'FLIGHT', 'handed_over' => true, 'cod' => 16000]);
        $this->step($first, 'approve', $this->exchange());
        $this->step($first, 'inspect', $this->inspection());
        $cases = $this->read()['cases'];
        self::assertSame(16000, $cases[1]['cod']);
        self::assertSame(4000, $cases[1]['due']);
        self::assertSame(0, $cases[0]['due']);
        $this->step($second, 'collection', ['amount' => 16000]);
        self::assertSame(12000, $this->read()['refund']);
    }

    public function test_failed_replacement_returns_once_and_does_not_reapply_original_credit(): void
    {
        $this->shipped();
        $no = $this->step(0, 'request', $this->request('accepted', 'defect'))['entry'];
        $this->step($no, 'approve', $this->exchange(0));
        $this->step($no, 'inspect', $this->inspection(0, 1));
        $this->step($no, 'pack');
        $shipment = $this->step($no, 'dispatch', ['tracking' => 'RETURN', 'handed_over' => true, 'cod' => 0])['entry'];
        $outcome = ['day' => $this->today(), 'agreed' => true, 'fee' => 0, 'lines' => [['line' => $shipment, 'accepted' => 0, 'returning' => 1, 'missing' => 0]]];
        $this->denied(422, fn () => $this->step($no, 'outcome', ['fee' => 8000] + $outcome));
        $report = $this->step($no, 'outcome', $outcome);
        $this->step($no, 'collection', ['amount' => 0]);
        self::assertSame(8000, $report['total']);
        self::assertSame(120000, $this->read()['refund']);
        self::assertSame([2, 0, 2], $this->counts($this->replacement));
        $back = ['items' => [['line' => $shipment, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]], 'received' => true];
        $this->step($no, 'inspect_back', $back);
        $this->denied(409, fn () => $this->step($no, 'inspect_back', $back));
        $this->denied(409, fn () => $this->step($no, 'outcome', $outcome + ['reason' => 'correction', 'previous' => $report['entry']]));
        self::assertSame([3, 0, 3], $this->counts($this->replacement));
        self::assertSame(120000, $this->read()['refund']);
    }

    public function test_window_is_advisory_with_explicit_late_review(): void
    {
        $this->shipped();
        $date = CarbonImmutable::now('Asia/Dhaka')->startOfMinute();
        $future = $date->utc()->addDays(5)->format('Y-m-d H:i:s.u');
        $delivery = new Delivery($this->id, 2);
        $delivery->outcome(['day' => $date->toDateString(), 'fee' => 8000,
            'lines' => [['line' => $this->line, 'accepted' => 1, 'missing' => 0, 'returning' => 0]]], 3, $future);
        $funds = new Funds;
        foreach ([4320, 4321] as $minutes) {
            $book = new CaseBook($this->id, $delivery, 128000);
            $book->apply(['step' => 'request', 'case_no' => null, 'payload' => ['requested_at' => $date->addMinutes($minutes)->format('Y-m-d\TH:i'),
                'received_at' => $date->format('Y-m-d\TH:i')] + $this->request('accepted', 'defect')], 5, $future, $funds);
            self::assertSame($minutes > 4320, $book->cases[5]['late']);
            $approve = ['step' => 'approve', 'case_no' => 5, 'payload' => ['agreed' => true, 'fee' => 0]];
            if ($minutes > 4320) {
                $this->denied(422, fn () => $book->apply($approve, 6, $future, $funds));
                $approve['payload']['exception'] = true;
            }
            $book->apply($approve, 6, $future, $funds);
            self::assertSame('approved', $book->cases[5]['stage']);
        }
    }

    public function test_shortage_blocks_fulfillment_and_release_preserves_inspected_credit(): void
    {
        $this->shipped();
        $n = $this->step(0, 'request', $this->request())['entry'];
        $this->step($n, 'approve', $this->exchange());
        $this->step($n, 'inspect', $this->inspection());
        $sku = DB::table('skus')->find($this->replacement);
        $product = DB::table('products')->find($sku->product_id);
        (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), ['action' => 'correct', 'sku' => $this->replacement,
            'product' => $product->id, 'product_revision' => $product->revision, 'revision' => 1, 'quantity' => 0]);
        $this->denied(409, fn () => $this->step($n, 'pack'));
        self::assertSame([0, 1, 0], $this->counts($this->replacement));
        $read = new StudioRead;
        $page = 1;
        do {
            $queue = $read->page(['screen' => 'cases', 'page' => $page++]);
            $row = $queue['caseRows']->firstWhere('id', $this->id);
        } while (! $row && $queue['more']);
        self::assertNotNull($row);
        self::assertTrue((bool) $row->shortage);
        $this->step($n, 'release', ['agreed' => true]);
        self::assertSame([0, 0, 0], $this->counts($this->replacement));
        self::assertSame(120000, $this->read()['refund']);
    }

    public function test_inspection_is_atomic_replayable_and_downgrade_is_blocked(): void
    {
        $this->shipped(1, 1, 128001);
        $no = $this->step(0, 'request', $this->request())['entry'];
        $this->step($no, 'approve', ['fee' => 0, 'agreed' => true]);
        $key = random_bytes(32);
        $command = ['action' => 'case', 'step' => 'inspect', 'case_no' => $no, 'payload' => $this->inspection(), 'finance' => $this->version];
        DB::unprepared("CREATE TRIGGER case_abort BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='rollback'");
        try {
            $this->send($command, $key);
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
            self::assertSame([4, 0, 4], $this->counts($this->sku));
            self::assertSame(1, $this->read()['refund']);
        } finally {
            DB::statement('DROP TRIGGER case_abort');
        }
        $answer = $this->send($command, $key);
        self::assertSame($answer, $this->send($command, $key));
        self::assertSame([5, 0, 5], $this->counts($this->sku));
        self::assertSame(120001, $this->read()['refund']);
        $this->denied(409, fn () => $this->send(['action' => 'refund', 'amount' => 2, 'method' => 'bank', 'exact_agreed' => true]));
        $this->send(['action' => 'refund', 'amount' => 1, 'method' => 'bank', 'exact_agreed' => true]);
        self::assertSame(120000, $this->read()['refund']);
        $migration = require database_path('migrations/2026_12_15_000016_after_sales.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Preserve after-sales history');
        $migration->down();
    }
}
