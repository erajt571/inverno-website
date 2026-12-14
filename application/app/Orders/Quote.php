<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Poisha;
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

        $selection = Selection::lock(array_keys($basket));
        $lines = [];
        $subtotal = new Poisha(0);
        foreach ($basket as $id => $quantity) {
            $line = $selection->sale($id, $quantity);
            $subtotal = $subtotal->plus(new Poisha($line['line_total']));
            $lines[] = $line;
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
    public static function basket(array $items): array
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
