<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Funds;
use App\Finance\Ledger;
use App\Integrity\Operation;
use App\Orders\Insights;
use App\Orders\Lifecycle;
use App\Orders\Zone;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class FinanceTest extends OrderTestCase
{
    private string $ref;

    protected function setUp(): void
    {
        parent::setUp();
        $this->items = [['sku' => $this->piece(120000, 4), 'quantity' => 1]];
        $this->ref = $this->pending();
    }

    private function pending(): string
    {
        $q = $this->orders->quote($this->web, $this->items, Zone::Inside);

        return $this->orders->submit($this->web, random_bytes(32), $this->body($q), Zone::Inside)->reference;
    }

    private function order(): object
    {
        return DB::table('orders')->where('reference', $this->ref)->sole();
    }

    /** @return array<string,mixed> */
    private function command(string $action, int $finance): array
    {
        $o = $this->order();

        return ['action' => $action, 'reference' => $this->ref, 'version' => $o->version, 'revision' => $o->revision, 'finance' => $finance];
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function send(array $data, ?string $key = null): array
    {
        return (new Lifecycle)->perform($this->manual, $key ?? random_bytes(32), $data);
    }

    /** @return array<string,mixed> */
    private function cash(int $amount, int $version, string $action = 'receipt'): array
    {
        return $this->command($action, $version) + ['amount' => $amount, 'method' => 'cash', 'verified' => true];
    }

    /** @return array<string,mixed> */
    private function reverse(int $entry, int $amount, int $version): array
    {
        return $this->command('reverse', $version) + ['amount' => $amount, 'original' => $entry, 'verified' => true];
    }

    /** @return array<string,mixed> */
    private function correct(int $entry, int $amount, int $version, int $actual): array
    {
        $input = $this->reverse($entry, $amount, $version) + ['proof' => 'Bank fixture', 'actual' => $actual];
        $preview = (new Lifecycle)->preview($this->manual, $input);
        self::assertNull($preview['blocked']);

        return $this->send($input + ['fingerprint' => $preview['fingerprint']]);
    }

    /** @return array<string,mixed> */
    private function pack(int $version): array
    {
        $this->send($this->command('confirm', $version));
        $this->send($this->command('pack', $version) + ['checked' => true]);

        return $this->command('dispatch', $version) + ['handed_over' => true, 'tracking' => 'TEST'];
    }

    private function event(int $entry): object
    {
        return DB::table('financial_events')->where('order_id', $this->order()->id)->where('entry', $entry)->sole();
    }

    public function test_golden_original_parcel_never_fabricates_a_collection(): void
    {
        foreach ([[0, 128000], [10000, 118000], [128000, 0]] as $i => [$advance, $expected]) {
            if ($i) {
                $this->ref = $this->pending();
                $this->send($this->cash($advance, 0));
            }
            $dispatch = $this->pack((int) (bool) $advance);
            $key = random_bytes(32);
            $saved = $this->send($dispatch, $key);
            self::assertSame($saved, $this->send($dispatch, $key));
            $order = $this->order();
            self::assertSame($expected, DB::table('parcels')->where('order_id', $order->id)->sole()->cod);
            $balance = Ledger::read($order)->summary();
            self::assertSame([$advance, $expected, 0], [$balance['net'], $balance['due'], $balance['refund']]);
            $parcel = $this->event($advance ? 3 : 2);
            self::assertSame($advance ? [2 => $advance] : [], json_decode($parcel->allocation, true)['receipts']);
            $this->denied(409, fn () => $this->send($dispatch));
            $this->denied(409, fn () => $this->send($this->reverse(2, 1, 1)));
            $this->denied(409, fn () => $this->send($this->cash(1, 1)));
        }
    }

    public function test_split_sources_partial_refund_and_linked_reversals(): void
    {
        $this->send($this->cash(500, 0));
        $result = $this->send($this->cash(129500, 1));
        self::assertSame([130000, 0, 2000], [$result['net'], $result['due'], $result['refund']]);
        $dispatch = $this->pack(2);
        $this->denied(409, fn () => $this->send($dispatch));
        $this->denied(409, fn () => $this->send($this->cash(2100, 2, 'refund')));
        $result = $this->send($this->cash(1200, 2, 'refund'));
        self::assertSame([128800, 800], [$result['net'], $result['refund']]);
        self::assertSame($this->event(3)->due_since, $this->event(4)->due_since);
        self::assertSame([2 => 500, 3 => 700], json_decode($this->event(4)->allocation, true)['receipts']);
        $this->denied(409, fn () => $this->send($this->reverse(2, 1, 3)));
        $this->denied(409, fn () => $this->send($this->reverse(1, 1, 3)));
        $result = $this->correct(4, 300, 3, 900);
        self::assertSame(1100, $result['refund']);
        $this->denied(409, fn () => $this->send($this->reverse(4, 901, 4)));
        $this->denied(409, fn () => $this->send($this->reverse(5, 1, 4)));
        $this->correct(2, 300, 4, 200);
        $this->denied(409, fn () => $this->send($this->reverse(2, 1, 5)));
        $result = $this->send($this->cash(800, 5, 'refund'));
        self::assertSame([128000, 0, 0], [$result['net'], $result['due'], $result['refund']]);
        $this->send(['finance' => 6] + $dispatch);
        self::assertSame([3 => 128000], json_decode($this->event(8)->allocation, true)['receipts']);
        $funds = new Funds;
        $funds->receive(1, 10000);
        self::assertSame([1 => 8000], $funds->allocate(8000));
        $this->denied(409, fn () => $funds->allocate(2001));
        self::assertSame([1 => 2000], $funds->allocate(2000));
        $this->denied(409, fn () => $funds->allocate(1));
    }

    public function test_cancelled_advance_immediate_due_exact_refund_and_reopening(): void
    {
        $cash = fn () => DB::transaction(fn () => Insights::report(['period' => 'today']))['cash'];
        $before = $cash();
        $this->send($this->cash(10000, 0));
        self::assertSame(10000, $cash()['direct'] - $before['direct']);
        $this->send($this->command('cancel', 1));
        $e = $this->event(3);
        self::assertSame($e->created_at, $e->due_since);
        self::assertSame([10000, 0], [$e->refund_due, $e->amount]);
        $this->denied(409, fn () => $this->send($this->cash(100, 1)));
        $this->denied(422, fn () => $this->send($this->cash(9999, 1, 'refund')));
        $amount = $this->send($this->cash(9999, 1, 'refund') + ['exact_agreed' => true]);
        self::assertSame(1, $amount['refund']);
        self::assertSame($e->created_at, $this->event(4)->due_since);
        $this->send($this->cash(1, 2, 'refund') + ['exact_agreed' => true]);
        $queue = fn () => Ledger::queue()->where('f.order_id', $e->order_id);
        self::assertFalse($queue()->exists());
        $this->correct(5, 1, 3, 0);
        $after = $cash();
        self::assertSame([10000, 10000, 1], array_map(fn ($k) => $after[$k] - $before[$k], ['direct', 'refunds', 'refund_reversals']));
        self::assertSame($e->created_at, $queue()->sole()->due_since);
        self::assertSame(1, $queue()->sole()->refund_due);
        $this->send($this->cash(1, 4, 'refund') + ['exact_agreed' => true]);
        self::assertFalse($queue()->exists());
    }

    public function test_amended_balance_and_fractional_handover_require_current_agreement(): void
    {
        $original = $this->event(1);
        $edit = $this->command('edit', 0) + ['zone' => 'outside', 'items' => $this->items];
        $fingerprint = fn ($command) => (new Lifecycle)->preview($this->manual, $command)['proposal']['fingerprint'];
        $old = $fingerprint($edit);
        $this->send($this->cash(130001, 0));
        $this->denied(409, fn () => $this->send($edit + ['agreed' => true, 'fingerprint' => $old]));
        $edit['finance'] = 1;
        $this->denied(409, fn () => $this->send($edit + ['agreed' => true, 'fingerprint' => $old]));
        $this->send($edit + ['agreed' => true, 'fingerprint' => $fingerprint($edit)]);
        self::assertEquals($original, $this->event(1));
        self::assertSame([2, 132000, 0], [$this->event(3)->revision, $this->event(3)->amount, $this->event(3)->refund_due]);
        $dispatch = $this->pack(1);
        $this->denied(422, fn () => $this->send($dispatch));
        $this->send($dispatch + ['exact_agreed' => true]);
        self::assertSame(1999, DB::table('parcels')->where('order_id', $original->order_id)->sole()->cod);
        self::assertSame(1, $this->event(4)->exact_agreed);
    }

    public function test_estimate_is_not_a_debt_and_an_agreed_packed_edit_can_create_a_refund(): void
    {
        $q = $this->orders->quote($this->web, $this->items);
        $this->ref = $this->orders->submit($this->web, random_bytes(32), $this->body($q))->reference;
        $initial = $this->send($this->cash(130000, 0));
        self::assertNull($initial['due']);
        self::assertSame(0, $initial['refund']);
        $this->denied(409, fn () => $this->send($this->command('confirm', 1)));
        $amend = function (string $zone): void {
            $command = $this->command('edit', 1) + ['zone' => $zone, 'items' => $this->items];
            $proposal = (new Lifecycle)->preview($this->manual, $command)['proposal'];
            $this->send($command + ['fingerprint' => $proposal['fingerprint'], 'agreed' => true]);
        };
        $amend('outside');
        self::assertSame(2000, Ledger::read($this->order())->due());
        $this->denied(409, fn () => $amend('unknown'));
        $this->pack(1);
        $amend('inside');
        self::assertSame('confirmed', $this->order()->status);
        self::assertSame(2000, $this->event(4)->refund_due);
        self::assertSame(1, DB::table('reservations')->where('order_id', $this->order()->id)->sole()->quantity);
        $this->send($this->command('cancel', 1));
        self::assertSame(130000, $this->event(5)->refund_due);
        self::assertSame($this->event(4)->due_since, $this->event(5)->due_since);
        self::assertFalse(DB::table('reservations')->where('order_id', $this->order()->id)->exists());
    }

    public function test_operation_result_survives_later_changes_but_never_revocation(): void
    {
        $command = $this->cash(1, 0);
        $key = random_bytes(32);
        $this->denied(403, fn () => (new Lifecycle)->perform($this->web, $key, $command));
        foreach ([['verified' => false], ['method' => 'courier'], ['amount' => 0], ['amount' => 1.01], ['amount' => '100'], ['amount' => Funds::MAX + 1]] as $bad) {
            $this->denied(422, fn () => $this->send($bad + $command, $key));
        }
        $answer = $this->send($command, $key);
        $this->send($this->cash(99, 1));
        self::assertSame($answer, $this->send($command, $key));
        self::assertSame(1, $answer['paid']);
        $this->denied(409, fn () => $this->send($command));
        try {
            $this->send(['amount' => 2] + $command, $key);
            self::fail('Changed operation');
        } catch (DomainException) {
            self::assertSame(100, Ledger::read($this->order())->summary()['net']);
        }
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->denied(403, fn () => $this->send($command, $key));
    }

    public function test_late_failure_rolls_back_and_history_is_immutable(): void
    {
        $key = random_bytes(32);
        $op = Operation::identity('owner:1', 'order.change', $key);
        DB::unprepared("CREATE TRIGGER fail_finance BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
        try {
            $this->send($this->cash(500, 0), $key);
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
            self::assertFalse(DB::table('operations')->where('id', $op)->exists());
            self::assertFalse(DB::table('financial_events')->where('operation_id', $op)->exists());
        } finally {
            DB::statement('DROP TRIGGER fail_finance');
        }
        $this->send($this->cash(500, 0), $key);
        $row = DB::table('financial_events')->where('operation_id', $op);
        $unrelated = $this->pending();
        $other = DB::table('orders')->where('reference', $unrelated)->sole();
        $forged = ['order_id' => $other->id, 'entry' => 2, 'operation_id' => DB::table('operations')->where('action', 'save')->value('id')] + (array) $row->sole();
        foreach ([fn () => $row->delete(), fn () => $row->update(['amount' => 501]),
            fn () => DB::table('financial_events')->insert($forged)] as $attack) {
            try {
                $attack();
                self::fail();
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
    }
}
