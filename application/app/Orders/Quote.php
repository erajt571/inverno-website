<?php

declare(strict_types=1);

namespace App\Orders;

use App\Catalogue\Piece;
use App\Integrity\Poisha;
use App\Inventory\Inventory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class Quote
{
    // Defensive input and arithmetic bounds for the domain service.
    private const MAX_ROWS = 100;

    private const MAX_UNITS = 9999;

    /**
     * @param  list<array<string,mixed>>  $lines
     * @param  array<string,mixed>  $terms
     */
    private function __construct(public array $lines, public array $terms, public string $fingerprint) {}

    /**
     * Both preview and submission take the same current reads inside their transaction.
     * Lock order after operation and optional owner: policy, products, editions, SKUs, stock.
     *
     * @param  array<mixed>  $items
     */
    public static function locked(Channel $channel, array $items, Zone $zone): self
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A quotation requires a transaction.');
        }
        $basket = self::basket($items);
        $policy = DB::table('order_policy')->where('id', 1)->sharedLock()->first();
        abort_unless($policy && trim($policy->terms) !== '', 409);

        $ids = array_keys($basket);
        // Only discover the parents here. Check membership again under the actual locks.
        $parents = DB::table('skus')->whereIn('id', $ids)->pluck('product_id')->unique();
        $products = DB::table('products')->whereIn('id', $parents)->orderBy('id')->lockForUpdate()
            ->get(['id', 'published', 'archived'])->keyBy('id');
        $editions = DB::table('editions')->whereIn('id', $products->pluck('published'))->orderBy('id')
            ->lockForUpdate()->get()->keyBy('id');
        $skus = DB::table('skus')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $balances = Inventory::balances($ids, lock: true);

        $lines = [];
        $subtotal = new Poisha(0);
        foreach ($basket as $id => $quantity) {
            $sku = $skus->get($id);
            $product = $sku ? $products->get($sku->product_id) : null;
            abort_if(! $product || $product->archived || ! $product->published || ($balances[$id]->available ?? 0) < $quantity, 409);
            $edition = $editions->get($product->published);
            abort_unless($edition && $edition->product_id === $product->id, 409);
            $data = json_decode($edition->content, true, flags: JSON_THROW_ON_ERROR);
            $price = $edition->price;
            abort_unless(($data['verified'] ?? null) === true && is_int($price) && $price > 0 && $price % 100 === 0 && $price === $data['price']
                && in_array($data['kind'], ['single', 'set'], true), 409);
            $matches = array_values(array_filter($data['variants'], fn ($v) => $v['id'] === $id));
            abort_unless(count($matches) === 1, 409);
            $colour = $matches[0]['colour'] ?? null;
            $size = $matches[0]['size'] ?? null;
            abort_unless(Piece::combination($size, $colour, $data['kind']) === $sku->combination, 409);
            $line = (new Poisha($price))->times($quantity);
            $subtotal = $subtotal->plus($line);
            $lines[] = [
                'sku_id' => $id, 'edition_id' => $edition->id, 'name' => $data['name'], 'kind' => $data['kind'],
                'colour' => $colour, 'size' => $size, 'quantity' => $quantity, 'unit_price' => $price, 'line_total' => $line->value,
            ];
        }

        $fees = match ($zone) {
            Zone::Inside => [$policy->inside],
            Zone::Outside => [$policy->outside],
            Zone::Unknown => [$policy->inside, $policy->outside],
        };
        $terms = [
            'policy_version' => $policy->version, 'terms' => $policy->terms, 'pricing_version' => 'bdt-whole-v1',
            'zone' => $zone->value, 'delivery_agreed' => $zone !== Zone::Unknown,
            'subtotal' => $subtotal->value, 'fee_min' => min($fees), 'fee_max' => max($fees),
            'total_min' => $subtotal->plus(new Poisha(min($fees)))->value,
            'total_max' => $subtotal->plus(new Poisha(max($fees)))->value,
        ];
        $bytes = json_encode([$channel->actor(), $lines, $terms], JSON_THROW_ON_ERROR);

        return new self($lines, $terms, hash_hmac('sha256', "quote\0".$bytes, Crypt::getKey()));
    }

    /**
     * @param  array<mixed>  $items
     * @return array<int,int>
     */
    private static function basket(array $items): array
    {
        abort_unless(array_is_list($items) && $items !== [] && count($items) <= self::MAX_ROWS, 422);
        $remaining = self::MAX_UNITS;
        $basket = [];
        foreach ($items as $item) {
            abort_unless(is_array($item) && count($item) === 2 && is_int($item['sku'] ?? null) && $item['sku'] > 0
                && is_int($item['quantity'] ?? null) && $item['quantity'] > 0 && $item['quantity'] <= $remaining, 422);
            $remaining -= $item['quantity'];
            $basket[$item['sku']] = ($basket[$item['sku']] ?? 0) + $item['quantity'];
        }
        ksort($basket, SORT_NUMERIC);

        return $basket;
    }
}
