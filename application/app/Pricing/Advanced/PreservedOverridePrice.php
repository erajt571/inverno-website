<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

use JsonSerializable;

// Canonical immutable pricing result for P4E2B2 R1 preserved historical override amendments (bdt-net-v5).
// Explicitly distinguishes:
//   1. Original immutable automatic comparison and eligibility evidence (anchored by origin_revision + origin_seal).
//   2. Existing customer-agreed entitlement (prior_comparison anchored by prior_revision + prior_seal).
//   3. Proposed preserved amendment terms (scenarios + truthful historical_automatic equivalence check).
//   4. Historical origin override attestation vs current amendment attestation (never fabricating fresh override consent).
final readonly class PreservedOverridePrice implements JsonSerializable
{
    public const VERSION = 'bdt-net-v5';

    public const KIND_PRESERVED_OVERRIDE = 'preserved_override';

    public const KIND_PRESERVED_OVERRIDE_WINNERS = 'preserved_override_winners';

    public const HISTORICAL_EQUIVALENT = 'equivalent';

    public const HISTORICAL_BASIS_DIFFERS = 'basis_differs';

    private const TOP_KEYS = [
        'version',
        'currency',
        'coupon',
        'gross',
        'applicable',
        'compatibility',
        'selection_mode',
        'provenance',
        'override',
        'origin_comparison',
        'prior_comparison',
        'historical_automatic',
        'scenarios',
    ];

    private const PROVENANCE_KEYS = [
        'kind',
        'origin_revision',
        'origin_seal',
        'prior_revision',
        'prior_seal',
        'origin_attestation',
        'amendment_attestation',
    ];

    private const ORIGIN_ATTESTATION_KEYS = [
        'customer_agreed',
        'higher_payable_agreed',
        'delivery_benefit_loss_agreed',
        'kind',
        'actor',
        'epoch',
        'recorded_at',
    ];

    private const AMENDMENT_ATTESTATION_KEYS = [
        'commercial_terms_changed',
        'renewed_agreement_recorded',
        'kind',
        'actor',
        'epoch',
        'recorded_at',
    ];

    private const OVERRIDE_KEYS = [
        'mode',
        'campaigns',
        'discretionary_discount',
        'reason_code',
        'reason_detail',
    ];

    private const ORIGIN_COMPARISON_KEYS = [
        'origin_gross',
        'origin_applicable',
        'origin_compatibility',
        'automatic_scenarios',
        'agreed_scenarios',
        'comparison',
    ];

    private const PRIOR_COMPARISON_KEYS = [
        'prior_gross',
        'prior_delivery_agreed',
        'prior_total_min',
        'prior_total_max',
        'comparison',
    ];

    private const HISTORICAL_AUTO_KEYS = [
        'status',
        'scenarios',
        'comparison',
    ];

    /** @param array<string, mixed> $data */
    private function __construct(public array $data) {}

    /**
     * Construct and self-verify a canonical bdt-net-v5 preserved override pricing result.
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
     * Mechanically verify all structural, conservation, provenance, attestation, origin/prior/historical
     * comparison, D1 rounding, and discretionary/alternative allocation invariants.
     *
     * @param  array<string, mixed>  $data
     * @param  list<BasketLine>  $lines
     */
    public static function verify(array $data, array $lines, bool $requireRecordedAt = false): void
    {
        if (array_keys($data) !== self::TOP_KEYS) {
            throw PricingException::invariant('Unexpected bdt-net-v5 structure.');
        }
        if ($data['version'] !== self::VERSION || $data['currency'] !== 'BDT') {
            throw PricingException::invariant('Unexpected preserved override version or currency.');
        }

        $mode = $data['selection_mode'];
        if (! in_array($mode, [OverrideRequest::MODE_ALTERNATIVE, OverrideRequest::MODE_DISCRETIONARY], true)) {
            throw PricingException::invariant('Invalid preserved override selection_mode.');
        }

        $provenance = $data['provenance'];
        $override = $data['override'];
        $originComp = $data['origin_comparison'];
        $priorComp = $data['prior_comparison'];
        $histAuto = $data['historical_automatic'];
        $scenarios = $data['scenarios'];

        if (! is_array($provenance) || array_keys($provenance) !== self::PROVENANCE_KEYS
            || ! is_array($override) || array_keys($override) !== self::OVERRIDE_KEYS
            || ! is_array($originComp) || array_keys($originComp) !== self::ORIGIN_COMPARISON_KEYS
            || ! is_array($priorComp) || array_keys($priorComp) !== self::PRIOR_COMPARISON_KEYS
            || ! is_array($histAuto) || array_keys($histAuto) !== self::HISTORICAL_AUTO_KEYS
            || ! is_array($scenarios) || ! array_is_list($scenarios) || $scenarios === []) {
            throw PricingException::invariant('Malformed bdt-net-v5 sections.');
        }
        if ($override['mode'] !== $mode) {
            throw PricingException::invariant('Preserved override mode mismatch.');
        }

        $kind = $provenance['kind'];
        if (! in_array($kind, [self::KIND_PRESERVED_OVERRIDE, self::KIND_PRESERVED_OVERRIDE_WINNERS], true)) {
            throw PricingException::invariant('Invalid preserved override provenance kind.');
        }
        if (! is_int($provenance['origin_revision']) || $provenance['origin_revision'] < 1
            || ! is_int($provenance['prior_revision']) || $provenance['prior_revision'] < $provenance['origin_revision']
            || ! is_string($provenance['origin_seal']) || preg_match('/\A[a-f0-9]{64}\z/', $provenance['origin_seal']) !== 1
            || ! is_string($provenance['prior_seal']) || preg_match('/\A[a-f0-9]{64}\z/', $provenance['prior_seal']) !== 1) {
            throw PricingException::invariant('Invalid preserved override revision provenance.');
        }

        $originAtt = $provenance['origin_attestation'];
        if (! is_array($originAtt) || array_keys($originAtt) !== self::ORIGIN_ATTESTATION_KEYS
            || $originAtt['customer_agreed'] !== true
            || ! is_bool($originAtt['higher_payable_agreed'])
            || ! is_bool($originAtt['delivery_benefit_loss_agreed'])
            || $originAtt['kind'] !== OverrideRequest::ATTESTATION_KIND
            || $originAtt['actor'] !== 'owner:1'
            || ! is_int($originAtt['epoch']) || $originAtt['epoch'] <= 0) {
            throw PricingException::invariant('Invalid preserved origin attestation.');
        }
        OverridePrice::assertTimestamp($originAtt['recorded_at']);

        $amendAtt = $provenance['amendment_attestation'];
        if (! is_array($amendAtt) || array_keys($amendAtt) !== self::AMENDMENT_ATTESTATION_KEYS
            || ! is_bool($amendAtt['commercial_terms_changed'])
            || ! is_bool($amendAtt['renewed_agreement_recorded'])
            || $amendAtt['renewed_agreement_recorded'] !== $amendAtt['commercial_terms_changed']
            || $amendAtt['kind'] !== ($amendAtt['commercial_terms_changed']
                ? OverrideRequest::PRESERVED_AMENDMENT_ATTESTED_KIND
                : OverrideRequest::PRESERVED_AMENDMENT_RECORDED_KIND)
            || $amendAtt['actor'] !== 'owner:1'
            || ! is_int($amendAtt['epoch']) || $amendAtt['epoch'] <= 0) {
            throw PricingException::invariant('Invalid preserved amendment attestation.');
        }
        if ($amendAtt['recorded_at'] === null) {
            if ($requireRecordedAt) {
                throw PricingException::invariant('Persisted preserved override requires server attestation timestamp.');
            }
        } else {
            OverridePrice::assertTimestamp($amendAtt['recorded_at']);
        }

        $parsedReq = OverrideRequest::fromStoredData($override, $originAtt);
        $expectedGross = (int) $data['gross'];

        if ($mode === OverrideRequest::MODE_ALTERNATIVE) {
            if ($override['discretionary_discount'] !== null || $parsedReq->campaigns === []) {
                throw PricingException::invariant('Invalid preserved alternative override parameters.');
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
                    throw PricingException::invariant('Preserved alternative scenario campaigns do not match override campaigns.');
                }
            }
        } else {
            if ($kind !== self::KIND_PRESERVED_OVERRIDE) {
                throw PricingException::invariant('Discretionary override cannot use preserved_override_winners.');
            }
            $disc = $parsedReq->discretionaryDiscount;
            if ($override['campaigns'] !== [] || $disc === null || $disc < 0 || $disc > $expectedGross || $disc % ExactMath::POISHA_PER_TAKA !== 0) {
                throw PricingException::invariant('Preserved discretionary discount out of bounds.');
            }
            OverridePrice::verifyDiscretionaryScenarios($scenarios, $lines, $expectedGross, $disc);
        }

        $scenCount = count($scenarios);
        if (! is_int($originComp['origin_gross']) || $originComp['origin_gross'] <= 0
            || ! is_array($originComp['origin_applicable']) || ! array_is_list($originComp['origin_applicable'])
            || ! is_array($originComp['origin_compatibility']) || array_keys($originComp['origin_compatibility']) !== ['version', 'pairs']
            || ! is_array($originComp['automatic_scenarios']) || ! array_is_list($originComp['automatic_scenarios']) || count($originComp['automatic_scenarios']) !== $scenCount
            || ! is_array($originComp['agreed_scenarios']) || ! array_is_list($originComp['agreed_scenarios']) || count($originComp['agreed_scenarios']) !== $scenCount
            || ! is_array($originComp['comparison']) || ! array_is_list($originComp['comparison']) || count($originComp['comparison']) !== $scenCount) {
            throw PricingException::invariant('Invalid preserved origin_comparison structure.');
        }
        if ($mode === OverrideRequest::MODE_DISCRETIONARY && $originComp['origin_gross'] !== $expectedGross) {
            throw PricingException::invariant('Preserved discretionary gross must match origin gross.');
        }
        foreach ($scenarios as $idx => $propScen) {
            $oAuto = $originComp['automatic_scenarios'][$idx];
            $oAgreed = $originComp['agreed_scenarios'][$idx];
            if (! is_array($oAuto) || ! is_array($oAgreed)
                || ($oAuto['gross_fee'] ?? null) !== $propScen['gross_fee']
                || ($oAgreed['gross_fee'] ?? null) !== $propScen['gross_fee']) {
                throw PricingException::invariant('Origin comparison fee alignment mismatch.');
            }
            if ($originComp['comparison'][$idx] !== OverridePrice::buildComparisonRow($oAuto, $oAgreed)) {
                throw PricingException::invariant('Origin comparison arithmetic mismatch.');
            }
        }

        if (! is_int($priorComp['prior_gross']) || $priorComp['prior_gross'] <= 0
            || ! is_bool($priorComp['prior_delivery_agreed'])
            || ! is_int($priorComp['prior_total_min']) || $priorComp['prior_total_min'] < 0
            || ! is_int($priorComp['prior_total_max']) || $priorComp['prior_total_max'] < $priorComp['prior_total_min']
            || ! is_array($priorComp['comparison']) || ! array_is_list($priorComp['comparison']) || count($priorComp['comparison']) !== $scenCount) {
            throw PricingException::invariant('Invalid preserved prior_comparison structure.');
        }
        foreach ($scenarios as $idx => $propScen) {
            $pRow = $priorComp['comparison'][$idx];
            if (! is_array($pRow)) {
                throw PricingException::invariant('Malformed prior comparison row.');
            }
            $rebuilt = self::buildPriorComparisonRow([
                'gross_fee' => $pRow['gross_fee'] ?? -1,
                'discount' => $pRow['prior_merchandise_discount'] ?? -1,
                'delivery' => $pRow['prior_delivery_benefit'] ?? -1,
                'fee' => $pRow['prior_fee'] ?? -1,
                'net' => $pRow['prior_net'] ?? -1,
                'total' => $pRow['prior_total'] ?? -1,
                'campaigns' => is_array($pRow['prior_campaigns'] ?? null) ? $pRow['prior_campaigns'] : [],
            ], $propScen);
            if ($pRow !== $rebuilt || $pRow['gross_fee'] !== $propScen['gross_fee']) {
                throw PricingException::invariant('Prior comparison arithmetic mismatch.');
            }
        }

        $histStatus = $histAuto['status'];
        if ($histStatus === self::HISTORICAL_BASIS_DIFFERS) {
            if ($histAuto['scenarios'] !== null || $histAuto['comparison'] !== null) {
                throw PricingException::invariant('Historical automatic comparison must be null when commercial basis differs.');
            }
        } elseif ($histStatus === self::HISTORICAL_EQUIVALENT) {
            $hScens = $histAuto['scenarios'];
            $hComps = $histAuto['comparison'];
            if (! is_array($hScens) || ! array_is_list($hScens) || count($hScens) !== $scenCount
                || ! is_array($hComps) || ! array_is_list($hComps) || count($hComps) !== $scenCount) {
                throw PricingException::invariant('Invalid equivalent historical_automatic structure.');
            }
            AdvancedPrice::verify([
                'version' => AdvancedPrice::VERSION,
                'currency' => $data['currency'],
                'coupon' => $data['coupon'],
                'gross' => $data['gross'],
                'applicable' => $originComp['origin_applicable'],
                'compatibility' => $originComp['origin_compatibility'],
                'scenarios' => $hScens,
            ], $lines);
            foreach ($scenarios as $idx => $propScen) {
                if (($hScens[$idx]['gross_fee'] ?? null) !== $propScen['gross_fee']) {
                    throw PricingException::invariant('Historical automatic fee mismatch.');
                }
                if ($hComps[$idx] !== OverridePrice::buildComparisonRow($hScens[$idx], $propScen)) {
                    throw PricingException::invariant('Historical automatic comparison arithmetic mismatch.');
                }
            }
        } else {
            throw PricingException::invariant('Unknown historical_automatic status.');
        }
    }

    /**
     * Build a canonical prior-revision vs proposed-preserved-amendment comparison row.
     *
     * @param  array<string, mixed>  $priorScen
     * @param  array<string, mixed>  $propScen
     * @return array{
     *     gross_fee: int,
     *     prior_merchandise_discount: int,
     *     prior_delivery_benefit: int,
     *     prior_fee: int,
     *     prior_net: int,
     *     prior_total: int,
     *     prior_campaigns: list<int>,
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
    public static function buildPriorComparisonRow(array $priorScen, array $propScen): array
    {
        $priorDeliv = (int) $priorScen['delivery'];
        $propDeliv = (int) $propScen['delivery'];
        $priorTotal = (int) $priorScen['total'];
        $propTotal = (int) $propScen['total'];

        return [
            'gross_fee' => (int) $propScen['gross_fee'],
            'prior_merchandise_discount' => (int) $priorScen['discount'],
            'prior_delivery_benefit' => $priorDeliv,
            'prior_fee' => (int) $priorScen['fee'],
            'prior_net' => (int) $priorScen['net'],
            'prior_total' => $priorTotal,
            'prior_campaigns' => array_values(array_map('intval', $priorScen['campaigns'] ?? [])),
            'proposed_merchandise_discount' => (int) $propScen['discount'],
            'proposed_delivery_benefit' => $propDeliv,
            'proposed_fee' => (int) $propScen['fee'],
            'proposed_net' => (int) $propScen['net'],
            'proposed_total' => $propTotal,
            'proposed_campaigns' => array_values(array_map('intval', $propScen['campaigns'] ?? [])),
            'payable_delta' => $propTotal - $priorTotal,
            'higher_payable' => $propTotal > $priorTotal,
            'removes_delivery_benefit' => $priorDeliv > 0 && $propDeliv < $priorDeliv,
            'delivery_benefit_lost' => max(0, $priorDeliv - $propDeliv),
        ];
    }

    /**
     * Stamp immutable server UTC timestamp on the amendment attestation at commit time.
     * Never alters origin_attestation.recorded_at.
     */
    public function withRecordedAt(string $recordedAt): self
    {
        OverridePrice::assertTimestamp($recordedAt);
        $copy = $this->data;
        $copy['provenance']['amendment_attestation']['recorded_at'] = $recordedAt;

        return new self($copy);
    }

    public function selectionMode(): string
    {
        return (string) $this->data['selection_mode'];
    }

    public function provenanceKind(): string
    {
        return (string) $this->data['provenance']['kind'];
    }

    public function commercialTermsChanged(): bool
    {
        return (bool) $this->data['provenance']['amendment_attestation']['commercial_terms_changed'];
    }

    /** @return list<int> */
    public function fees(): array
    {
        return array_column($this->data['scenarios'], 'gross_fee');
    }

    /**
     * Unique sorted genuine campaign IDs preserved (always [] for discretionary overrides).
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
     * Deterministic seal excluding commit-time amendment recorded_at so preview and commit fingerprints align.
     */
    public function proposalSeal(): string
    {
        $copy = $this->data;
        $copy['provenance']['amendment_attestation']['recorded_at'] = null;

        return hash('sha256', json_encode($copy, JSON_THROW_ON_ERROR));
    }

    public function seal(): string
    {
        return hash('sha256', $this->encode());
    }

    /**
     * Customer-safe bounded scenario summaries — strips all provenance, override, comparison,
     * attestation, compatibility, segment, exact_*_bps, and coupon fields.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function customerScenarios(array $data): array
    {
        return AdvancedPrice::customerScenarios($data);
    }

    /**
     * Owner-safe Studio scenario display summaries.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function studioScenarios(array $data): array
    {
        $mode = (string) ($data['selection_mode'] ?? OverrideRequest::MODE_DISCRETIONARY);
        $kind = (string) ($data['provenance']['kind'] ?? self::KIND_PRESERVED_OVERRIDE);

        return array_map(
            static fn (array $row): array => $row + ['selection_mode' => $mode, 'provenance_kind' => $kind],
            AdvancedPrice::studioScenarios($data),
        );
    }

    /**
     * Owner-only Studio presentation contract for a preserved historical override amendment (bdt-net-v5).
     * Separately exposes:
     *   - origin_comparison (original immutable automatic vs originally agreed terms),
     *   - prior_comparison (actual prior agreed payable vs proposed preserved payable),
     *   - historical_automatic (equivalent historical full-offer comparison ONLY when basis is unchanged, else null + basis_differs),
     *   - immutable origin_attestation vs current amendment_attestation (never fabricating fresh override consent).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function studioSummary(array $data): array
    {
        $prov = $data['provenance'];
        $override = $data['override'];
        $originComp = $data['origin_comparison'];
        $priorComp = $data['prior_comparison'];
        $histAuto = $data['historical_automatic'];
        $propScenarios = $data['scenarios'];
        $gross = (int) $data['gross'];

        $originRows = [];
        foreach ($originComp['comparison'] as $idx => $row) {
            $originRows[] = [
                'gross_fee' => $row['gross_fee'],
                'merchandise_subtotal' => (int) $originComp['origin_gross'],
                'automatic' => OverridePrice::safeScenarioDetail($originComp['automatic_scenarios'][$idx]),
                'agreed' => OverridePrice::safeScenarioDetail($originComp['agreed_scenarios'][$idx]),
                'payable_delta' => $row['payable_delta'],
                'higher_payable' => $row['higher_payable'],
                'removes_delivery_benefit' => $row['removes_delivery_benefit'],
                'delivery_benefit_lost' => $row['delivery_benefit_lost'],
            ];
        }

        $histComparison = null;
        $anyHistHigher = false;
        $anyHistDelivLoss = false;
        if ($histAuto['status'] === self::HISTORICAL_EQUIVALENT) {
            $histComparison = [];
            foreach ($histAuto['comparison'] as $idx => $row) {
                if ($row['higher_payable']) {
                    $anyHistHigher = true;
                }
                if ($row['removes_delivery_benefit']) {
                    $anyHistDelivLoss = true;
                }
                $histComparison[] = [
                    'gross_fee' => $row['gross_fee'],
                    'merchandise_subtotal' => $gross,
                    'automatic' => OverridePrice::safeScenarioDetail($histAuto['scenarios'][$idx]),
                    'proposed' => OverridePrice::safeScenarioDetail($propScenarios[$idx]),
                    'payable_delta' => $row['payable_delta'],
                    'higher_payable' => $row['higher_payable'],
                    'removes_delivery_benefit' => $row['removes_delivery_benefit'],
                    'delivery_benefit_lost' => $row['delivery_benefit_lost'],
                ];
            }
        }

        $anyPriorHigher = false;
        foreach ($priorComp['comparison'] as $row) {
            if ($row['higher_payable']) {
                $anyPriorHigher = true;
            }
        }

        $termsChanged = (bool) $prov['amendment_attestation']['commercial_terms_changed'];

        return [
            'is_preserved' => true,
            'provenance_kind' => $prov['kind'],
            'selection_mode' => $data['selection_mode'],
            'mode' => $override['mode'],
            'campaigns' => $override['campaigns'],
            'discretionary_discount' => $override['discretionary_discount'],
            'reason_code' => $override['reason_code'],
            'reason_detail' => $override['reason_detail'],
            'commercial_terms_changed' => $termsChanged,
            'requires_renewed_agreement' => $termsChanged,
            'any_higher_payable' => $anyPriorHigher,
            'any_removes_delivery_benefit' => false,
            'requires_higher_payable_acknowledgment' => false,
            'requires_delivery_benefit_loss_acknowledgment' => false,
            'attestation_notice' => OverrideRequest::PRESERVED_AMENDMENT_NOTICE,
            'attestation' => $prov['origin_attestation'],
            'amendment_attestation' => $prov['amendment_attestation'],
            'provenance' => [
                'kind' => $prov['kind'],
                'origin_revision' => $prov['origin_revision'],
                'prior_revision' => $prov['prior_revision'],
                'origin_attestation' => $prov['origin_attestation'],
                'amendment_attestation' => $prov['amendment_attestation'],
            ],
            'origin_comparison' => [
                'origin_revision' => $prov['origin_revision'],
                'origin_gross' => (int) $originComp['origin_gross'],
                'origin_applicable_campaigns' => array_values(array_map(
                    static fn (array $a): int => (int) $a['campaign'],
                    $originComp['origin_applicable'],
                )),
                'comparison' => $originRows,
            ],
            'prior_comparison' => [
                'prior_revision' => $prov['prior_revision'],
                'prior_gross' => (int) $priorComp['prior_gross'],
                'prior_delivery_agreed' => (bool) $priorComp['prior_delivery_agreed'],
                'prior_total_min' => (int) $priorComp['prior_total_min'],
                'prior_total_max' => (int) $priorComp['prior_total_max'],
                'comparison' => $priorComp['comparison'],
            ],
            'historical_automatic' => [
                'status' => $histAuto['status'],
                'any_higher_payable' => $anyHistHigher,
                'any_removes_delivery_benefit' => $anyHistDelivLoss,
                'comparison' => $histComparison,
            ],
            'proposed' => array_map(
                static fn (array $s): array => OverridePrice::safeScenarioDetail($s),
                $propScenarios,
            ),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function jsonSerialize(): array
    {
        return self::customerScenarios($this->data);
    }
}
