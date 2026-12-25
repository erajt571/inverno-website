<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Piece;
use App\Identity\GuestSecret;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\PendingOrders;
use App\Orders\Receipt;
use App\Orders\Requote;
use App\Orders\Zone;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use Symfony\Component\Process\Process;

final class PendingOrderTest extends OrderTestCase
{
    private function revision(Receipt $receipt): object
    {
        $order = DB::table('orders')->where('reference', $receipt->reference)->sole();

        return DB::table('order_revisions')->where('order_id', $order->id)->sole();
    }

    public function test_merged_lines_whole_taka_fees_and_unresolved_estimate(): void
    {
        $set = $this->piece(34500, 1, 'set');
        $this->items = [['sku' => $set, 'quantity' => 1], ...$this->items, ...$this->items];
        $quote = $this->orders->quote($this->web, $this->items);
        self::assertSame([$this->sku, $set], array_column($quote->lines, 'sku_id'));
        self::assertSame([2, 1], array_column($quote->lines, 'quantity'));
        self::assertSame([238000, 34500], array_column($quote->lines, 'line_total'));
        self::assertSame(272500, $quote->terms['subtotal']);
        self::assertFalse($quote->terms['delivery_agreed']);
        $merged = [['sku' => $this->sku, 'quantity' => 2], $this->items[0]];
        self::assertEquals($quote, $this->orders->quote($this->web, $merged));
        $receipt = $this->orders->submit($this->web, random_bytes(32), $this->body($quote));
        self::assertSame([280500, 284500, false], [$receipt->totalMin, $receipt->totalMax, $receipt->deliveryAgreed]);
        $revision = $this->revision($receipt);
        self::assertSame('unknown', $revision->zone);
        self::assertSame(0, $revision->delivery_agreed);
        self::assertSame([8000, 12000], [$revision->fee_min, $revision->fee_max]);
        self::assertSame(['single', 'set'], DB::table('order_lines')->where('revision_id', $revision->id)->orderBy('sku_id')->pluck('kind')->all());
        foreach ([Zone::Inside, Zone::Outside] as $zone) {
            $known = $this->orders->quote($this->web, $merged, $zone);
            self::assertSame($zone === Zone::Inside ? 280500 : 284500, $known->terms['total_min']);
            self::assertSame($known->terms['total_min'], $known->terms['total_max']);
            self::assertTrue($known->terms['delivery_agreed']);
        }
    }

    public function test_invalid_quantities_input_bounds_and_untrusted_fields(): void
    {
        foreach ([0, -1, 1.5, '1', true, null, PHP_INT_MAX] as $bad) {
            $this->denied(422, fn () => $this->orders->quote($this->web, [['sku' => $this->sku, 'quantity' => $bad]]));
        }
        foreach ([[], [['sku' => $this->sku, 'quantity' => 9999], ...$this->items],
            [['price' => 1] + $this->items[0]], array_fill(0, 101, $this->items[0])] as $bad) {
            $this->denied(422, fn () => $this->orders->quote($this->web, $bad));
        }
        $quote = $this->orders->quote($this->web, $this->items);
        $contact = json_decode($this->body($quote), true)['contact'];
        foreach ([['agreed' => false], ['agreed' => 1], ['fee' => 0], ['contact' => ['phone' => '01200000000'] + $contact],
            ['contact' => ['address' => '  '] + $contact], ['contact' => ['email' => 'extra'] + $contact]] as $bad) {
            $this->denied(422, fn () => $this->orders->submit($this->web, random_bytes(32), $this->body($quote, $bad)));
        }
        $this->denied(403, fn () => Channel::website('short'));
        $this->expectException(InvalidArgumentException::class);
        $this->orders->submit($this->web, 'short', $this->body($quote));
    }

