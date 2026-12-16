<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Catalogue;
use App\Catalogue\Piece;
use App\Integrity\Operation;
use App\Inventory\Balance;
use App\Inventory\Inventory;
use App\Models\User;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

final class InventoryTest extends OwnerTestCase
{
    private User $owner;

    private int $product;

    private int $sku;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::query()->findOrFail(1);
        $this->product = $this->save('set');
        $this->sku = DB::table('skus')->where('product_id', $this->product)->sole()->id;
    }

    private function save(string $kind, int $id = 0, int $revision = 0): int
    {
        $input = ['action' => 'save', 'id' => $id, 'revision' => $revision, 'data' => [
            'name' => 'Fixture', 'kind' => $kind, 'variants' => [['count' => 71]], 'verified' => false, 'gallery' => [], 'chart' => [],
        ]];

        return (int) (new Operation)->run('fixture', 'save', random_bytes(32), json_encode($input, JSON_THROW_ON_ERROR),
            fn ($op) => (string) (new Catalogue)->change($input, $op)['id']);
    }

    /** @return array<string,mixed> */
    private function opening(int $qty = 0): array
    {
        return StockFixture::opening($this->product, $this->sku, $qty);
    }

    /** @return array<string,mixed> */
    private function change(string $action, int $quantity, int $revision): array
    {
        return ['action' => $action, 'quantity' => $quantity, 'revision' => $revision,
            'sku' => $this->sku, 'product' => $this->product, 'product_revision' => 1];
    }

    /** @param array<string,mixed> $input */
    private function record(array $input, ?string $key = null): Balance
    {
        return (new Inventory)->record($this->owner, 1, $key ?? random_bytes(32), $input);
    }

    /** @param array<string,mixed> $input */
    private function rejected(array $input, int $status, ?string $key = null): void
    {
        try {
            $this->record($input, $key);
            self::fail('Expected rejected inventory operation');
        } catch (HttpException $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }

    public function test_unknown_zero_audited_changes_and_exact_replay(): void
    {
        self::assertSame([], Inventory::balances([$this->sku]));
        $this->rejected($this->change('correct', 2, 0), 409);
        $key = random_bytes(32);
        $zero = $this->record($this->opening(), $key);
        self::assertSame(0, $zero->available);
        $this->rejected($this->opening(), 409);
        $restock = $this->change('restock', 8, 1) + ['note' => 'counted'];
        $retry = random_bytes(32);
        $this->record($restock, $retry);
        $this->record($this->change('correct', 3, 2));
        self::assertEquals($zero, $this->record(array_reverse($this->opening()), $key));
        self::assertSame(8, $this->record($restock, $retry)->physical);
        self::assertEquals(new Balance(3, 3, 0), Inventory::balances([$this->sku])[$this->sku]);
        $events = DB::table('stock_events')->where('sku_id', $this->sku)->orderBy('revision')->get();
        self::assertSame([null, 0, 8], $events->pluck('previous')->all());
        self::assertSame([0, 8, 3], $events->pluck('physical')->all());
        self::assertSame(['initialize', 'restock', 'correct'], $events->pluck('action')->all());
        self::assertSame([null, 'counted', null], $events->pluck('note')->all());
        foreach ($events as $event) {
            self::assertSame('owner:1', $event->actor);
            self::assertSame(1, $event->epoch);
            self::assertNotNull($event->created_at);
            self::assertSame('inventory.count', DB::table('operations')->find($event->operation_id)->action);
        }
        $this->expectException(DomainException::class);
        $this->record($this->change('correct', 4, 3), $retry);
    }

    public function test_strict_inputs_bounds_and_shortage_arithmetic(): void
    {
        $total = DB::table('operations')->count();
        foreach ([-1, 1.1, true, '1', null, Balance::MAX + 1, PHP_INT_MAX] as $bad) {
            $this->rejected(['quantity' => $bad] + $this->opening(), 422);
        }
        foreach (['verified' => 1, 'independent' => false, 'pool' => '', 'note' => str_repeat('a', 256), 'reserved' => 1] as $field => $bad) {
            $this->rejected([$field => $bad] + $this->opening(), 422);
        }
        self::assertSame($total, DB::table('operations')->count());
        $this->record($this->opening(Balance::MAX));
        $this->rejected($this->change('restock', 1, 1), 422);
        $this->rejected($this->change('restock', 0, 1), 422);
        self::assertSame(Balance::MAX, Inventory::balances([$this->sku])[$this->sku]->physical);
        $short = new Balance(1, 2, 4);
        self::assertSame([0, 2], [$short->available, $short->shortage]);
        self::assertSame(3, (new Balance(1, 5, 2))->available);
    }

    public function test_set_identity_pool_exclusion_and_retirement(): void
    {
        $this->record($this->opening(4));
        $other = $this->save('single');
        $second = DB::table('skus')->where('product_id', $other)->sole()->id;
        $this->rejected(['sku' => $second] + $this->opening(), 409);
        $this->rejected(['sku' => $second, 'product' => $other] + $this->opening(), 409);
        self::assertSame([], Inventory::balances([$second]));
        $this->save('single', $this->product, 1);
        $this->rejected(['product_revision' => 2] + $this->change('restock', 2, 1), 409);
        $this->save('set', $this->product, 2);
        $this->rejected($this->change('correct', 0, 1), 409);
        $this->rejected(['product_revision' => 3] + $this->opening(), 409);
        $this->record(['product_revision' => 3] + $this->change('restock', 2, 1));
        self::assertSame(6, Inventory::balances([$this->sku])[$this->sku]->physical);
        DB::table('products')->where('id', $this->product)->update(['archived' => true]);
        $this->rejected(['product_revision' => 3] + $this->change('correct', 7, 2), 409);
        self::assertSame(2, DB::table('stock_events')->where('sku_id', $this->sku)->count());
    }

    public function test_blocked_pool_is_unknown_and_cannot_be_reinitialized(): void
    {
        $this->record($this->opening(8));
        DB::table('verified_stock')->where('sku_id', $this->sku)->update(['independent' => false]);
        self::assertSame([], Inventory::balances([$this->sku]));
        $data = json_decode(DB::table('products')->find($this->product)->draft, true, flags: JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Stock and separate', implode(' ', Piece::needs($data)));
        $this->rejected($this->change('correct', 1, 1), 409);
        $this->rejected($this->opening(), 409);
    }

    public function test_owner_and_stock_are_locked_until_the_event_commits(): void
    {
        $this->record($this->opening(3));
        $peer = DB::build(config('database.connections.mariadb'));
        $blocked = [];
        DB::listen(function (QueryExecuted $query) use ($peer, &$blocked) {
            if (! str_starts_with($query->sql, 'insert into `stock_events`')) {
                return;
            }
            foreach (['users' => 'id = 1', 'verified_stock' => 'sku_id = '.$this->sku] as $table => $where) {
                try {
                    $peer->transaction(fn () => $peer->select("SELECT * FROM {$table} WHERE {$where} FOR UPDATE NOWAIT"));
                    self::fail('Lock was not held');
                } catch (QueryException $e) {
                    self::assertSame(1205, $e->errorInfo[1]);
                    $blocked[] = $table;
                }
            }
        });
        $this->record($this->change('restock', 2, 1));
        self::assertSame(['users', 'verified_stock'], $blocked);
        self::assertSame(2, $peer->table('verified_stock')->where('sku_id', $this->sku)->value('revision'));
    }

    public function test_event_failure_rolls_back_pointer_and_operation_and_history_is_immutable(): void
    {
        $original = $this->record($this->opening(2));
        $count = DB::table('operations')->count();
        $key = random_bytes(32);
        $input = $this->change('restock', 3, 1);
        DB::unprepared("CREATE TRIGGER fail_stock BEFORE INSERT ON stock_events FOR EACH ROW SIGNAL SQLSTATE '45000'");
        try {
            $this->record($input, $key);
            self::fail();
        } catch (QueryException $e) {
            self::assertSame('45000', $e->errorInfo[0]);
        } finally {
            DB::unprepared('DROP TRIGGER fail_stock');
        }
        self::assertSame($count, DB::table('operations')->count());
        self::assertEquals($original, Inventory::balances([$this->sku])[$this->sku]);
        self::assertSame(5, $this->record($input, $key)->physical);
        foreach (['DELETE FROM stock_events', 'UPDATE stock_events SET physical = 1'] as $sql) {
            try {
                DB::statement($sql.' WHERE sku_id = ?', [$this->sku]);
                self::fail();
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }
    }

    #[Group('empty-order-history')]
    public function test_legacy_preflight_and_downgrade_guards_preserve_rows(): void
    {
        $migration = require database_path('migrations/2026_12_14_000008_inventory.php');
        $fulfillment = require database_path('migrations/2026_12_14_000010_fulfillment.php');
        $finance = require database_path('migrations/2026_12_14_000014_finance.php');
        $delivery = require database_path('migrations/2026_12_14_000015_delivery.php');
        $cases = require database_path('migrations/2026_12_15_000016_after_sales.php');
        $pricing = require database_path('migrations/2026_12_15_000018_pricing.php');
        $replacement = require database_path('migrations/2026_12_16_000022_replacement_returns.php');
        $corrections = require database_path('migrations/2026_12_16_000023_payment_corrections.php');
        $corrections->down();
        $replacement->down();
        $pricing->down();
        $cases->down();
        $delivery->down();
        $finance->down();
        $fulfillment->down();
        DB::table('stock_events')->truncate();
        DB::table('verified_stock')->delete();
        $migration->down();
        try {
            DB::table('verified_stock')->insert(['sku_id' => $this->sku, 'available' => 0, 'independent' => true]);
            try {
                $migration->up();
                self::fail();
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Legacy availability', $e->getMessage());
            }
            self::assertSame(0, DB::table('verified_stock')->sole()->available);
            self::assertFalse(Schema::hasTable('stock_events'));
        } finally {
            DB::table('verified_stock')->delete();
            $migration->up();
            $fulfillment->up();
            $finance->up();
            $delivery->up();
            $cases->up();
            $pricing->up();
            $replacement->up();
            $corrections->up();
        }
        $this->record($this->opening());
        try {
            $migration->down();
            self::fail();
        } catch (RuntimeException $e) {
            self::assertStringContainsString('discard inventory', $e->getMessage());
        }
        self::assertSame(1, DB::table('stock_events')->count());
    }

    public function test_competing_initialization_restock_and_correction_recheck_current_revision(): void
    {
        foreach ([
            [$this->opening(2), $this->opening(5)],
            [$this->change('restock', 3, 1), $this->change('correct', 7, 1)],
            [$this->change('correct', 1, 2), $this->change('restock', 4, 2)],
        ] as [$winner, $stale]) {
            $this->duringOperation(function () use ($winner) {
                $worker = new Process([PHP_BINARY, __DIR__.'/inventory-worker.php', json_encode($winner, JSON_THROW_ON_ERROR)]);
                $worker->mustRun();
                self::assertSame('committed', $worker->getOutput());
            });
            $this->rejected($stale, 409);
        }
        self::assertSame([2, 5, 1], DB::table('stock_events')->where('sku_id', $this->sku)->orderBy('revision')->pluck('physical')->all());
        self::assertEquals(new Balance(3, 1, 0), Inventory::balances([$this->sku])[$this->sku]);
    }

    public function test_revocation_in_flight_blocks_write_and_replay(): void
    {
        $key = random_bytes(32);
        $this->record($this->opening(), $key);
        $count = DB::table('operations')->count();
        $this->duringOperation(function () {
            $worker = new Process([PHP_BINARY, __DIR__.'/inventory-worker.php', 'revoke']);
            $worker->mustRun();
            self::assertSame('committed', $worker->getOutput());
        });
        $this->rejected($this->change('restock', 2, 1), 403);
        $this->rejected($this->opening(), 403, $key);
        self::assertSame($count, DB::table('operations')->count());
        self::assertSame(0, Inventory::balances([$this->sku])[$this->sku]->physical);
    }

    // Deterministic overlap: the first transaction has claimed its operation but not locked the owner.
    private function duringOperation(callable $peer): void
    {
        DB::listen(function (QueryExecuted $event) use ($peer) {
            static $ran = false;
            if (! $ran && str_contains($event->sql, 'insert into `operations`')) {
                $ran = true;
                $peer();
            }
        });
    }
}
