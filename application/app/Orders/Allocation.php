<?php

declare(strict_types=1);

namespace App\Orders;

use App\Inventory\Balance;
use Illuminate\Support\Facades\DB;

// Called after Selection and the order have been locked. Never infer ownership
// from the total reserved amount or release another order's units.
final readonly class Allocation
{
    /** @param array<int,int> $owned */
    private function __construct(private object $order, private Selection $selection, private array $owned) {}

    /** @param array<int,int> $basket */
    public static function verify(object $order, Selection $selection, array $basket): self
    {
        $expected = in_array($order->status, ['confirmed', 'packed'], true) ? $basket : [];
        $owned = [];
        foreach (DB::table('reservations')->where('order_id', $order->id)->orderBy('sku_id')->lockForUpdate()->get() as $row) {
            abort_unless($row->revision === $order->revision, 409, 'Reservation revision mismatch');
            $owned[$row->sku_id] = $row->quantity;
        }
        abort_unless($owned === $expected, 409, 'Reservation mismatch');

        return new self($order, $selection, $owned);
    }

    public function packable(): void
    {
        foreach ($this->owned as $sku => $quantity) {
            $balance = $this->selection->balances[$sku] ?? null;
            abort_unless($balance && $balance->reserved >= $quantity && $balance->shortage === 0, 409, 'Stock shortage or unverified mapping');
        }
    }

    /** @param array<int,int> $basket */
    public function replace(array $basket, int $revision): void
    {
        foreach ($basket as $sku => $quantity) {
            $increase = $quantity - ($this->owned[$sku] ?? 0);
            if ($increase > 0) {
                $this->selection->sale($sku, $increase, price: false);
            }
        }
        $this->release();
        foreach ($basket as $sku => $quantity) {
            DB::table('reservations')->insert([
                'sku_id' => $sku, 'order_id' => $this->order->id, 'revision' => $revision, 'quantity' => $quantity,
            ]);
        }
    }

    public function release(): void
    {
        if ($this->owned !== []) {
            $count = DB::table('reservations')->where('order_id', $this->order->id)
                ->where('revision', $this->order->revision)->delete();
            abort_unless($count === count($this->owned), 409, 'Reservation mismatch');
        }
    }

    public function dispatch(string $op, int $epoch): void
    {
        $this->packable();
        foreach ($this->owned as $sku => $quantity) {
            $before = $this->selection->balances[$sku];
            abort_if($before->revision >= Balance::MAX, 409);
            $advanced = DB::table('verified_stock')->where('sku_id', $sku)
                ->where('revision', $before->revision)->increment('revision');
            abort_unless($advanced === 1, 409);
            DB::table('stock_events')->insert([
                'operation_id' => $op, 'actor' => 'owner:1', 'epoch' => $epoch, 'action' => 'dispatch',
                'product_revision' => $this->selection->productRevision($sku), 'sku_id' => $sku,
                'revision' => $before->revision + 1, 'previous' => $before->physical, 'physical' => $before->physical - $quantity,
            ]);
        }
        $this->release();
    }
}