    public function test_unknown_blocked_zero_retired_mismatched_and_unpublished_skus(): void
    {
        foreach ([$this->piece(10000, null), $this->piece(10000, 0), $this->piece(10009, 1), PHP_INT_MAX] as $sku) {
            $this->denied(409, fn () => $this->orders->quote($this->web, [['sku' => $sku, 'quantity' => 1]]));
        }
        $this->denied(409, fn () => $this->orders->quote($this->web, array_fill(0, 4, $this->items[0])));
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $submit = fn () => $this->orders->submit($this->web, random_bytes(32), $body);
        $mapping = DB::table('verified_stock')->where('sku_id', $this->sku);
        $mapping->update(['independent' => false]);
        $this->denied(409, $submit);
        $mapping->update(['independent' => true]);
        // Publish a mismatched legacy combination without changing the stable SKU.
        $draft = DB::table('products')->find($this->product)->draft;
        $invalid = json_decode($draft, true, flags: JSON_THROW_ON_ERROR);
        $invalid['variants'][0]['size'] = 'S';
        DB::table('products')->where('id', $this->product)->update(['draft' => json_encode($invalid, JSON_THROW_ON_ERROR)]);
        $this->publish($this->product, 119000);
        $this->denied(409, fn () => $this->orders->quote($this->web, $this->items));
        DB::table('products')->where('id', $this->product)->update(['draft' => $draft]);
        $this->publish($this->product, 119000, retire: true);
        $this->denied(409, $submit);
        DB::table('products')->where('id', $this->product)->update(['published' => null, 'archived' => true]);
        $this->denied(409, $submit);
    }

    public function test_overflow_aborts_instead_of_rounding(): void
    {
        $sku = $this->piece(9223372036854775800, 1);
        $this->expectException(OverflowException::class);
        $this->orders->quote($this->web, [['sku' => $sku, 'quantity' => 1]]);
    }

    public function test_stale_edition_price_fee_policy_and_zone_require_new_agreement(): void
    {
        $key = random_bytes(32);
        $quote = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $policy = DB::table('order_policy')->where('id', 1);
        $total = DB::table('operations')->count();
        foreach ([
            fn () => $this->publish($this->product, 119000),
            fn () => $this->publish($this->product, 100000),
            fn () => $policy->update(['inside' => 9000]),
            fn () => $policy->update(['version' => 2, 'terms' => 'Revised fixture']),
            fn () => null,
        ] as $index => $change) {
            $change();
            $zone = $index === 4 ? Zone::Outside : Zone::Inside;
            try {
                $this->orders->submit($this->web, $key, $this->body($quote), $zone);
                self::fail('Stale terms accepted');
            } catch (Requote $e) {
                self::assertNotSame($quote->fingerprint, $e->current->fingerprint);
                self::assertSame([127000, 108000, 109000, 109000, 112000][$index], $e->current->terms['total_max']);
                $quote = $e->current;
            }
            self::assertSame($total, DB::table('operations')->count());
        }
        $receipt = $this->orders->submit($this->web, $key, $this->body($quote), Zone::Outside);
        self::assertSame(112000, $receipt->totalMax);
        self::assertSame('Revised fixture', $this->revision($receipt)->terms);
    }

    public function test_browser_bound_replay_survives_price_and_stock_changes_and_keeps_credentials_private(): void
    {
        $key = random_bytes(32);
        $quote = $this->orders->quote($this->web, $this->items);
        $body = $this->body($quote);
        $receipt = $this->orders->submit($this->web, $key, $body);
        $revision = $this->revision($receipt);
        $guest = DB::table('guest_credentials')->where('order_id', $revision->order_id)->sole();
        $op = DB::table('operations')->find($revision->operation_id);
        $token = $receipt->privateToken();
        self::assertSame(43, strlen($token));
        self::assertTrue((new GuestSecret($this->copy))->matches('order:'.$receipt->reference.':1', $token, $guest->verifier));
        self::assertSame($receipt->reference, Crypt::decryptString($op->result));
        $contact = json_decode(Crypt::decryptString($revision->contact), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('+8801700000000', $contact['phone']);
        self::assertSame('Test Lane', $contact['address']);
        $visible = json_encode([$receipt, $quote, $revision, $guest, $op], JSON_THROW_ON_ERROR);
        foreach ([$token, 'Fixture Guest', 'Test Lane', 'Private fixture', $contact['phone'], bin2hex($key), bin2hex($this->proof)] as $secret) {
            self::assertStringNotContainsString($secret, $visible);
        }
        self::assertSame('order.pending', DB::table('outbox')->where('operation_id', $op->id)->sole()->topic);
        try {
            $this->orders->submit(Channel::website(random_bytes(32)), $key, $body);
            self::fail('Another browser recovered the receipt');
        } catch (Requote $e) {
            self::assertNotSame($quote->fingerprint, $e->current->fingerprint);
        }
        (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), [
            'action' => 'correct', 'product' => $this->product, 'product_revision' => 2,
            'sku' => $this->sku, 'revision' => 1, 'quantity' => 0,
        ]);
        $this->publish($this->product, 150000);
        $this->denied(409, fn () => $this->orders->submit($this->web, random_bytes(32), $body));
        DB::table('order_policy')->delete();
        self::assertEquals($receipt, $this->orders->submit(Channel::website($this->proof), $key, $body));
        self::assertSame(119000, DB::table('order_lines')->where('revision_id', $revision->id)->sole()->unit_price);
        try {
            $this->orders->submit($this->web, $key, $body.' ');
            self::fail('Different bytes replayed');
        } catch (DomainException $e) {
            self::assertNotInstanceOf(Requote::class, $e);
        }
        DB::table('guest_credentials')->where('order_id', $revision->order_id)->increment('epoch');
        $this->denied(403, fn () => $this->orders->submit($this->web, $key, $body));
    }

