<?php

declare(strict_types=1);

namespace App\Pricing;

use Illuminate\Support\Facades\DB;

final class Agreement
{
    // Read membership only from each signed edition. A product's current
    // publication or a renamed collection cannot move an agreed unit.
    /** @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>> */
    public static function scope(array $lines): array
    {
        $editions = DB::table('editions')->whereIn('id', array_column($lines, 'edition_id'))
            ->get(['id', 'product_id', 'content'])->keyBy('id');
        foreach ($lines as &$line) {
            $e = $editions[$line['edition_id']] ?? abort(409, 'Check edition');
            $line['product_id'] = $e->product_id;
            $line['collection'] = json_decode($e->content, true, flags: JSON_THROW_ON_ERROR)['collection'] ?? null;
        }

        return $lines;
    }

    /** @return array<string,mixed> */
    public static function data(object $r): array
    {
        return isset($r->pricing) ? json_decode($r->pricing, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    /** @return list<array<string,mixed>> */
    public static function display(object $r): array
    {
        return self::data($r)['scenarios'] ?? [];
    }

    /** @param array<string,mixed> $data
     * @return list<array<string,mixed>> */
    private static function rules(array $data): array
    {
        $rules = [];
        foreach ($data['applicable'] as $campaign => $version) {
            $rule = DB::table('offer_versions')->where(compact('campaign', 'version'))->where('state', 'published')->first();
            abort_unless($rule !== null, 409, 'Check offer history');
            // Re-evaluate the sealed assignment, never today's publication window.
            $rules[] = ['start' => null, 'end' => null] + Offers::rule($rule);
        }

        return $rules;
    }

    /** @param list<array<string,mixed>> $lines
     * @return array<string,mixed> */
    public static function replay(object $r, array $lines): array
    {
        $data = self::data($r);
        $price = NetPrice::best(self::scope($lines), array_column($data['scenarios'], 'gross_fee'), self::rules($data), '', $data['coupon']);
        abort_unless($price->encode() === $r->pricing && count($price->fees()) === ($r->delivery_agreed ? 1 : 2), 409, 'Check pricing seal');
        foreach ($price->totals() as $key => $value) {
            abort_unless($value === $r->$key, 409, 'Check pricing totals');
        }
        $ids = [];
        foreach ($lines as $line) {
            $ids[$line['sku_id']][$line['edition_id']] = $line['id'];
        }
        $net = [];
        foreach ($data['scenarios'] as $scenario) {
            $parts = [];
            foreach ($scenario['units'] as $unit) {
                $parts[$ids[$unit['sku']][$unit['edition']]] = NetPrice::slice($unit, 0, $unit['qty']);
            }
            $net[] = ['lines' => $parts, 'delivery' => $scenario['fee']];
        }

        return ['version' => 2, 'seal' => hash('sha256', $r->pricing), 'scenarios' => $net];
    }

    /** @param list<array<string,mixed>> $old
     * @param list<array<string,mixed>> $lines
     * @param list<int> $fees
     * @param array<string,mixed> $input */
    public static function amend(object $order, object $r, array $old, array $lines, array $fees, array $input): NetPrice
    {
        $data = self::data($r);
        $oldFees = $data ? array_column($data['scenarios'], 'gross_fee') : [$r->fee_min, $r->fee_max];
        $held = $order->status === 'pending' ? null : ($data['scenarios'][0]['campaign'] ?? null);
        $coupon = $data['coupon'] ?? null;
        $new = self::scope($lines);
        $changedCoupon = array_key_exists('coupon', $input) && ($coupon = Rule::coupon($input['coupon'])) !== ($data['coupon'] ?? null);
        $reprice = $input['reprice'] ?? false;
        abort_unless(is_bool($reprice), 422);
        if ($reprice) {
            abort_unless($order->status === 'pending' && $r->delivery_agreed && isset($data['scenarios'][0]['campaign'])
                && Offers::full($data['scenarios'][0]['campaign']), 409, 'Keep agreed offer');
        }
        $keep = ! $changedCoupon && ! $reprice;
        if ($keep && ! $data && $old === $lines && ! array_diff($fees, $oldFees)) {
            return NetPrice::best($new, $fees, [], '');
        }
        if ($keep && $data) {
            $before = self::scope($old);
            $rules = self::rules($data);
            $winners = array_column($data['scenarios'], 'campaign');
            foreach ($rules as $rule) {
                if (! in_array($rule['campaign'], $winners, true)) {
                    continue;
                }
                $eligible = fn ($rows) => array_values(array_filter($rows, fn ($line) => Rule::includes($rule, $line)));
                if ($eligible($before) !== $eligible($new) || ($rule['type'] === 'delivery' && array_diff($fees, $oldFees))) {
                    $keep = false;
                }
            }
            if ($keep && ($old === $lines || $rules)) {
                if ($old === $lines && ! array_diff($fees, $oldFees)) {
                    return NetPrice::best($new, $fees, $rules, '', $coupon);
                }
                // Keep both possible winners of a pending estimate when an
                // unrelated piece changes. Never revive an expired losing rule.
                $retained = array_values(array_filter($rules, fn ($rule) => in_array($rule['campaign'], $winners, true)));
                if ($retained) {
                    return NetPrice::best($new, $fees, $retained, '', $coupon);
                }
            }
        }

        return NetPrice::best($new, $fees, Offers::active($held), now('UTC')->toDateTimeString(), $coupon);
    }
}
