<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Catalogue\Catalogue;
use App\Catalogue\Piece;
use App\Identity\OwnerAccess;
use App\Integrity\Operation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class Inventory
{
    /**
     * Missing means unknown or blocked. Only the current event supplies physical stock.
     * Public reads use a single consistent statement. Writers first lock the physical
     * rows, then take a current read of reservations, independent of any older snapshot.
     *
     * @param  list<int>  $ids
     * @return array<int,Balance>
     */
    public static function balances(array $ids, bool $lock = false): array
    {
        $query = DB::table('verified_stock as s')
            ->join('stock_events as e', fn ($join) => $join->on('e.sku_id', 's.sku_id')->on('e.revision', 's.revision'))
            ->whereIn('s.sku_id', $ids)->where('s.independent', true)->orderBy('s.sku_id');
        $query->select(['s.sku_id', 's.revision', 'e.physical']);
        if (! $lock) {
            $query->selectRaw('(SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE sku_id=s.sku_id)
                + (SELECT COALESCE(SUM(quantity),0) FROM replacement_holds WHERE sku_id=s.sku_id) AS reserved');
        }
        $rows = ($lock ? $query->lockForUpdate() : $query)->get();
        $reserved = [];
        if ($lock) {
            $reservations = DB::table('reservations')->whereIn('sku_id', $ids)
                ->orderBy('sku_id')->orderBy('order_id')->lockForUpdate()->get();
            foreach ($reservations as $reservation) {
                $reserved[$reservation->sku_id] = ($reserved[$reservation->sku_id] ?? 0) + $reservation->quantity;
            }
            foreach (DB::table('replacement_holds')->whereIn('sku_id', $ids)->orderBy('sku_id')->orderBy('order_id')
                ->orderBy('case_no')->lockForUpdate()->get() as $hold) {
                $reserved[$hold->sku_id] = ($reserved[$hold->sku_id] ?? 0) + $hold->quantity;
            }
        }
        $result = [];
        foreach ($rows as $row) {
            $result[$row->sku_id] = new Balance($row->revision, $row->physical, (int) ($row->reserved ?? $reserved[$row->sku_id] ?? 0));
        }

        return $result;
    }

    /**
     * Actor and session epoch must come from the authenticated owner context.
     * One scope across actions prevents reuse of a retry key for a different change.
     *
     * @param  array<string,mixed>  $input
     */
    public function record(User $actor, int $epoch, string $key, array $input): Balance
    {
        abort_unless($actor->exists && $actor->getKey() === 1 && $epoch > 0, 403);
        $action = $input['action'] ?? null;
        abort_unless(in_array($action, ['initialize', 'restock', 'correct'], true), 422);
        $fields = ['action', 'sku', 'product', 'product_revision', 'revision', 'quantity', 'note'];
        foreach (['sku', 'product', 'product_revision', 'revision', 'quantity'] as $field) {
            abort_unless(is_int($input[$field] ?? null) && $input[$field] >= 0, 422);
        }
        abort_if($input['sku'] === 0 || $input['product'] === 0 || $input['product_revision'] === 0
            || $input['revision'] >= Balance::MAX || $input['quantity'] > Balance::MAX
            || ($action === 'restock' && $input['quantity'] === 0), 422);
        if (isset($input['note'])) {
            abort_unless(is_string($input['note']) && mb_check_encoding($input['note'], 'UTF-8') && mb_strlen($input['note']) <= 255, 422);
        }
        if ($action === 'initialize') {
            array_push($fields, 'verified', 'independent', 'pool');
            abort_unless($input['revision'] === 0 && ($input['verified'] ?? null) === true && ($input['independent'] ?? null) === true
                && is_string($input['pool'] ?? null) && preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $input['pool']), 422);
        }
        abort_if(array_diff(array_keys($input), $fields) !== [], 422);
        ksort($input);
        $result = (new Operation)->run('owner:1', 'inventory.count', $key, json_encode($input, JSON_THROW_ON_ERROR),
            fn (string $op) => json_encode($this->apply($op, $epoch, $input), JSON_THROW_ON_ERROR),
            fn () => (new OwnerAccess)->lockOwner($epoch));
        $saved = json_decode($result, true, flags: JSON_THROW_ON_ERROR);

        return new Balance($saved['revision'], $saved['physical'], $saved['reserved']);
    }

    /** @param array<string,mixed> $input */
    private function apply(string $op, int $epoch, array $input): Balance
    {
        // Operation -> owner -> product -> stable SKU (even before first count) -> stock.
        $product = (new Catalogue)->lock($input['product'], $input['product_revision']);
        $sku = $input['sku'];
        $combination = DB::table('skus')->where('product_id', $product->id)->where('id', $sku)->lockForUpdate()->value('combination');
        $stock = DB::table('verified_stock')->where('sku_id', $sku);
        $before = self::balances([$sku], true)[$sku] ?? null;
        // Retirement blocks new stock initialization, but counts must remain correctable
        // while a confirmed order still owns units of this historical SKU.
        abort_unless($combination && (($before->reserved ?? 0) > 0 || $this->active($product, $sku, $combination)), 409);
        $quantity = $input['quantity'];
        if ($input['action'] === 'initialize') {
            // A blocked mapping is still occupied. Never initialize it again or reuse its pool.
            abort_if(DB::table('verified_stock')->where('sku_id', $sku)->orWhere('pool', $input['pool'])->lockForUpdate()->first() !== null, 409);
            DB::table('verified_stock')->insert(['sku_id' => $sku, 'pool' => $input['pool'], 'independent' => true, 'revision' => 1]);
        } else {
            abort_unless($before && $before->revision === $input['revision'], 409);
            if ($input['action'] === 'restock') {
                abort_if($quantity > Balance::MAX - $before->physical, 422);
                $quantity += $before->physical;
            }
            abort_unless($stock->where('revision', $before->revision)->increment('revision') === 1, 409);
        }

        $after = new Balance($input['revision'] + 1, $quantity, $before->reserved ?? 0);
        DB::table('stock_events')->insert([
            'operation_id' => $op, 'actor' => 'owner:1', 'epoch' => $epoch, 'action' => $input['action'],
            'product_revision' => $product->revision, 'sku_id' => $sku, 'revision' => $after->revision,
            'previous' => $before?->physical, 'physical' => $after->physical, 'note' => $input['note'] ?? null,
        ]);

        return $after;
    }

    private function active(object $product, int $sku, string $combination): bool
    {
        if ($product->archived) {
            return false;
        }
        // A draft edit must not retire a SKU still sold by the published edition.
        $sources = [$product->draft];
        if ($product->published !== null) {
            $sources[] = DB::table('editions')->where('id', $product->published)->value('content');
        }
        foreach ($sources as $source) {
            $data = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
            if (! in_array($data['kind'] ?? null, ['single', 'set'], true)) {
                continue;
            }
            foreach ($data['variants'] as $variant) {
                if ($variant['id'] === $sku && Piece::combination($variant['size'] ?? null, $variant['colour'] ?? null, $data['kind']) === $combination) {
                    return true;
                }
            }
        }

        return false;
    }
}