    public function test_manual_parity_soft_duplicate_and_competing_pending_orders_do_not_consume_stock(): void
    {
        $this->items = [['sku' => $this->sku, 'quantity' => 3]];
        $web = $this->orders->quote($this->web, $this->items, Zone::Inside);
        $manual = $this->orders->quote($this->manual, $this->items, Zone::Inside);
        self::assertSame($web->lines, $manual->lines);
        self::assertSame($web->terms, $manual->terms);
        self::assertNotSame($web->fingerprint, $manual->fingerprint);
        $before = Inventory::balances([$this->sku]);
        $events = DB::table('stock_events')->count();
        $first = $this->orders->submit($this->web, random_bytes(32), $this->body($web), Zone::Inside);
        $body = str_replace('01700-000 000', '+8801700000000', $this->body($manual, [
            'items' => [['sku' => $this->sku, 'quantity' => 1], ['sku' => $this->sku, 'quantity' => 2]],
        ]));
        $second = $this->orders->submit($this->manual, random_bytes(32), $body, Zone::Inside);
        $rows = DB::table('orders')->whereIn('reference', [$first->reference, $second->reference])->orderBy('id')->get();
        self::assertSame(['website', 'instagram'], $rows->pluck('source')->all());
        self::assertSame(['pending', 'pending'], $rows->pluck('status')->all());
        self::assertSame([0, 1], $rows->pluck('possible_duplicate')->all());
        self::assertSame($first->totalMax, $second->totalMax);
        self::assertSame($this->revision($first)->phone_index, $this->revision($second)->phone_index);
        self::assertEquals($before, Inventory::balances([$this->sku]));
        self::assertSame($events, DB::table('stock_events')->count());
        self::assertStringNotContainsString('duplicate', json_encode($second, JSON_THROW_ON_ERROR));
    }

    public function test_manual_revocation_during_submission_blocks_fresh_write_and_replay(): void
    {
        $key = random_bytes(32);
        $body = $this->body($this->orders->quote($this->manual, $this->items));
        $receipt = $this->orders->submit($this->manual, $key, $body);
        self::assertEquals($receipt, $this->orders->submit($this->manual, $key, $body));
        $peer = DB::build(config('database.connections.mariadb'));
        $count = DB::table('operations')->count();
        DB::listen(function (QueryExecuted $event) use ($peer) {
            static $done = false;
            if (! $done && str_starts_with($event->sql, 'insert into `operations`')) {
                $done = true;
                $peer->table('users')->where('id', 1)->increment('epoch');
            }
        });
        $this->denied(403, fn () => $this->orders->submit($this->manual, random_bytes(32), $body));
        $this->denied(403, fn () => $this->orders->submit($this->manual, $key, $body));
        $this->denied(403, fn () => $this->orders->quote($this->manual, $this->items));
        self::assertSame($count, DB::table('operations')->count());
    }

    public function test_duplicate_window_excludes_other_baskets_and_expired_matches(): void
    {
        $key = random_bytes(32);
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $this->orders->submit($this->web, $key, $body);
        $this->items[0]['quantity'] = 2;
        $other = $this->body($this->orders->quote($this->web, $this->items));
        $receipt = $this->orders->submit($this->web, random_bytes(32), $other);
        self::assertSame(0, DB::table('orders')->where('reference', $receipt->reference)->value('possible_duplicate'));
        DB::statement('SET timestamp = UNIX_TIMESTAMP() + 86401');
        try {
            $later = $this->orders->submit($this->web, random_bytes(32), $body);
            self::assertSame(0, DB::table('orders')->where('reference', $later->reference)->value('possible_duplicate'));
        } finally {
            DB::statement('SET timestamp = DEFAULT');
        }
    }

