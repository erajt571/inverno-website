<?php

declare(strict_types=1);

namespace Tests;

use App\Pricing\NetPrice;
use App\Pricing\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class NetPriceTest extends AppTestCase
{
    /** @return array<string,mixed> */
    private function line(int $sku = 1, int $qty = 1, int $price = 119000): array
    {
        return ['sku_id' => $sku, 'edition_id' => 10, 'product_id' => 4, 'collection' => 'A', 'quantity' => $qty,
            'unit_price' => $price, 'line_total' => $qty * $price];
    }

    /** @param array<string,mixed> $extra
     * @return array<string,mixed> */
    private function rule(int $id, string $type, int $value, array $extra = []): array
    {
        return ['campaign' => $id, 'version' => 1] + Rule::make(compact('type', 'value') + ['name' => 'Fixture'] + $extra);
    }

    public function test_whole_taka_benefit_and_exact_ordinal_slices(): void
    {
        $price = NetPrice::best([$this->line()], [0], [$this->rule(1, 'percent', 1500)], '');
        self::assertSame(101100, $price->totals()['total_min']);
        self::assertSame(17900, $price->data['scenarios'][0]['discount']);
        $fixed = $this->rule(1, 'fixed', 100);
        $runs = NetPrice::best([$this->line(2), $this->line(1, 2)], [0], [$fixed], '')->data['scenarios'][0]['units'];
        self::assertSame([1, 0], array_column($runs, 'extra'));
        self::assertSame(118900, NetPrice::slice($runs[0], 0, 1));
        self::assertSame(119000, NetPrice::slice($runs[0], 1, 1));
        self::assertSame(119000, NetPrice::slice($runs[1], 0, 1));
        $max = NetPrice::best([$this->line(1, 9999)], [0], [$fixed], '');
        self::assertLessThan(600, strlen(json_encode($max->data, JSON_THROW_ON_ERROR)));
        self::assertSame(9999 * 119000 - 100, NetPrice::slice($max->data['scenarios'][0]['units'][0], 0, 9999));
    }

    public function test_scope_minimums_private_coupon_and_dhaka_window(): void
    {
        $rule = $this->rule(2, 'percent', 10000, ['collections' => ['A'], 'exclude_skus' => [2], 'quantity' => 2, 'spend' => 238000,
            'coupon' => ' Test-01 ', 'start' => '2026-12-15T00:00', 'end' => '2026-12-16T00:00']);
        $check = fn ($time, $qty = 2, $code = 'test-01') => NetPrice::best([$this->line(1, $qty), $this->line(2)], [8000], [$rule],
            $time, Rule::coupon($code))->data['scenarios'][0]['discount'];
        self::assertSame(0, $check('2026-12-14 17:59:59'));
        self::assertSame(238000, $check('2026-12-14 18:00:00'));
        self::assertSame(0, $check('2026-12-15 18:00:00'));
        self::assertSame(0, $check('2026-12-15 12:00:00', 1));
        self::assertSame(0, $check('2026-12-15 12:00:00', 2, ''));
        self::assertSame(0, NetPrice::best([$this->line()], [0], [$this->rule(1, 'fixed', 999900)], '')->totals()['total_max']);
    }

    public function test_best_single_per_zone_and_stable_ties(): void
    {
        $rules = [$this->rule(3, 'delivery', 20000), $this->rule(2, 'fixed', 9900), $this->rule(1, 'fixed', 9900)];
        $price = NetPrice::best([$this->line()], [12000, 8000], $rules, '');
        self::assertSame([1, 3], array_column($price->data['scenarios'], 'campaign'));
        self::assertSame([117100, 119000], array_column($price->data['scenarios'], 'total'));
        $rules[1]['priority'] = 1;
        self::assertSame(2, NetPrice::best([$this->line()], [0], $rules, '')->data['scenarios'][0]['campaign']);
    }

    public function test_large_rational_allocation_and_transport_bound(): void
    {
        $lines = [$this->line(1, 2, 3000000000000000)];
        $price = NetPrice::best($lines, [0], [$this->rule(2, 'fixed', 5000000000000100)], '');
        self::assertSame(999999999999900, NetPrice::slice($price->data['scenarios'][0]['units'][0], 0, 2));
        $this->expectException(HttpException::class);
        NetPrice::best($lines, [4000000000000000], [], '');
    }
}
