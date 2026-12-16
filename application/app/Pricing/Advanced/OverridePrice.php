<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

use JsonSerializable;

// Canonical immutable pricing result for P4E2B1 D3 Instagram promotional overrides (bdt-net-v4).
// Stores both the authoritative automatic pricing baseline and the agreed override proposal
// (either an explicitly selected genuinely eligible alternative offer/stack, or an unconditional
// fixed whole-taka discretionary merchandise discount) alongside immutable owner attestation
// and exact per-scenario before/after comparisons.
final readonly class OverridePrice implements JsonSerializable
{
    public const VERSION = 'bdt-net-v4';

    private const TOP_KEYS = [
        'version',
        'currency',
        'coupon',
        'gross',
        'applicable',
        'compatibility',
        'selection_mode',
        'override',
        'automatic',
        'scenarios',
    ];

    private const OVERRIDE_KEYS = [
        'mode',
        'campaigns',
        'discretionary_discount',
        'reason_code',
        'reason_detail',
        'attestation',
        'comparison',
    ];

    private const ATTESTATION_KEYS = [
        'customer_agreed',
        'higher_payable_agreed',
        'delivery_benefit_loss_agreed',
        'kind',
        'actor',
        'epoch',
        'recorded_at',
    ];

    private const SCENARIO_KEYS = [
        'gross_fee',
        'delivery',
        'fee',
        'discount',
        'exact_discount_bps',
        'net',
        'total',
        'campaigns',
        'selected',
        'lines',
    ];

    /** @param array<string, mixed> $data */
    private function __construct(public array $data) {}

    /**
     * Construct and self-verify a canonical bdt-net-v4 override pricing result.
     *
     * @param  array<string, mixed>  $data
     * @param  list<BasketLine>  $lines
     */
    public static function fromData(array $data, array $lines, bool $requireRecordedAt = false): self
    {
        self::verify($data, $lines, $requireRecordedAt);

        return new self($data);
    }

    /**
     * Mechanically verify all structural, conservation, D1 rounding, D2 uniqueness,
     * proportional discretionary allocation, automatic baseline, comparison, and attestation invariants.
     *
     * @param  array<string, mixed>  $data
     * @param  list<BasketLine>  $lines
     */
    public static function verify(array $data, array $lines, bool $requireRecordedAt = false): void
    {
        if (array_keys($data) !== self::TOP_KEYS) {
            throw PricingException::invariant('Unexpected bdt-net-v4 structure.');
        }
        if ($data['version'] !== self::VERSION || $data['currency'] !== 'BDT') {
            throw PricingException::invariant('Unexpected override pricing version or currency.');
        }

        $mode = $data['selection_mode'];
        if (! in_array($mode, [OverrideRequest::MODE_ALTERNATIVE, OverrideRequest::MODE_DISCRETIONARY], true)) {
            throw PricingException::invariant('Invalid override selection_mode.');
        }

        $override = $data['override'];
        $automatic = $data['automatic'];
        $scenarios = $data['scenarios'];
        if (! is_array($override) || array_keys($override) !== self::OVERRIDE_KEYS
            || ! is_array($automatic) || array_keys($automatic) !== ['scenarios']
            || ! is_array($automatic['scenarios']) || ! array_is_list($automatic['scenarios'])
            || ! is_array($scenarios) || ! array_is_list($scenarios)) {
            throw PricingException::invariant('Malformed bdt-net-v4 override or automatic sections.');
        }
        if ($override['mode'] !== $mode) {
            throw PricingException::invariant('Override mode mismatch.');
        }

        // Verify the stored reason & parameters through OverrideRequest.
        $parsedReq = OverrideRequest::fromStoredData($override);

        // Verify automatic baseline against full bdt-net-v3 structural invariants (gross, coupon, applicable, compatibility, segments).
        AdvancedPrice::verify([
            'version' => AdvancedPrice::VERSION,
            'currency' => $data['currency'],
            'coupon' => $data['coupon'],
            'gross' => $data['gross'],
            'applicable' => $data['applicable'],
            'compatibility' => $data['compatibility'],
            'scenarios' => $automatic['scenarios'],
        ], $lines);

        $expectedGross = (int) $data['gross'];
        if ($mode === OverrideRequest::MODE_ALTERNATIVE) {
            if ($override['discretionary_discount'] !== null || $parsedReq->campaigns === []) {
                throw PricingException::invariant('Invalid alternative override parameters.');
            }
            AdvancedPrice::verify([
                'version' => AdvancedPrice::VERSION,
                'currency' => $data['currency'],
                'coupon' => $data['coupon'],
                'gross' => $data['gross'],
                'applicable' => $data['applicable'],
                'compatibility' => $data['compatibility'],
                'scenarios' => $scenarios,
            ], $lines);
            foreach ($scenarios as $scenario) {
                if (($scenario['campaigns'] ?? null) !== $parsedReq->campaigns) {
                    throw PricingException::invariant('Alternative scenario campaigns do not match selected override campaigns.');
                }
            }
        } else {
            $disc = $parsedReq->discretionaryDiscount;
            if ($override['campaigns'] !== [] || $disc === null || $disc < 0 || $disc > $expectedGross || $disc % ExactMath::POISHA_PER_TAKA !== 0) {
                throw PricingException::invariant('Discretionary discount exceeds eligible merchandise bounds.');
            }
            self::verifyDiscretionaryScenarios($scenarios, $lines, $expectedGross, $disc);
        }

        $autoScenarios = $automatic['scenarios'];
        $comparison = $override['comparison'];
        if (count($autoScenarios) !== count($scenarios)
            || ! is_array($comparison) || ! array_is_list($comparison) || count($comparison) !== count($scenarios)) {
            throw PricingException::invariant('Automatic, proposed, and comparison scenario counts must match.');
        }

        $anyHigherPayable = false;
        $anyRemovesDelivery = false;
        foreach ($scenarios as $idx => $propScen) {
            $autoScen = $autoScenarios[$idx];
            if ($autoScen['gross_fee'] !== $propScen['gross_fee']) {
                throw PricingException::invariant('Automatic and proposed scenarios must share identical gross delivery fees.');
            }
            $expectedComp = self::buildComparisonRow($autoScen, $propScen);
            if ($comparison[$idx] !== $expectedComp) {
                throw PricingException::invariant('Override before/after comparison mismatch.');
            }
            if ($expectedComp['higher_payable']) {
                $anyHigherPayable = true;
            }
            if ($expectedComp['removes_delivery_benefit']) {
                $anyRemovesDelivery = true;
            }
        }

        $attestation = $override['attestation'];
        if (! is_array($attestation) || array_keys($attestation) !== self::ATTESTATION_KEYS) {
            throw PricingException::invariant('Malformed owner attestation payload.');
        }
        if ($attestation['customer_agreed'] !== true
            || $attestation['higher_payable_agreed'] !== $anyHigherPayable
            || $attestation['delivery_benefit_loss_agreed'] !== $anyRemovesDelivery
            || $attestation['kind'] !== OverrideRequest::ATTESTATION_KIND
            || $attestation['actor'] !== 'owner:1'
            || ! is_int($attestation['epoch']) || $attestation['epoch'] <= 0) {
            throw PricingException::invariant('Invalid owner attestation metadata.');
        }

        $recordedAt = $attestation['recorded_at'];
        if ($recordedAt === null) {
            if ($requireRecordedAt) {
                throw PricingException::invariant('Persisted override requires server attestation timestamp.');
            }
        } else {
            self::assertTimestamp($recordedAt);
        }
    }

    /**
     * Build the canonical per-scenario comparison entry between automatic and proposed scenarios.
     *
     * @param  array<string, mixed>  $autoScen
     * @param  array<string, mixed>  $propScen
     * @return array{
     *     gross_fee: int,
     *     automatic_merchandise_discount: int,
     *     automatic_delivery_benefit: int,
     *     automatic_fee: int,
     *     automatic_net: int,
     *     automatic_total: int,
     *     automatic_campaigns: list<int>,
     *     proposed_merchandise_discount: int,
     *     proposed_delivery_benefit: int,
     *     proposed_fee: int,
     *     proposed_net: int,
     *     proposed_total: int,
     *     proposed_campaigns: list<int>,
     *     payable_delta: int,
     *     higher_payable: bool,
     *     removes_delivery_benefit: bool,
     *     delivery_benefit_lost: int
     * }
     */
    public static function buildComparisonRow(array $autoScen, array $propScen): array
    {
        $autoDeliv = (int) $autoScen['delivery'];
        $propDeliv = (int) $propScen['delivery'];
        $autoTotal = (int) $autoScen['total'];
        $propTotal = (int) $propScen['total'];
        $delivLost = max(0, $autoDeliv - $propDeliv);

        return [
            'gross_fee' => (int) $propScen['gross_fee'],
            'automatic_merchandise_discount' => (int) $autoScen['discount'],
            'automatic_delivery_benefit' => $autoDeliv,
            'automatic_fee' => (int) $autoScen['fee'],
            'automatic_net' => (int) $autoScen['net'],
            'automatic_total' => $autoTotal,
            'automatic_campaigns' => array_values(array_map('intval', $autoScen['campaigns'])),
            'proposed_merchandise_discount' => (int) $propScen['discount'],
            'proposed_delivery_benefit' => $propDeliv,
            'proposed_fee' => (int) $propScen['fee'],
            'proposed_net' => (int) $propScen['net'],
            'proposed_total' => $propTotal,
            'proposed_campaigns' => array_values(array_map('intval', $propScen['campaigns'])),
            'payable_delta' => $propTotal - $autoTotal,
            'higher_payable' => $propTotal > $autoTotal,
            'removes_delivery_benefit' => $autoDeliv > 0 && $propDeliv < $autoDeliv,
            'delivery_benefit_lost' => $delivLost,
        ];
    }

    /**
     * Stamp immutable server UTC timestamp at commit time.
     */
    public function withRecordedAt(string $recordedAt): self
    {
        self::assertTimestamp($recordedAt);
        $copy = $this->data;
        $copy['override']['attestation']['recorded_at'] = $recordedAt;

        return new self($copy);
    }

    public function selectionMode(): string
    {
        return (string) $this->data['selection_mode'];
    }

    public function hasHigherPayable(): bool
    {
        foreach ($this->data['override']['comparison'] as $row) {
            if ($row['higher_payable'] === true) {
                return true;
            }
        }

        return false;
    }

    public function removesDeliveryBenefit(): bool
    {
        foreach ($this->data['override']['comparison'] as $row) {
            if ($row['removes_delivery_benefit'] === true) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    public function fees(): array
    {
        return array_column($this->data['scenarios'], 'gross_fee');
    }

    /**
     * Unique sorted genuine campaign IDs selected (always [] for discretionary overrides).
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

    /**
     * Deterministic seal excluding commit-time recorded_at so preview and commit fingerprints align.
     */
    public function proposalSeal(): string
    {
        $copy = $this->data;
        $copy['override']['attestation']['recorded_at'] = null;

        return hash('sha256', json_encode($copy, JSON_THROW_ON_ERROR));
    }

    public function seal(): string
    {
        return hash('sha256', $this->encode());
    }

    /**
     * Customer-safe bounded scenario summaries.
     * Deliberately strips all private override reasons, attestation metadata, automatic comparisons,
     * internal segments, exact_discount_bps / exact_benefit_bps, compatibility graphs, applicable lists,
     * and private coupon HMAC digests.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function customerScenarios(array $data): array
    {
        return AdvancedPrice::customerScenarios($data);
    }

    /**
     * Owner-safe Studio scenario display summaries (no unsafe JS integers or coupon digests).
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function studioScenarios(array $data): array
    {
        $mode = (string) ($data['selection_mode'] ?? OverrideRequest::MODE_DISCRETIONARY);

        return array_map(
            static fn (array $row): array => $row + ['selection_mode' => $mode],
            AdvancedPrice::studioScenarios($data),
        );
    }

    /**
     * Owner-only P4E2B2 Studio presentation contract for promotional overrides.
     * Exposes original automatic vs proposed comparison, unit allocations, reason, attestation,
     * and explicit higher-payable / delivery-benefit-loss disclosures using safe whole-taka integers only.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function studioSummary(array $data): array
    {
        $override = $data['override'];
        $gross = (int) $data['gross'];
        $autoScenarios = $data['automatic']['scenarios'];
        $propScenarios = $data['scenarios'];
        $compRows = $override['comparison'];

        $anyHigher = false;
        $anyDelivLoss = false;
        $comparisons = [];

        foreach ($compRows as $idx => $comp) {
            if ($comp['higher_payable']) {
                $anyHigher = true;
            }
            if ($comp['removes_delivery_benefit']) {
                $anyDelivLoss = true;
            }
            $comparisons[] = [
                'gross_fee' => $comp['gross_fee'],
                'merchandise_subtotal' => $gross,
                'automatic' => self::safeScenarioDetail($autoScenarios[$idx]),
                'proposed' => self::safeScenarioDetail($propScenarios[$idx]),
                'payable_delta' => $comp['payable_delta'],
                'higher_payable' => $comp['higher_payable'],
                'removes_delivery_benefit' => $comp['removes_delivery_benefit'],
                'delivery_benefit_lost' => $comp['delivery_benefit_lost'],
            ];
        }

        return [
            'is_preserved' => false,
            'provenance_kind' => 'live_override',
            'selection_mode' => $data['selection_mode'],
            'mode' => $override['mode'],
            'campaigns' => $override['campaigns'],
            'discretionary_discount' => $override['discretionary_discount'],
            'reason_code' => $override['reason_code'],
            'reason_detail' => $override['reason_detail'],
            'any_higher_payable' => $anyHigher,
            'any_removes_delivery_benefit' => $anyDelivLoss,
            'requires_higher_payable_acknowledgment' => $anyHigher,
            'requires_delivery_benefit_loss_acknowledgment' => $anyDelivLoss,
            'attestation_notice' => OverrideRequest::ATTESTATION_NOTICE,
            'attestation' => $override['attestation'],
            'comparison' => $comparisons,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function jsonSerialize(): array
    {
        return self::customerScenarios($this->data);
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    public static function safeScenarioDetail(array $scenario): array
    {
        $selected = [];
        foreach ($scenario['selected'] ?? [] as $sel) {
            $selected[] = [
                'campaign' => (int) $sel['campaign'],
                'version' => (int) $sel['version'],
                'type' => (string) $sel['type'],
                'scope' => (string) $sel['scope'],
                'repetitions' => (int) $sel['repetitions'],
                'discount' => (int) $sel['discount'],
                'coupon' => (bool) $sel['coupon'],
            ];
        }

        return [
            'merchandise_discount' => (int) $scenario['discount'],
            'delivery_benefit' => (int) $scenario['delivery'],
            'fee' => (int) $scenario['fee'],
            'merchandise_net' => (int) $scenario['net'],
            'total' => (int) $scenario['total'],
            'campaigns' => array_values(array_map('intval', $scenario['campaigns'] ?? [])),
            'selected' => $selected,
            'lines' => $scenario['lines'] ?? [],
        ];
    }

    /**
     * @param  list<mixed>  $scenarios
     * @param  list<BasketLine>  $lines
     */
    public static function verifyDiscretionaryScenarios(array $scenarios, array $lines, int $expectedGross, int $discountPoisha): void
    {
        if (count($scenarios) < 1 || count($scenarios) > 2) {
            throw PricingException::invariant('Expected 1 or 2 delivery fee scenarios.');
        }

        $expectedBps = ExactMath::takaBps(ExactMath::takaFromPoisha($discountPoisha), ExactMath::BPS_SCALE);
        $expectedNet = ExactMath::checkedSub($expectedGross, $discountPoisha);
        $expectedLines = AdvancedEvaluator::materializeDiscretionaryLines($lines, $expectedGross, $discountPoisha);

        $prevFee = -1;
        foreach ($scenarios as $scenario) {
            if (! is_array($scenario) || array_keys($scenario) !== self::SCENARIO_KEYS) {
                throw PricingException::invariant('Invalid discretionary scenario payload.');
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
                throw PricingException::invariant('Discretionary scenario amounts must be integers.');
            }
            if ($grossFee < $prevFee || $grossFee < 0 || $grossFee % ExactMath::POISHA_PER_TAKA !== 0
                || $delivery !== 0 || $fee !== $grossFee || $discount !== $discountPoisha
                || $exactBps !== $expectedBps || $net !== $expectedNet
                || $total !== $expectedNet + $fee || $total > ExactMath::MAX_AMOUNT) {
                throw PricingException::invariant('Discretionary scenario conservation failed.');
            }
            $prevFee = $grossFee;

            if (($scenario['campaigns'] ?? null) !== [] || ($scenario['selected'] ?? null) !== []) {
                throw PricingException::invariant('Discretionary override must not attach campaign identities.');
            }
            if (($scenario['lines'] ?? null) !== $expectedLines) {
                throw PricingException::invariant('Discretionary unit allocations do not match deterministic proportional largest remainder.');
            }
        }

        if (count($scenarios) === 2 && $scenarios[0]['total'] > $scenarios[1]['total']) {
            throw PricingException::invariant('Total payable must not decrease with higher delivery fee.');
        }
    }

    public static function assertTimestamp(mixed $value): void
    {
        if (! is_string($value)
            || preg_match('/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\.\d{6}\z/', $value, $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            throw PricingException::invariant('Invalid UTC microsecond attestation timestamp.');
        }
    }
}