    public function test_submit_holds_authoritative_dependencies_through_persistence(): void
    {
        $peer = DB::build(config('database.connections.mariadb'));
        $edition = DB::table('products')->find($this->product)->published;
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $blocked = [];
        DB::listen(function (QueryExecuted $event) use ($peer, $edition, &$blocked) {
            if (! str_starts_with($event->sql, 'insert into `outbox`')) {
                return;
            }
            foreach (['order_policy' => 'id = 1', 'products' => 'id = '.$this->product, 'editions' => 'id = '.$edition,
                'skus' => 'id = '.$this->sku, 'verified_stock' => 'sku_id = '.$this->sku] as $table => $where) {
                try {
                    $peer->transaction(fn () => $peer->select("SELECT * FROM {$table} WHERE {$where} FOR UPDATE NOWAIT"));
                    self::fail('Unlocked quotation dependency');
                } catch (QueryException $e) {
                    self::assertSame(1205, $e->errorInfo[1]);
                    $blocked[] = $table;
                }
            }
        });
        $this->orders->submit($this->web, random_bytes(32), $body);
        self::assertCount(5, $blocked);
    }

    public function test_late_sql_failure_rolls_back_everything_and_snapshots_reject_mutation(): void
    {
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $key = random_bytes(32);
        $counts = fn () => array_map(fn ($table) => DB::table($table)->count(),
            ['operations', 'orders', 'order_revisions', 'order_lines', 'guest_credentials', 'outbox', 'stock_events']);
        $before = $counts();
        DB::unprepared("CREATE TRIGGER pending_failure BEFORE INSERT ON outbox FOR EACH ROW SIGNAL SQLSTATE '45000'");
        try {
            $this->orders->submit($this->web, $key, $body);
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        } finally {
            DB::unprepared('DROP TRIGGER pending_failure');
        }
        self::assertSame($before, $counts());
        $revision = $this->revision($this->orders->submit($this->web, $key, $body));
        foreach ([
            "UPDATE orders SET source = 'instagram' WHERE id = ".$revision->order_id,
            "UPDATE order_revisions SET terms = 'changed' WHERE id = ".$revision->id,
            'DELETE FROM order_revisions WHERE id = '.$revision->id,
            'UPDATE order_lines SET quantity = 9 WHERE revision_id = '.$revision->id,
            'DELETE FROM order_lines WHERE revision_id = '.$revision->id,
        ] as $sql) {
            try {
                DB::statement($sql);
                self::fail();
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
    }

    public function test_simultaneous_exact_submit_waits_and_returns_one_durable_receipt(): void
    {
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $key = random_bytes(32);
        $worker = new Process([PHP_BINARY, __DIR__.'/pending-worker.php']);
        $worker->setInput(json_encode([bin2hex($this->copy), bin2hex($this->proof), bin2hex($key), $body], JSON_THROW_ON_ERROR));
        $before = DB::table('orders')->count();
        DB::listen(function (QueryExecuted $event) use ($worker) {
            if (! str_starts_with($event->sql, 'insert into `guest_credentials`')) {
                return;
            }
            $worker->start();
            self::assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready:')));
            $deadline = microtime(true) + 5;
            do {
                usleep(10000);
                $waiting = DB::table('information_schema.PROCESSLIST')->whereRaw('ID <> CONNECTION_ID()')
                    ->where('INFO', 'like', 'insert into `operations`%')->exists();
            } while (! $waiting && microtime(true) < $deadline);
            self::assertTrue($waiting);
        });
        $receipt = $this->orders->submit($this->web, $key, $body);
        self::assertSame(0, $worker->wait());
        self::assertSame('ready:'.hash('sha256', $receipt->reference.$receipt->privateToken()), $worker->getOutput());
        self::assertSame($before + 1, DB::table('orders')->count());
    }

    public function test_distinct_credential_key_required(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PendingOrders(Crypt::getKey());
    }

    public function test_edition_and_sku_identity_are_protected_while_drafts_remain_editable(): void
    {
        $edition = DB::table('editions')->where('id', DB::table('products')->find($this->product)->published);
        $sku = DB::table('skus')->where('id', $this->sku);
        $other = $this->piece(123000, 4);
        $this->publish($this->product, 129000);
        foreach ([
            fn () => $edition->update(['price' => 1]),
            fn () => $edition->update(['content' => '{}']),
            fn () => $edition->delete(),
            fn () => $sku->update(['combination' => Piece::combination('S', 'Wine', 'single')]),
            fn () => $sku->update(['product_id' => DB::table('skus')->find($other)->product_id]),
            fn () => $sku->delete(),
        ] as $write) {
            try {
                $write();
                self::fail('History changed');
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
        self::assertSame(1, $sku->update(['proposed' => 12]));
        self::assertSame(119000, $edition->value('price'));
    }
}
