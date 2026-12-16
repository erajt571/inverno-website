<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

use JsonSerializable;

// Canonical immutable pricing result for P4E1 (bdt-net-v3).
// Supports multiple selected campaign/rule versions, explicit qualifier and reward
// attribution, heterogeneous net unit prices via compact contiguous 1-based ordinal
// segments, separate delivery fee scenarios, and exact partial acceptance/return slicing.
final readonly class AdvancedPrice implements JsonSerializable
{
    public const VERSION = 'bdt-net-v3';

    /** @param array<string, mixed> $data */
    private function __construct(public array $data) {}

    /**
     * Construct and self-verify a canonical bdt-net-v3 result against normalized basket lines.
     *
     * @param  array<string, mixed>  $data
     * @param  list<BasketLine>  $lines
     */
    public static function fromData(array $data, array $lines): self
    {
        self::verify($data, $lines);

        return new self($data);
    }

    /**
     * Mechanically verify all structural, conservation, D1 rounding, D2 uniqueness,
     * nonnegativity, and segment contiguity invariants on a bdt-net-v3 document.
     *
     * @param  array<string, mixed>  $data
     * @param  list<BasketLine>  $lines
     */
    public static function verify(array $data, array $lines): void
    {
        if (($data['version'] ?? null) !== self::VERSION || ($data['currency'] ?? null) !== 'BDT') {
            throw PricingException::invariant('Unexpected pricing version or currency.');
        }

        $coupon = $data['coupon'] ?? null;
        if ($coupon !== null && (! is_string($coupon) || preg_match('/\A[0-9a-f]{64}\z/', $coupon) !== 1)) {
            throw PricingException::invariant('Invalid coupon digest in pricing result.');
        }

        $expectedGross = 0;
        foreach ($lines as $line) {
            $expectedGross = ExactMath::checkedAdd($expectedGross, $line->lineTotal);
        }
        if (($data['gross'] ?? null) !== $expectedGross) {
            throw PricingException::invariant('Gross subtotal mismatch.');
        }

        $applicable = $data['applicable'] ?? null;
        if (! is_array($applicable) || ! array_is_list($applicable)) {
            throw PricingException::invariant('Invalid applicable campaign list.');
        }
        $prevApp = 0;
        $applicableIds = [];
        foreach ($applicable as $entry) {
            if (! is_array($entry) || ! is_int($entry['campaign'] ?? null) || ! is_int($entry['version'] ?? null)
                || $entry['campaign'] <= $prevApp || $entry['version'] <= 0) {
                throw PricingException::invariant('Applicable campaign list must be strictly sorted and unique.');
            }
            $prevApp = $entry['campaign'];
            $applicableIds[$entry['campaign']] = $entry['version'];
        }

        // Canonical immutable compatibility snapshot evidence (version + canonical induced pairs among applicable campaigns).
        $compatData = $data['compatibility'] ?? null;
        if (! is_array($compatData) || array_keys($compatData) !== ['version', 'pairs']) {
            throw PricingException::invariant('Missing or malformed compatibility snapshot metadata.');
        }
        $compatVersion = $compatData['version'];
        if ($compatVersion !== null && (! is_int($compatVersion) || $compatVersion <= 0 || $compatVersion > ExactMath::MAX_AMOUNT)) {
            throw PricingException::invariant('Invalid compatibility snapshot version.');
        }
        $compatPairs = $compatData['pairs'];
        if (! is_array($compatPairs) || ! array_is_list($compatPairs)) {
            throw PricingException::invariant('Invalid compatibility pairs list.');
        }
        $compatEdgeSet = [];
        $prevPair = null;
        foreach ($compatPairs as $pair) {
            if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2
                || ! is_int($pair[0]) || ! is_int($pair[1]) || $pair[0] <= 0 || $pair[0] >= $pair[1]
                || ! isset($applicableIds[$pair[0]]) || ! isset($applicableIds[$pair[1]])) {
                throw PricingException::invariant('Compatibility pair must reference two distinct applicable campaigns in canonical order.');
            }
            if ($prevPair !== null && ($pair <=> $prevPair) <= 0) {
                throw PricingException::invariant('Compatibility pairs must be strictly sorted and unique.');
            }
            $prevPair = $pair;
            $compatEdgeSet[$pair[0].':'.$pair[1]] = true;
        }
        if ($compatVersion === null && $compatPairs !== []) {
            // Standalone non-persisted evaluations (e.g. unit tests / oracle) may supply pairs with null snapshot version;
            // persisted replay separately validates compatibility.version against offer_compatibilities.
        }

        $scenarios = $data['scenarios'] ?? null;
        if (! is_array($scenarios) || ! array_is_list($scenarios) || count($scenarios) < 1 || count($scenarios) > 2) {
            throw PricingException::invariant('Expected 1 or 2 delivery fee scenarios.');
        }

        if (count($scenarios) === 2 && $scenarios[0]['total'] > $scenarios[1]['total']) {
            throw PricingException::invariant('Total payable must not decrease with higher delivery fee.');
        }

        $prevFee = -1;
        foreach ($scenarios as $scenario) {
            if (! is_array($scenario)) {
                throw PricingException::invariant('Invalid scenario payload.');
            }
            $grossFee = $scenario['gross_fee'] ?? null;
            $delivery = $scenario['delivery'] ?? null;
            $fee = $scenario['fee'] ?? null;
            $discount = $scenario['discount'] ?? null;
            $exactBps = $scenario['exact_discount_bps'] ?? null;
            $net = $scenario['net'] ?? null;
            $total = $scenario['total'] ?? null;

            if (! is_int($grossFee) || ! is_int($delivery) || ! is_int($fee) || ! is_int($discount)
                || ! is_int($exactBps) || ! is_int($net) || ! is_int($total)) {
                throw PricingException::invariant('Scenario amounts must be integers.');
            }
            if ($grossFee < $prevFee || $grossFee < 0 || $delivery < 0 || $fee < 0 || $discount < 0 || $net < 0 || $exactBps < 0) {
                throw PricingException::invariant('Negative or misordered scenario amounts.');
            }
            $prevFee = $grossFee;

            if ($grossFee % 100 !== 0 || $delivery % 100 !== 0 || $fee % 100 !== 0
                || $discount % 100 !== 0 || $net % 100 !== 0 || $total % 100 !== 0) {
                throw PricingException::invariant('Quoted scenario amounts must be whole taka.');
            }
            if ($fee + $delivery !== $grossFee || $net + $discount !== $expectedGross
                || $total !== $net + $fee || $total > ExactMath::MAX_AMOUNT) {
                throw PricingException::invariant('Scenario conservation equation failed.');
            }
            if (ExactMath::ceilTakaBpsToTaka($exactBps) * 100 !== $discount) {
                throw PricingException::invariant('D1 aggregate rounding invariant violated.');
            }

            $selected = $scenario['selected'] ?? null;
            $campaigns = $scenario['campaigns'] ?? null;
            if (! is_array($selected) || ! array_is_list($selected) || ! is_array($campaigns) || ! array_is_list($campaigns)) {
                throw PricingException::invariant('Invalid selected campaigns payload.');
            }

            $selectedMerch = [];
            $selectedIds = [];
            $deliveryRules = 0;
            $sumMerchExactBps = 0;
            $sumMerchDiscount = 0;
            $sumDeliveryDiscount = 0;

            foreach ($selected as $sel) {
                if (! is_array($sel) || ! is_int($sel['campaign'] ?? null) || ! is_int($sel['version'] ?? null)
                    || ! is_string($sel['type'] ?? null) || ! is_string($sel['scope'] ?? null)
                    || ! is_int($sel['priority'] ?? null) || ! is_bool($sel['coupon'] ?? null)
                    || ! is_int($sel['repetitions'] ?? null) || ! is_int($sel['qualifier_units'] ?? null)
                    || ! is_int($sel['reward_units'] ?? null) || ! is_int($sel['exact_benefit_bps'] ?? null)
                    || ! is_int($sel['discount'] ?? null)) {
                    throw PricingException::invariant('Malformed selected rule entry.');
                }
                $cid = $sel['campaign'];
                if ($cid <= 0 || $sel['version'] <= 0 || isset($selectedIds[$cid]) || $sel['repetitions'] < 1
                    || $sel['qualifier_units'] < 0 || $sel['reward_units'] < 0 || $sel['discount'] < 0
                    || $sel['discount'] % 100 !== 0 || $sel['exact_benefit_bps'] < 0) {
                    throw PricingException::invariant('Invalid or duplicate selected campaign entry.');
                }
                $selectedIds[$cid] = true;

                if ($sel['scope'] === 'delivery') {
                    $deliveryRules++;
                    if ($deliveryRules > 1 || $sel['discount'] <= 0 || $sel['qualifier_units'] !== 0 || $sel['reward_units'] !== 0) {
                        throw PricingException::invariant('Invalid delivery rule selection.');
                    }
                    $sumDeliveryDiscount += $sel['discount'];
                } elseif ($sel['scope'] === 'merchandise') {
                    if ($sel['exact_benefit_bps'] <= 0 || $sel['reward_units'] <= 0) {
                        throw PricingException::invariant('Selected merchandise rule must provide positive benefit.');
                    }
                    $floorPoisha = intdiv($sel['exact_benefit_bps'], ExactMath::BPS_SCALE) * 100;
                    $ceilPoisha = ExactMath::ceilTakaBpsToTaka($sel['exact_benefit_bps']) * 100;
                    if ($sel['discount'] < $floorPoisha || $sel['discount'] > $ceilPoisha) {
                        throw PricingException::invariant('Rule discount share outside exact rational floor/ceil bounds.');
                    }
                    $sumMerchExactBps = ExactMath::checkedAdd($sumMerchExactBps, $sel['exact_benefit_bps'], ExactMath::MAX_TAKA_BPS);
                    $sumMerchDiscount = ExactMath::checkedAdd($sumMerchDiscount, $sel['discount']);
                    $selectedMerch[$cid] = $sel;
                } else {
                    throw PricingException::invariant('Unknown selected rule scope.');
                }
            }

            $expectedCampaigns = array_keys($selectedIds);
            sort($expectedCampaigns, SORT_NUMERIC);
            if ($campaigns !== $expectedCampaigns) {
                throw PricingException::invariant('Unique sorted selected campaigns list mismatch.');
            }
            // Verify every selected rule version appears in applicable and every selected pair is mutually compatible.
            foreach ($selected as $sel) {
                if (($applicableIds[$sel['campaign']] ?? null) !== $sel['version']) {
                    throw PricingException::invariant('Selected rule version missing from applicable list.');
                }
            }
            $selCount = count($expectedCampaigns);
            for ($ci = 0; $ci < $selCount; $ci++) {
                for ($cj = $ci + 1; $cj < $selCount; $cj++) {
                    if (! isset($compatEdgeSet[$expectedCampaigns[$ci].':'.$expectedCampaigns[$cj]])) {
                        throw PricingException::invariant('Selected campaign combination is not authorized by compatibility pairs.');
                    }
                }
            }
            if ($sumDeliveryDiscount !== $delivery || $sumMerchExactBps !== $exactBps || $sumMerchDiscount !== $discount) {
                throw PricingException::invariant('Rule-level discount conservation failed.');
            }

            $resultLines = $scenario['lines'] ?? null;
            if (! is_array($resultLines) || ! array_is_list($resultLines) || count($resultLines) !== count($lines)) {
                throw PricingException::invariant('Result line count does not match basket.');
            }

            $sumLineNet = 0;
            $sumLineDiscount = 0;
            $ruleQualUnits = [];
            $ruleRewardUnits = [];
            $ruleRewardDiscount = [];

            foreach ($lines as $idx => $basketLine) {
                $rLine = $resultLines[$idx];
                if (! is_array($rLine)
                    || ($rLine['sku'] ?? null) !== $basketLine->skuId
                    || ($rLine['edition'] ?? null) !== $basketLine->editionId
                    || ($rLine['qty'] ?? null) !== $basketLine->quantity
                    || ($rLine['unit_price'] ?? null) !== $basketLine->unitPrice
                    || ($rLine['gross'] ?? null) !== $basketLine->lineTotal
                    || ! is_int($rLine['discount'] ?? null)
                    || ! is_int($rLine['net'] ?? null)
                    || $rLine['discount'] < 0 || $rLine['net'] < 0
                    || $rLine['discount'] % 100 !== 0 || $rLine['net'] % 100 !== 0
                    || $basketLine->lineTotal !== $rLine['discount'] + $rLine['net']) {
                    throw PricingException::invariant('Line totals conservation failed.');
                }

                $segments = $rLine['segments'] ?? null;
                if (! is_array($segments) || ! array_is_list($segments) || $segments === []) {
                    throw PricingException::invariant('Each line must have at least one ordinal segment.');
                }

                $nextOrdinal = 1;
                $segNetSum = 0;
                $segDiscSum = 0;
                foreach ($segments as $seg) {
                    if (! is_array($seg)
                        || ! is_int($seg['from'] ?? null) || ! is_int($seg['qty'] ?? null)
                        || ! is_int($seg['unit_net'] ?? null) || ! is_int($seg['unit_discount'] ?? null)
                        || ! is_string($seg['role'] ?? null)) {
                        throw PricingException::invariant('Malformed ordinal segment.');
                    }
                    if ($seg['from'] !== $nextOrdinal || $seg['qty'] <= 0
                        || $seg['unit_net'] < 0 || $seg['unit_discount'] < 0
                        || $seg['unit_net'] % 100 !== 0 || $seg['unit_discount'] % 100 !== 0
                        || $basketLine->unitPrice !== $seg['unit_net'] + $seg['unit_discount']) {
                        throw PricingException::invariant('Segment ordinal contiguity or unit price conservation failed.');
                    }
                    $nextOrdinal += $seg['qty'];
                    $segNetSum = ExactMath::checkedAdd($segNetSum, ExactMath::checkedMul($seg['qty'], $seg['unit_net']));
                    $segDiscSum = ExactMath::checkedAdd($segDiscSum, ExactMath::checkedMul($seg['qty'], $seg['unit_discount']));

                    $segCampaign = $seg['campaign'] ?? null;
                    $segVersion = $seg['version'] ?? null;
                    if ($seg['role'] === 'unused') {
                        if ($seg['unit_discount'] !== 0 || $segCampaign !== null || $segVersion !== null) {
                            throw PricingException::invariant('Unused segment cannot carry discount or campaign attribution.');
                        }
                    } elseif ($seg['role'] === 'qualifier') {
                        if ($seg['unit_discount'] !== 0 || ! is_int($segCampaign) || ! isset($selectedMerch[$segCampaign])
                            || $segVersion !== $selectedMerch[$segCampaign]['version']) {
                            throw PricingException::invariant('Invalid qualifier segment attribution.');
                        }
                        $ruleQualUnits[$segCampaign] = ($ruleQualUnits[$segCampaign] ?? 0) + $seg['qty'];
                    } elseif ($seg['role'] === 'reward') {
                        if (! is_int($segCampaign) || ! isset($selectedMerch[$segCampaign])
                            || $segVersion !== $selectedMerch[$segCampaign]['version']) {
                            throw PricingException::invariant('Invalid reward segment attribution.');
                        }
                        $ruleRewardUnits[$segCampaign] = ($ruleRewardUnits[$segCampaign] ?? 0) + $seg['qty'];
                        $ruleRewardDiscount[$segCampaign] = ExactMath::checkedAdd(
                            $ruleRewardDiscount[$segCampaign] ?? 0,
                            ExactMath::checkedMul($seg['qty'], $seg['unit_discount']),
                        );
                    } else {
                        throw PricingException::invariant('Unknown segment role.');
                    }
                }

                if ($nextOrdinal !== $basketLine->quantity + 1 || $segNetSum !== $rLine['net'] || $segDiscSum !== $rLine['discount']) {
                    throw PricingException::invariant('Segment sum does not conserve line quantity or net amount.');
                }

                $sumLineNet = ExactMath::checkedAdd($sumLineNet, $rLine['net']);
                $sumLineDiscount = ExactMath::checkedAdd($sumLineDiscount, $rLine['discount']);
            }

            if ($sumLineNet !== $net || $sumLineDiscount !== $discount) {
                throw PricingException::invariant('Scenario line sum conservation failed.');
            }

            foreach ($selectedMerch as $cid => $sel) {
                if (($ruleQualUnits[$cid] ?? 0) !== $sel['qualifier_units']
                    || ($ruleRewardUnits[$cid] ?? 0) !== $sel['reward_units']
                    || ($ruleRewardDiscount[$cid] ?? 0) !== $sel['discount']) {
                    throw PricingException::invariant('Selected rule attribution does not match line segments.');
                }
            }
        }
    }

    /**
     * Exact net poisha sum for 0-based ordinal interval [$offset, $offset + $quantity) on one result line.
     * Mirrors NetPrice::slice($run, $offset, $quantity) for Delivery and CaseBook integration.
     *
     * @param  array<string, mixed>  $line
     */
    public static function sliceLine(array $line, int $offset, int $quantity): int
    {
        $lineQty = $line['qty'] ?? null;
        $segments = $line['segments'] ?? null;
        if (! is_int($lineQty) || ! is_array($segments) || $offset < 0 || $quantity < 0 || $quantity > $lineQty - $offset) {
            throw PricingException::invalid('slice_bounds', 'Invalid ordinal slice bounds.');
        }
        if ($quantity === 0) {
            return 0;
        }

        $startOrd = $offset + 1;
        $endOrd = $offset + $quantity; // inclusive 1-based
        $total = 0;
        $covered = 0;

        foreach ($segments as $seg) {
            $segStart = $seg['from'];
            $segEnd = $segStart + $seg['qty'] - 1;
            $lo = max($startOrd, $segStart);
            $hi = min($endOrd, $segEnd);
            if ($lo <= $hi) {
                $take = $hi - $lo + 1;
                $total = ExactMath::checkedAdd($total, ExactMath::checkedMul($take, $seg['unit_net']));
                $covered += $take;
            }
        }

        if ($covered !== $quantity) {
            throw PricingException::invariant('Segment slice failed to cover requested ordinal quantity.');
        }

        return $total;
    }

    /**
     * Exact net poisha sum across CaseBook-style disjoint [offset, length] ranges.
     *
     * @param  array<string, mixed>  $line
     * @param  array<mixed>  $ranges
     */
    public static function sliceRanges(array $line, array $ranges): int
    {
        $lineQty = $line['qty'] ?? null;
        if (! is_int($lineQty) || $lineQty <= 0 || ! array_is_list($ranges)) {
            throw PricingException::invalid('slice_bounds', 'Invalid line for range slicing.');
        }
        $normalized = [];
        foreach ($ranges as $range) {
            if (! is_array($range) || ! array_is_list($range) || count($range) !== 2
                || ! is_int($range[0]) || ! is_int($range[1])
                || $range[0] < 0 || $range[1] <= 0 || $range[1] > $lineQty - $range[0]) {
                throw PricingException::invalid('slice_range', 'Invalid [offset, length] range.');
            }
            $normalized[] = [$range[0], $range[1]];
        }
        usort($normalized, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $prevEnd = 0;
        $sum = 0;
        foreach ($normalized as [$offset, $length]) {
            if ($offset < $prevEnd) {
                throw PricingException::invalid('slice_overlap', 'Overlapping ordinal ranges are not permitted.');
            }
            $sum = ExactMath::checkedAdd($sum, self::sliceLine($line, $offset, $length));
            $prevEnd = $offset + $length;
        }

        return $sum;
    }

    /**
     * Return exact sub-segments (with attribution and net/discount prices) for 0-based [$offset, $offset + $quantity).
     * Enables P4E2/S06 partial acceptance and promotional return workflows without averaging or catalogue lookup.
     *
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    public static function unitDetails(array $line, int $offset, int $quantity): array
    {
        $lineQty = $line['qty'] ?? null;
        $segments = $line['segments'] ?? null;
        if (! is_int($lineQty) || ! is_array($segments) || $offset < 0 || $quantity < 0 || $quantity > $lineQty - $offset) {
            throw PricingException::invalid('slice_bounds', 'Invalid ordinal slice bounds.');
        }
        if ($quantity === 0) {
            return [];
        }

        $startOrd = $offset + 1;
        $endOrd = $offset + $quantity;
        $out = [];
        foreach ($segments as $seg) {
            $segStart = $seg['from'];
            $segEnd = $segStart + $seg['qty'] - 1;
            $lo = max($startOrd, $segStart);
            $hi = min($endOrd, $segEnd);
            if ($lo <= $hi) {
                $out[] = [
                    'from' => $lo,
                    'qty' => $hi - $lo + 1,
                    'unit_net' => $seg['unit_net'],
                    'unit_discount' => $seg['unit_discount'],
                    'role' => $seg['role'],
                    'campaign' => $seg['campaign'],
                    'version' => $seg['version'],
                ];
            }
        }

        return $out;
    }

    /** @return list<int> */
    public function fees(): array
    {
        return array_column($this->data['scenarios'], 'gross_fee');
    }

    /**
     * Unique sorted campaign IDs selected (D2: each stable campaign ID returned once per order).
     * Pass $scenarioIndex (0 or 1) for a specific delivery scenario, or null for the union across scenarios.
     *
     * @return list<int>
     */
    public function selectedCampaigns(?int $scenarioIndex = null): array
    {
        if ($scenarioIndex !== null) {
            if (! isset($this->data['scenarios'][$scenarioIndex])) {
                throw PricingException::invalid('scenario_index', 'Unknown scenario index.');
            }

            return $this->data['scenarios'][$scenarioIndex]['campaigns'];
        }
        $ids = [];
        foreach ($this->data['scenarios'] as $scenario) {
            foreach ($scenario['campaigns'] as $cid) {
                $ids[$cid] = true;
            }
        }
        $unique = array_keys($ids);
        sort($unique, SORT_NUMERIC);

        return $unique;
    }

    /** @return array<string, int|string> */
    public function totals(): array
    {
        $low = $this->data['scenarios'][0];
        $high = $this->data['scenarios'][1] ?? $low;

        return [
            'pricing_version' => self::VERSION,
            'subtotal' => $this->data['gross'],
            'fee_min' => min($low['fee'], $high['fee']),
            'fee_max' => max($low['fee'], $high['fee']),
            'total_min' => $low['total'],
            'total_max' => $high['total'],
        ];
    }

    public function encode(): string
    {
        return json_encode($this->data, JSON_THROW_ON_ERROR);
    }

    public function seal(): string
    {
        return hash('sha256', $this->encode());
    }

    /**
     * Customer-safe bounded scenario summaries.
     * Deliberately strips internal segments, exact_discount_bps / exact_benefit_bps (which may exceed JS Number.MAX_SAFE_INTEGER),
     * compatibility graphs, applicable lists, override reasons/attestations, and private coupon HMAC digests.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $names
     * @return list<array<string, mixed>>
     */
    public static function customerScenarios(array $data, array $names = []): array
    {
        $out = [];
        foreach ($data['scenarios'] ?? [] as $scenario) {
            $hasCoupon = false;
            $offers = [];
            foreach ($scenario['selected'] ?? [] as $sel) {
                $isCoupon = ($sel['coupon'] ?? false) === true;
                if ($isCoupon) {
                    $hasCoupon = true;
                }
                $label = $isCoupon
                    ? 'Coupon offer'
                    : ($names[$sel['campaign'].':'.$sel['version']] ?? (($sel['scope'] ?? '') === 'delivery' ? 'Delivery offer' : 'Offer'));
                $offers[] = [
                    'label' => $label,
                    'scope' => (string) ($sel['scope'] ?? 'merchandise'),
                    'discount' => (int) ($sel['discount'] ?? 0),
                    'repetitions' => (int) ($sel['repetitions'] ?? 1),
                    'coupon' => $isCoupon,
                ];
            }
            if ($offers === [] && (int) ($scenario['discount'] ?? 0) > 0) {
                $offers[] = [
                    'label' => 'Agreed savings',
                    'scope' => 'merchandise',
                    'discount' => (int) $scenario['discount'],
                    'repetitions' => 1,
                    'coupon' => false,
                ];
            }
            $campaigns = $scenario['campaigns'] ?? [];
            $out[] = [
                'campaign' => $campaigns[0] ?? null,
                'campaigns' => $campaigns,
                'coupon' => $hasCoupon,
                'gross_fee' => $scenario['gross_fee'],
                'delivery' => $scenario['delivery'],
                'fee' => $scenario['fee'],
                'discount' => $scenario['discount'],
                'net' => $scenario['net'],
                'total' => $scenario['total'],
                'offers' => $offers,
            ];
        }

        return $out;
    }

    /**
     * Owner-safe Studio display summaries (safe whole-taka integers only; omits exact_benefit_bps and private coupon digest).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $names
     * @return list<array<string, mixed>>
     */
    public static function studioScenarios(array $data, array $names = []): array
    {
        $out = [];
        foreach ($data['scenarios'] ?? [] as $scenario) {
            $hasCoupon = false;
            $selected = [];
            foreach ($scenario['selected'] ?? [] as $sel) {
                if (($sel['coupon'] ?? false) === true) {
                    $hasCoupon = true;
                }
                $selected[] = [
                    'campaign' => $sel['campaign'],
                    'version' => $sel['version'],
                    'name' => $names[$sel['campaign'].':'.$sel['version']] ?? null,
                    'type' => $sel['type'],
                    'scope' => $sel['scope'],
                    'repetitions' => $sel['repetitions'],
                    'discount' => $sel['discount'],
                    'coupon' => $sel['coupon'],
                ];
            }
            $lines = [];
            foreach ($scenario['lines'] ?? [] as $line) {
                $lines[] = [
                    'sku' => $line['sku'],
                    'edition' => $line['edition'],
                    'qty' => $line['qty'],
                    'gross' => $line['gross'],
                    'discount' => $line['discount'],
                    'net' => $line['net'],
                ];
            }
            $campaigns = $scenario['campaigns'] ?? [];
            $primary = $scenario['selected'][0] ?? null;
            $out[] = [
                'campaign' => $campaigns[0] ?? null,
                'version' => $primary['version'] ?? null,
                'campaigns' => $campaigns,
                'selected' => $selected,
                'coupon' => $hasCoupon,
                'gross_fee' => $scenario['gross_fee'],
                'delivery' => $scenario['delivery'],
                'fee' => $scenario['fee'],
                'discount' => $scenario['discount'],
                'net' => $scenario['net'],
                'total' => $scenario['total'],
                'lines' => $lines,
                'units' => [],
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function jsonSerialize(): array
    {
        return self::customerScenarios($this->data);
    }
}
