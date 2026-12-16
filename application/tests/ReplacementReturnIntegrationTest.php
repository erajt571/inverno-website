<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\CorrectionJournal;
use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Finance\SettlementQueue;
use App\Identity\GuestSecret;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\StudioRead;
use App\Orders\Zone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class ReplacementReturnIntegrationTest extends OrderTestCase
{
    private int $orderId;

    private int $origLine;

    private int $version = 0;

    private int $repSku;

    private string $ref;

    private string $guestSession;

    private string $guestCode;

    /**
     * @param  array<string,mixed>  $payload
     * @return TestResponse<Response>
     */
    private function postDesk(string $task, array $payload, bool $authenticated = true): TestResponse
    {
        return $this->call(
            'POST',
            self::ORIGIN.'/desk/'.$task,
            [],
            $authenticated && $this->cookie !== '' ? ['__Host-inverno-studio' => $this->cookie] : [],
            [],
            [
                'HTTP_ORIGIN' => self::ORIGIN,
                'HTTP_X_CSRF_TOKEN' => $this->csrf,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    private function today(): string
    {
        return now('Asia/Dhaka')->toDateString();
    }

    private function stamp(): string
    {
        return now('Asia/Dhaka')->format('Y-m-d\TH:i');
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function send(array $data, ?string $key = null): array
    {
        $command = array_filter(
            $data + ['version' => 4, 'revision' => 1, 'reference' => $this->ref, 'finance' => $this->version, 'verified' => true],
            static fn ($v): bool => $v !== null,
        );
        $result = (new Lifecycle)->perform($this->manual, $key ?? random_bytes(32), $command);
        $this->version = $result['finance'] ?? $this->version;

        return $result;
    }

    /** @param array<string,mixed> $payload
     * @return array<string,mixed> */
    private function step(int $no, string $step, array $payload = [], ?string $key = null): array
    {
        return $this->send(['action' => 'case', 'case_no' => $no ?: null, 'step' => $step, 'payload' => $payload], $key);
    }

    /** @return array<string,mixed> */
    private function studio(): array
    {
        return Ledger::read(DB::table('orders')->find($this->orderId))->studio();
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

    /**
     * Ship and deliver an original order (BDT 1,200 x $qty + BDT 80 delivery).
     */
    private function seedDelivered(int $qty = 1, int $repPrice = 100000, int $repStock = 5, ?int $gross = null, int $advance = 0): void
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
        $this->guestCode = $this->ref.'.'.$receipt->privateToken();
        $this->guestSession = (new GuestAccess(new GuestSecret($this->copy)))->redeem($this->guestCode);

        if ($advance > 0) {
            $this->send(['action' => 'receipt', 'version' => 1, 'amount' => $advance, 'method' => 'bank']);
        }
        $this->send(['action' => 'confirm', 'version' => 1, 'verified' => null]);
        $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
        $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'ORIG-TRACK', 'handed_over' => true, 'exact_agreed' => true, 'verified' => null]);
        $this->send([
            'action' => 'outcome', 'day' => $this->today(), 'fee' => 8000, 'agreed' => true,
            'lines' => [['line' => $this->origLine, 'accepted' => $qty, 'returning' => 0, 'missing' => 0]],
        ]);
        $this->send(['action' => 'collection', 'amount' => $gross ?? (120000 * $qty + 8000 - $advance)]);
    }

    /**
     * Complete a first exchange on the original order and return the eligible replacement descriptor.
     *
     * @return array<string,mixed>
     */
    private function completeFirstExchange(
        int $origReturnQty = 1,
        int $repQty = 1,
        int $repAccepted = 1,
        int $repFee = 8000,
        bool $refundFirst = true,
        bool $resolveParent = true,
        ?int $repSkuOverride = null,
        ?int $repPriceOverride = null,
    ): array {
        $sku = $repSkuOverride ?? $this->repSku;
        $price = $repPriceOverride ?? 100000;
        $stamp = $this->stamp();
        $parent = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'fit', 'items' => [['line' => $this->origLine, 'quantity' => $origReturnQty]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        $this->step($parent, 'approve', ['sku' => $sku, 'quantity' => $repQty, 'price' => $price, 'fee' => $repFee, 'agreed' => true]);
        $this->step($parent, 'inspect', ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => $origReturnQty, 'damaged' => 0, 'lost' => 0]]]);
        if ($refundFirst) {
            $refundDue = $this->studio()['refund'];
            if ($refundDue > 0) {
                $this->send(['action' => 'refund', 'case_no' => $parent, 'amount' => $refundDue, 'method' => 'cash', 'exact_agreed' => ($refundDue % 100) !== 0]);
            }
        }
        $this->step($parent, 'pack');
        $parentDue = array_column($this->studio()['cases'], null, 'number')[$parent]['due'];
        $shipment = $this->step($parent, 'dispatch', [
            'tracking' => 'REP1-'.$parent, 'handed_over' => true, 'cod' => $parentDue, 'exact_agreed' => ($parentDue % 100) !== 0,
        ])['entry'];
        $this->step($parent, 'outcome', [
            'day' => $this->today(), 'fee' => $repFee, 'agreed' => true,
            'lines' => [['line' => $shipment, 'accepted' => $repAccepted, 'returning' => $repQty - $repAccepted, 'missing' => 0]],
        ]);
        $this->step($parent, 'collection', ['amount' => $parentDue]);
        if ($resolveParent && $repAccepted === $repQty && $refundFirst) {
            $this->step($parent, 'resolve');
        }

        $elig = array_column($this->studio()['eligible_replacements'], null, 'parent_case');

        return $elig[$parent];
    }

    /**
     * Spawn two real independent PHP processes against MariaDB to prove concurrent lock serialization.
     *
     * @param  array<string,mixed>  $first
     * @param  array<string,mixed>  $second
     * @return list<string>
     */
    private function race(array $first, array $second): array
    {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $procs = [];
        $pipes = [];
        foreach ([$first, $second] as $i => $payload) {
            $procs[$i] = proc_open([PHP_BINARY, base_path('tests/lifecycle-worker.php')], $spec, $pipes[$i], base_path());
            self::assertIsResource($procs[$i]);
            fwrite($pipes[$i][0], json_encode($payload, JSON_THROW_ON_ERROR));
            fclose($pipes[$i][0]);
        }
        $results = [];
        $connections = [];
        foreach ($procs as $i => $proc) {
            $out = trim((string) stream_get_contents($pipes[$i][1]));
            $err = trim((string) stream_get_contents($pipes[$i][2]));
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            self::assertSame(0, proc_close($proc), "Worker {$i} failed: {$err} {$out}");
            [$connId, $status] = explode(':', $out, 2);
            $connections[] = $connId;
            $results[] = $status;
        }
        self::assertNotSame($connections[0], $connections[1], 'Must use two distinct MariaDB connections');
        sort($results);

        return $results;
    }

    /** @return array<string,mixed> */
    private function correction(int $original, int $amount, int $actual, ?string $blocked = null): array
    {
        $command = ['action' => 'reverse', 'reference' => $this->ref, 'revision' => 1, 'version' => 4,
            'finance' => $this->version, 'verified' => true, 'proof' => 'PRIVATE-CHECK', 'original' => $original,
            'amount' => $amount, 'actual' => $actual];
        $preview = (new Lifecycle)->preview($this->manual, $command);
        if ($blocked === null) {
            self::assertNull($preview['blocked']);
        } else {
            self::assertStringContainsString($blocked, $preview['blocked']);
            self::assertSame($preview['before'], $preview['after']);
        }

        return $command + ['fingerprint' => $preview['fingerprint']];
    }

    private function physicalHistory(): string
    {
        return serialize([
            DB::table('parcels')->where('order_id', $this->orderId)->get(),
            DB::table('case_origins')->where('order_id', $this->orderId)->get(),
            DB::table('replacement_holds')->where('order_id', $this->orderId)->get(),
            DB::table('stock_events')->whereIn('sku_id', [$this->sku, $this->repSku])->get(),
            DB::table('parcel_reports')->where('order_id', $this->orderId)->whereIn('kind', ['case', 'outcome', 'collection'])->orderBy('entry')->get(),
        ]);
    }

    private function assertRecognition(int $merchandise, int $fees, int $units): void
    {
        $facts = Ledger::read(DB::table('orders')->find($this->orderId))->recognized();
        self::assertSame([$merchandise, $fees, $units], [$facts['merchandise'], $facts['fees'], array_sum($facts['units'])]);
    }

    public function test_correction_golden_a_verified_late_payment_poisha_bounds_and_sql_guards(): void
    {
        $this->seedDelivered(advance: 128000);
        $physical = $this->physicalHistory();
        $this->assertRecognition(120000, 8000, 1);
        $command = $this->correction(2, 10000, 118000);
        $result = $this->send($command);
        self::assertSame([128000, 118000, 10000, 0], [$result['total'], $result['net'], $result['due'], $result['refund']]);
        $this->send(['action' => 'receipt', 'method' => 'bank', 'amount' => 10000, 'reason' => 'late']);
        self::assertSame(0, $this->studio()['due']);
        $this->assertRecognition(120000, 8000, 1);
        $this->send($this->correction(2, 117999, 1));
        $this->denied(409, fn () => $this->correction(2, 2, 0));
        $this->send($this->correction(2, 1, 0));
        self::assertSame(118000, $this->studio()['due']);
        self::assertSame($physical, $this->physicalHistory());
        $journal = DB::table('payment_corrections')->where('order_id', $this->orderId);
        self::assertSame(3, $journal->count());
        self::assertStringNotContainsString('PRIVATE-CHECK', serialize($journal->get()));
        foreach ([fn () => $journal->update(['amount' => 1]), fn () => $journal->delete(),
            fn () => DB::table('financial_events')->where('order_id', $this->orderId)->where('kind', 'reverse')->update(['original' => 1])] as $attack) {
            try {
                $attack();
                self::fail('History changed');
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
        $migration = require database_path('migrations/2026_12_16_000023_payment_corrections.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Preserve correction history.');
        $migration->down();
    }

    public function test_correction_golden_b_revives_only_overdue_child_refund_without_physical_access(): void
    {
        $this->seedDelivered(gross: 116000);
        $rep = $this->completeFirstExchange();
        $child = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep['origin'],
            'items' => [['line' => $rep['line'], 'quantity' => 1]],
            'received_at' => $this->stamp(), 'requested_at' => $this->stamp(),
        ])['entry'];
        $this->step($child, 'approve', ['fee' => 0, 'agreed' => true]);
        $this->step($child, 'inspect', ['received' => true, 'approved' => true,
            'items' => [['line' => $rep['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $deadline = $this->studio()['since'];
        $refund = $this->send(['action' => 'refund', 'case_no' => $child, 'method' => 'bank', 'amount' => 100000]);
        $this->step($child, 'resolve');
        $physical = $this->physicalHistory();
        $parent = $this->studio()['cases'][0];
        $this->assertRecognition(0, 16000, 0);
        DB::statement('SET timestamp = UNIX_TIMESTAMP() + 259200');
        try {
            $result = $this->send($this->correction($refund['entry'], 10000, 90000));
            self::assertSame([16000, 116000, 90000, 26000, 10000], [$result['total'], $result['paid'], $result['returned'], $result['net'], $result['refund']]);
            $this->assertRecognition(0, 16000, 0);
            $studio = $this->studio();
            self::assertSame($parent, $studio['cases'][0]);
            self::assertSame('financial', $studio['cases'][1]['stage']);
            self::assertSame($deadline, $studio['cases'][1]['deadline']);
            self::assertLessThan(DB::scalar('SELECT UTC_TIMESTAMP(6)'), $deadline);
            self::assertSame($deadline, Ledger::queue()->where('order_id', $this->orderId)->sole()->due_since);
            $allocation = json_decode(DB::table('financial_events')->where('order_id', $this->orderId)->where('kind', 'reverse')->sole()->allocation, true);
            self::assertSame(6, $allocation['version']);
            self::assertSame([4 => 10000], $allocation['receipts']);
            self::assertSame([8000, 8000, 0], array_column($allocation['source_liabilities'], 'total'));
            $this->denied(409, fn () => $this->step($child, 'resolve'));
            $this->denied(409, fn () => $this->step($child, 'pack'));
            $this->denied(409, fn () => $this->step($child, 'inspect', ['received' => true, 'approved' => true,
                'items' => [['line' => $rep['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]));
            $this->send(['action' => 'refund', 'case_no' => $child, 'amount' => 10000, 'method' => 'bank']);
            self::assertSame('financial', $this->studio()['cases'][1]['stage']);
            self::assertSame($physical, $this->physicalHistory());
            $this->step($child, 'resolve');
            self::assertSame('resolved', $this->studio()['cases'][1]['stage']);
        } finally {
            DB::statement('SET timestamp = DEFAULT');
        }
    }

    public function test_correction_refuses_real_transfers_spent_slices_and_preserves_ordinary_deadline(): void
    {
        $this->seedDelivered(advance: 128000);
        $this->completeFirstExchange();
        $before = $this->studio();
        $refund = $before['history'][0]['entry'];
        $blocked = $this->correction($refund, 1, 12000, 'verified transfer');
        $this->send($blocked);
        $this->send($this->correction(2, 116001, 11999, 'funded a refund'));
        self::assertSame(2, CorrectionJournal::pending()->where('order_id', $this->orderId)->count());
        self::assertSame($before['version'], $this->studio()['version']);
        self::assertSame($before['net'], $this->studio()['net']);
        $deadline = DB::table('case_tasks')->where('order_id', $this->orderId)->whereNotNull('deadline')->value('deadline');
        $this->send($this->correction($refund, 1, 11999));
        self::assertSame(1, $this->studio()['refund']);
        self::assertSame($deadline, $this->studio()['since']);
        self::assertSame(1, CorrectionJournal::pending()->where('order_id', $this->orderId)->count());
    }

    public function test_correction_http_consent_retry_epoch_and_private_status(): void
    {
        $this->seedDelivered(advance: 10000);
        $other = $this->correction(2, 125, 9875);
        $this->seedDelivered(advance: 10000);
        $command = ['reference' => $this->ref] + $other;
        $request = ['key' => bin2hex(random_bytes(32)), 'data' => $command];
        self::assertContains($this->postDesk('preview', $request, false)->status(), [401, 403, 419]);
        $this->loginWith($this->device);
        $this->postDesk('change', $request)->assertStatus(409);
        unset($command['fingerprint']);
        $preview = $this->postDesk('preview', ['data' => $command])->assertOk();
        self::assertSame(128000, $preview->json('before.net'));
        self::assertSame(127875, $preview->json('after.net'));
        self::assertSame(125, $preview->json('after.due'));
        $command['fingerprint'] = $preview->json('fingerprint');
        foreach ([['fingerprint' => str_repeat('0', 64)], ['proof' => 'OTHER'], ['amount' => 1, 'actual' => 9999], ['revision' => 2]] as $invalid) {
            $this->postDesk('change', ['data' => $invalid + $command] + $request)->assertStatus(409);
        }
        $request['data'] = $command;
        $counts = fn () => array_map(fn ($table) => DB::table($table)->count(), [
            'operations', 'payment_corrections', 'financial_events', 'parcel_reports', 'redx_snapshots', 'case_tasks', 'outbox',
        ]);
        $result = $this->postDesk('change', $request)->assertOk()->json();
        $after = $counts();
        self::assertSame($result, $this->postDesk('change', $request)->assertOk()->json());
        self::assertSame($after, $counts());
        $this->postDesk('change', ['key' => bin2hex(random_bytes(32))] + $request)->assertStatus(409);
        $guest = GuestAccess::status($this->guestSession);
        self::assertSame(125, $guest['balance']['due']);
        foreach (['PRIVATE-CHECK', 'proof', 'payment_review', 'original', 'case_no', 'operation_id', 'correction_version'] as $private) {
            self::assertStringNotContainsString($private, json_encode($guest, JSON_THROW_ON_ERROR));
        }
        DB::table('users')->where('id', 1)->update(['epoch' => 2]);
        try {
            self::assertContains($this->postDesk('change', $request)->status(), [401, 403]);
            $this->denied(403, fn () => (new Lifecycle)->perform($this->manual, hex2bin($request['key']), $command));
        } finally {
            DB::table('users')->where('id', 1)->update(['epoch' => 1]);
        }
    }

    public function test_correction_rollback_open_review_resolution_and_idempotent_clear(): void
    {
        $this->seedDelivered(advance: 128000);
        $this->completeFirstExchange();
        $parent = $this->studio()['cases'][0]['number'];
        $refund = $this->studio()['history'][0]['entry'];
        $command = $this->correction($refund, 100, 11900);
        $counts = fn () => array_map(fn ($table) => DB::table($table)->count(), [
            'operations', 'payment_corrections', 'financial_events', 'parcel_reports', 'redx_snapshots', 'case_tasks', 'outbox',
        ]);
        $before = $counts();
        DB::unprepared("CREATE TRIGGER abort_correction BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='rollback'");
        try {
            $this->send($command);
            self::fail('Expected forced rollback');
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        } finally {
            DB::statement('DROP TRIGGER abort_correction');
        }
        self::assertSame($before, $counts());
        $this->send($command);
        $this->send(['action' => 'refund', 'case_no' => $parent, 'amount' => 100, 'method' => 'bank']);
        $key = random_bytes(32);
        $blocked = $this->correction($refund, 1, 11900, 'verified transfer');
        $result = $this->send($blocked, $key);
        $saved = $counts();
        self::assertSame($result, $this->send($blocked, $key));
        self::assertSame($saved, $counts());
        self::assertTrue($this->studio()['cases'][0]['payment_review']);
        $this->denied(409, fn () => $this->step($parent, 'resolve'));
        $clear = ['action' => 'clear_review', 'review' => $result['review'], 'proof' => 'Statement B'] + $blocked;
        unset($clear['fingerprint']);
        $this->denied(409, fn () => $this->send(['actual' => 0] + $clear));
        $key = random_bytes(32);
        $cleared = $this->send($clear, $key);
        $saved = $counts();
        self::assertSame($cleared, $this->send($clear, $key));
        self::assertSame($saved, $counts());
        self::assertFalse($this->studio()['cases'][0]['payment_review']);
        $this->denied(409, fn () => $this->send($clear));
        $this->step($parent, 'resolve');
        self::assertSame(['applied', 'blocked', 'cleared'], DB::table('payment_corrections')->where('order_id', $this->orderId)->orderBy('seq')->pluck('decision')->all());
    }

    public function test_correction_two_connections_last_slice_competing_refund_receipt_and_settlement(): void
    {
        $this->seedDelivered(advance: 10000);
        $last = $this->correction(2, 10000, 0);
        self::assertSame(['409', 'committed'], $this->race($last, $last));
        self::assertSame(10000, $this->studio()['due']);
        foreach (['receipt', 'refund'] as $action) {
            $this->seedDelivered(gross: 128000, advance: 10000);
            $other = ['action' => $action, 'method' => 'cash', 'amount' => 10000,
                'finance' => $this->version, 'verified' => true, 'version' => 4, 'revision' => 1, 'reference' => $this->ref];
            if ($action === 'receipt') {
                $other['reason'] = 'late';
            }
            self::assertSame(['409', 'committed'], $this->race($this->correction(2, 10000, 0), $other));
            self::assertContains($this->studio()['net'], [128000, 148000]);
        }

        $this->seedDelivered(advance: 10000);
        $first = ['key' => $this->orderId.'-3', 'finance' => $this->version, 'amount' => 70000];
        $this->seedDelivered(advance: 10000);
        $second = ['key' => $this->orderId.'-3', 'finance' => $this->version, 'amount' => 50000];
        $batch = ['kind' => 'batch', 'version' => RedxBook::read()->version, 'net' => 119000, 'fee' => 1000, 'lines' => [$first, $second]];
        Settlement::record($this->manual, random_bytes(32), $batch);
        $before = RedxBook::read()->batches;
        $this->send($this->correction(2, 100, 9900));
        self::assertSame($before, RedxBook::read()->batches);
        $row = fn () => array_column(SettlementQueue::page()['shipments'], null, 'key')[$second['key']];
        self::assertSame(68000, $row()['remaining']);
        $settle = ['action' => 'settle', 'data' => ['kind' => 'batch', 'version' => RedxBook::read()->version,
            'net' => 68000, 'fee' => 0, 'lines' => [['amount' => 68000, 'finance' => $this->version] + $second]]];
        $statuses = $this->race($this->correction(2, 9900, 0), $settle);
        self::assertContains($statuses, [['409', 'committed'], ['committed', 'committed']]);
        self::assertSame(10000, $this->studio()['due']);
        self::assertSame($statuses[0] === '409' ? 68000 : 0, $row()['remaining']);
    }

    public function test_correction_unrelated_surplus_and_seal_tampering(): void
    {
        $this->seedDelivered(advance: 128000);
        $this->completeFirstExchange();
        $entry = $this->studio()['history'][0]['entry'];
        $this->send($this->correction($entry, 250, 11750));
        $case = $this->studio()['cases'][0];
        $this->send(['action' => 'receipt', 'method' => 'bank', 'reason' => 'late', 'amount' => 500]);
        self::assertSame(500, $this->studio()['ordinaryRefund']);
        self::assertSame($case, $this->studio()['cases'][0]);
        $this->send(['action' => 'refund', 'amount' => 500, 'method' => 'bkash', 'exact_agreed' => true]);
        self::assertSame($case['deadline'], $this->studio()['since']);
        self::assertSame(250, $this->studio()['refund']);
        $this->send($this->correction($entry, 50, 11700));
        self::assertSame(300, $this->studio()['refund']);
        self::assertSame($case['deadline'], $this->studio()['since']);

        // A structurally plausible row inserted with no authentic seal cannot
        // become part of a trusted replay, even with an in-progress operation.
        DB::beginTransaction();
        try {
            $op = bin2hex(random_bytes(32));
            DB::table('operations')->insert(['id' => $op, 'action' => 'order.change', 'request_digest' => str_repeat('a', 64)]);
            $copy = (array) DB::table('payment_corrections')->where('order_id', $this->orderId)->orderByDesc('seq')->first();
            $copy['seq']++;
            $copy['anchor']++;
            $copy['operation_id'] = $op;
            $copy['decision'] = 'blocked';
            $copy['reason'] = 'forged';
            $copy['event_hash'] = null;
            DB::table('payment_corrections')->insert($copy);
            $this->denied(409, fn () => $this->studio());
        } finally {
            DB::rollBack();
        }
        self::assertSame(300, $this->studio()['refund']);
    }

    public function test_end_to_end_mandatory_golden_return_subsequent_exchange_stock_and_guest_status(): void
    {
        // Confirm default-disabled advanced promotions guard remains intact!
        self::assertFalse((bool) config('commerce.advanced_promotions'));

        // Golden Example 1 via live Lifecycle:
        // Original BDT 1,200 + 80 = 1,280 (verified receipt 1,280).
        // Exchange 1: credit original 1,200 once; replacement #1 = 1,000 + fee 80 -> T = 1,160, refund 120 paid -> C = 1,160.
        // Parent resolved.
        $this->seedDelivered(1, 100000, 5);
        $rep1 = $this->completeFirstExchange(1, 1, 1, 8000, refundFirst: true, resolveParent: true);
        self::assertSame([10, 0, 10], $this->counts($this->sku)); // orig restocked on inspection
        self::assertSame([4, 0, 4], $this->counts($this->repSku)); // rep1 dispatched (-1)
        self::assertSame([116000, 116000, 0, 0], [$this->studio()['total'], $this->studio()['net'], $this->studio()['due'], $this->studio()['refund']]);

        // Subsequent defect return of accepted BDT 1,000 replacement (no replacement, merchant-fault fee 0).
        $stamp = $this->stamp();
        $childReqKey = random_bytes(32);
        $childCmd = [
            'action' => 'case', 'case_no' => null, 'step' => 'request',
            'payload' => [
                'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
                'items' => [['line' => $rep1['line'], 'quantity' => 1]],
                'received_at' => $stamp, 'requested_at' => $stamp,
            ],
        ];
        $childRes = $this->send($childCmd, $childReqKey);
        $childNo = $childRes['entry'];

        // Exact committed retry returns identical output without duplicate case_origins/events/outbox!
        $eventsBefore = DB::table('financial_events')->where('order_id', $this->orderId)->count();
        $originsBefore = DB::table('case_origins')->where('order_id', $this->orderId)->count();
        $outboxBefore = DB::table('outbox')->count();
        $this->version = $childRes['finance'] - 1;
        $retryRes = $this->send($childCmd, $childReqKey);
        self::assertSame($childRes, $retryRes);
        self::assertSame($eventsBefore, DB::table('financial_events')->where('order_id', $this->orderId)->count());
        self::assertSame($originsBefore, DB::table('case_origins')->where('order_id', $this->orderId)->count());
        self::assertSame($outboxBefore, DB::table('outbox')->count());

        // Request alone does NOT restock or adjust total!
        self::assertSame([4, 0, 4], $this->counts($this->repSku));
        self::assertSame(116000, $this->studio()['total']);

        // Open child case is visible in StudioRead::cases() even though parent case is resolved!
        $childTaskRow = null;
        $parentFound = false;
        for ($page = 1; ; $page++) {
            $casesPage = (new StudioRead)->page(['screen' => 'cases', 'page' => $page]);
            foreach ($casesPage['caseRows'] as $r) {
                if ((int) $r->id === $this->orderId && (int) $r->case_no === $childNo) {
                    $childTaskRow = $r;
                }
                if ((int) $r->id === $this->orderId && (int) $r->case_no === (int) $rep1['parent_case']) {
                    $parentFound = true;
                }
            }
            if (! $casesPage['more']) {
                break;
            }
        }
        self::assertNotNull($childTaskRow);
        self::assertFalse($parentFound);
        self::assertSame('requested', $childTaskRow->stage);

        // Duplicate claim on already-claimed unit rejected!
        $this->denied(409, fn () => $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ]));

        // Merchant-fault fee > 0 rejected; promotional treatment rejected.
        $this->denied(422, fn () => $this->step($childNo, 'approve', ['agreed' => true, 'fee' => 8000]));
        $this->denied(422, fn () => $this->step($childNo, 'approve', ['agreed' => true, 'fee' => 0, 'treatment' => 'original_net']));

        // Authoritative preview + approve with bound consent fingerprint!
        $preview = (new Lifecycle)->preview($this->manual, [
            'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1, 'finance' => $this->version,
            'case_no' => $childNo, 'step' => 'approve', 'payload' => ['fee' => 0],
        ]);
        self::assertSame('replacement', $preview['source_kind']);
        self::assertSame(100000, $preview['options']['original_net']['credit']);
        self::assertSame(16000, $preview['options']['original_net']['projected_total']);
        self::assertSame(100000, $preview['options']['original_net']['projected_refund']);
        $fp = $preview['options']['original_net']['fingerprint'];

        // Tampered / stale fingerprint fails closed (409).
        $this->denied(409, fn () => $this->step($childNo, 'approve', ['agreed' => true, 'fee' => 0, 'fingerprint' => str_repeat('a', 64)]));
        $this->step($childNo, 'approve', ['agreed' => true, 'fee' => 0, 'fingerprint' => $fp]);
        // Approval does NOT restock yet!
        self::assertSame([4, 0, 4], $this->counts($this->repSku));

        // Receive + inspect sellable (1) -> restocks replacement SKU exactly once (+1 -> 5)!
        $this->step($childNo, 'receive', ['items' => [['line' => $rep1['line'], 'quantity' => 1]]]);
        self::assertSame([4, 0, 4], $this->counts($this->repSku));
        $finalized = $this->step($childNo, 'inspect', [
            'received' => false, 'approved' => true,
            'items' => [['line' => $rep1['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]],
        ]);
        self::assertSame([5, 0, 5], $this->counts($this->repSku));
        // Re-inspecting rejected!
        $this->denied(409, fn () => $this->step($childNo, 'inspect', [
            'received' => false, 'approved' => true,
            'items' => [['line' => $rep1['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]],
        ]));

        // Verify mandatory Example 1 financial conservation: T = 16,000, C = 116,000, refund due = 100,000 (not transferred!).
        self::assertSame([16000, 116000, 0, 100000], [$finalized['total'], $finalized['net'], $finalized['due'], $finalized['refund']]);
        // Cannot resolve while refund due > 0!
        $this->denied(409, fn () => $this->step($childNo, 'resolve'));

        // Partial refund preserves child deadline; completing refund enables resolve!
        $childRowBefore = array_column($this->studio()['cases'], null, 'number')[$childNo];
        $deadline = $childRowBefore['deadline'];
        self::assertNotNull($deadline);
        $this->send(['action' => 'refund', 'case_no' => $childNo, 'amount' => 40000, 'method' => 'bkash']);
        self::assertSame($deadline, array_column($this->studio()['cases'], null, 'number')[$childNo]['deadline']);
        self::assertSame(60000, $this->studio()['refund']);
        $this->send(['action' => 'refund', 'case_no' => $childNo, 'amount' => 60000, 'method' => 'bkash']);
        self::assertSame([16000, 16000, 0, 0], [$this->studio()['total'], $this->studio()['net'], $this->studio()['due'], $this->studio()['refund']]);
        $this->step($childNo, 'resolve');

        // Resolved child claim units remain permanently consumed!
        $this->denied(409, fn () => $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ]));

        // Customer-safe status projection reflects subsequent return without internal/private leakage!
        $guestStatus = GuestAccess::status($this->guestSession);
        self::assertSame(16000, $guestStatus['balance']['total']);
        self::assertSame(16000, $guestStatus['balance']['net']);
        self::assertCount(2, $guestStatus['delivery']['cases']);
        self::assertFalse($guestStatus['delivery']['cases'][0]['for_replacement']);
        self::assertTrue($guestStatus['delivery']['cases'][1]['for_replacement']);
        self::assertSame(100000, $guestStatus['delivery']['cases'][1]['credit']);
        foreach (['origin', 'parent_case', 'shipment', 'edition_id', 'sku_id', 'ranges', 'source_liabilities', 'proof'] as $forbidden) {
            self::assertArrayNotHasKey($forbidden, $guestStatus['delivery']['cases'][1]);
        }

        // Also test real HTTP GET /order/status renders customer-safe copy and leaks zero internal IDs.
        config(['commerce.key' => 'base64:'.base64_encode($this->copy), 'commerce.enabled' => true]);
        try {
            $appUrl = (string) config('app.url');
            $entryResp = $this->call('GET', $appUrl.'/order');
            $entryResp->assertOk();
            $guestCsrf = $entryResp->headers->getCookies();
            $raw = (string) $entryResp->getContent();
            self::assertSame(1, preg_match('/name="csrf-token" content="([^"]+)"/', $raw, $m));
            $cookies = [];
            foreach ($guestCsrf as $c) {
                $cookies[$c->getName()] = $c->getValue();
            }
            $redeemResp = $this->call(
                'POST',
                $appUrl.'/order',
                [],
                $cookies,
                [],
                ['HTTP_ORIGIN' => $appUrl, 'HTTP_X_CSRF_TOKEN' => $m[1], 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                json_encode(['code' => $this->guestCode], JSON_THROW_ON_ERROR),
            );
            $redeemResp->assertNoContent();
            foreach ($redeemResp->headers->getCookies() as $c) {
                $cookies[$c->getName()] = $c->getValue();
            }
            $resp = $this->call('GET', $appUrl.'/order/status', [], $cookies);
            $resp->assertOk();
            $resp->assertSee('Return of replacement');
            $resp->assertDontSee('source_liabilities');
            $resp->assertDontSee('parent_case');
        } finally {
            config(['commerce.enabled' => false]);
        }
    }

    public function test_subsequent_exchange_with_second_replacement_stock_shortage_release_and_settlement_conservation(): void
    {
        // Original 1,200 + 80 (advance 20,037 fractional + courier 107,963 = 128,000!).
        $this->seedDelivered(1, 100000, 5, gross: 107963, advance: 20037);
        $rep1 = $this->completeFirstExchange(1, 1, 1, 8000, refundFirst: true, resolveParent: true);
        // Verified receipts = 128,000 - 12,000 refund = 116,000.

        // Second replacement SKU @ BDT 1,350 (135,000), stock = 2.
        $rep2Sku = $this->piece(135000, 2);
        $stamp = $this->stamp();
        $childNo = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'fit', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        // Customer-paid preference exchange: fee = BDT 80 (8,000), replacement #2 = 135,000 -> total charge = 143,000.
        $this->step($childNo, 'approve', ['sku' => $rep2Sku, 'quantity' => 1, 'price' => 135000, 'fee' => 8000, 'agreed' => true]);
        self::assertSame([2, 1, 1], $this->counts($rep2Sku));
        // Cancel unsent approval before receipt -> releases stock hold & eligibility cleanly!
        $this->step($childNo, 'cancel');
        self::assertSame([2, 0, 2], $this->counts($rep2Sku));
        self::assertSame(1, $this->studio()['eligible_replacements'][0]['remaining']);

        // Re-open child exchange (defect, fee = 0), approve, inspect damaged (0 restock), test shortage visibility, then dispatch!
        $child2 = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        $this->step($child2, 'approve', ['sku' => $rep2Sku, 'quantity' => 1, 'price' => 135000, 'fee' => 0, 'agreed' => true]);
        self::assertSame([2, 1, 1], $this->counts($rep2Sku));
        $this->step($child2, 'inspect', [
            'received' => true, 'approved' => true,
            'items' => [['line' => $rep1['line'], 'sellable' => 0, 'damaged' => 1, 'lost' => 0]],
        ]);
        // Damaged unit does NOT restock rep1 SKU!
        self::assertSame([4, 0, 4], $this->counts($this->repSku));
        // T = 8,000 (orig fee) + 8,000 (rep1 fee) + 135,000 (rep2) = 151,000; C = 116,000 -> due = 35,000.
        self::assertSame([151000, 116000, 35000, 0], [$this->studio()['total'], $this->studio()['net'], $this->studio()['due'], $this->studio()['refund']]);

        // Verify replacement stock shortage visibility on child case!
        $skuRow = DB::table('skus')->find($rep2Sku);
        $prod = DB::table('products')->find($skuRow->product_id);
        (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), [
            'action' => 'correct', 'sku' => $rep2Sku, 'product' => $prod->id, 'product_revision' => $prod->revision, 'revision' => 1, 'quantity' => 0,
        ]);
        $this->denied(409, fn () => $this->step($child2, 'pack'));
        $shortages = (new Lifecycle)->shortages($this->manual);
        self::assertNotEmpty(array_filter($shortages, fn ($s) => $s['sku'] === $rep2Sku && $s['reference'] === $this->ref));
        // Restore stock (+2), pack, dispatch Replacement #2 with exact COD = 35,000!
        (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), [
            'action' => 'restock', 'sku' => $rep2Sku, 'product' => $prod->id, 'product_revision' => $prod->revision, 'revision' => 2, 'quantity' => 2,
        ]);
        $this->step($child2, 'pack');
        $rep2Ship = $this->step($child2, 'dispatch', ['tracking' => 'REP2-TRACK', 'handed_over' => true, 'cod' => 35000])['entry'];
        self::assertSame([1, 0, 1], $this->counts($rep2Sku));
        $flight = $this->physicalHistory();
        $this->send($this->correction(2, 1, 20036, 'in-flight replacement COD'));
        self::assertSame($flight, $this->physicalHistory());
        self::assertSame(35000, $this->studio()['due']);
        $this->step($child2, 'outcome', [
            'day' => $this->today(), 'fee' => 0, 'agreed' => true,
            'lines' => [['line' => $rep2Ship, 'accepted' => 1, 'returning' => 0, 'missing' => 0]],
        ]);
        $this->step($child2, 'collection', ['amount' => 35000]);
        $this->send($this->correction(2, 1, 20036));
        self::assertSame(1, $this->studio()['due']);
        self::assertSame(1, $this->studio()['cases'][2]['due']);
        $this->send(['action' => 'receipt', 'method' => 'cash', 'reason' => 'late', 'amount' => 1]);
        $this->step($child2, 'resolve');
        $this->send($this->correction(2, 100, 19936));
        self::assertSame('financial', $this->studio()['cases'][2]['stage']);
        self::assertSame('resolved', $this->studio()['cases'][0]['stage']);
        self::assertSame(100, $this->studio()['cases'][2]['due']);
        $this->send(['action' => 'receipt', 'method' => 'bank', 'reason' => 'late', 'amount' => 100]);
        $this->step($child2, 'resolve');

        // Verify REDX receivables & settlement conservation across original (107,963), rep1 (0), rep2 (35,000)!
        $order = DB::table('orders')->find($this->orderId);
        $receivables = Ledger::read($order)->receivables();
        self::assertCount(3, $receivables);
        self::assertSame([107963, 0, 35000], array_column($receivables, 'gross'));
        $keys = array_keys($receivables);
        $batchSeq = Settlement::record($this->manual, random_bytes(32), [
            'kind' => 'batch', 'version' => RedxBook::read()->version,
            'net' => 140000, 'fee' => 2963,
            'lines' => [
                ['key' => $keys[0], 'amount' => 107963, 'finance' => $this->version],
                ['key' => $keys[2], 'amount' => 35000, 'finance' => $this->version],
            ],
        ])['seq'];
        self::assertSame('verified', RedxBook::read()->batches[$batchSeq]['status']);
        // Bank settlement MUST NOT change customer paid/net/due/refund!
        self::assertSame([151000, 151000, 0, 0], [$this->studio()['total'], $this->studio()['net'], $this->studio()['due'], $this->studio()['refund']]);

        // Grandchild return of Replacement #2 (135,000) + fractional refund (67,501 + 67,499) does NOT duplicate courier receivables or settlements!
        $rep2Elig = array_column($this->studio()['eligible_replacements'], null, 'parent_case')[$child2];
        $child3 = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'wrong', 'origin' => $rep2Elig['origin'],
            'items' => [['line' => $rep2Elig['line'], 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        $this->step($child3, 'approve', ['agreed' => true, 'fee' => 0]);
        // Wrong-item inspection requires explicit actual_sku!
        $this->denied(422, fn () => $this->step($child3, 'inspect', [
            'received' => true, 'approved' => true,
            'items' => [['line' => $rep2Elig['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]],
        ]));
        $this->step($child3, 'inspect', [
            'received' => true, 'approved' => true,
            'items' => [['line' => $rep2Elig['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0, 'actual_sku' => $rep2Sku]],
        ]);
        self::assertSame([2, 0, 2], $this->counts($rep2Sku));
        // Fractional refund without exact_agreed rejected (422), then accepted with exact_agreed = true!
        $this->denied(422, fn () => $this->send(['action' => 'refund', 'case_no' => $child3, 'amount' => 67501, 'method' => 'bank']));
        $this->send(['action' => 'refund', 'case_no' => $child3, 'amount' => 67501, 'method' => 'bank', 'exact_agreed' => true]);
        self::assertSame(67499, $this->studio()['refund']);
        $grandDeadline = $this->studio()['since'];
        $lastRefund = $this->send(['action' => 'refund', 'case_no' => $child3, 'amount' => 67499, 'method' => 'bank', 'exact_agreed' => true]);
        $this->step($child3, 'resolve');

        $matches = RedxBook::read()->batches;
        $this->send($this->correction($lastRefund['entry'], 123, 67376));
        self::assertSame([16000, 16123, 123, $grandDeadline], [$this->studio()['total'], $this->studio()['net'], $this->studio()['refund'], $this->studio()['since']]);
        self::assertSame($matches, RedxBook::read()->batches);
        self::assertSame(array_column($receivables, 'sources'), array_column(Ledger::read($order)->receivables(), 'sources'));
        $this->send(['action' => 'refund', 'case_no' => $child3, 'amount' => 123, 'method' => 'bank', 'exact_agreed' => true]);
        $this->step($child3, 'resolve');

        // Receivables remain exact (no duplicated shipment/receivable/settlement!).
        self::assertSame([107963, 0, 35000], array_column(Ledger::read($order)->receivables(), 'gross'));
        // Attempted settlement-reviewed withdrawal of Replacement #2's gross while committed grandchild exists -> blocked & retained in RedxBook!
        $rep2Collection = $receivables[$keys[2]]['collection'];
        $blocked = $this->send([
            'action' => 'case', 'case_no' => $child2, 'step' => 'collection',
            'settlement' => RedxBook::read()->version,
            'payload' => ['previous' => $rep2Collection, 'reason' => 'correction', 'withdraw' => true],
        ]);
        self::assertTrue($blocked['blocked']);
        $queueRow = array_column(SettlementQueue::page()['shipments'], null, 'key')[$keys[2]];
        self::assertSame('Outstanding case work', $queueRow['blocked']['reason']);
        // Customer status shows Exchange of replacement (Case child2) and Return of replacement (Case child3)!
        $guest = GuestAccess::status($this->guestSession);
        self::assertCount(4, $guest['delivery']['cases']);
        self::assertTrue($guest['delivery']['cases'][2]['for_replacement']);
        self::assertTrue($guest['delivery']['cases'][3]['for_replacement']);
    }

    public function test_partial_replacement_acceptance_multiple_child_cases_and_parent_back_disjointness(): void
    {
        // Original 2 x 120,000 + 8,000 = 248,000.
        $this->seedDelivered(2, 50000, 10);
        // Exchange 2 orig (240,000) for 4 x 50,000 (200,000) + fee 8,000; partial acceptance: 3 accepted, 1 returning!
        $rep1 = $this->completeFirstExchange(2, 4, 3, 8000, refundFirst: true, resolveParent: false, repPriceOverride: 50000);
        self::assertSame([3, 3], [$rep1['accepted'], $rep1['remaining']]);
        self::assertSame([6, 0, 6], $this->counts($this->repSku)); // 10 - 4 dispatched = 6

        $stamp = $this->stamp();
        // Child A returns 1 accepted unit (50,000); Child B returns 2 accepted units (100,000).
        $childA = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        $childB = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'mind', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 2]], 'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        // Trying to claim 4th unit (the unaccepted returning unit) MUST fail closed!
        $this->denied(409, fn () => $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
            'items' => [['line' => $rep1['line'], 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp,
        ]));

        // Parent's 1 unaccepted returning unit completes independently via inspect_back (+1 -> 7).
        $this->step($rep1['parent_case'], 'inspect_back', [
            'received' => true, 'items' => [['line' => $rep1['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]],
        ]);
        self::assertSame([7, 0, 7], $this->counts($this->repSku));

        // Child A (1 sellable) and Child B (1 sellable + 1 lost) complete cleanly without overlap!
        $this->step($childA, 'approve', ['agreed' => true, 'fee' => 0]);
        $this->step($childA, 'inspect', ['received' => true, 'approved' => true, 'items' => [['line' => $rep1['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
        $this->step($childB, 'approve', ['agreed' => true, 'fee' => 8000]);
        $this->step($childB, 'inspect', ['received' => true, 'approved' => true, 'items' => [['line' => $rep1['line'], 'sellable' => 1, 'damaged' => 0, 'lost' => 1]]]);
        // Only 1 (back) + 1 (Child A) + 1 (Child B sellable) = 3 restocked (lost unit NOT restocked)! 6 + 3 = 9.
        self::assertSame([9, 0, 9], $this->counts($this->repSku));
        // Total obligation = 8,000 (orig fee) + 8,000 (rep1 fee) + 8,000 (childB fee) = 24,000!
        self::assertSame(24000, $this->studio()['total']);
    }

    public function test_real_two_connection_concurrency_stock_race_and_mid_transaction_rollback(): void
    {
        // Race 1: Two connections compete for the single accepted replacement unit!
        $this->seedDelivered(1, 100000, 5);
        $rep1 = $this->completeFirstExchange(1, 1, 1, 8000, refundFirst: true, resolveParent: true);
        $stamp = $this->stamp();
        $reqCmd = [
            'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
            'finance' => $this->version, 'verified' => true, 'step' => 'request', 'case_no' => null,
            'payload' => [
                'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep1['origin'],
                'items' => [['line' => $rep1['line'], 'quantity' => 1]],
                'received_at' => $stamp, 'requested_at' => $stamp,
            ],
        ];
        self::assertSame(['409', 'committed'], $this->race($reqCmd, $reqCmd));
        self::assertSame(1, DB::table('case_origins')->where('order_id', $this->orderId)->count());
        $this->version = $this->studio()['version'];

        // Race 2: Two connections on two separate orders compete for the LAST unit of subsequent replacement SKU!
        $scarceSku = $this->piece(90000, 1);
        $childOnOrder1 = array_values(array_filter($this->studio()['cases'], fn ($c) => $c['source_kind'] === 'replacement'))[0]['number'];
        $approve1 = [
            'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
            'finance' => $this->version, 'verified' => true, 'step' => 'approve', 'case_no' => $childOnOrder1,
            'payload' => ['agreed' => true, 'fee' => 0, 'sku' => $scarceSku, 'quantity' => 1, 'price' => 90000],
        ];

        // Create second order with its own child replacement return requesting the exact same scarce SKU!
        $this->seedDelivered(1, 100000, 5);
        $repOnOrder2 = $this->completeFirstExchange(1, 1, 1, 8000, refundFirst: true, resolveParent: true);
        $childOnOrder2 = $this->step(0, 'request', [
            'source' => 'accepted', 'reason' => 'defect', 'origin' => $repOnOrder2['origin'],
            'items' => [['line' => $repOnOrder2['line'], 'quantity' => 1]],
            'received_at' => $stamp, 'requested_at' => $stamp,
        ])['entry'];
        $approve2 = [
            'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
            'finance' => $this->version, 'verified' => true, 'step' => 'approve', 'case_no' => $childOnOrder2,
            'payload' => ['agreed' => true, 'fee' => 0, 'sku' => $scarceSku, 'quantity' => 1, 'price' => 90000],
        ];
        self::assertSame(['409', 'committed'], $this->race($approve1, $approve2));
        self::assertSame([1, 1, 0], $this->counts($scarceSku));
        self::assertSame(1, DB::table('replacement_holds')->where('sku_id', $scarceSku)->count());

        // Mid-transaction failure (outbox trigger) rolls back ALL linked effects (financial_events, parcel_reports, case_origins, case_tasks)!
        $this->seedDelivered(1, 100000, 5);
        $rep3 = $this->completeFirstExchange(1, 1, 1, 8000, refundFirst: true, resolveParent: true);
        $countsBefore = [
            'events' => DB::table('financial_events')->where('order_id', $this->orderId)->count(),
            'reports' => DB::table('parcel_reports')->where('order_id', $this->orderId)->count(),
            'origins' => DB::table('case_origins')->where('order_id', $this->orderId)->count(),
            'tasks' => DB::table('case_tasks')->where('order_id', $this->orderId)->count(),
            'snapshots' => DB::table('redx_snapshots')->count(),
        ];
        DB::unprepared("CREATE TRIGGER p4x1_abort BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='mid-tx-rollback'");
        try {
            $this->step(0, 'request', [
                'source' => 'accepted', 'reason' => 'defect', 'origin' => $rep3['origin'],
                'items' => [['line' => $rep3['line'], 'quantity' => 1]],
                'received_at' => $stamp, 'requested_at' => $stamp,
            ]);
            self::fail('Expected mid-transaction rollback');
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        } finally {
            DB::statement('DROP TRIGGER p4x1_abort');
        }
        self::assertSame($countsBefore, [
            'events' => DB::table('financial_events')->where('order_id', $this->orderId)->count(),
            'reports' => DB::table('parcel_reports')->where('order_id', $this->orderId)->count(),
            'origins' => DB::table('case_origins')->where('order_id', $this->orderId)->count(),
            'tasks' => DB::table('case_tasks')->where('order_id', $this->orderId)->count(),
            'snapshots' => DB::table('redx_snapshots')->count(),
        ]);
    }

    public function test_http_integration_authorization_revoked_owner_stale_state_and_d4_discretionary_isolation(): void
    {
        // Create a discretionary bdt-net-v4 Instagram order (BDT 1,200 - 200 discretionary = 1,000 + 80 fee = 1,080)
        // to also prove discretionary/D4 original orders stay untouched on replacement returns!
        config(['commerce.advanced_promotions' => true]);
        try {
            $this->sku = $this->piece(120000, 10);
            $this->repSku = $this->piece(95000, 5);
            $items = [['sku' => $this->sku, 'quantity' => 1]];
            $ov = ['mode' => 'discretionary', 'discount' => 20000, 'reason_code' => 'loyalty_goodwill'];
            $quote = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ov);
            $receipt = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($quote, [
                'items' => $items,
                'override' => $ov + ['customer_agreed' => true, 'higher_payable_agreed' => false, 'delivery_benefit_loss_agreed' => false],
            ]), Zone::Inside);
            $this->ref = $receipt->reference;
            $this->orderId = (int) DB::table('orders')->where('reference', $this->ref)->sole()->id;
            $revId = (int) DB::table('order_revisions')->where('order_id', $this->orderId)->sole()->id;
            $this->origLine = (int) DB::table('order_lines')->where('revision_id', $revId)->sole()->id;
            $this->version = 0;

            $this->send(['action' => 'pack', 'version' => 2, 'checked' => true, 'verified' => null]);
            $this->send(['action' => 'dispatch', 'version' => 3, 'tracking' => 'DISC-ORIG', 'handed_over' => true, 'exact_agreed' => true, 'verified' => null]);
            $this->send(['action' => 'outcome', 'day' => $this->today(), 'fee' => 8000, 'agreed' => true, 'lines' => [['line' => $this->origLine, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
            $this->send(['action' => 'collection', 'amount' => 108000]);

            // Exchange original (net credit 100,000) for replacement @ 95,000 + fee 0 -> refund 5,000.
            $stamp = $this->stamp();
            $p1 = $this->step(0, 'request', ['source' => 'accepted', 'reason' => 'defect', 'items' => [['line' => $this->origLine, 'quantity' => 1]], 'received_at' => $stamp, 'requested_at' => $stamp])['entry'];
            $this->step($p1, 'approve', ['agreed' => true, 'fee' => 0, 'treatment' => 'original_net', 'sku' => $this->repSku, 'quantity' => 1, 'price' => 95000]);
            $this->step($p1, 'inspect', ['received' => true, 'approved' => true, 'items' => [['line' => $this->origLine, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]]);
            $this->send(['action' => 'refund', 'case_no' => $p1, 'amount' => 5000, 'method' => 'cash']);
            $this->step($p1, 'pack');
            $ship1 = $this->step($p1, 'dispatch', ['tracking' => 'DISC-REP1', 'handed_over' => true, 'cod' => 0])['entry'];
            $this->step($p1, 'outcome', ['day' => $this->today(), 'fee' => 0, 'agreed' => true, 'lines' => [['line' => $ship1, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
            $this->step($p1, 'collection', ['amount' => 0]);
            $this->step($p1, 'resolve');
        } finally {
            config(['commerce.advanced_promotions' => false]);
        }

        // Now even with advanced_promotions = false, Studio HTTP workflow handles accepted replacement return cleanly!
        $owner = User::query()->findOrFail(1);
        $epoch = (int) DB::table('users')->where('id', 1)->value('epoch');
        $reqPayload = [
            'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
            'finance' => $this->version, 'step' => 'request', 'case_no' => null, 'verified' => true,
            'payload' => [
                'source' => 'accepted', 'reason' => 'defect',
                'origin' => $this->studio()['eligible_replacements'][0]['origin'],
                'items' => [['line' => $this->studio()['eligible_replacements'][0]['line'], 'quantity' => 1]],
                'received_at' => $this->stamp(), 'requested_at' => $this->stamp(),
            ],
        ];

        // 1. Unauthenticated request rejected (401/403/419).
        $unauth = $this->postDesk('change', ['key' => bin2hex(random_bytes(32)), 'data' => $reqPayload], authenticated: false);
        self::assertContains($unauth->getStatusCode(), [401, 403, 419]);

        // Authenticate real owner session via WebAuthn passkey assertion.
        $this->loginWith($this->device);

        // 2. Stale finance version rejected (409).
        $staleFin = $this->postDesk('change', [
            'key' => bin2hex(random_bytes(32)),
            'data' => ['finance' => $this->version - 1] + $reqPayload,
        ]);
        $staleFin->assertStatus(409);

        // 3. Stale order version rejected (409).
        $staleVer = $this->postDesk('change', [
            'key' => bin2hex(random_bytes(32)),
            'data' => ['version' => 3] + $reqPayload,
        ]);
        $staleVer->assertStatus(409);

        // 4. Real authenticated HTTP POST /desk/read, /desk/change, /desk/preview!
        $readResp = $this->postDesk('read', [
            'data' => ['screen' => 'order', 'id' => $this->orderId],
        ]);
        $readResp->assertOk();
        self::assertCount(1, $readResp->json('order.balance.eligible_replacements'));

        $createResp = $this->postDesk('change', [
            'key' => bin2hex(random_bytes(32)), 'data' => $reqPayload,
        ]);
        $createResp->assertOk();
        $childNo = (int) $createResp->json('entry');
        $fin = (int) $createResp->json('finance');

        $prevResp = $this->postDesk('preview', [
            'data' => [
                'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
                'finance' => $fin, 'step' => 'approve', 'case_no' => $childNo, 'payload' => ['fee' => 0],
            ],
        ]);
        $prevResp->assertOk();
        self::assertFalse((bool) $prevResp->json('advanced_promotional'));
        self::assertSame(95000, $prevResp->json('options.original_net.credit'));
        self::assertSame(8000, $prevResp->json('options.original_net.projected_total'));
        self::assertSame(95000, $prevResp->json('options.original_net.projected_refund'));

        $approveResp = $this->postDesk('change', [
            'key' => bin2hex(random_bytes(32)),
            'data' => [
                'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
                'finance' => $fin, 'step' => 'approve', 'case_no' => $childNo, 'verified' => true,
                'payload' => ['agreed' => true, 'fee' => 0, 'fingerprint' => $prevResp->json('options.original_net.fingerprint')],
            ],
        ]);
        $approveResp->assertOk();

        // 5. Revoked owner session (incremented epoch in DB) rejected on HTTP (401/403) AND on Channel directly (403)!
        $revokedChannel = Channel::instagram($owner, $epoch + 1);
        $this->denied(403, fn () => (new Lifecycle)->perform($revokedChannel, random_bytes(32), [
            'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
            'finance' => (int) $approveResp->json('finance'), 'step' => 'cancel', 'case_no' => $childNo, 'verified' => true, 'payload' => [],
        ]));
        DB::table('users')->where('id', 1)->update(['epoch' => $epoch + 1]);
        try {
            $revokedHttp = $this->postDesk('change', [
                'key' => bin2hex(random_bytes(32)),
                'data' => [
                    'action' => 'case', 'reference' => $this->ref, 'version' => 4, 'revision' => 1,
                    'finance' => (int) $approveResp->json('finance'), 'step' => 'cancel', 'case_no' => $childNo, 'verified' => true, 'payload' => [],
                ],
            ]);
            self::assertContains($revokedHttp->getStatusCode(), [401, 403]);
        } finally {
            DB::table('users')->where('id', 1)->update(['epoch' => $epoch]);
        }

        // Confirm default-disabled guard stays intact after HTTP workflow!
        self::assertFalse((bool) config('commerce.advanced_promotions'));
    }
}
