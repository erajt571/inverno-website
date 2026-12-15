<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\BasketLine;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use App\Pricing\Advanced\Workload;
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
            $line['product_id'] = (int) $e->product_id;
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
    public static function display(object $r, bool $studio = false): array
    {
        $data = self::data($r);
        if (($r->pricing_version ?? null) === AdvancedPrice::VERSION) {
            return $studio ? AdvancedPrice::studioScenarios($data) : AdvancedPrice::customerScenarios($data);
        }

        return $data['scenarios'] ?? [];
    }

    /** @return NetPrice|list<array<string,mixed>> */
    public static function displayPrice(NetPrice|AdvancedPrice $price, bool $studio = false): NetPrice|array
    {
        if ($price instanceof AdvancedPrice) {
            return $studio ? AdvancedPrice::studioScenarios($price->data) : AdvancedPrice::customerScenarios($price->data);
        }

        return $price;
    }

    /** @return list<int> */
    public static function grossFees(object $r): array
    {
        $data = self::data($r);
        $fees = array_column($data['scenarios'] ?? [], 'gross_fee');

        return $fees ?: ($r->delivery_agreed ? [(int) $r->fee_max] : [(int) $r->fee_min, (int) $r->fee_max]);
    }

    /**
     * Unique sorted campaign IDs selected on a sealed revision.
     * Pass $scenario = 0 for the confirmed/primary scenario, or null for union across scenarios.
     *
     * @return list<int>
     */
    public static function selectedCampaigns(object $r, ?int $scenario = 0): array
    {
        $data = self::data($r);
        if ($data === []) {
            return [];
        }
        if (($r->pricing_version ?? null) === AdvancedPrice::VERSION) {
            if ($scenario !== null) {
                return array_map('intval', $data['scenarios'][$scenario]['campaigns'] ?? []);
            }
            $ids = [];
            foreach ($data['scenarios'] ?? [] as $scen) {
                foreach ($scen['campaigns'] ?? [] as $cid) {
                    $ids[(int) $cid] = true;
                }
            }
            $unique = array_keys($ids);
            sort($unique, SORT_NUMERIC);

            return $unique;
        }
        if ($scenario !== null) {
            $cid = $data['scenarios'][$scenario]['campaign'] ?? null;

            return $cid === null ? [] : [(int) $cid];
        }
        $ids = [];
        foreach ($data['scenarios'] ?? [] as $scen) {
            if (isset($scen['campaign'])) {
                $ids[(int) $scen['campaign']] = true;
            }
        }
        $unique = array_keys($ids);
        sort($unique, SORT_NUMERIC);

        return $unique;
    }

    /** @return list<int> */
    public static function priceCampaigns(NetPrice|AdvancedPrice $price, int $scenario = 0): array
    {
        if ($price instanceof AdvancedPrice) {
            return $price->selectedCampaigns($scenario);
        }
        $cid = $price->data['scenarios'][$scenario]['campaign'] ?? null;

        return $cid === null ? [] : [(int) $cid];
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

    /**
     * Load immutable published RuleDefinitions and verify canonical non-null compatibility snapshot
     * binding (M1) for a persisted bdt-net-v3 pricing document.
     *
     * @param  array<string,mixed>  $data
     * @return array{list<RuleDefinition>, Compatibility, int, array<int,int>}
     */
    public static function advancedRulesAndCompatibility(array $data): array
    {
        $applicable = $data['applicable'] ?? null;
        $compatData = $data['compatibility'] ?? null;
        abort_unless(is_array($applicable) && array_is_list($applicable)
            && is_array($compatData) && array_keys($compatData) === ['version', 'pairs'], 409, 'Check pricing seal');

        $ruleDefs = [];
        $applicableMap = [];
        foreach ($applicable as $entry) {
            abort_unless(is_array($entry) && is_int($entry['campaign'] ?? null) && is_int($entry['version'] ?? null), 409, 'Check offer history');
            $campaign = $entry['campaign'];
            $version = $entry['version'];
            $row = DB::table('offer_versions')->where(compact('campaign', 'version'))->where('state', 'published')->first();
            abort_unless($row !== null, 409, 'Check offer history');
            // Re-evaluate the sealed assignment, never today's publication window.
            $raw = ['start' => null, 'end' => null] + Offers::rule($row);
            try {
                $ruleDefs[] = RuleDefinition::fromArray($raw);
            } catch (PricingException) {
                abort(409, 'Check offer history');
            }
            $applicableMap[$campaign] = $version;
        }

        $compatVersion = $compatData['version'];
        $storedPairs = $compatData['pairs'];
        abort_unless(is_array($storedPairs) && array_is_list($storedPairs), 409, 'Check offer compatibility history');
        // M1: persisted bdt-net-v3 documents must anchor to a non-null authoritative offer_compatibilities snapshot.
        abort_unless(is_int($compatVersion) && $compatVersion > 0, 409, 'Check offer compatibility history');

        $snap = Offers::compatibilitySnapshot($compatVersion);
        $snapRules = json_decode($snap->rules, true, flags: JSON_THROW_ON_ERROR);
        $snapPairs = json_decode($snap->pairs, true, flags: JSON_THROW_ON_ERROR);
        $snapMap = [];
        foreach ($snapRules as $entry) {
            $snapMap[(int) $entry['campaign']] = (int) $entry['version'];
        }
        foreach ($applicableMap as $cid => $ver) {
            abort_unless(($snapMap[$cid] ?? null) === $ver, 409, 'Check offer compatibility binding');
        }
        $inducedPairs = [];
        foreach ($snapPairs as $pair) {
            if (isset($applicableMap[$pair[0]], $applicableMap[$pair[1]])) {
                $inducedPairs[] = [(int) $pair[0], (int) $pair[1]];
            }
        }
        usort($inducedPairs, static fn (array $a, array $b): int => $a <=> $b);
        abort_unless($inducedPairs === $storedPairs, 409, 'Check offer compatibility pairs');

        try {
            $compat = $inducedPairs === [] ? Compatibility::none($ruleDefs) : Compatibility::fromPairs($inducedPairs, $ruleDefs);
            Workload::assertValid($ruleDefs, $compat);
        } catch (PricingException) {
            abort(409, 'Check offer compatibility workload');
        }

        return [$ruleDefs, $compat, $compatVersion, $applicableMap];
    }

    /** @param list<array<string,mixed>> $lines
     * @return array<string,mixed> */
    public static function replay(object $r, array $lines): array
    {
        if (($r->pricing_version ?? null) === AdvancedPrice::VERSION) {
            return self::replayAdvanced($r, $lines);
        }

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

    /** @param list<array<string,mixed>> $lines
     * @return array<string,mixed> */
    private static function replayAdvanced(object $r, array $lines): array
    {
        $data = self::data($r);
        $scoped = self::scope($lines);
        try {
            $basketLines = BasketLine::normalizeAll($scoped)['lines'];
            AdvancedPrice::verify($data, $basketLines);
        } catch (PricingException) {
            abort(409, 'Check pricing seal');
        }

        [$ruleDefs, $compat, $compatVersion, $applicableMap] = self::advancedRulesAndCompatibility($data);
        $availability = array_fill_keys(array_keys($applicableMap), true);
        try {
            $price = AdvancedEvaluator::evaluate(
                $scoped,
                array_column($data['scenarios'], 'gross_fee'),
                $ruleDefs,
                $compat,
                '',
                $data['coupon'],
                $availability,
                $compatVersion,
            );
        } catch (PricingException) {
            abort(409, 'Check pricing seal');
        }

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
            foreach ($scenario['lines'] as $line) {
                $parts[$ids[$line['sku']][$line['edition']]] = AdvancedPrice::sliceLine($line, 0, $line['qty']);
            }
            $net[] = ['lines' => $parts, 'delivery' => $scenario['fee']];
        }

        return ['version' => 3, 'seal' => hash('sha256', $r->pricing), 'scenarios' => $net];
    }

    /** @param list<array<string,mixed>> $old
     * @param list<array<string,mixed>> $lines
     * @param list<int> $fees
     * @param array<string,mixed> $input */
    public static function amend(object $order, object $r, array $old, array $lines, array $fees, array $input): NetPrice|AdvancedPrice
    {
        return self::amendWithBasis($order, $r, $old, $lines, $fees, $input)['price'];
    }

    /**
     * Evaluate a pre-dispatch amendment and return both the authoritative price and an explicit
     * Studio presentation contract (L2) describing whether existing agreed promotions were preserved
     * while unrelated additions were priced at gross, or whether live recalculation applied.
     *
     * @param  list<array<string,mixed>>  $old
     * @param  list<array<string,mixed>>  $lines
     * @param  list<int>  $fees
     * @param  array<string,mixed>  $input
     * @return array{
     *     price: NetPrice|AdvancedPrice,
     *     basis: array{
     *         mode: string,
     *         explicit_reprice_available: bool,
     *         preserved_campaigns: list<int>,
     *         unpriced_added_skus: list<int>
     *     }
     * }
     */
    public static function amendWithBasis(object $order, object $r, array $old, array $lines, array $fees, array $input): array
    {
        if (($r->pricing_version ?? null) === AdvancedPrice::VERSION) {
            return self::amendAdvanced($order, $r, $old, $lines, $fees, $input);
        }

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
            return [
                'price' => NetPrice::best($new, $fees, [], ''),
                'basis' => [
                    'mode' => 'gross',
                    'explicit_reprice_available' => false,
                    'preserved_campaigns' => [],
                    'unpriced_added_skus' => [],
                ],
            ];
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
                    return [
                        'price' => NetPrice::best($new, $fees, $rules, '', $coupon),
                        'basis' => [
                            'mode' => 'preserved_sealed',
                            'explicit_reprice_available' => false,
                            'preserved_campaigns' => self::selectedCampaigns($r, null),
                            'unpriced_added_skus' => [],
                        ],
                    ];
                }
                // Keep both possible winners of a pending estimate when an
                // unrelated piece changes. Never revive an expired losing rule.
                $retained = array_values(array_filter($rules, fn ($rule) => in_array($rule['campaign'], $winners, true)));
                if ($retained) {
                    $retainedIds = array_values(array_unique(array_map(static fn (array $rule): int => (int) $rule['campaign'], $retained)));
                    sort($retainedIds, SORT_NUMERIC);

                    return [
                        'price' => NetPrice::best($new, $fees, $retained, '', $coupon),
                        'basis' => [
                            'mode' => 'preserved_winners',
                            'explicit_reprice_available' => false,
                            'preserved_campaigns' => $retainedIds,
                            'unpriced_added_skus' => self::addedSkus($old, $lines),
                        ],
                    ];
                }
            }
        }

        return [
            'price' => self::evaluateLive($new, $fees, $held === null ? [] : [(int) $held], $coupon),
            'basis' => [
                'mode' => 'live_reprice',
                'explicit_reprice_available' => false,
                'preserved_campaigns' => [],
                'unpriced_added_skus' => [],
            ],
        ];
    }

    /**
     * Material amendment handler for bdt-net-v3 revisions.
     * Preserves unaffected agreed allocations and entitlements, recalculates only genuinely affected
     * pricing, and fails closed if promotion relationships prevent a safe partial recalculation
     * without explicit repricing agreement.
     *
     * L2 presentation contract: adding an unrelated line preserves existing agreed winning promotions
     * while pricing the newly added line at gross (`mode = 'preserved_winners'`,
     * `explicit_reprice_available = true`) unless the owner and customer explicitly agree to live
     * recalculation (`reprice = true` + renewed customer agreement).
     *
     * @param  list<array<string,mixed>>  $old
     * @param  list<array<string,mixed>>  $lines
     * @param  list<int>  $fees
     * @param  array<string,mixed>  $input
     * @return array{
     *     price: NetPrice|AdvancedPrice,
     *     basis: array{
     *         mode: string,
     *         explicit_reprice_available: bool,
     *         preserved_campaigns: list<int>,
     *         unpriced_added_skus: list<int>
     *     }
     * }
     */
    private static function amendAdvanced(object $order, object $r, array $old, array $lines, array $fees, array $input): array
    {
        $data = self::data($r);
        $oldFees = array_column($data['scenarios'], 'gross_fee');
        $selected0 = self::selectedCampaigns($r, 0);
        $held = $order->status === 'pending' ? [] : $selected0;
        $coupon = $data['coupon'] ?? null;
        $before = self::scope($old);
        $new = self::scope($lines);
        $changedCoupon = array_key_exists('coupon', $input) && ($coupon = Rule::coupon($input['coupon'])) !== ($data['coupon'] ?? null);
        $reprice = $input['reprice'] ?? false;
        abort_unless(is_bool($reprice), 422);

        $sameItemsAndFees = $old === $lines && array_diff($fees, $oldFees) === [];
        if ($reprice) {
            $capacityExhausted = $order->status === 'pending' && $r->delivery_agreed
                && $selected0 !== [] && Offers::anyFull($selected0);
            abort_unless($capacityExhausted || ! $sameItemsAndFees || $changedCoupon, 409, 'Keep agreed offer');
        }

        [$applicableDefs, $applicableCompat, $compatVersion, $applicableMap] = self::advancedRulesAndCompatibility($data);
        $beforeBasket = BasketLine::normalizeAll($before)['lines'];
        $newBasket = BasketLine::normalizeAll($new)['lines'];

        if (! $changedCoupon && ! $reprice) {
            if ($sameItemsAndFees) {
                // Unchanged basket & fee subset (including resolving Zone::Unknown to Inside/Outside):
                // re-evaluate against the exact immutable sealed rules and compatibility snapshot.
                return [
                    'price' => AdvancedEvaluator::evaluate(
                        $new,
                        $fees,
                        $applicableDefs,
                        $applicableCompat,
                        '',
                        $coupon,
                        array_fill_keys(array_keys($applicableMap), true),
                        $compatVersion,
                    ),
                    'basis' => [
                        'mode' => 'preserved_sealed',
                        'explicit_reprice_available' => false,
                        'preserved_campaigns' => self::selectedCampaigns($r, null),
                        'unpriced_added_skus' => [],
                    ],
                ];
            }

            $winnerIds = self::selectedCampaigns($r, null);
            $touchedWinners = [];
            $untouchedWinners = [];
            foreach ($applicableDefs as $def) {
                if (! in_array($def->campaign, $winnerIds, true)) {
                    continue;
                }
                if (self::ruleTouched($def, $beforeBasket, $newBasket, $oldFees, $fees)) {
                    $touchedWinners[] = $def;
                } else {
                    $untouchedWinners[] = $def;
                }
            }

            if ($winnerIds !== [] && $touchedWinners === []) {
                // No agreed winning rule was touched by the edit: preserve all agreed winning rules
                // and their immutable compatibility binding without reviving expired losing rules.
                // Any unrelated added lines are priced at gross unless explicit reprice=true is agreed.
                $retainedIds = array_map(static fn (RuleDefinition $d): int => $d->campaign, $untouchedWinners);
                sort($retainedIds, SORT_NUMERIC);
                $retainedSet = array_fill_keys($retainedIds, true);
                $retainedPairs = array_values(array_filter(
                    $data['compatibility']['pairs'],
                    static fn (array $p): bool => isset($retainedSet[$p[0]], $retainedSet[$p[1]]),
                ));
                $retainedCompat = $retainedPairs === []
                    ? Compatibility::none($untouchedWinners)
                    : Compatibility::fromPairs($retainedPairs, $untouchedWinners);
                $addedSkus = self::addedSkus($old, $lines);

                return [
                    'price' => AdvancedEvaluator::evaluate(
                        $new,
                        $fees,
                        $untouchedWinners,
                        $retainedCompat,
                        '',
                        $coupon,
                        $retainedSet,
                        $compatVersion,
                    ),
                    'basis' => [
                        'mode' => 'preserved_winners',
                        'explicit_reprice_available' => $addedSkus !== [] || array_diff($fees, $oldFees) !== [],
                        'preserved_campaigns' => $retainedIds,
                        'unpriced_added_skus' => $addedSkus,
                    ],
                ];
            }

            if ($untouchedWinners !== [] && $touchedWinners !== []) {
                // Partial edit: attempt safe live recalculation and verify every untouched winner's
                // agreed unit allocations and discounts are preserved identically; otherwise fail closed.
                $candidate = self::evaluateLive($new, $fees, $held, $coupon);
                if (self::preservesUntouchedWinners($data, $newBasket, $fees, $untouchedWinners, $candidate)) {
                    $untouchedIds = array_map(static fn (RuleDefinition $d): int => $d->campaign, $untouchedWinners);
                    sort($untouchedIds, SORT_NUMERIC);

                    return [
                        'price' => $candidate,
                        'basis' => [
                            'mode' => 'partial_recalculation',
                            'explicit_reprice_available' => false,
                            'preserved_campaigns' => $untouchedIds,
                            'unpriced_added_skus' => [],
                        ],
                    ];
                }
                abort(409, 'Promotion relationship prevents partial recalculation. Explicit repricing agreement required.');
            }
        }

        return [
            'price' => self::evaluateLive($new, $fees, $held, $coupon),
            'basis' => [
                'mode' => 'live_reprice',
                'explicit_reprice_available' => false,
                'preserved_campaigns' => [],
                'unpriced_added_skus' => [],
            ],
        ];
    }

    /**
     * Sorted unique SKU IDs whose quantity increased or was newly introduced in the edited basket.
     *
     * @param  list<array<string,mixed>>  $old
     * @param  list<array<string,mixed>>  $new
     * @return list<int>
     */
    private static function addedSkus(array $old, array $new): array
    {
        $oldQty = [];
        foreach ($old as $line) {
            $sku = (int) $line['sku_id'];
            $oldQty[$sku] = ($oldQty[$sku] ?? 0) + (int) $line['quantity'];
        }
        $newQty = [];
        foreach ($new as $line) {
            $sku = (int) $line['sku_id'];
            $newQty[$sku] = ($newQty[$sku] ?? 0) + (int) $line['quantity'];
        }
        $added = [];
        foreach ($newQty as $sku => $qty) {
            if ($qty > ($oldQty[$sku] ?? 0)) {
                $added[] = $sku;
            }
        }
        sort($added, SORT_NUMERIC);

        return $added;
    }

    /**
     * Evaluate live active rules inside a locked transaction using authoritative availability.
     * Emits bdt-net-v2 when active rules are simple-only with empty compatibility pairs;
     * emits bdt-net-v3 when advanced rules or compatibility pairs are active (fail-closed if disabled).
     *
     * @param  list<array<string,mixed>>  $scopedLines
     * @param  list<int>  $fees
     * @param  list<int>  $held
     */
    public static function evaluateLive(array $scopedLines, array $fees, array $held, ?string $coupon): NetPrice|AdvancedPrice
    {
        $active = Offers::activeSet($held);
        $now = now('UTC')->toDateTimeString();
        if ($active['is_advanced']) {
            abort_unless(Offers::advancedEnabled(), 409, 'Advanced promotions unavailable');

            return AdvancedEvaluator::evaluate(
                $scopedLines,
                $fees,
                $active['rules'],
                $active['compatibility'],
                $now,
                $coupon,
                $active['availability'],
                $active['compatibility_version'],
            );
        }

        return NetPrice::best($scopedLines, $fees, $active['simple_rules'], $now, $coupon);
    }

    /**
     * Determine whether an edit touched a winning rule's relevant lines or delivery fee.
     *
     * @param  list<BasketLine>  $before
     * @param  list<BasketLine>  $after
     * @param  list<int>  $oldFees
     * @param  list<int>  $newFees
     */
    private static function ruleTouched(RuleDefinition $rule, array $before, array $after, array $oldFees, array $newFees): bool
    {
        if ($rule->isDelivery() && array_diff($newFees, $oldFees) !== []) {
            return true;
        }
        $relevant = static function (array $rows) use ($rule): array {
            $out = [];
            foreach ($rows as $line) {
                if ($rule->qualifier->matches($line) || $rule->reward->matches($line)) {
                    $out[] = [
                        'sku_id' => $line->skuId,
                        'edition_id' => $line->editionId,
                        'quantity' => $line->quantity,
                        'unit_price' => $line->unitPrice,
                        'line_total' => $line->lineTotal,
                    ];
                }
            }

            return $out;
        };

        return $relevant($before) !== $relevant($after);
    }

    /**
     * Verify a live recalculation preserved every untouched winning rule's exact agreed version,
     * discount share, and line-level ordinal segments without silent loss or reattribution.
     *
     * @param  array<string,mixed>  $originalData
     * @param  list<BasketLine>  $newBasket
     * @param  list<int>  $newFees
     * @param  list<RuleDefinition>  $untouchedWinners
     */
    private static function preservesUntouchedWinners(
        array $originalData,
        array $newBasket,
        array $newFees,
        array $untouchedWinners,
        NetPrice|AdvancedPrice $candidate,
    ): bool {
        if (! $candidate instanceof AdvancedPrice) {
            return false;
        }

        $origScenariosByFee = [];
        foreach ($originalData['scenarios'] as $scen) {
            $origScenariosByFee[$scen['gross_fee']] = $scen;
        }

        foreach ($newFees as $sIdx => $fee) {
            $origScen = $origScenariosByFee[$fee] ?? $originalData['scenarios'][0];
            $candScen = $candidate->data['scenarios'][$sIdx] ?? null;
            if (! is_array($candScen)) {
                return false;
            }
            $origSelected = [];
            foreach ($origScen['selected'] as $sel) {
                $origSelected[$sel['campaign']] = $sel;
            }
            $candSelected = [];
            foreach ($candScen['selected'] as $sel) {
                $candSelected[$sel['campaign']] = $sel;
            }
            $origLines = [];
            foreach ($origScen['lines'] as $l) {
                $origLines[$l['sku'].':'.$l['edition']] = $l;
            }
            $candLines = [];
            foreach ($candScen['lines'] as $l) {
                $candLines[$l['sku'].':'.$l['edition']] = $l;
            }

            foreach ($untouchedWinners as $rule) {
                $cid = $rule->campaign;
                if (! isset($origSelected[$cid])) {
                    continue;
                }
                $oSel = $origSelected[$cid];
                $cSel = $candSelected[$cid] ?? null;
                if ($cSel === null
                    || $cSel['version'] !== $oSel['version']
                    || $cSel['discount'] !== $oSel['discount']
                    || $cSel['exact_benefit_bps'] !== $oSel['exact_benefit_bps']
                    || $cSel['qualifier_units'] !== $oSel['qualifier_units']
                    || $cSel['reward_units'] !== $oSel['reward_units']) {
                    return false;
                }
                if ($rule->isMerchandise()) {
                    foreach ($newBasket as $line) {
                        if (! $rule->qualifier->matches($line) && ! $rule->reward->matches($line)) {
                            continue;
                        }
                        $key = $line->skuId.':'.$line->editionId;
                        if (! isset($origLines[$key], $candLines[$key])) {
                            return false;
                        }
                        if ($origLines[$key]['segments'] !== $candLines[$key]['segments']
                            || $origLines[$key]['net'] !== $candLines[$key]['net']) {
                            return false;
                        }
                    }
                }
            }
        }

        return true;
    }
}
