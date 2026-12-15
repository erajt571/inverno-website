<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Identity\GuestSecret;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\StudioRead;
use App\Orders\Zone;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class DeliveryTest extends OrderTestCase
{
    private object $order;

    private string $session;

    private int $line;

    private int $version;

    private int $item;

    private function ship(int $advance = 0): void
    {
        $this->item = $this->piece(40000, 4);
        $this->items = [['sku' => $this->item, 'quantity' => 3]];
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $receipt = $this->orders->submit($this->web, random_bytes(32), $this->body($quote), Zone::Inside);
        $ref = $receipt->reference;
        $this->session = (new GuestAccess(new GuestSecret($this->copy)))->redeem($ref.'.'.$receipt->privateToken());
        $this->version = 0;
        $this->order = DB::table('orders')->where('reference', $ref)->sole();
        if ($advance) {
            $this->write(['action' => 'receipt', 'amount' => $advance, 'method' => 'bank', 'proof' => 'PRIVATE-TEST']);
        }
        foreach (['confirm' => [], 'pack' => ['checked' => true], 'dispatch' => ['tracking' => 'SAMPLE', 'handed_over' => true, 'exact_agreed' => (bool) ($advance % 100)]] as $action => $extra) {
            $this->send($this->command(['action' => $action] + $extra));
            $this->order = DB::table('orders')->where('reference', $ref)->sole();
        }
        $this->line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')
            ->where('order_id', $this->order->id)->sole()->id)->sole()->id;
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    private function command(array $data): array
    {
        return $data + ['reference' => $this->order->reference, 'revision' => $this->order->revision,
            'version' => $this->order->version, 'finance' => $this->version];
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function send(array $input, ?string $key = null): array
    {
        return (new Lifecycle)->perform($this->manual, $key ?? random_bytes(32), $input);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function write(array $input): array
    {
        $command = $this->command($input + ['verified' => true]);
        if (isset($command['actual'])) {
            $command['proof'] = 'Fixture check';
            $command['fingerprint'] = (new Lifecycle)->preview($this->manual, $command)['fingerprint'];
        }
        $result = $this->send($command);
        self::assertSame(++$this->version, $result['finance']);

        return $result;
    }

    /** @return array<string,mixed> */
    private function outcome(int $accepted = 3, int $returning = 0, int $missing = 0, int $fee = 8000): array
    {
        return ['action' => 'outcome', 'day' => now('Asia/Dhaka')->toDateString(), 'fee' => $fee, 'agreed' => $accepted !== 3,
            'lines' => [['line' => $this->line] + compact('accepted', 'returning', 'missing')]];
    }

    /** @return array<string,mixed> */
    private function balance(): array
    {
        return Ledger::read($this->order)->studio();
    }

    /** @return array<string,mixed> */
    private function collect(int $amount, ?int $previous = null): array
    {
        return $this->write(['action' => 'collection', 'amount' => $amount] +
            ($previous ? ['reason' => 'correction', 'previous' => $previous] : []));
    }

    private function queued(): bool
    {
        for ($page = 1; ; $page++) {
            $view = (new StudioRead)->page(['screen' => 'deliveries', 'page' => $page]);
            if ($view['parcels']->contains('id', $this->order->id)) {
                return true;
            }
            if (! $view['more']) {
                return false;
            }
        }
    }

    public function test_full_paid_unknown_zero_short_and_corrected_gross(): void
    {
        foreach ([0, 10000] as $advance) {
            $this->ship($advance);
            $due = 128000 - $advance;
            self::assertTrue($this->queued());
            $this->write($this->outcome());
            $balance = $this->balance();
            self::assertSame('delivered', $balance['delivery']['state']);
            self::assertSame($due, $balance['due']);
            self::assertNull($balance['delivery']['gross']);
            self::assertTrue($this->queued());
            $zero = $this->collect(0);
            self::assertSame(0, $this->balance()['delivery']['gross']);
            self::assertSame($due, $zero['due']);
            $this->denied(409, fn () => $this->collect($due));
            $short = $this->collect(10001, $zero['entry']);
            self::assertSame($due - 10001, $short['due']);
            $paid = $this->collect($due, $short['entry']);
            self::assertSame([128000, 0, 0], [$paid['net'], $paid['due'], $paid['refund']]);
            self::assertFalse($this->queued());
            $this->denied(422, fn () => $this->write(['action' => 'reverse', 'original' => $paid['entry'], 'amount' => 1, 'reason' => 'correction']));
            $this->write(['action' => 'collection', 'withdraw' => true, 'reason' => 'correction', 'previous' => $paid['entry']]);
            self::assertNull($this->balance()['delivery']['gross']);
            self::assertSame($advance, $this->balance()['net']);
        }
    }

    public function test_partial_refusal_missing_and_original_stock_and_cod(): void
    {
        $this->ship();
        $history = fn () => [
            DB::table('stock_events')->where('sku_id', $this->item)->get()->all(),
            DB::table('parcels')->where('order_id', $this->order->id)->sole(),
            DB::table('order_lines')->find($this->line),
        ];
        $before = $history();
        $this->write($this->outcome(2, 1));
        $result = $this->collect(88000);
        self::assertSame([88000, 0, 0], [$result['total'], $result['due'], $result['refund']]);
        $delivery = $this->balance()['delivery'];
        self::assertSame(['partial', 88000, 1], [$delivery['state'], $delivery['expected'], $delivery['returning_units']]);
        self::assertTrue($this->queued());
        $guest = GuestAccess::status($this->session);
        self::assertSame(80000, $guest['delivery']['lines'][0]['net']);
        self::assertSame(88000, $guest['balance']['paid']);
        $this->write($this->outcome(2, 0, 1) + ['previous' => 3, 'reason' => 'correction']);
        self::assertSame(1, $this->balance()['delivery']['missing_units']);
        self::assertEquals($before, $history());
        self::assertSame(128000, $before[1]->cod);

        $this->ship();
        $this->collect(0);
        $result = $this->write($this->outcome(0, 3, 0, 0));
        self::assertSame([0, 0, 0, 0], [$result['total'], $result['net'], $result['due'], $result['refund']]);
        self::assertSame('failed', $this->balance()['delivery']['state']);
        self::assertSame(1, DB::table('stock_events')->where('sku_id', $this->item)->orderByDesc('revision')->first()->physical);
        self::assertTrue($this->queued());
    }

    public function test_excess_advance_release_fractional_refund_and_post_dispatch_correction(): void
    {
        $this->ship(100001);
        $adjustment = $this->write($this->outcome(2, 1));
        self::assertSame(12001, $adjustment['refund']);
        $event = DB::table('financial_events')->where('order_id', $this->order->id)->where('entry', 4)->sole();
        $parts = json_decode($event->allocation, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([2 => 100001], $parts['released']);
        self::assertSame([2 => 88000], $parts['assigned']);
        $refund = ['action' => 'refund', 'method' => 'cash', 'amount' => 12000];
        $this->denied(422, fn () => $this->write($refund));
        $this->write($refund + ['exact_agreed' => true]);
        self::assertSame(1, $this->balance()['refund']);
        self::assertSame($event->due_since, $this->balance()['since']);
        $this->write(['amount' => 1, 'exact_agreed' => true] + $refund);
        $this->denied(409, fn () => $this->write($refund));
        $reverse = ['action' => 'reverse', 'reason' => 'correction', 'original' => 2];
        $this->denied(409, fn () => $this->write($reverse + ['amount' => 88001]));
        $reversed = $this->write($reverse + ['amount' => 201, 'actual' => 99800]);
        self::assertSame(201, $reversed['due']);
        $this->write(['action' => 'receipt', 'method' => 'bank', 'amount' => 201, 'reason' => 'late']);
        $this->collect(0);
        self::assertSame(88000, $this->balance()['net']);
        self::assertSame(27999, DB::table('parcels')->where('order_id', $this->order->id)->sole()->cod);
        $guest = json_encode(GuestAccess::status($this->session), JSON_THROW_ON_ERROR);
        foreach (['PRIVATE-TEST', 'bank', 'method', 'Fixture Guest', 'reports', '1700000000', 'proof'] as $private) {
            self::assertStringNotContainsString($private, $guest);
        }
    }

    public function test_overcollection_cannot_be_retracted_past_actual_refund(): void
    {
        $this->ship();
        $this->write($this->outcome());
        $over = $this->collect(130001);
        self::assertSame(2001, $over['refund']);
        $refund = $this->write(['action' => 'refund', 'verified' => true, 'method' => 'bank', 'amount' => 2001, 'exact_agreed' => true]);
        $this->denied(409, fn () => $this->collect(0, $over['entry']));
        $this->write(['action' => 'reverse', 'reason' => 'correction', 'original' => $refund['entry'], 'amount' => 2001, 'actual' => 0]);
        $this->collect(128000, $over['entry']);
        self::assertSame(0, $this->balance()['refund']);
        self::assertSame(128000, $this->balance()['net']);
    }

    public function test_no_unlinked_delivery_writes_or_retroactive_edits(): void
    {
        $this->ship(10000);
        $this->write($this->outcome());
        $source = DB::table('parcel_reports')->where('order_id', $this->order->id);
        $events = DB::table('financial_events')->where('order_id', $this->order->id);
        $unrelated = DB::table('operations')->where('action', 'save')->value('id');
        $fake = ['entry' => 5, 'operation_id' => $unrelated];
        $event = (array) (clone $events)->where('entry', 4)->sole();
        foreach ([fn () => $source->delete(), fn () => $source->update(['state' => 'failed']),
            fn () => DB::table('parcel_reports')->insert($fake + (array) $source->sole()),
            fn () => DB::table('financial_events')->insert($fake + $event)] as $attack) {
            try {
                $attack();
                self::fail('Parcel history changed');
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
        self::assertSame(118000, $this->balance()['due']);
        $this->collect(118000);
        self::assertSame(0, $this->balance()['due']);
        self::assertSame(118000, $this->balance()['delivery']['gross']);
        self::assertSame(10000, $this->balance()['paid'] - $this->balance()['delivery']['gross']);
    }

    public function test_line_bounds_agreement_replay_and_rollback(): void
    {
        $this->ship();
        foreach ([['verified' => false], ['agreed' => false], ['fee' => -100], ['fee' => 1], ['lines' => []], ['day' => '2020-01-01'], ['day' => '2099-12-31'],
            $this->outcome(3, 1), $this->outcome(1), $this->outcome(-1, 4)] as $bad) {
            $this->denied(422, fn () => $this->write($bad + $this->outcome(2, 1)));
        }
        $command = $this->command($this->outcome() + ['verified' => true]);
        $key = random_bytes(32);
        DB::unprepared("CREATE TRIGGER fail_delivery BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
        try {
            $this->send($command, $key);
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
            self::assertFalse(DB::table('parcel_reports')->where('order_id', $this->order->id)->exists());
            self::assertSame(2, DB::table('financial_events')->where('order_id', $this->order->id)->count());
        } finally {
            DB::statement('DROP TRIGGER fail_delivery');
        }
        $saved = $this->send($command, $key);
        $this->version++;
        $this->collect(128000);
        self::assertSame($saved, $this->send($command, $key));
        try {
            $this->send(['fee' => 0] + $command, $key);
            self::fail();
        } catch (DomainException) {
            self::assertSame(128000, $this->balance()['total']);
        }
        $this->denied(409, fn () => $this->write($this->outcome()));
        DB::table('users')->where('id', 1)->increment('epoch');
        $this->denied(403, fn () => $this->send($command, $key));
    }
}
