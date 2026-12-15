<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\ExactMath;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\OverrideRequest;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use App\Pricing\Advanced\Workload;

/**
 * Canonical D4 safeguarded retained-basket merchandise evaluator for shipped bdt-net-v3 orders.
 *
 * Uses ONLY immutable order lines, signed editions, sealed winning merchandise offer versions
 * (with start=null, end=null), verified immutable compatibility snapshot, and sealed coupon.
 * Never consults current catalogue prices, never introduces new live campaigns, never mutates
 * D2 redemption capacity, and bounds retained merchandise liability at current agreed liability
 * so no automatic discount clawback or extra customer debt is ever silently imposed.
 */
final readonly class RetainedPricing
{
    public const ADJUSTMENT_VERSION = 1;

    /**
     * @param  array<int, array<string, mixed>>  $scopedLines  Keyed by order_lines.id
     * @param  array<int, array<string, mixed>>  $originalLineDocs  Keyed by order_lines.id
     * @param  list<RuleDefinition>  $winningMerchRules
     * @param  array<int, bool>  $winningAvail
     * @param  list<array{campaign: int, version: int, type: string}>  $sealedWinningSummary
     */
    private function __construct(
        private array $scopedLines,
        private array $originalLineDocs,
        private array $winningMerchRules,
        private Compatibility $winningCompat,
        private array $winningAvail,
        private ?int $compatVersion,
        private ?string $sealedCoupon,
        private int $originalMerchandise,
        private array $sealedWinningSummary,
    ) {}

    /**
     * Build a RetainedPricing evaluator for a shipped bdt-net-v3 or alternative bdt-net-v4 revision
     * with winning merchandise offers.
     *
     * Returns null for bdt-whole-v1, bdt-net-v2, discretionary bdt-net-v4 overrides (which use
     * original allocated net amounts without fictional campaign recalculation), or revisions without
     * winning merchandise campaigns. For alternative bdt-net-v4 overrides, uses ONLY the actual
     * selected sealed campaign(s), never discarded automatic winners.
     *
     * @param  array<int, object>  $shippedLines  Keyed by order_lines.id
     */
    public static function fromRevision(object $revision, array $shippedLines): ?self
    {
        $version = $revision->pricing_version ?? null;
        if (! in_array($version, [AdvancedPrice::VERSION, OverridePrice::VERSION, PreservedOverridePrice::VERSION], true)) {
            return null;
        }
        $data = Agreement::data($revision);
        $isOverrideVersion = in_array($version, [OverridePrice::VERSION, PreservedOverridePrice::VERSION], true);
        if ($isOverrideVersion && ($data['selection_mode'] ?? null) === OverrideRequest::MODE_DISCRETIONARY) {
            return null;
        }
        $scenario = $data['scenarios'][0] ?? null;
        if (! is_array($scenario)) {
            abort(409, 'Check pricing seal');
        }

        $winningMerchSelected = [];
        foreach ($scenario['selected'] ?? [] as $sel) {
            if (($sel['scope'] ?? null) === 'merchandise') {
                $winningMerchSelected[(int) $sel['campaign']] = $sel;
            }
        }
        if ($winningMerchSelected === []) {
            return null;
        }

        [$applicableDefs, , $compatVersion] = Agreement::advancedRulesAndCompatibility(
            $data,
            allowNullCompatForOverride: $isOverrideVersion,
        );

        $defByCampaign = [];
        foreach ($applicableDefs as $def) {
            $defByCampaign[$def->campaign] = $def;
        }

        $winningRules = [];
        $winningSummary = [];
        foreach ($winningMerchSelected as $cid => $sel) {
            $def = $defByCampaign[$cid] ?? null;
            abort_unless($def !== null && $def->version === (int) $sel['version'], 409, 'Check offer history');
            $winningRules[] = $def;
            $winningSummary[] = [
                'campaign' => $def->campaign,
                'version' => $def->version,
                'type' => $def->type,
            ];
        }
        usort($winningSummary, static fn (array $a, array $b): int => $a['campaign'] <=> $b['campaign']);

        $winningAvail = array_fill_keys(array_keys($winningMerchSelected), true);
        $inducedPairs = [];
        foreach ($data['compatibility']['pairs'] ?? [] as $pair) {
            if (isset($winningAvail[(int) $pair[0]], $winningAvail[(int) $pair[1]])) {
                $inducedPairs[] = [(int) $pair[0], (int) $pair[1]];
            }
        }
        usort($inducedPairs, static fn (array $a, array $b): int => $a <=> $b);

        try {
            $winningCompat = $inducedPairs === []
                ? Compatibility::none($winningRules)
                : Compatibility::fromPairs($inducedPairs, $winningRules);
            Workload::assertValid($winningRules, $winningCompat);
        } catch (PricingException) {
            abort(409, 'Check offer compatibility workload');
        }

        $rawLines = [];
        foreach ($shippedLines as $lineId => $line) {
            $unitPrice = isset($line->unit_price)
                ? (int) $line->unit_price
                : intdiv((int) $line->line_total, (int) $line->quantity);
            $rawLines[] = [
                'id' => (int) $lineId,
                'sku_id' => (int) $line->sku_id,
                'edition_id' => (int) $line->edition_id,
                'quantity' => (int) $line->quantity,
                'unit_price' => $unitPrice,
                'line_total' => (int) $line->line_total,
            ];
        }
        $scopedList = Agreement::scope($rawLines);
        $scopedLines = [];
        foreach ($scopedList as $scoped) {
            $scopedLines[(int) $scoped['id']] = $scoped;
        }

        $docBySkuEd = [];
        foreach ($scenario['lines'] ?? [] as $docLine) {
            $docBySkuEd[(int) $docLine['sku'].':'.(int) $docLine['edition']] = $docLine;
        }
        $originalLineDocs = [];
        foreach ($scopedLines as $lineId => $scoped) {
            $key = $scoped['sku_id'].':'.$scoped['edition_id'];
            $originalLineDocs[$lineId] = $docBySkuEd[$key] ?? abort(409, 'Check unit history');
        }

        return new self(
            scopedLines: $scopedLines,
            originalLineDocs: $originalLineDocs,
            winningMerchRules: $winningRules,
            winningCompat: $winningCompat,
            winningAvail: $winningAvail,
            compatVersion: $compatVersion,
            sealedCoupon: $data['coupon'] ?? null,
            originalMerchandise: (int) $scenario['net'],
            sealedWinningSummary: $winningSummary,
        );
    }

    public function originalMerchandise(): int
    {
        return $this->originalMerchandise;
    }

    /** @return list<array{campaign: int, version: int, type: string}> */
    public function sealedWinningSummary(): array
    {
        return $this->sealedWinningSummary;
    }

    /**
     * Expand original sealed scenario line segments into 0-based ordinal unit maps.
     *
     * @return array{
     *     nets: array<int, array<int, int>>,
     *     details: array<int, array<int, array<string, mixed>>>
     * }
     */
    public function originalUnitMaps(): array
    {
        $nets = [];
        $details = [];
        foreach ($this->originalLineDocs as $lineId => $docLine) {
            [$uNets, $uDetails] = self::expandLineSegments($docLine);
            $nets[$lineId] = $uNets;
            $details[$lineId] = $uDetails;
        }

        return ['nets' => $nets, 'details' => $details];
    }

    /**
     * Compute the safeguarded retained-basket merchandise price for retained quantities,
     * bounded above by $liabilityCap (original agreed merchandise for partial acceptance,
     * or current remaining merchandise liability for voluntary partial returns).
     *
     * @param  array<int, int>  $retainedQuantities  Map of order_lines.id => retained qty (>= 0)
     * @return array{
     *     gross_retained: int,
     *     discount_retained: int,
     *     raw_retained_merchandise: int,
     *     retained_merchandise: int,
     *     would_increase_liability: bool,
     *     liability_increase_suppressed: int,
     *     line_nets: array<int, int>,
     *     line_unit_nets: array<int, list<int>>,
     *     line_unit_details: array<int, list<array<string, mixed>>>,
     *     sealed_winning_campaigns: list<array{campaign: int, version: int, type: string}>,
     *     retained_winning_campaigns: list<array{campaign: int, version: int, type: string, repetitions: int, discount: int}>
     * }
     */
    public function evaluate(array $retainedQuantities, int $liabilityCap): array
    {
        abort_unless($liabilityCap >= 0 && $liabilityCap % 100 === 0, 409, 'Check amount');

        $subsetRawLines = [];
        $lineIdBySkuEd = [];
        $totalRetainedUnits = 0;
        $isFullShipped = true;

        foreach ($this->scopedLines as $lineId => $scoped) {
            $qty = $retainedQuantities[$lineId] ?? 0;
            abort_unless($qty >= 0 && $qty <= $scoped['quantity'], 422, 'Check shipped quantities');
            if ($qty !== $scoped['quantity']) {
                $isFullShipped = false;
            }
            $totalRetainedUnits += $qty;
            if ($qty > 0) {
                $lineIdBySkuEd[$scoped['sku_id'].':'.$scoped['edition_id']] = $lineId;
                $subsetRawLines[] = [
                    'sku_id' => $scoped['sku_id'],
                    'edition_id' => $scoped['edition_id'],
                    'product_id' => $scoped['product_id'],
                    'collection' => $scoped['collection'],
                    'quantity' => $qty,
                    'unit_price' => $scoped['unit_price'],
                    'line_total' => ExactMath::checkedMul($qty, $scoped['unit_price']),
                ];
            }
        }

        $lineNets = array_fill_keys(array_keys($this->scopedLines), 0);
        $lineUnitNets = array_fill_keys(array_keys($this->scopedLines), []);
        $lineUnitDetails = array_fill_keys(array_keys($this->scopedLines), []);

        if ($totalRetainedUnits === 0) {
            return [
                'gross_retained' => 0,
                'discount_retained' => 0,
                'raw_retained_merchandise' => 0,
                'retained_merchandise' => 0,
                'would_increase_liability' => false,
                'liability_increase_suppressed' => 0,
                'line_nets' => $lineNets,
                'line_unit_nets' => $lineUnitNets,
                'line_unit_details' => $lineUnitDetails,
                'sealed_winning_campaigns' => $this->sealedWinningSummary,
                'retained_winning_campaigns' => [],
            ];
        }

        try {
            $price = AdvancedEvaluator::evaluate(
                $subsetRawLines,
                [0],
                $this->winningMerchRules,
                $this->winningCompat,
                '',
                $this->sealedCoupon,
                $this->winningAvail,
                $this->compatVersion,
            );
        } catch (PricingException) {
            abort(409, 'Check pricing seal');
        }

        $scen0 = $price->data['scenarios'][0];
        $grossRetained = (int) $price->data['gross'];
        $discountRetained = (int) $scen0['discount'];
        $rawRetained = (int) $scen0['net'];

        if ($isFullShipped) {
            abort_unless($rawRetained === $this->originalMerchandise, 409, 'Check pricing seal');
        }

        $wouldIncrease = $rawRetained > $liabilityCap;
        $suppressed = $wouldIncrease ? ($rawRetained - $liabilityCap) : 0;
        $boundedRetained = $wouldIncrease ? $liabilityCap : $rawRetained;

        // Ordered in canonical (sku_id ASC, edition_id ASC) from AdvancedEvaluator output.
        $canonicalLineIds = [];
        foreach ($scen0['lines'] as $docLine) {
            $key = (int) $docLine['sku'].':'.(int) $docLine['edition'];
            $lineId = $lineIdBySkuEd[$key] ?? abort(409, 'Check unit history');
            $canonicalLineIds[] = $lineId;
            [$uNets, $uDetails] = self::expandLineSegments($docLine);
            $lineUnitNets[$lineId] = $uNets;
            $lineUnitDetails[$lineId] = $uDetails;
            $lineNets[$lineId] = (int) $docLine['net'];
        }

        if ($wouldIncrease) {
            self::scaleUnitNetsToCap($canonicalLineIds, $lineUnitNets, $lineUnitDetails, $this->scopedLines, $rawRetained, $boundedRetained);
            foreach ($canonicalLineIds as $lineId) {
                $lineUnitNets[$lineId] = array_values($lineUnitNets[$lineId]);
                $lineUnitDetails[$lineId] = array_values($lineUnitDetails[$lineId]);
                $lineNets[$lineId] = array_sum($lineUnitNets[$lineId]);
            }
        }

        abort_unless(array_sum($lineNets) === $boundedRetained, 409, 'Check pricing totals');

        $retainedCampaigns = [];
        foreach ($scen0['selected'] as $sel) {
            $retainedCampaigns[] = [
                'campaign' => (int) $sel['campaign'],
                'version' => (int) $sel['version'],
                'type' => (string) $sel['type'],
                'repetitions' => (int) $sel['repetitions'],
                'discount' => (int) $sel['discount'],
            ];
        }

        return [
            'gross_retained' => $grossRetained,
            'discount_retained' => $discountRetained,
            'raw_retained_merchandise' => $rawRetained,
            'retained_merchandise' => $boundedRetained,
            'would_increase_liability' => $wouldIncrease,
            'liability_increase_suppressed' => $suppressed,
            'line_nets' => $lineNets,
            'line_unit_nets' => $lineUnitNets,
            'line_unit_details' => $lineUnitDetails,
            'sealed_winning_campaigns' => $this->sealedWinningSummary,
            'retained_winning_campaigns' => $retainedCampaigns,
        ];
    }

    /**
     * Deterministic whole-taka largest-remainder distribution across ordered integer keys.
     * Preserves exact sum === $totalPoisha with nonnegative whole-taka shares.
     *
     * @param  array<int, int>  $weights  Map of line_id => nonnegative integer weight
     * @return array<int, int>
     */
    public static function allocateWholeTaka(int $totalPoisha, array $weights): array
    {
        abort_unless($totalPoisha >= 0 && $totalPoisha % 100 === 0 && $weights !== [], 409, 'Check amount');
        ksort($weights, SORT_NUMERIC);
        $out = array_fill_keys(array_keys($weights), 0);
        if ($totalPoisha === 0) {
            return $out;
        }
        $totalTaka = intdiv($totalPoisha, 100);
        $weightSum = array_sum($weights);
        if ($weightSum <= 0) {
            $weights = array_fill_keys(array_keys($weights), 1);
            $weightSum = count($weights);
        }

        $remainders = [];
        $allocated = 0;
        foreach ($weights as $key => $weight) {
            if ($weight <= 0) {
                continue;
            }
            [$q, $rem] = ExactMath::mulDivMod($totalTaka, $weight, $weightSum);
            $out[$key] = $q;
            $allocated += $q;
            $remainders[] = ['key' => $key, 'rem' => $rem];
        }

        $left = $totalTaka - $allocated;
        usort($remainders, static fn (array $a, array $b): int => [$b['rem'], $a['key']] <=> [$a['rem'], $b['key']]);
        for ($i = 0; $i < $left; $i++) {
            $out[$remainders[$i]['key']]++;
        }

        foreach ($out as $key => $taka) {
            $out[$key] = $taka * 100;
        }
        abort_unless(array_sum($out) === $totalPoisha, 409, 'Check amount');

        return $out;
    }

    /**
     * Expand compact contiguous bdt-net-v3 segments of one line into 0-based unit nets & details.
     *
     * @param  array<string, mixed>  $docLine
     * @return array{list<int>, list<array<string, mixed>>}
     */
    public static function expandLineSegments(array $docLine): array
    {
        $nets = [];
        $details = [];
        foreach ($docLine['segments'] ?? [] as $seg) {
            for ($k = 0; $k < $seg['qty']; $k++) {
                $nets[] = (int) $seg['unit_net'];
                $details[] = [
                    'unit_net' => (int) $seg['unit_net'],
                    'unit_discount' => (int) $seg['unit_discount'],
                    'role' => (string) $seg['role'],
                    'campaign' => $seg['campaign'] === null ? null : (int) $seg['campaign'],
                    'version' => $seg['version'] === null ? null : (int) $seg['version'],
                ];
            }
        }

        return [$nets, $details];
    }

    /**
     * Compact 0-based ordinal unit details for a range [offset, offset + length) into CaseBook's
     * standard segment summary format (1-based `from`, `qty`, `unit_net`, `unit_discount`, `role`, `campaign`, `version`).
     *
     * @param  array<int, array<string, mixed>>  $unitDetailsMap  Keyed by 0-based accepted ordinal
     * @param  list<array{int, int}>  $ranges
     * @return list<array<string, mixed>>
     */
    public static function summarizeRanges(array $unitDetailsMap, array $ranges): array
    {
        $out = [];
        foreach ($ranges as [$offset, $length]) {
            $current = null;
            for ($ord = $offset; $ord < $offset + $length; $ord++) {
                $d = $unitDetailsMap[$ord] ?? abort(409, 'Check unit history');
                if ($current !== null
                    && $current['unit_net'] === $d['unit_net']
                    && $current['unit_discount'] === $d['unit_discount']
                    && $current['role'] === $d['role']
                    && $current['campaign'] === $d['campaign']
                    && $current['version'] === $d['version']) {
                    $current['qty']++;
                } else {
                    if ($current !== null) {
                        $out[] = $current;
                    }
                    $current = [
                        'from' => $ord + 1,
                        'qty' => 1,
                        'unit_net' => $d['unit_net'],
                        'unit_discount' => $d['unit_discount'],
                        'role' => $d['role'],
                        'campaign' => $d['campaign'],
                        'version' => $d['version'],
                    ];
                }
            }
            if ($current !== null) {
                $out[] = $current;
            }
        }

        return $out;
    }

    /**
     * Proportionally scale unit nets downward from $rawRetained to $boundedRetained (0 <= cap < raw)
     * in whole taka using exact 94-bit-safe largest remainder ordered by canonical (sku, edition, ordinal).
     * Guarantees 0 <= scaled_net <= raw_net <= unit_price and exact sum === $boundedRetained.
     *
     * @param  list<int>  $canonicalLineIds
     * @param  array<int, array<int, int>>  $lineUnitNets
     * @param  array<int, array<int, array<string, mixed>>>  $lineUnitDetails
     * @param  array<int, array<string, mixed>>  $scopedLines
     */
    private static function scaleUnitNetsToCap(
        array $canonicalLineIds,
        array &$lineUnitNets,
        array &$lineUnitDetails,
        array $scopedLines,
        int $rawRetained,
        int $boundedRetained,
    ): void {
        if ($boundedRetained === 0) {
            foreach ($canonicalLineIds as $lineId) {
                $up = (int) $scopedLines[$lineId]['unit_price'];
                foreach ($lineUnitNets[$lineId] as $idx => $_) {
                    $lineUnitNets[$lineId][$idx] = 0;
                    $lineUnitDetails[$lineId][$idx]['unit_net'] = 0;
                    $lineUnitDetails[$lineId][$idx]['unit_discount'] = $up;
                }
            }

            return;
        }

        $capTaka = intdiv($boundedRetained, 100);
        $rawTaka = intdiv($rawRetained, 100);
        $slots = [];
        $allocated = 0;
        $order = 0;

        foreach ($canonicalLineIds as $lineId) {
            foreach ($lineUnitNets[$lineId] as $idx => $uNet) {
                $uTaka = intdiv($uNet, 100);
                if ($uTaka === 0) {
                    $slots[] = ['line' => $lineId, 'idx' => $idx, 'taka' => 0, 'rem' => 0, 'ord' => $order++, 'max' => 0];

                    continue;
                }
                [$q, $rem] = ExactMath::mulDivMod($capTaka, $uTaka, $rawTaka);
                $slots[] = ['line' => $lineId, 'idx' => $idx, 'taka' => $q, 'rem' => $rem, 'ord' => $order++, 'max' => $uTaka];
                $allocated += $q;
            }
        }

        $left = $capTaka - $allocated;
        $ranked = $slots;
        usort($ranked, static fn (array $a, array $b): int => [$b['rem'], $a['ord']] <=> [$a['rem'], $b['ord']]);
        $bump = [];
        for ($i = 0; $i < $left; $i++) {
            $slot = $ranked[$i];
            abort_unless($slot['max'] >= $slot['taka'] + 1, 409, 'Check amount');
            $bump[$slot['ord']] = true;
        }

        $sumCheck = 0;
        foreach ($slots as $slot) {
            $lineId = $slot['line'];
            $idx = $slot['idx'];
            $taka = $slot['taka'] + (isset($bump[$slot['ord']]) ? 1 : 0);
            $poisha = $taka * 100;
            $up = (int) $scopedLines[$lineId]['unit_price'];
            abort_unless($poisha >= 0 && $poisha <= $up, 409, 'Check amount');
            $lineUnitNets[$lineId][$idx] = $poisha;
            $lineUnitDetails[$lineId][$idx]['unit_net'] = $poisha;
            $lineUnitDetails[$lineId][$idx]['unit_discount'] = $up - $poisha;
            $sumCheck += $poisha;
        }
        abort_unless($sumCheck === $boundedRetained, 409, 'Check amount');
    }
}
