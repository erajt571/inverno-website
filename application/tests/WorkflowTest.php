<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Inventory\Balance;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Lifecycle;
use App\Orders\Requote;
use App\Orders\StudioRead;
use App\Orders\Zone;
use App\Pricing\Offers;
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

    public function test_expired_offer_pending_agreement_zero_cod_and_rollback(): void
    {
        DB::table('order_policy')->update(['inside' => 0]);
        $offer = OfferFixture::publish($this->manual, $this->sku, ['type' => 'percent', 'value' => 10000,
            'end' => now('Asia/Dhaka')->addHour()->format('Y-m-d\TH:i')], 1);
        $body = $this->body($this->orders->quote($this->web, $this->items, Zone::Inside));
        $key = random_bytes(32);
        $receipt = $this->orders->submit($this->web, $key, $body, Zone::Inside);
        self::assertSame(0, $receipt->totalMax);
        $this->travel(2)->hours();
        self::assertSame($receipt->reference, $this->orders->submit($this->web, $key, $body, Zone::Inside)->reference);
        try {
            $this->orders->submit($this->web, random_bytes(32), $body, Zone::Inside);
            self::fail('Expired quote accepted');
        } catch (Requote $changed) {
            self::assertSame(119000, $changed->current->terms['total_max']);
        }
        $ref = $receipt->reference;
        DB::unprepared("CREATE TRIGGER reject_redemption BEFORE INSERT ON order_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
        try {
            $this->runCommand($this->command($ref, 'confirm'));
            self::fail('Expected rollback');
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        } finally {
            DB::statement('DROP TRIGGER reject_redemption');
        }
        $this->assertBalance(3, 0);
        self::assertSame(0, Offers::listing()[0]['used']);
        $this->runCommand($this->command($ref, 'confirm'));
        $this->runCommand($this->command($ref, 'pack', ['checked' => true]));
        $this->runCommand($this->dispatch($ref));
        self::assertSame(0, DB::table('parcels')->where('order_id', $this->order($ref)->id)->value('cod'));
        self::assertSame(1, Offers::listing()[0]['used']);
        $this->travelBack();
    }

    public function test_unrelated_edit_keeps_agreed_units_and_removing_eligibility_releases_capacity(): void
    {
        $offer = OfferFixture::publish($this->manual, $this->sku, [], 1);
        $incoming = $this->piece(80000, 2);
        $ref = $this->pending();
        $this->runCommand($this->command($ref, 'confirm'));
        $other = ['sku' => $incoming, 'quantity' => 1];
        $this->publish($this->product, 199900);
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $offer);
        $this->runCommand($this->edit($ref, ['items' => [$other, ...$this->items]]));
        $revision = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->where('revision', 2)->sole();
        self::assertSame(206900, $revision->total_max);
        self::assertSame(1, Offers::listing()[0]['used']);
        $this->runCommand($this->edit($ref, ['items' => [$other]]));
        $this->assertBalance(3, 0);
        self::assertSame(0, Offers::listing()[0]['used']);
    }

    public function test_pricing_guards_reject_corrupted_runs_and_terms_before_stock_commit(): void
    {
        OfferFixture::publish($this->manual, $this->sku, [], 1);
        $body = $this->body($this->orders->quote($this->manual, $this->items, Zone::Inside));
        $before = DB::table('orders')->count();
        foreach (["order_revisions FOR EACH ROW SET NEW.pricing=JSON_SET(NEW.pricing,'$.scenarios[0].units[0].price',0)",
            "financial_events FOR EACH ROW PRECEDES net_terms SET NEW.allocation='{}'"] as $fixture) {
            DB::unprepared('CREATE TRIGGER corrupt_price BEFORE INSERT ON '.$fixture);
            try {
                $this->orders->createConfirmed($this->manual, random_bytes(32), $body, Zone::Inside);
                self::fail('Damaged pricing accepted');
            } catch (QueryException $error) {
                self::assertSame('45000', $error->errorInfo[0]);
            } finally {
                DB::statement('DROP TRIGGER corrupt_price');
            }
            self::assertSame($before, DB::table('orders')->count());
            $this->assertBalance(3, 0);
        }
    }

    public function test_zone_specific_best_offer_is_sealed_and_preserved_after_pause(): void
    {
        OfferFixture::publish($this->manual, $this->sku, ['value' => 9900]);
        $offer = OfferFixture::publish($this->manual, $this->sku, ['type' => 'delivery', 'value' => 12000]);
        $ref = $this->pending(Zone::Unknown);
        $ord = $this->order($ref);
        $r = DB::table('order_revisions')->where('order_id', $ord->id)->sole();
        self::assertSame([117100, 119000], [$r->total_min, $r->total_max]);
        Offers::change($this->manual, random_bytes(32), ['action' => 'pause'] + $offer);
        $this->runCommand($this->edit($ref, ['zone' => 'outside']));
        $this->runCommand($this->command($ref, 'confirm'));
        self::assertSame(119000, DB::table('financial_events')->where('order_id', $ord->id)->where('entry', 2)->value('amount'));
    }

    public function test_last_offer_slot_serializes_with_stock_and_releases_only_before_dispatch(): void
    {
        $offer = OfferFixture::publish($this->manual, $this->sku, [], 1);
        $a = $this->pending();
        $b = $this->pending();
        $direct = $this->body($this->orders->quote($this->manual, $this->items, Zone::Inside));
        $this->race(fn () => $this->runCommand($this->command($a, 'confirm')), $this->command($b, 'confirm'));
        $this->assertBalance(3, 1);
        self::assertSame('pending', $this->order($b)->status);
        try {
            $this->orders->createConfirmed($this->manual, random_bytes(32), $direct, Zone::Inside);
            self::fail('Silent repricing');
        } catch (Requote $changed) {
            self::assertSame(127000, $changed->current->terms['total_max']);
        }
        $this->runCommand($this->command($a, 'receipt', ['finance' => 0, 'verified' => true, 'amount' => 10001, 'method' => 'cash']));
        $key = random_bytes(32);
        $cancel = $this->command($a, 'cancel', ['finance' => 1]);
        $this->runCommand($cancel, $key);
        $this->runCommand($cancel, $key);
        $this->assertBalance(3, 0);
        $this->runCommand($this->command($b, 'confirm'));
        $pause = Offers::change($this->manual, random_bytes(32), ['action' => 'pause'] + $offer);
        $resume = Offers::change($this->manual, random_bytes(32), ['action' => 'resume'] + $pause);
        $revision = OfferFixture::publish($this->manual, $this->sku, ['value' => 200], null, $resume);
        self::assertSame(127000, $this->orders->quote($this->web, $this->items, Zone::Inside)->terms['total_max']);
        $this->runCommand($this->edit($b));
        self::assertSame(126900, DB::table('order_revisions')->where('order_id', $this->order($b)->id)->where('revision', 2)->value('total_max'));
        $this->runCommand($this->edit($b, ['items' => [['sku' => $this->sku, 'quantity' => 2]]]));
        $this->assertBalance(3, 2);
        self::assertSame(245800, DB::table('order_revisions')->where('order_id', $this->order($b)->id)->where('revision', 3)->value('total_max'));
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $revision['campaign'])['used']);
    }

    public function test_competing_batches_cannot_consume_the_same_gross(): void
    {
        $ref = $this->packed();
        $this->runCommand($this->dispatch($ref));
        $order = $this->order($ref);
        $this->runCommand($this->command($ref, 'collection', ['finance' => 0, 'verified' => true, 'amount' => 127000]));
        $data = ['kind' => 'batch', 'version' => RedxBook::read()->version, 'net' => 127000,
            'lines' => [['key' => $order->id.'-2', 'finance' => 1, 'amount' => 127000]]];
        $this->race(fn () => Settlement::record($this->manual, random_bytes(32), $data),
            ['action' => 'settle', 'data' => $data]);
        self::assertSame([3 => 127000], RedxBook::read()->used[$order->id.'-2']);
    }

    public function test_competing_return_requests_and_inspections_use_the_order_lock_and_version(): void
    {
        $ref = $this->packed();
        $this->runCommand($this->dispatch($ref));
        $order = $this->order($ref);
        $line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')->where('order_id', $order->id)->sole()->id)->sole()->id;
        $this->runCommand($this->command($ref, 'outcome', ['verified' => true, 'finance' => 0, 'day' => now('Asia/Dhaka')->toDateString(),
            'fee' => 8000, 'lines' => [['line' => $line, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]));
        $when = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $request = $this->command($ref, 'case', ['step' => 'request', 'finance' => 1, 'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'requested_at' => $when, 'received_at' => $when,
                'items' => [['line' => $line, 'quantity' => 1]]]]);
        $this->race(fn () => $this->runCommand($request), $request);
        $this->denied(409, fn () => $this->runCommand(['finance' => 2] + $request));
        $approve = ['case_no' => 4, 'step' => 'approve', 'payload' => ['fee' => 0, 'agreed' => true], 'finance' => 2] + $request;
        $this->runCommand($approve);
        $inspect = ['step' => 'inspect', 'payload' => ['items' => [['line' => $line, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]],
            'received' => true, 'approved' => true], 'finance' => 3] + $approve;
        $this->race(fn () => $this->runCommand($inspect), $inspect);
        $this->assertBalance(3, 0);
        self::assertSame(1, DB::table('stock_events')->where('sku_id', $this->sku)->where('action', 'restock')->count());
    }

    public function test_delivery_collection_correction_and_refund_races_share_the_same_serialization(): void
    {
        $ref = $this->packed();
        $this->runCommand($this->dispatch($ref));
        $order = $this->order($ref);
        $line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')->where('order_id', $order->id)->sole()->id)->sole();
        $outcome = $this->command($ref, 'outcome', ['verified' => true, 'finance' => 0, 'day' => now('Asia/Dhaka')->toDateString(),
            'fee' => 8000, 'lines' => [['line' => $line->id, 'accepted' => 1, 'returning' => 0, 'missing' => 0]]]);
        $collection = $this->command($ref, 'collection', ['finance' => 0, 'verified' => true, 'amount' => 130000]);
        $this->race(fn () => $this->runCommand($outcome), $collection);
        $collection['finance'] = 1;
        $late = $this->command($ref, 'receipt', ['method' => 'cash', 'verified' => true, 'reason' => 'late', 'amount' => 500, 'finance' => 1]);
        $this->race(fn () => $this->runCommand($collection), $late);
        $correction = ['finance' => 2, 'amount' => 128000, 'previous' => 4, 'reason' => 'correction'] + $collection;
        $refund = $this->command($ref, 'refund', ['method' => 'bank', 'verified' => true, 'amount' => 1000, 'finance' => 2]);
        $this->race(fn () => $this->runCommand($correction), $refund);
        $refund['finance'] = 3;
        $this->race(fn () => $this->runCommand($refund), $refund);
        $this->assertBalance(2, 0);
        self::assertSame(4, DB::table('parcel_reports')->where('order_id', $order->id)->count());
        self::assertSame(1, DB::table('financial_events')->where('order_id', $order->id)->where('kind', 'refund')->count());
        self::assertSame(127000, (new StudioRead)->page(['screen' => 'order', 'id' => $order->id])['order']->balance['net']);
    }

    public function test_payment_races_invalidate_both_financial_and_fulfillment_previews(): void
    {
        $ref = $this->packed();
        $payment = fn (int $finance) => $this->command($ref, 'receipt',
            ['finance' => $finance, 'amount' => 10000, 'verified' => true, 'method' => 'bank']);
        $this->race(fn () => $this->runCommand($payment(0)), $payment(0));
        $edit = $this->command($ref, 'edit', ['items' => $this->items, 'zone' => 'outside', 'finance' => 1]);
        $edit['fingerprint'] = (new Lifecycle)->preview($this->manual, $edit)['proposal']['fingerprint'];
        $this->race(fn () => $this->runCommand($payment(1)), $edit + ['agreed' => true]);
        $this->race(fn () => $this->runCommand($payment(2)), $this->command($ref, 'cancel', ['finance' => 2]));
        $this->race(fn () => $this->runCommand($payment(3)), $this->dispatch($ref) + ['finance' => 3]);
        $this->assertBalance(3, 1);
        $this->race(fn () => $this->runCommand($this->dispatch($ref) + ['finance' => 4]), $payment(4));
        $this->assertBalance(2, 0);
        $order = $this->order($ref);
        self::assertSame(87000, DB::table('parcels')->where('order_id', $order->id)->sole()->cod);
        self::assertSame(4, DB::table('financial_events')->where('order_id', $order->id)->where('kind', 'receipt')->count());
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
        self::assertSame([1, 2, 2], $history->pluck('policy_version')->all());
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

    public function test_policy_and_fee_move_together_only_on_recalculation(): void
    {
        $ref = $this->pending();
        $policy = DB::table('order_policy');
        $policy->update(['version' => 2, 'terms' => 'Second policy', 'outside' => 15000]);
        $this->publish($this->product, 140000);
        $this->runCommand($this->edit($ref));
        $move = ['zone' => 'outside'];
        $stale = $this->edit($ref, $move);
        $policy->update(['version' => 3, 'terms' => 'Third policy']);
        $this->denied(409, fn () => $this->runCommand($stale));
        $this->runCommand($this->edit($ref, $move));
        $rows = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->orderBy('revision')->get();
        self::assertSame([1, 1, 3], $rows->pluck('policy_version')->all());
        self::assertSame(['Fixture policy', 'Fixture policy', 'Third policy'], $rows->pluck('terms')->all());
        self::assertSame([127000, 127000, 134000], $rows->pluck('total_max')->all());
    }

    public function test_current_duplicate_after_edits_and_status_changes(): void
    {
        $read = new StudioRead;
        $flag = fn ($ref) => (bool) $read->page(['screen' => 'order', 'id' => $this->order($ref)->id])['order']->possible_duplicate;
        $a = $this->pending();
        self::assertFalse($flag($a));
        $b = $this->pending();
        self::assertTrue($flag($a));
        self::assertTrue($flag($b));
        $this->runCommand($this->edit($b, ['items' => [['sku' => $this->sku, 'quantity' => 2]]]));
        self::assertFalse($flag($a));
        self::assertFalse($flag($b));
        $this->runCommand($this->edit($b));
        self::assertTrue($flag($b));
        DB::statement('SET timestamp = UNIX_TIMESTAMP() + 86402');
        try {
            self::assertFalse($flag($a));
        } finally {
            DB::statement('SET timestamp = DEFAULT');
        }
        $this->runCommand($this->command($a, 'confirm'));
        self::assertFalse($flag($a));
        self::assertFalse($flag($b));
        $this->runCommand($this->command($b, 'cancel'));
        $c = $this->pending();
        self::assertSame(0, $this->order($c)->possible_duplicate);
        self::assertFalse($flag($c));
    }

    public function test_pending_edit_rechecks_even_retained_units(): void
    {
        $ref = $this->pending();
        $edit = $this->edit($ref);
        $this->countStock(0);
        $this->denied(409, fn () => $this->runCommand($edit));
        self::assertSame(1, $this->order($ref)->revision);
        $this->assertBalance(0, 0);
    }

    public function test_stray_or_wrong_hold_stops_the_entire_transition(): void
    {
        $ref = $this->pending();
        $id = $this->order($ref)->id;
        $holds = DB::table('reservations')->where('order_id', $id);
        $holds->insert(['sku_id' => $this->sku, 'order_id' => $id, 'revision' => 1, 'quantity' => 1]);
        foreach (['pending', 'confirmed'] as $stage) {
            $before = $this->order($ref);
            $events = DB::table('order_events')->count();
            $operations = DB::table('operations')->count();
            $this->denied(409, fn () => $this->runCommand($this->command($ref, 'cancel')));
            self::assertEquals($before, $this->order($ref));
            self::assertSame($events, DB::table('order_events')->count());
            self::assertSame($operations, DB::table('operations')->count());
            $this->assertBalance(3, $stage === 'pending' ? 1 : 2);
            if ($stage === 'pending') {
                $holds->delete();
                $this->runCommand($this->command($ref, 'confirm'));
                $holds->update(['quantity' => 2]);
            }
        }
        $holds->update(['quantity' => 1]);
    }

    public function test_reservation_read_independently_excludes_a_concurrent_writer(): void
    {
        $id = $this->order($this->packed())->id;
        $peer = DB::build(config('database.connections.mariadb'));
        $peer->statement('SET innodb_lock_wait_timeout = 1');
        $hold = $peer->table('reservations')->where(['sku_id' => $this->sku, 'order_id' => $id]);
        DB::transaction(function () use ($hold) {
            Inventory::balances([$this->sku], lock: true);
            try {
                $hold->update(['quantity' => 2]);
                self::fail('Concurrent reservation change was accepted');
            } catch (QueryException $e) {
                self::assertSame(1205, $e->errorInfo[1]);
            }
        });
        $peer->beginTransaction();
        try {
            self::assertSame(1, $hold->update(['quantity' => 2]));
        } finally {
            $peer->rollBack();
        }
    }

    public function test_confirmation_rechecks_legacy_line_identity_before_change(): void
    {
        DB::unprepared("CREATE TRIGGER corrupt_identity BEFORE INSERT ON order_lines FOR EACH ROW PRECEDES lines_open SET NEW.size='S'");
        try {
            $ref = $this->pending();
        } finally {
            DB::unprepared('DROP TRIGGER corrupt_identity');
        }
        $this->denied(409, fn () => $this->runCommand($this->command($ref, 'confirm')));
        self::assertSame('pending', $this->order($ref)->status);
        $this->assertBalance(3, 0);
    }
}
