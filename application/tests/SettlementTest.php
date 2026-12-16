<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Finance\SettlementQueue;
use App\Orders\Lifecycle;
use App\Orders\StudioRead;
use App\Orders\Zone;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SettlementTest extends OrderTestCase
{
    /** @return array<string,mixed> */
    private function ship(?int $gross, bool $failed = false): array
    {
        $items = [['sku' => $this->piece(92000, 2), 'quantity' => 1]];
        $quote = $this->orders->quote($this->web, $items, Zone::Inside);
        $reference = $this->orders->submit($this->web, random_bytes(32), $this->body($quote, compact('items')), Zone::Inside)->reference;
        $id = DB::table('orders')->where('reference', $reference)->sole()->id;
        $line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')->where('order_id', $id)->sole()->id)->sole()->id;
        $flow = new Lifecycle;
        $version = 1;
        foreach (['confirm' => [], 'pack' => ['checked' => true], 'dispatch' => ['tracking' => 'TEST', 'handed_over' => true]] as $action => $extra) {
            $flow->perform($this->manual, random_bytes(32), compact('reference', 'action', 'version') + ['revision' => 1] + $extra);
            $version++;
        }
        $base = compact('reference', 'version') + ['revision' => 1, 'verified' => true];
        $flow->perform($this->manual, random_bytes(32), $base + ['action' => 'outcome', 'finance' => 0,
            'day' => now('Asia/Dhaka')->toDateString(), 'agreed' => true, 'fee' => $failed ? 0 : 8000,
            'lines' => [['line' => $line, 'accepted' => (int) ! $failed, 'returning' => (int) $failed, 'missing' => 0]]]);
        if ($gross !== null) {
            $flow->perform($this->manual, random_bytes(32), $base + ['action' => 'collection', 'finance' => 1, 'amount' => $gross]);
        }

        return ['key' => $id.'-2', 'finance' => $gross === null ? 1 : 2, 'amount' => $gross];
    }

    /** @param array<string,mixed> $p */
    private function settle(array $p): int
    {
        return Settlement::record($this->manual, random_bytes(32), $p + ['version' => RedxBook::read()->version, 'kind' => 'batch'])['seq'];
    }

    /** @return array<string,mixed> */
    private function row(string $key): array
    {
        return array_column(SettlementQueue::page()['shipments'], null, 'key')[$key];
    }

    public function test_unknown_deductions_estimates_then_exact_aggregate_and_reopening(): void
    {
        $lines = [$this->ship(100000), $this->ship(120000), $this->ship(80000)];
        $state = fn () => [DB::table('financial_events')->count(), DB::table('stock_events')->count(),
            DB::table('parcel_reports')->count(), DB::table('parcels')->sum('cod')];
        $before = $state();
        $batch = ['net' => 270000, 'lines' => $lines];
        $id = $this->settle($batch);
        $read = fn () => RedxBook::read()->batches[$id];
        self::assertSame([30000, 0, 0, 0, 'open'], array_map(fn ($k) => $read()[$k], ['difference', 'allocated', 'applied', 'fee', 'status']));
        $batch['id'] = $id;
        $this->denied(422, fn () => $this->settle($batch + ['estimate' => 30000]));
        $this->settle($batch + ['estimate' => 30000, 'acknowledged' => true]);
        self::assertSame('estimated', $read()['status']);
        self::assertSame(0, $read()['allocated']);
        $this->settle($batch + ['fee' => 30000]);
        self::assertSame(['verified', 270000, 300000, 0], array_map(fn ($k) => $read()[$k], ['status', 'applied', 'allocated', 'difference']));
        foreach ($lines as $line) {
            self::assertSame(0, $this->row($line['key'])['remaining']);
        }
        $this->denied(409, fn () => $this->settle(['net' => 300000, 'lines' => $lines]));
        $this->denied(422, fn () => $this->settle(['net' => 1] + $batch));
        $this->settle(['net' => 270000, 'id' => $id]);
        self::assertSame(270000, $read()['net']);
        self::assertSame(100000, $this->row($lines[0]['key'])['remaining']);
        self::assertSame($before, $state());
    }

    public function test_partial_payouts_signed_adjustments_exact_residual_and_age(): void
    {
        $line = $this->ship(100000);
        $key = $line['key'];
        $at = CarbonImmutable::parse($this->row($key)['checked'], 'UTC');
        $this->settle(['net' => 60000, 'fee' => 5000, 'lines' => [['amount' => 65000] + $line]]);
        self::assertSame(35000, $this->row($key)['remaining']);
        $this->settle(['net' => 34996, 'fee' => 5, 'adjustment' => 2, 'lines' => [['amount' => 34999] + $line]]);
        self::assertSame(1, $this->row($key)['remaining']);
        try {
            $this->travelTo($at->addDays(7)->subSecond());
            self::assertFalse($this->row($key)['overdue']);
            $this->travelTo($at->addDays(7));
            self::assertTrue($this->row($key)['overdue']);
            $this->settle(['kind' => 'days', 'days' => 8]);
            self::assertFalse($this->row($key)['overdue']);
        } finally {
            $this->travelBack();
            $this->settle(['kind' => 'days', 'days' => 7]);
        }
        $this->settle(['net' => 0, 'adjustment' => -1, 'lines' => [['amount' => 1] + $line]]);
        self::assertSame(0, $this->row($key)['remaining']);
        $this->denied(422, fn () => $this->settle(['net' => 1.5]));
    }

    public function test_unmatched_unknown_zero_failed_cost_and_partial_net(): void
    {
        $movement = fn () => RedxBook::movements(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());
        $base = $movement();
        $unknown = $this->ship(null);
        $zero = $this->ship(0, true);
        $line = $this->ship(100000);
        $id = $this->settle(['net' => 90000]);
        self::assertNull($this->row($unknown['key'])['remaining']);
        self::assertNotNull($this->row($unknown['key'])['review']);
        self::assertSame(0, $this->row($zero['key'])['remaining']);
        self::assertNull($this->row($zero['key'])['review']);
        foreach ([$unknown, $zero] as $bad) {
            $this->denied(409, fn () => $this->settle(['id' => $id, 'net' => 90000, 'lines' => [['amount' => 90000] + $bad]]));
        }
        $expense = ['kind' => 'cost', 'type' => 'failed', 'amount' => 12000] + $zero;
        $cost = $this->settle($expense);
        $this->denied(409, fn () => $this->settle($expense));
        $this->denied(409, fn () => $this->settle(['net' => 1, 'costs' => [$cost, $cost]]));
        $this->settle(['id' => $id, 'net' => 90000, 'apply' => 88000, 'costs' => [$cost], 'lines' => [$line]]);
        $book = RedxBook::read();
        self::assertSame($id, $book->deducted[$cost]);
        self::assertSame([90000, 12000, 0], array_map(fn ($k) => $movement()[$k] - $base[$k], ['bank', 'known', 'estimated']));
        self::assertSame(-2000, $book->batches[$id]['difference']);
        self::assertSame('open', $book->batches[$id]['status']);
        self::assertSame(0, $this->row($line['key'])['remaining']);
        $this->denied(409, fn () => $this->settle(['net' => 5, 'costs' => [$cost]]));
        $this->denied(409, fn () => $this->settle(['id' => $cost] + $expense));
        $failed = DB::table('orders')->find($this->row($zero['key'])['order']);
        self::assertSame(0, Ledger::read($failed)->summary()['total']);
    }

    public function test_explicit_bank_allocation_requires_a_real_exact_share_and_keeps_prior_evidence(): void
    {
        $line = $this->ship(100000);
        $input = ['net' => 97000, 'fee' => 3000, 'lines' => [$line]];
        foreach ([0, null, 96999, 97001] as $apply) {
            $this->denied(422, fn () => $this->settle($input + ['apply' => $apply]));
        }
        $id = $this->settle(['net' => 100000] + $input);
        $this->settle($input + ['id' => $id, 'correct_bank' => true, 'apply' => 97000]);
        $batch = array_column(SettlementQueue::page()['batches'], null, 'id')[$id];
        self::assertSame(100000, $batch['history'][0]['net']);
        self::assertSame(97000, $batch['applied']);
        self::assertSame('verified', $batch['status']);
    }

    public function test_home_count_uses_no_private_reference_even_with_a_separate_browser_key(): void
    {
        $input = ['net' => 100, 'proof' => 'HOME-'.bin2hex(random_bytes(4))];
        $id = $this->settle($input);
        $this->settle(['id' => $id, 'net' => 100]);
        $this->denied(409, fn () => $this->settle($input));
        $expected = SettlementQueue::page(true)['urgent'];
        $original = Crypt::getFacadeRoot();
        try {
            Crypt::swap(new Encrypter(random_bytes(32), 'aes-256-cbc'));
            $home = (new StudioRead)->page(['screen' => 'home']);
            self::assertSame($expected, $home['settlements']);
            self::assertStringNotContainsString($input['proof'], json_encode($home, JSON_THROW_ON_ERROR));
        } finally {
            Crypt::swap($original);
        }
    }

    public function test_owner_http_lost_response_conflict_encryption_and_epoch(): void
    {
        $key = random_bytes(32);
        $data = ['kind' => 'batch', 'version' => RedxBook::read()->version, 'net' => 4999, 'proof' => 'FIXTURE-'.bin2hex(random_bytes(4))];
        $body = json_encode(['key' => bin2hex($key), 'data' => $data], JSON_THROW_ON_ERROR);
        $this->loginWith($this->device);
        $first = $this->visit('/desk/settle', $body)->assertOk()->json();
        self::assertSame($first, $this->visit('/desk/settle', $body)->assertOk()->json());
        $this->visit('/desk/read', '{"data":{"screen":"settlements"}}')->assertOk()->assertJsonPath('redx.batches.0.proof', $data['proof']);
        self::assertStringNotContainsString($data['proof'], DB::table('redx_entries')->where('seq', $first['seq'])->value('data'));
        $this->denied(409, fn () => $this->settle(['version' => $first['seq']] + $data));
        try {
            Settlement::record($this->manual, $key, ['net' => 5000] + $data);
            self::fail();
        } catch (DomainException $e) {
            self::assertStringContainsString('already used', $e->getMessage());
        }
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->denied(403, fn () => Settlement::record($this->manual, $key, $data));
    }

    public function test_rollback_immutable_journal_and_guarded_downgrade(): void
    {
        $line = $this->ship(100000);
        $version = RedxBook::read()->version;
        DB::unprepared("CREATE TRIGGER redx_abort BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='rollback'");
        try {
            $this->settle(['net' => 100000, 'lines' => [$line]]);
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
            self::assertSame($version, RedxBook::read()->version);
        } finally {
            DB::statement('DROP TRIGGER redx_abort');
        }
        $id = $this->settle(['net' => 100000, 'lines' => [$line]]);
        try {
            DB::table('redx_entries')->where('seq', $id)->delete();
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        }
        $this->expectExceptionMessage('Preserve REDX history');
        (require database_path('migrations/2026_12_15_000017_redx.php'))->down();
    }
}
