<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Finance\Funds;

// Unit identity is (SKU, immutable edition, one-based ordinal). A run's first
// "extra" units receive one more taka. No unit list crosses the wire.
final readonly class NetPrice implements \JsonSerializable
{
    public const VERSION = 'bdt-net-v2';

    /** @param array<string,mixed> $data */
    private function __construct(public array $data) {}

    /** @param list<array<string,mixed>> $lines
     * @param list<mixed> $fees
     * @param list<array<string,mixed>> $rules */
    public static function best(array $lines, array $fees, array $rules, string $now, ?string $coupon = null): self
    {
        usort($lines, fn ($a, $b) => [$a['sku_id'], $a['edition_id']] <=> [$b['sku_id'], $b['edition_id']]);
        $gross = $count = 0;
        $previous = null;
        foreach ($lines as $line) {
            $price = $line['unit_price'];
            $qty = $line['quantity'];
            $key = [$line['sku_id'], $line['edition_id']];
            abort_unless($previous !== $key && is_int($qty) && $qty > 0 && $qty <= 9999 - $count && is_int($price)
                && $price > 0 && $price % 100 === 0 && $price <= intdiv(Funds::MAX - $gross, $qty)
                && $line['line_total'] === $price * $qty, 409, 'Check pricing');
            $previous = $key;
            $gross += $price * $qty;
            $count += $qty;
        }
        abort_unless($gross > 0 && count($fees) >= 1 && count($fees) <= 2, 409);
        sort($fees);
        usort($rules, fn ($a, $b) => [$b['priority'], $a['campaign']] <=> [$a['priority'], $b['campaign']]);
        $scenarios = $applicable = [];
        foreach ($fees as $fee) {
            abort_unless(is_int($fee) && $fee >= 0 && $fee % 100 === 0 && $fee <= Funds::MAX - $gross, 409, 'Check delivery fee');
            $winner = null;
            $saving = 0;
            foreach ($rules as $rule) {
                if (($rule['start'] && $now < $rule['start']) || ($rule['end'] && $now >= $rule['end'])
                    || ($rule['coupon'] !== null && $rule['coupon'] !== $coupon)) {
                    continue;
                }
                $eligible = array_filter($lines, fn ($line) => Rule::includes($rule, $line));
                $amount = array_sum(array_column($eligible, 'line_total'));
                if (! $amount || $amount < $rule['spend'] || array_sum(array_column($eligible, 'quantity')) < $rule['quantity']) {
                    continue;
                }
                $value = $rule['value'];
                $benefit = match ($rule['type']) {
                    'percent' => intdiv(intdiv($amount, 100) * $value + 9999, 10000) * 100,
                    'fixed' => min($amount, $value),
                    'delivery' => min($fee, $value),
                    default => abort(409, 'Unknown benefit'),
                };
                if ($benefit > 0) {
                    $applicable[$rule['campaign']] = $rule['version'];
                }
                if ($benefit > $saving) {
                    $saving = $benefit;
                    $winner = $rule;
                }
            }
            $delivery = ($winner['type'] ?? null) === 'delivery' ? $saving : 0;
            $discount = $saving - $delivery;
            $scenarios[] = ['campaign' => $winner['campaign'] ?? null, 'version' => $winner['version'] ?? null,
                'coupon' => isset($winner['coupon']), 'gross_fee' => $fee, 'delivery' => $delivery, 'fee' => $fee - $delivery,
                'discount' => $discount, 'net' => $gross - $discount, 'total' => $gross + $fee - $saving,
                'units' => self::allocate($lines, $winner, $discount)];
        }

        return new self(['currency' => 'BDT', 'coupon' => $coupon, 'gross' => $gross, 'scenarios' => $scenarios, 'applicable' => $applicable]);
    }

    /** @return list<int> */
    public function fees(): array
    {
        return array_column($this->data['scenarios'], 'gross_fee');
    }

    /** @return list<array<string,mixed>> */
    public function jsonSerialize(): array
    {
        return $this->data['scenarios'];
    }

    public function encode(): ?string
    {
        return $this->data['applicable'] || $this->data['coupon'] !== null
            ? json_encode($this->data, JSON_THROW_ON_ERROR) : null;
    }

    // Exact divmod(a*b,d), with both factors <= d <= JSON_MAX/100.
    // Doubling the quotient and remainder avoids a potentially 94-bit product.
    /** @return array{int,int} */
    private static function share(int $a, int $b, int $d): array
    {
        if ($a === 0 || $b <= intdiv(PHP_INT_MAX, $a)) {
            return [intdiv($a * $b, $d), ($a * $b) % $d];
        }
        $q = $r = 0;
        foreach (str_split(decbin($a)) as $bit) {
            $r = 2 * $r + ($bit === '1' ? $b : 0);
            $q = 2 * $q + intdiv($r, $d);
            $r %= $d;
        }

        return [$q, $r];
    }

    /** @param list<array<string,mixed>> $lines
     * @param array<string,mixed>|null $winner
     * @return list<array<string,mixed>> */
    private static function allocate(array $lines, ?array $winner, int $discount): array
    {
        $eligible = $winner ? array_filter($lines, fn ($line) => Rule::includes($winner, $line)) : [];
        $denominator = intdiv(array_sum(array_column($eligible, 'line_total')), 100);
        $left = $benefit = intdiv($discount, 100);
        $runs = $remainders = [];
        foreach ($lines as $i => $line) {
            $qty = $line['quantity'];
            $amount = $line['unit_price'];
            $included = isset($eligible[$i]);
            [$base,$remainder] = $included ? self::share($benefit, intdiv($amount, 100), $denominator) : [0, 0];
            $left -= $qty * $base;
            if ($remainder) {
                $remainders[$i] = $remainder;
            }
            $runs[] = ['sku' => $line['sku_id'], 'edition' => $line['edition_id'], 'qty' => $qty, 'eligible' => $included,
                'price' => $amount - $base * 100, 'extra' => 0];
        }
        // Stable sort retains canonical identity on equal remainders.
        arsort($remainders, SORT_REGULAR);
        foreach (array_keys($remainders) as $i) {
            $runs[$i]['extra'] = min($left, $runs[$i]['qty']);
            $left -= $runs[$i]['extra'];
        }
        abort_unless($left === 0, 409, 'Check pricing');

        return $runs;
    }

    /** @param array<string,mixed> $run */
    public static function slice(array $run, int $offset, int $quantity): int
    {
        abort_unless($offset >= 0 && $quantity >= 0 && $quantity <= $run['qty'] - $offset, 409, 'Check unit allocation');

        return $quantity * $run['price'] - 100 * min($quantity, max(0, $run['extra'] - $offset));
    }

    /** @return array<string,int|string> */
    public function totals(): array
    {
        $low = $this->data['scenarios'][0];
        $high = $this->data['scenarios'][1] ?? $low;

        return ['pricing_version' => $this->encode() === null ? 'bdt-whole-v1' : self::VERSION, 'subtotal' => $this->data['gross'], 'fee_min' => min($low['fee'], $high['fee']),
            'fee_max' => max($low['fee'], $high['fee']), 'total_min' => $low['total'], 'total_max' => $high['total']];
    }
}
