<?php

declare(strict_types=1);

namespace Tests;

use App\Inventory\Balance;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Lifecycle;
use App\Orders\Zone;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

final class WorkflowTest extends OrderTestCase
{
    private function pending(Zone $zone = Zone::Inside): string
    {
        $body = $this->body($this->orders->quote($this->web, $this->items, $zone));

        return $this->orders->submit($this->web, random_bytes(32), $body, $zone)->reference;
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

    /** @param array<string,mixed> $command
     * @return array<string,mixed> */
    private function runCommand(array $command, ?string $key = null): array
    {
        return (new Lifecycle)->perform($this->manual, $key ?? random_bytes(32), $command);
    }

    /** @param array<string,mixed> $extra
     * @return array<string,mixed> */
    private function edit(string $ref, array $extra = []): array
    {
        $command = $this->command($ref, 'edit', $extra + ['items' => $this->items]);
        $proposal = (new Lifecycle)->preview($this->manual, $command)['proposal'];

        return $command + ['agreed' => true, 'fingerprint' => $proposal['fingerprint']];
    }

    private function packed(): string
    {
        $ref = $this->pending();
        $this->runCommand($this->command($ref, 'confirm'));
        $this->runCommand($this->command($ref, 'pack', ['checked' => true]));

        return $ref;
    }

    /** @return array<string,mixed> */
    private function dispatch(string $ref): array
    {
        return $this->command($ref, 'dispatch', ['handed_over' => true, 'tracking' => 'TEST-0001']);
    }

    /** @return array<string,mixed> */
    private function countCommand(int $quantity, string $action = 'correct'): array
    {
        return ['action' => $action, 'product' => $this->product, 'product_revision' => DB::table('products')->find($this->product)->revision,
            'sku' => $this->sku, 'quantity' => $quantity, 'revision' => $this->balance()->revision];
    }

    private function countStock(int $quantity, string $action = 'correct'): Balance
    {
        return (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), $this->countCommand($quantity, $action));
    }

    private function balance(): Balance
    {
        return Inventory::balances([$this->sku])[$this->sku];
    }

    private function assertBalance(int $physical, int $reserved): void
    {
        $balance = $this->balance();
        self::assertSame([$physical, $reserved, max(0, $physical - $reserved), max(0, $reserved - $physical)],
            [$balance->physical, $balance->reserved, $balance->available, $balance->shortage]);
        self::assertSame($physical, DB::table('stock_events')->where('sku_id', $this->sku)->orderByDesc('revision')->value('physical'));
        self::assertSame($reserved, (int) DB::table('reservations')->where('sku_id', $this->sku)->sum('quantity'));
    }

    // Begin a second real transaction after the winner's last event insert. Observe
    // the specific peer waiting on the owner's row before letting the winner commit.
    /** @param array<string,mixed> $second */
    private function race(callable $winner, array $second, string $expected = '409'): void
    {
        $peer = new Process([PHP_BINARY, __DIR__.'/lifecycle-worker.php']);
        $peer->setInput(json_encode($second, JSON_THROW_ON_ERROR));
        DB::listen(function (QueryExecuted $event) use ($peer) {
            if ($peer->isStarted() || ! preg_match('/^insert into .(order_events|stock_events). /', $event->sql)) {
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

    public function test_competing_confirmations_last_unit_and_atomic_direct_instagram_failure(): void
    {
        $this->countStock(1);
        $a = $this->pending();
        $b = $this->pending();
        $manual = $this->body($this->orders->quote($this->manual, $this->items, Zone::Inside));
        $before = DB::table('orders')->count();
        $this->race(fn () => $this->runCommand($this->command($a, 'confirm')), $this->command($b, 'confirm'));
        $this->assertBalance(1, 1);
        self::assertSame('pending', $this->order($b)->status);
        $this->runCommand($this->command($a, 'cancel'));
        $this->race(fn () => $this->runCommand($this->command($b, 'confirm')), ['action' => 'direct', 'body' => $manual]);
        self::assertSame($before, DB::table('orders')->count());
        $this->assertBalance(1, 1);
        self::assertSame($this->order($b)->id, DB::table('reservations')->where('sku_id', $this->sku)->sole()->order_id);
    }

    public function test_direct_confirmation_replay_and_late_failure_cannot_leave_pending(): void
    {
        $key = random_bytes(32);
        $body = $this->body($this->orders->quote($this->manual, $this->items, Zone::Inside));
        $place = fn () => $this->orders->createConfirmed($this->manual, $key, $body, Zone::Inside);
        $this->denied(403, fn () => $this->orders->createConfirmed($this->web, $key, $body, Zone::Inside));
        $counts = fn () => array_map(fn ($t) => DB::table($t)->count(),
            ['operations', 'orders', 'order_seals', 'order_events', 'guest_credentials', 'reservations', 'outbox']);
        $before = $counts();
        $this->failEvent($place);
        self::assertSame($before, $counts());
        $receipt = $place();
        self::assertSame('confirmed', $receipt->status);
        self::assertSame('confirmed', $this->order($receipt->reference)->status);
        self::assertEquals($receipt, $place());
        self::assertEquals($receipt, $this->orders->createConfirmed($this->manual, $key, $body, Zone::Unknown));
        $this->assertBalance(3, 1);
        $this->expectException(DomainException::class);
        $this->orders->submit($this->manual, $key, $body, Zone::Inside);
    }

    private function failEvent(callable $action): void
    {
        DB::unprepared("CREATE TRIGGER fail_transition BEFORE INSERT ON order_events FOR EACH ROW SIGNAL SQLSTATE '45000'");
        try {
            $action();
            self::fail('Event failure ignored');
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        } finally {
            DB::unprepared('DROP TRIGGER fail_transition');
        }
    }

    public function test_correction_dispatch_restock_and_cancellation_races(): void
    {
        $ref = $this->packed();
        $dispatch = $this->dispatch($ref);
        $this->race(fn () => $this->countStock(0), $dispatch);
        $this->assertBalance(0, 1);
        $shortages = (new Lifecycle)->shortages($this->manual);
        self::assertContains(['sku' => $this->sku, 'shortage' => 1, 'reference' => $ref, 'quantity' => 1], $shortages);
        $this->race(fn () => $this->countStock(2, 'restock'), $dispatch, 'committed');
        $this->assertBalance(1, 0);
        self::assertSame('dispatched', $this->order($ref)->status);
        $next = $this->packed();
        $this->race(fn () => $this->runCommand($this->dispatch($next)), $this->command($next, 'cancel'));
        $this->assertBalance(0, 0);
        self::assertSame('dispatched', $this->order($next)->status);
        $this->countStock(1);
        $last = $this->packed();
        $this->race(fn () => $this->runCommand($this->command($last, 'cancel')), $this->dispatch($last));
        $this->assertBalance(1, 0);
        self::assertSame('cancelled', $this->order($last)->status);
    }

    public function test_multiline_atomicity_exact_dispatch_tracking_and_parcel_lines(): void
    {
        $other = $this->piece(30000, 1, 'set');
        $this->items[] = ['sku' => $other, 'quantity' => 1];
        $ref = $this->pending();
        $this->items = [['sku' => $other, 'quantity' => 1]];
        $competitor = $this->pending();
        $this->runCommand($this->command($competitor, 'confirm'));
        $confirm = $this->command($ref, 'confirm');
        $key = random_bytes(32);
        $this->denied(409, fn () => $this->runCommand($confirm, $key));
        $this->assertBalance(3, 0);
        $this->runCommand($this->command($competitor, 'cancel'));
        $confirmed = $this->runCommand($confirm, $key);
        $this->denied(422, fn () => $this->runCommand($this->command($ref, 'pack')));
        $this->runCommand($this->command($ref, 'pack', ['checked' => true]));
        $this->assertBalance(3, 1);
        $this->denied(422, fn () => $this->runCommand($this->command($ref, 'dispatch', ['tracking' => 'TEST-1'])));
        $this->denied(422, fn () => $this->runCommand($this->command($ref, 'dispatch', ['handed_over' => true])));
        $this->denied(422, fn () => $this->runCommand(['tracking' => 'https://example.invalid/'] + $this->dispatch($ref)));
        $dispatch = $this->dispatch($ref);
        $dispatchKey = random_bytes(32);
        $send = fn () => $this->runCommand($dispatch, $dispatchKey);
        $this->failEvent($send);
        $this->assertBalance(3, 1);
        self::assertSame(1, Inventory::balances([$other])[$other]->physical);
        self::assertSame('packed', $this->order($ref)->status);
        $done = $send();
        self::assertSame($done, $send());
        self::assertSame($confirmed, $this->runCommand($confirm, $key));
        $this->denied(409, fn () => $this->runCommand($this->command($ref, 'cancel')));
        $this->denied(409, fn () => $this->runCommand($this->dispatch($ref)));
        $this->assertBalance(2, 0);
        self::assertEquals(new Balance(2, 0, 0), Inventory::balances([$other])[$other]);
        $order = $this->order($ref);
        $parcel = DB::table('parcels')->where('order_id', $order->id)->sole();
        self::assertSame(157000, $parcel->cod);
        $revision = DB::table('order_revisions')->where(['order_id' => $order->id, 'revision' => $parcel->revision])->sole();
        $movements = DB::table('stock_events')->where('operation_id', $parcel->operation_id)->get()->keyBy('sku_id');
        self::assertCount(2, $movements);
        foreach (DB::table('order_lines')->where('revision_id', $revision->id)->get() as $line) {
            $movement = $movements[$line->sku_id];
            self::assertSame('dispatch', $movement->action);
            self::assertSame($line->quantity, $movement->previous - $movement->physical);
        }
        $this->runCommand($this->command($ref, 'correct_tracking', ['tracking' => 'TEST-0002']));
        $events = DB::table('order_events')->where('order_id', $order->id)->whereNotNull('tracking')->orderBy('version')->pluck('tracking');
        self::assertSame(['TEST-0001', 'TEST-0002'], $events->map(fn ($sealed) => Crypt::decryptString($sealed))->all());
        self::assertEquals($parcel, DB::table('parcels')->where('order_id', $order->id)->sole());
        $this->assertBalance(2, 0);
    }

    public function test_estimate_and_repriced_quantity_edits_require_explicit_current_agreement_and_repack(): void
    {
        $ref = $this->pending(Zone::Unknown);
        $this->denied(409, fn () => $this->runCommand($this->command($ref, 'confirm')));
        $resolved = $this->edit($ref, ['zone' => 'inside']);
        $this->denied(409, fn () => $this->runCommand(['agreed' => false] + $resolved));
        DB::table('order_policy')->update(['inside' => 9000, 'version' => 2, 'terms' => 'Changed']);
        $this->denied(409, fn () => $this->runCommand($resolved));
        $this->runCommand($this->edit($ref, ['zone' => 'inside']));
        $this->assertBalance(3, 0);
        $this->publish($this->product, 150000);
        DB::table('order_policy')->update(['inside' => 20000]);
        $this->runCommand($this->command($ref, 'confirm'));
        $this->runCommand($this->command($ref, 'pack', ['checked' => true]));
        $staleDispatch = $this->dispatch($ref);
        $this->items[0]['quantity'] = 3;
        $staleEdit = $this->edit($ref);
        $this->publish($this->product, 160000);
        $this->denied(409, fn () => $this->runCommand($staleEdit));
        $new = $this->edit($ref);
        $key = random_bytes(32);
        $this->countStock(2);
        $this->denied(409, fn () => $this->runCommand($new, $key));
        $this->assertBalance(2, 1);
        self::assertSame('packed', $this->order($ref)->status);
        $this->countStock(3);
        $changed = $this->runCommand($new, $key);
        self::assertSame($changed, $this->runCommand($new, $key));
        self::assertSame('confirmed', $changed['status']);
        $this->denied(409, fn () => $this->runCommand($new));
        $this->denied(409, fn () => $this->runCommand($staleDispatch));
        $this->denied(409, fn () => $this->runCommand($this->dispatch($ref)));
        $this->assertBalance(3, 3);
        $order = $this->order($ref);
        $history = DB::table('order_revisions')->where('order_id', $order->id)->orderBy('revision')->get();
        self::assertSame([131000, 128000, 448000], $history->pluck('total_max')->all());
        self::assertSame([1, 1, 1], $history->pluck('policy_version')->all());
        self::assertSame([119000, 160000], DB::table('order_lines')->where('revision_id', $history[2]->id)->orderBy('id')->pluck('unit_price')->all());
        $this->items[0]['quantity'] = 1;
        $this->runCommand($this->edit($ref));
        $this->assertBalance(3, 1);
        $this->runCommand($this->command($ref, 'pack', ['checked' => true]));
        $this->runCommand($this->dispatch($ref));
        self::assertSame(128000, DB::table('parcels')->where('order_id', $order->id)->value('cod'));
    }

    public function test_retirement_blocks_new_sales_but_existing_commitments_remain_fulfillable(): void
    {
        $a = $this->pending();
        $b = $this->pending();
        $this->runCommand($this->command($a, 'confirm'));
        $confirm = $this->command($b, 'confirm');
        DB::table('verified_stock')->where('sku_id', $this->sku)->update(['independent' => false]);
        $this->denied(409, fn () => $this->runCommand($confirm));
        DB::table('verified_stock')->where('sku_id', $this->sku)->update(['independent' => true]);
        $this->publish($this->product, 119000, retire: true);
        $this->denied(409, fn () => $this->runCommand($confirm));
        DB::table('products')->where('id', $this->product)->update(['archived' => true, 'published' => null]);
        $this->denied(409, fn () => $this->runCommand($confirm));
        $this->runCommand($this->command($b, 'cancel'));
        $this->countStock(0);
        $pack = $this->command($a, 'pack', ['checked' => true]);
        $this->denied(409, fn () => $this->runCommand($pack));
        $this->countStock(1, 'restock');
        $this->runCommand($pack);
        $this->runCommand($this->dispatch($a));
        $this->assertBalance(0, 0);
    }

    public function test_mixed_batch_preview_retry_verified_exception_and_owner_revocation(): void
    {
        $a = $this->pending();
        $b = $this->pending();
        $this->runCommand($this->command($a, 'confirm'));
        $service = new Lifecycle;
        $row = fn ($command) => ['key' => random_bytes(32), 'command' => $command];
        $pack = array_map(fn ($ref) => $row($this->command($ref, 'pack', ['checked' => true])), [$a, $b]);
        $preview = $service->batch($this->manual, 'pack', $pack, true);
        self::assertSame([true, false], array_column($preview, 'ok'));
        self::assertSame('confirmed', $this->order($a)->status);
        $results = $service->batch($this->manual, 'pack', $pack);
        self::assertSame([true, false], array_column($results, 'ok'));
        self::assertSame($results, $service->batch($this->manual, 'pack', $pack));
        $this->runCommand($this->command($b, 'confirm'));
        $this->runCommand($this->command($b, 'pack', ['checked' => true]));
        $batch = [$row($this->dispatch($a)), $row($this->command($b, 'dispatch', [
            'handed_over' => true, 'exception' => 'Manual handover confirmed at counter',
        ]))];
        $results = $service->batch($this->manual, 'dispatch', $batch);
        self::assertSame([true, false], array_column($results, 'ok'));
        self::assertSame(422, $results[1]['code']);
        $this->assertBalance(2, 1);
        $batch[1]['command']['exception_verified'] = true;
        self::assertSame([true, true], array_column($service->batch($this->manual, 'dispatch', $batch), 'ok'));
        $this->assertBalance(1, 0);
        $note = DB::table('parcels')->where('order_id', $this->order($b)->id)->value('exception');
        self::assertSame($batch[1]['command']['exception'], Crypt::decryptString($note));
        $batch[0]['command']['tracking'] = 'CHANGED';
        self::assertSame(409, $service->batch($this->manual, 'dispatch', $batch)[0]['code']);
        $this->denied(403, fn () => $service->batch($this->web, 'pack', $pack));
        DB::table('users')->where('id', 1)->increment('epoch');
        self::assertSame([403, 403], array_column($service->batch($this->manual, 'pack', $pack), 'code'));
        $this->denied(403, fn () => $this->runCommand($this->command($a, 'correct_tracking', ['tracking' => 'TEST'])));
    }

    public function test_payment_review_flag_blocks_dispatch_and_cancellation_without_any_money_events(): void
    {
        DB::unprepared("CREATE TRIGGER fixture_payment BEFORE UPDATE ON orders FOR EACH ROW
            BEGIN IF NEW.status='packed' THEN SET NEW.payment_state='review'; END IF; END");
        try {
            $ref = $this->packed();
        } finally {
            DB::unprepared('DROP TRIGGER fixture_payment');
        }
        $this->denied(409, fn () => $this->runCommand($this->dispatch($ref)));
        $this->denied(409, fn () => $this->runCommand($this->command($ref, 'cancel')));
        $this->assertBalance(3, 1);
        self::assertFalse(DB::table('parcels')->where('order_id', $this->order($ref)->id)->exists());
    }

    public function test_wrong_seal_count_or_mismatched_subtotal_aborts_the_complete_agreement(): void
    {
        $ref = $this->pending();
        $this->items[0]['quantity'] = 2;
        $change = $this->edit($ref);
        foreach (['order_seals' => 'SET NEW.line_count=2', 'order_lines' => 'SET NEW.quantity=1, NEW.line_total=NEW.unit_price'] as $table => $alter) {
            DB::unprepared("CREATE TRIGGER corrupt_snapshot BEFORE INSERT ON {$table} FOR EACH ROW PRECEDES ".
                ($table === 'order_seals' ? 'seal_check' : 'lines_open')." {$alter}");
            try {
                $this->runCommand($change);
                self::fail('Invalid snapshot sealed');
            } catch (QueryException $error) {
                self::assertSame('45000', $error->errorInfo[0]);
            } finally {
                DB::unprepared('DROP TRIGGER corrupt_snapshot');
            }
            $order = $this->order($ref);
            self::assertSame(1, $order->revision);
            self::assertSame(1, DB::table('order_revisions')->where('order_id', $order->id)->count());
        }
    }

    public function test_seals_block_late_inserts_dangling_revisions_and_state_skips(): void
    {
        $ref = $this->pending();
        $order = $this->order($ref);
        $revision = DB::table('order_revisions')->where('order_id', $order->id)->sole();
        $line = (array) DB::table('order_lines')->where('revision_id', $revision->id)->sole();
        unset($line['id']);
        $line['sku_id'] = $this->piece(119000, 1);
        $line['edition_id'] = DB::table('products')->find(DB::table('skus')->find($line['sku_id'])->product_id)->published;
        $header = DB::table('orders')->where('id', $order->id);
        foreach ([
            fn () => DB::table('order_lines')->insert($line),
            fn () => $header->update(['revision' => 2, 'version' => 2]),
            fn () => $header->update(['status' => 'invented', 'version' => 2]),
            fn () => $header->update(['status' => 'dispatched', 'version' => 2]),
            fn () => $header->update(['status' => 'confirmed']),
            fn () => DB::table('order_seals')->where('order_id', $order->id)->delete(),
        ] as $attack) {
            try {
                $attack();
                self::fail('Snapshot or pointer change accepted');
            } catch (QueryException $error) {
                self::assertContains($error->errorInfo[0], ['45000', '23000']);
            }
        }
        self::assertEquals($order, $this->order($ref));
        self::assertSame(1, DB::table('order_lines')->where('revision_id', $revision->id)->count());
    }
}
