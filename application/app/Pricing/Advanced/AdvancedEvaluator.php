<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Pure, deterministic, versioned (bdt-net-v3) advanced promotion evaluator.
// Evaluates single promotions and explicitly mutually compatible combinations
// without modifying P4D NetPrice/Rule/Agreement/Offers or mutating campaign caps.
final class AdvancedEvaluator
{
    /**
     * Evaluate optimal valid promotions and deterministic unit-level allocations.
     *
     * @param  array<mixed>  $rawLines  Basket lines in P4D Agreement::scope format.
     * @param  array<mixed>  $fees  1 or 2 delivery fee scenarios in whole-taka poisha.
     * @param  list<RuleDefinition>  $rules  Validated promotion definitions (<= 32).
     * @param  ?Compatibility  $compatibility  Mutual compatibility graph (null = single offers only).
     * @param  string  $nowUtc  UTC timestamp ('Y-m-d H:i:s'), or '' when no rule has schedule bounds.
     * @param  ?string  $couponDigest  Optional 64-hex HMAC coupon digest.
     * @param  ?array<mixed>  $availability  D2 campaign availability map (null = all available; array = fail-closed).
     */
    public static function evaluate(
        array $rawLines,
        array $fees,
        array $rules,
        ?Compatibility $compatibility = null,
        string $nowUtc = '',
        ?string $couponDigest = null,
        ?array $availability = null,
        ?int $compatibilityVersion = null,
    ): AdvancedPrice {
        return self::evaluateWithMetrics($rawLines, $fees, $rules, $compatibility, $nowUtc, $couponDigest, $availability, $compatibilityVersion)['price'];
    }

    /**
     * Evaluate optimal valid promotions and return both the canonical bdt-net-v3 result
     * and exact instrumented execution metrics verifying runtime work against Workload bounds.
     *
     * @param  array<mixed>  $rawLines  Basket lines in P4D Agreement::scope format.
     * @param  array<mixed>  $fees  1 or 2 delivery fee scenarios in whole-taka poisha.
     * @param  list<RuleDefinition>  $rules  Validated promotion definitions (<= 32).
     * @param  ?Compatibility  $compatibility  Mutual compatibility graph (null = single offers only).
     * @param  string  $nowUtc  UTC timestamp ('Y-m-d H:i:s'), or '' when no rule has schedule bounds.
     * @param  ?string  $couponDigest  Optional 64-hex HMAC coupon digest.
     * @param  ?array<mixed>  $availability  D2 campaign availability map (null = all available; array = fail-closed).
     * @param  ?int  $compatibilityVersion  Immutable persisted offer_compatibilities version (null when non-persisted).
     * @return array{price: AdvancedPrice, metrics: EvaluationMetrics}
     */
    public static function evaluateWithMetrics(
        array $rawLines,
        array $fees,
        array $rules,
        ?Compatibility $compatibility = null,
        string $nowUtc = '',
        ?string $couponDigest = null,
        ?array $availability = null,
        ?int $compatibilityVersion = null,
    ): array {
        $state = self::prepareEvaluation($rawLines, $fees, $rules, $compatibility, $nowUtc, $couponDigest, $availability);

        $price = AdvancedPrice::fromData([
            'version' => AdvancedPrice::VERSION,
            'currency' => 'BDT',
            'coupon' => $couponDigest,
            'gross' => $state['gross'],
            'applicable' => $state['applicable'],
            'compatibility' => [
                'version' => $compatibilityVersion,
                'pairs' => $state['inducedPairs'],
            ],
            'scenarios' => $state['automaticScenarios'],
        ], $state['lines']);

        return ['price' => $price, 'metrics' => $state['metrics']];
    }

    /**
     * Evaluate a canonical D3 Instagram promotional override (single eligible alternative campaign or
     * fixed whole-taka discretionary merchandise discount) alongside the complete unmodified automatic
     * pricing baseline, returning an immutable self-verified bdt-net-v4 OverridePrice.
     *
     * Newly created overrides enforce R2 (exactly one genuine eligible campaign for alternative mode).
     * Pass $allowHistoricalMultiCampaign = true ONLY when replaying an immutable historical pre-R2
     * multi-campaign bdt-net-v4 record constructed via OverrideRequest::fromStoredData().
     *
     * @param  array<mixed>  $rawLines
     * @param  array<mixed>  $fees
     * @param  list<RuleDefinition>  $rules
     * @param  ?array<mixed>  $availability
     */
    public static function evaluateOverride(
        array $rawLines,
        array $fees,
        array $rules,
        ?Compatibility $compatibility,
        string $nowUtc,
        ?string $couponDigest,
        ?array $availability,
        ?int $compatibilityVersion,
        OverrideRequest $override,
        string $actor,
        int $epoch,
        bool $allowHistoricalMultiCampaign = false,
    ): OverridePrice {
        if ($actor !== 'owner:1' || $epoch <= 0) {
            throw PricingException::invalid('override_actor', 'Authenticated owner authorization is required.');
        }
        if ($override->isAlternative()
            && count($override->campaigns) !== 1
            && ! ($allowHistoricalMultiCampaign && $override->fromHistoricalRecord)) {
            throw PricingException::invalid('override_campaigns', 'Select exactly one eligible campaign for a manual alternative override.');
        }

        $state = self::prepareEvaluation($rawLines, $fees, $rules, $compatibility, $nowUtc, $couponDigest, $availability);
        $lines = $state['lines'];
        $gross = $state['gross'];
        $sortedFees = $state['sortedFees'];
        $autoScenarios = $state['automaticScenarios'];
        $proposedScenarios = self::materializeOverrideScenarios($state, $override, $nowUtc, $couponDigest, $availability);

        $comparison = [];
        $anyHigherPayable = false;
        $anyRemovesDelivery = false;
        foreach ($proposedScenarios as $idx => $propScen) {
            $row = OverridePrice::buildComparisonRow($autoScenarios[$idx], $propScen);
            $comparison[] = $row;
            if ($row['higher_payable']) {
                $anyHigherPayable = true;
            }
            if ($row['removes_delivery_benefit']) {
                $anyRemovesDelivery = true;
            }
        }

        return OverridePrice::fromData([
            'version' => OverridePrice::VERSION,
            'currency' => 'BDT',
            'coupon' => $couponDigest,
            'gross' => $gross,
            'applicable' => $state['applicable'],
            'compatibility' => [
                'version' => $compatibilityVersion,
                'pairs' => $state['inducedPairs'],
            ],
            'selection_mode' => $override->mode,
            'override' => [
                'mode' => $override->mode,
                'campaigns' => $override->campaigns,
                'discretionary_discount' => $override->discretionaryDiscount,
                'reason_code' => $override->reasonCode,
                'reason_detail' => $override->reasonDetail,
                'attestation' => [
                    'customer_agreed' => true,
                    'higher_payable_agreed' => $anyHigherPayable,
                    'delivery_benefit_loss_agreed' => $anyRemovesDelivery,
                    'kind' => OverrideRequest::ATTESTATION_KIND,
                    'actor' => $actor,
                    'epoch' => $epoch,
                    'recorded_at' => null,
                ],
                'comparison' => $comparison,
            ],
            'automatic' => [
                'scenarios' => $autoScenarios,
            ],
            'scenarios' => $proposedScenarios,
        ], $lines);
    }

    /**
     * Evaluate a truthful preserved historical override amendment (bdt-net-v5, R1) without
     * regenerating a fake automatic comparison from a restricted winner set or fabricating a fresh
     * override attestation.
     *
     * @param  array<mixed>  $rawLines
     * @param  array<mixed>  $fees
     * @param  list<RuleDefinition>  $preservedRules
     * @param  list<RuleDefinition>  $originApplicableDefs
     * @param  array<string, mixed>  $originData
     * @param  array<string, mixed>  $priorData
     */
    public static function evaluatePreservedOverride(
        array $rawLines,
        array $fees,
        array $preservedRules,
        ?Compatibility $preservedCompatibility,
        ?int $compatibilityVersion,
        ?string $couponDigest,
        OverrideRequest $storedOverride,
        string $provenanceKind,
        int $originRevision,
        string $originSeal,
        array $originData,
        array $originApplicableDefs,
        ?Compatibility $originCompatibility,
        int $priorRevision,
        string $priorSeal,
        array $priorData,
        bool $priorDeliveryAgreed,
        int $priorTotalMin,
        int $priorTotalMax,
        bool $commercialTermsChanged,
        string $actor,
        int $epoch,
    ): PreservedOverridePrice {
        if ($actor !== 'owner:1' || $epoch <= 0) {
            throw PricingException::invalid('override_actor', 'Authenticated owner authorization is required.');
        }
        if (! $storedOverride->fromHistoricalRecord) {
            throw PricingException::invariant('Preserved override evaluation requires a stored historical override request.');
        }
        if (! in_array($provenanceKind, [PreservedOverridePrice::KIND_PRESERVED_OVERRIDE, PreservedOverridePrice::KIND_PRESERVED_OVERRIDE_WINNERS], true)) {
            throw PricingException::invariant('Unknown preserved override provenance kind.');
        }

        $preservedAvail = [];
        foreach ($preservedRules as $r) {
            $preservedAvail[$r->campaign] = true;
        }
        $state = self::prepareEvaluation($rawLines, $fees, $preservedRules, $preservedCompatibility, '', $couponDigest, $preservedAvail);
        $lines = $state['lines'];
        $gross = $state['gross'];
        $sortedFees = $state['sortedFees'];
        $proposedScenarios = self::materializeOverrideScenarios($state, $storedOverride, '', $couponDigest, $preservedAvail);

        // 1. Original immutable automatic comparison & eligibility evidence from origin bdt-net-v4.
        $originAutoAll = $originData['automatic']['scenarios'];
        $originAgreedAll = $originData['scenarios'];
        $originCompAll = $originData['override']['comparison'];
        $originIndices = self::matchScenariosByFees($originAgreedAll, $sortedFees);
        $matchedOriginAuto = [];
        $matchedOriginAgreed = [];
        $matchedOriginComp = [];
        foreach ($originIndices as $oIdx) {
            $matchedOriginAuto[] = $originAutoAll[$oIdx];
            $matchedOriginAgreed[] = $originAgreedAll[$oIdx];
            $matchedOriginComp[] = $originCompAll[$oIdx];
        }

        // 2. Actual prior agreed entitlement vs proposed preserved amendment terms.
        $priorAll = $priorData['scenarios'];
        $priorIndices = self::matchScenariosByFees($priorAll, $sortedFees);
        $priorCompRows = [];
        foreach ($proposedScenarios as $idx => $propScen) {
            $priorCompRows[] = PreservedOverridePrice::buildPriorComparisonRow($priorAll[$priorIndices[$idx]], $propScen);
        }

        // 3. Truthful historical full-offer comparison ONLY when origin_applicable produces the exact
        // same automatic winners, discount, delivery benefit, and original-line allocations (zero discount
        // on added items) as origin_revision.automatic.scenarios; otherwise explicitly mark basis_differs.
        $originAvail = [];
        foreach ($originApplicableDefs as $def) {
            $originAvail[$def->campaign] = true;
        }
        $histAutoPrice = self::evaluate(
            $rawLines,
            $sortedFees,
            $originApplicableDefs,
            $originCompatibility,
            '',
            $couponDigest,
            $originAvail,
            $originData['compatibility']['version'],
        );
        $histScenarios = $histAutoPrice->data['scenarios'];
        if (self::isHistoricalAutomaticEquivalent($histScenarios, $matchedOriginAuto)) {
            $histCompRows = [];
            foreach ($proposedScenarios as $idx => $propScen) {
                $histCompRows[] = OverridePrice::buildComparisonRow($histScenarios[$idx], $propScen);
            }
            $historicalAutomatic = [
                'status' => PreservedOverridePrice::HISTORICAL_EQUIVALENT,
                'scenarios' => $histScenarios,
                'comparison' => $histCompRows,
            ];
        } else {
            $historicalAutomatic = [
                'status' => PreservedOverridePrice::HISTORICAL_BASIS_DIFFERS,
                'scenarios' => null,
                'comparison' => null,
            ];
        }

        return PreservedOverridePrice::fromData([
            'version' => PreservedOverridePrice::VERSION,
            'currency' => 'BDT',
            'coupon' => $couponDigest,
            'gross' => $gross,
            'applicable' => $state['applicable'],
            'compatibility' => [
                'version' => $compatibilityVersion,
                'pairs' => $state['inducedPairs'],
            ],
            'selection_mode' => $storedOverride->mode,
            'provenance' => [
                'kind' => $provenanceKind,
                'origin_revision' => $originRevision,
                'origin_seal' => $originSeal,
                'prior_revision' => $priorRevision,
                'prior_seal' => $priorSeal,
                'origin_attestation' => $originData['override']['attestation'],
                'amendment_attestation' => [
                    'commercial_terms_changed' => $commercialTermsChanged,
                    'renewed_agreement_recorded' => $commercialTermsChanged,
                    'kind' => $commercialTermsChanged
                        ? OverrideRequest::PRESERVED_AMENDMENT_ATTESTED_KIND
                        : OverrideRequest::PRESERVED_AMENDMENT_RECORDED_KIND,
                    'actor' => $actor,
                    'epoch' => $epoch,
                    'recorded_at' => null,
                ],
            ],
            'override' => [
                'mode' => $storedOverride->mode,
                'campaigns' => $storedOverride->campaigns,
                'discretionary_discount' => $storedOverride->discretionaryDiscount,
                'reason_code' => $storedOverride->reasonCode,
                'reason_detail' => $storedOverride->reasonDetail,
            ],
            'origin_comparison' => [
                'origin_gross' => (int) $originData['gross'],
                'origin_applicable' => $originData['applicable'],
                'origin_compatibility' => $originData['compatibility'],
                'automatic_scenarios' => $matchedOriginAuto,
                'agreed_scenarios' => $matchedOriginAgreed,
                'comparison' => $matchedOriginComp,
            ],
            'prior_comparison' => [
                'prior_gross' => (int) $priorData['gross'],
                'prior_delivery_agreed' => $priorDeliveryAgreed,
                'prior_total_min' => $priorTotalMin,
                'prior_total_max' => $priorTotalMax,
                'comparison' => $priorCompRows,
            ],
            'historical_automatic' => $historicalAutomatic,
            'scenarios' => $proposedScenarios,
        ], $lines);
    }

    /**
     * Enumerate every genuinely eligible single-campaign alternative offer (R2) for the current
     * basket with exact server-calculated comparison against the full automatic pricing baseline
     * (automatic compatible combinations remain intact and are the benchmark compared against).
     *
     * @param  array<mixed>  $rawLines
     * @param  array<mixed>  $fees
     * @param  list<RuleDefinition>  $rules
     * @param  ?array<mixed>  $availability
     * @return list<array<string, mixed>>
     */
    public static function eligibleOptions(
        array $rawLines,
        array $fees,
        array $rules,
        ?Compatibility $compatibility = null,
        string $nowUtc = '',
        ?string $couponDigest = null,
        ?array $availability = null,
    ): array {
        $state = self::prepareEvaluation($rawLines, $fees, $rules, $compatibility, $nowUtc, $couponDigest, $availability);
        $lines = $state['lines'];
        $gross = $state['gross'];
        $sortedFees = $state['sortedFees'];
        $autoScenarios = $state['automaticScenarios'];

        /** @var array<string, array{merch: ?MerchandiseSolution, delivery: ?RuleDefinition, campaigns: list<int>, rules: list<RuleDefinition>}> $candidates */
        $candidates = [];

        $register = static function (?MerchandiseSolution $merch, ?RuleDefinition $del) use (&$candidates, $sortedFees): void {
            if ($del !== null) {
                foreach ($sortedFees as $fee) {
                    if (min($fee, $del->value) <= 0) {
                        return;
                    }
                }
            }
            $ruleList = $merch !== null ? $merch->rules : [];
            if ($del !== null) {
                $ruleList[] = $del;
            }
            // R2: newly selected manual alternatives are restricted to exactly one genuine eligible campaign.
            if (count($ruleList) !== 1) {
                return;
            }
            $cids = [$ruleList[0]->campaign];
            $key = (string) $cids[0];
            if (! isset($candidates[$key])) {
                $candidates[$key] = ['merch' => $merch, 'delivery' => $del, 'campaigns' => $cids, 'rules' => $ruleList];
            }
        };

        foreach ($state['qualifiedDelivery'] as $delRule) {
            $register(null, $delRule);
        }
        foreach ($state['merchSolutions'] as $sol) {
            if (count($sol->rules) === 1) {
                $register($sol, null);
            }
        }

        $options = [];
        foreach ($candidates as $cand) {
            $propScens = [];
            $compRows = [];
            $matchesAuto = true;
            $anyHigher = false;
            $anyDelivLoss = false;
            foreach ($sortedFees as $idx => $fee) {
                $prop = self::materializeScenario($lines, $gross, $fee, $cand['merch'], $cand['delivery']);
                $propScens[] = $prop;
                $comp = OverridePrice::buildComparisonRow($autoScenarios[$idx], $prop);
                $compRows[] = $comp;
                if ($autoScenarios[$idx]['campaigns'] !== $cand['campaigns']) {
                    $matchesAuto = false;
                }
                if ($comp['higher_payable']) {
                    $anyHigher = true;
                }
                if ($comp['removes_delivery_benefit']) {
                    $anyDelivLoss = true;
                }
            }
            $options[] = [
                'campaigns' => $cand['campaigns'],
                'rules' => array_map(static fn (RuleDefinition $r): array => [
                    'campaign' => $r->campaign,
                    'version' => $r->version,
                    'name' => $r->name,
                    'type' => $r->type,
                    'scope' => $r->isDelivery() ? 'delivery' : 'merchandise',
                    'coupon' => $r->coupon !== null,
                ], $cand['rules']),
                'is_automatic_winner' => $matchesAuto,
                'any_higher_payable' => $anyHigher,
                'any_removes_delivery_benefit' => $anyDelivLoss,
                'scenarios' => $compRows,
            ];
        }

        usort($options, static fn (array $a, array $b): int => [
            $a['scenarios'][0]['proposed_total'],
            count($a['campaigns']),
            $a['campaigns'],
        ] <=> [
            $b['scenarios'][0]['proposed_total'],
            count($b['campaigns']),
            $b['campaigns'],
        ]);

        return $options;
    }

    /**
     * Deterministic proportional largest-remainder whole-taka unit allocation for an unconditional
     * discretionary merchandise discount across all basket units, tie-broken by canonical
     * (sku_id ASC, edition_id ASC, ordinal ASC) identity.
     *
     * @param  list<BasketLine>  $lines
     * @return list<array<string, mixed>>
     */
    public static function materializeDiscretionaryLines(array $lines, int $gross, int $discountPoisha): array
    {
        $grossTaka = ExactMath::takaFromPoisha($gross);
        $discountTaka = ExactMath::takaFromPoisha($discountPoisha);
        if ($grossTaka <= 0 || $discountTaka < 0 || $discountTaka > $grossTaka) {
            throw PricingException::invalid('override_discount_bounds', 'Discretionary discount out of merchandise subtotal bounds.');
        }

        $lineCount = count($lines);
        $basePerLine = array_fill(0, $lineCount, 0);
        $extraPerLine = array_fill(0, $lineCount, 0);

        if ($discountTaka > 0) {
            $leftTaka = $discountTaka;
            $lineRemainders = [];
            for ($i = 0; $i < $lineCount; $i++) {
                [$baseUnit, $remUnit] = ExactMath::mulDivMod($discountTaka, $lines[$i]->unitPriceTaka, $grossTaka);
                $basePerLine[$i] = $baseUnit;
                $leftTaka -= $lines[$i]->quantity * $baseUnit;
                if ($remUnit > 0) {
                    $lineRemainders[$i] = $remUnit;
                }
            }
            $lineOrder = array_keys($lineRemainders);
            usort($lineOrder, static fn (int $a, int $b): int => [$lineRemainders[$b], $a] <=> [$lineRemainders[$a], $b]);
            foreach ($lineOrder as $i) {
                if ($leftTaka <= 0) {
                    break;
                }
                $take = min($leftTaka, $lines[$i]->quantity);
                $extraPerLine[$i] = $take;
                $leftTaka -= $take;
            }
            if ($leftTaka !== 0) {
                throw PricingException::invariant('Discretionary unit remainder distribution failed conservation.');
            }
        }

        $resultLines = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $baseDiscPoisha = ExactMath::poishaFromTaka($basePerLine[$i]);
            $extraCnt = $extraPerLine[$i];
            $remCnt = $line->quantity - $extraCnt;
            $segments = [];
            $nextOrd = 1;
            $lineDiscount = 0;

            if ($extraCnt > 0) {
                $hiDisc = ExactMath::checkedAdd($baseDiscPoisha, ExactMath::POISHA_PER_TAKA);
                $segments[] = [
                    'from' => $nextOrd,
                    'qty' => $extraCnt,
                    'unit_net' => ExactMath::checkedSub($line->unitPrice, $hiDisc),
                    'unit_discount' => $hiDisc,
                    'role' => 'discretionary',
                    'campaign' => null,
                    'version' => null,
                ];
                $nextOrd += $extraCnt;
                $lineDiscount = ExactMath::checkedAdd($lineDiscount, ExactMath::checkedMul($extraCnt, $hiDisc));
            }
            if ($remCnt > 0) {
                $segments[] = [
                    'from' => $nextOrd,
                    'qty' => $remCnt,
                    'unit_net' => ExactMath::checkedSub($line->unitPrice, $baseDiscPoisha),
                    'unit_discount' => $baseDiscPoisha,
                    'role' => $baseDiscPoisha > 0 ? 'discretionary' : 'unused',
                    'campaign' => null,
                    'version' => null,
                ];
                $lineDiscount = ExactMath::checkedAdd($lineDiscount, ExactMath::checkedMul($remCnt, $baseDiscPoisha));
            }

            $resultLines[] = [
                'sku' => $line->skuId,
                'edition' => $line->editionId,
                'qty' => $line->quantity,
                'unit_price' => $line->unitPrice,
                'gross' => $line->lineTotal,
                'discount' => $lineDiscount,
                'net' => ExactMath::checkedSub($line->lineTotal, $lineDiscount),
                'segments' => $segments,
            ];
        }

        return $resultLines;
    }

    /**
     * Shared exact solver preparation for automatic evaluation, override evaluation, and eligible option discovery.
     *
     * @param  array<mixed>  $rawLines
     * @param  array<mixed>  $fees
     * @param  list<RuleDefinition>  $rules
     * @param  ?array<mixed>  $availability
     * @return array{
     *     lines: list<BasketLine>,
     *     gross: int,
     *     sortedFees: list<int>,
     *     applicable: list<array{campaign: int, version: int}>,
     *     inducedPairs: list<array{int, int}>,
     *     automaticScenarios: list<array<string, mixed>>,
     *     metrics: EvaluationMetrics,
     *     compat: Compatibility,
     *     allRulesById: array<int, RuleDefinition>,
     *     merchSolutions: array<string, MerchandiseSolution>,
     *     qualifiedDelivery: array<int, RuleDefinition>
     * }
     */
    private static function prepareEvaluation(
        array $rawLines,
        array $fees,
        array $rules,
        ?Compatibility $compatibility,
        string $nowUtc,
        ?string $couponDigest,
        ?array $availability,
    ): array {
        ExactMath::assert64Bit();

        $normalized = BasketLine::normalizeAll($rawLines);
        $lines = $normalized['lines'];
        $gross = $normalized['gross'];
        $totalUnits = $normalized['totalUnits'];

        $sortedFees = self::validateFees($fees, $gross);
        self::validateCoupon($couponDigest);
        self::validateAvailability($availability);

        $compat = $compatibility ?? Compatibility::none($rules);
        $compat->assertMatchesRules($rules);
        $workload = Workload::assertValid($rules, $compat);

        $counters = [
            'standaloneRuleSolves' => 0,
            'standaloneFlowSolves' => 0,
            'standaloneSpendScans' => 0,
            'cliqueComponentsSolved' => 0,
            'cliqueComponentCacheHits' => 0,
            'overlappingSearchFlowSolves' => 0,
            'overlappingLexFlowSolves' => 0,
        ];

        // Canonical rule ordering: priority DESC, campaign ASC.
        $orderedRules = $rules;
        usort($orderedRules, static fn (RuleDefinition $a, RuleDefinition $b): int => [$b->priority, $a->campaign] <=> [$a->priority, $b->campaign]);

        /** @var array<int, RuleDefinition> $allRulesById */
        $allRulesById = [];
        // Filter active rules by schedule, coupon and D2 availability (fail-closed when map supplied).
        /** @var array<int, RuleDefinition> $activeById */
        $activeById = [];
        /** @var list<RuleDefinition> $activeMerch */
        $activeMerch = [];
        /** @var list<RuleDefinition> $activeDelivery */
        $activeDelivery = [];

        foreach ($orderedRules as $rule) {
            $allRulesById[$rule->campaign] = $rule;
            if ($availability !== null && ($availability[$rule->campaign] ?? false) !== true) {
                continue;
            }
            if (($rule->start !== null || $rule->end !== null) && $nowUtc === '') {
                throw PricingException::invalid('now_utc', 'UTC evaluation timestamp is required for scheduled promotions.');
            }
            if (! $rule->isActiveAt($nowUtc) || ! $rule->matchesCoupon($couponDigest)) {
                continue;
            }
            $activeById[$rule->campaign] = $rule;
            if ($rule->isDelivery()) {
                $activeDelivery[] = $rule;
            } else {
                $activeMerch[] = $rule;
            }
        }

        // 1. Evaluate qualifying delivery rules (independent of merchandise unit assignment).
        /** @var array<int, RuleDefinition> $qualifiedDelivery */
        $qualifiedDelivery = [];
        /** @var array<int, int> $applicableMap campaign => version */
        $applicableMap = [];
        $maxFee = max($sortedFees);

        foreach ($activeDelivery as $rule) {
            $eligAmount = 0;
            $eligQty = 0;
            foreach ($lines as $line) {
                if ($rule->qualifier->matches($line)) {
                    $eligAmount = ExactMath::checkedAdd($eligAmount, $line->lineTotal);
                    $eligQty += $line->quantity;
                }
            }
            if ($eligQty > 0 && $eligQty >= $rule->quantity && $eligAmount >= $rule->spend) {
                $qualifiedDelivery[$rule->campaign] = $rule;
                if (min($maxFee, $rule->value) > 0) {
                    $applicableMap[$rule->campaign] = $rule->version;
                }
            }
        }

        // 2. Solve single merchandise rules once (fee-independent).
        /** @var array<int, MerchandiseSolution> $singleMerchSolutions */
        $singleMerchSolutions = [];
        /** @var array<string, MerchandiseSolution> $merchSolutions key => solution */
        $merchSolutions = [];

        foreach ($activeMerch as $rule) {
            $counters['standaloneRuleSolves']++;
            $singleMetrics = ['standaloneFlowSolves' => 0, 'standaloneSpendScans' => 0];
            $sol = SingleRuleSolver::solve($lines, $rule, $singleMetrics);
            $counters['standaloneFlowSolves'] += $singleMetrics['standaloneFlowSolves'];
            $counters['standaloneSpendScans'] += $singleMetrics['standaloneSpendScans'];
            if ($sol !== null && $sol->totalExactBps > 0) {
                $singleMerchSolutions[$rule->campaign] = $sol;
                $merchSolutions[(string) $rule->campaign] = $sol;
                $applicableMap[$rule->campaign] = $rule->version;
            }
        }

        // 3. Collect unique active merchandise cliques of size 2..3 from validated workload cliques.
        /** @var array<string, list<RuleDefinition>> $uniqueMerchCliques */
        $uniqueMerchCliques = [];
        foreach ($workload->cliques as $cliqueIds) {
            $merchInClique = [];
            $allActive = true;
            foreach ($cliqueIds as $cid) {
                if (! isset($activeById[$cid])) {
                    $allActive = false;
                    break;
                }
                if ($activeById[$cid]->isMerchandise()) {
                    $merchInClique[] = $activeById[$cid];
                }
            }
            if (! $allActive || count($merchInClique) < 2) {
                continue;
            }
            $possible = true;
            foreach ($merchInClique as $mRule) {
                if (! isset($singleMerchSolutions[$mRule->campaign])) {
                    $possible = false;
                    break;
                }
            }
            if (! $possible) {
                continue;
            }
            $key = implode(',', array_map(static fn (RuleDefinition $r): string => (string) $r->campaign, $merchInClique));
            $uniqueMerchCliques[$key] = $merchInClique;
        }

        /** @var array<string, ?MerchandiseSolution> $componentCache */
        $componentCache = [];
        foreach ($uniqueMerchCliques as $key => $cliqueMerch) {
            $sol = self::solveMerchandiseClique($lines, $totalUnits, $cliqueMerch, $singleMerchSolutions, $componentCache, $counters);
            if ($sol !== null) {
                $merchSolutions[$key] = $sol;
            }
        }

        // 4. Select exact optimal valid combination for each delivery fee scenario.
        $scenarios = [];
        foreach ($sortedFees as $fee) {
            $best = self::selectBestForFee($lines, $gross, $fee, $merchSolutions, $qualifiedDelivery, $compat);
            $scenarios[] = self::materializeScenario($lines, $gross, $fee, $best['merch'], $best['delivery']);
        }

        ksort($applicableMap, SORT_NUMERIC);
        $applicable = [];
        foreach ($applicableMap as $cid => $ver) {
            $applicable[] = ['campaign' => $cid, 'version' => $ver];
        }

        $inducedPairs = [];
        foreach ($compat->pairs() as [$a, $b]) {
            if (isset($applicableMap[$a]) && isset($applicableMap[$b])) {
                $inducedPairs[] = [$a, $b];
            }
        }

        $metrics = new EvaluationMetrics(
            standaloneRuleSolves: $counters['standaloneRuleSolves'],
            standaloneFlowSolves: $counters['standaloneFlowSolves'],
            standaloneSpendScans: $counters['standaloneSpendScans'],
            cliqueComponentsSolved: $counters['cliqueComponentsSolved'],
            cliqueComponentCacheHits: $counters['cliqueComponentCacheHits'],
            overlappingSearchFlowSolves: $counters['overlappingSearchFlowSolves'],
            overlappingLexFlowSolves: $counters['overlappingLexFlowSolves'],
            feeScenariosEvaluated: count($sortedFees),
            workloadReport: $workload,
        );

        if ($metrics->totalFlowSolves > $workload->estimatedFlowSolves
            || $metrics->standaloneFlowSolves > $workload->standaloneFlowSolves
            || $metrics->overlappingFlowSolves > $workload->overlappingFlowSolves
            || $metrics->standaloneSpendScans > $workload->standaloneSpendScans) {
            throw PricingException::invariant('Actual evaluation workload exceeded conservative publication bound.');
        }

        return [
            'lines' => $lines,
            'gross' => $gross,
            'sortedFees' => $sortedFees,
            'applicable' => $applicable,
            'inducedPairs' => $inducedPairs,
            'automaticScenarios' => $scenarios,
            'metrics' => $metrics,
            'compat' => $compat,
            'allRulesById' => $allRulesById,
            'merchSolutions' => $merchSolutions,
            'qualifiedDelivery' => $qualifiedDelivery,
        ];
    }

    /**
     * Solve a mutually compatible clique of 2 or 3 merchandise rules by decomposing
     * into runtime basket-line connected components.
     *
     * @param  list<BasketLine>  $lines
     * @param  list<RuleDefinition>  $cliqueMerch  Sorted canonically (priority DESC, campaign ASC).
     * @param  array<int, MerchandiseSolution>  $singleSolutions
     * @param  array<string, ?MerchandiseSolution>  $componentCache
     * @param  array{standaloneRuleSolves: int, standaloneFlowSolves: int, standaloneSpendScans: int, cliqueComponentsSolved: int, cliqueComponentCacheHits: int, overlappingSearchFlowSolves: int, overlappingLexFlowSolves: int}  $counters
     */
    private static function solveMerchandiseClique(
        array $lines,
        int $totalUnits,
        array $cliqueMerch,
        array $singleSolutions,
        array &$componentCache,
        array &$counters,
    ): ?MerchandiseSolution {
        $mCount = count($cliqueMerch);
        $lineCount = count($lines);

        // Determine which basket lines each rule can touch (qualifier or reward).
        /** @var list<array<int, bool>> $touches */
        $touches = [];
        for ($j = 0; $j < $mCount; $j++) {
            $rule = $cliqueMerch[$j];
            $t = [];
            foreach ($lines as $i => $line) {
                if ($rule->qualifier->matches($line) || $rule->reward->matches($line)) {
                    $t[$i] = true;
                }
            }
            $touches[] = $t;
        }

        // Partition rules into runtime connected components based on shared eligible basket lines.
        $visited = array_fill(0, $mCount, false);
        $qualCounts = array_fill(0, $lineCount, array_fill(0, $mCount, 0));
        $rewardCounts = array_fill(0, $lineCount, array_fill(0, $mCount, 0));
        $repetitions = array_fill(0, $mCount, 1);
        $exactBenefits = array_fill(0, $mCount, 0);
        $totalExact = 0;

        for ($start = 0; $start < $mCount; $start++) {
            if ($visited[$start]) {
                continue;
            }
            $compRuleIdx = [];
            $queue = [$start];
            $visited[$start] = true;
            while ($queue !== []) {
                $cur = array_shift($queue);
                $compRuleIdx[] = $cur;
                for ($next = 0; $next < $mCount; $next++) {
                    if (! $visited[$next] && array_intersect_key($touches[$cur], $touches[$next]) !== []) {
                        $visited[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
            sort($compRuleIdx, SORT_NUMERIC);

            if (count($compRuleIdx) === 1) {
                $j = $compRuleIdx[0];
                $rule = $cliqueMerch[$j];
                $sol = $singleSolutions[$rule->campaign] ?? null;
                if ($sol === null) {
                    return null;
                }
                $repetitions[$j] = $sol->repetitions[0];
                $exactBenefits[$j] = $sol->exactBenefitBps[0];
                $totalExact = ExactMath::checkedAdd($totalExact, $sol->exactBenefitBps[0], ExactMath::MAX_TAKA_BPS);
                for ($i = 0; $i < $lineCount; $i++) {
                    $qualCounts[$i][$j] = $sol->qualCounts[$i][0];
                    $rewardCounts[$i][$j] = $sol->rewardCounts[$i][0];
                }

                continue;
            }

            // Runtime overlapping component of size 2 or 3:
            // All overlapping compatible merchandise rules are validated linear-for-overlap
            // (percent, bxgy, mix_match(percent), spend == 0) by Compatibility.
            $compRules = array_map(static fn (int $idx): RuleDefinition => $cliqueMerch[$idx], $compRuleIdx);
            $compLineIndices = [];
            foreach ($compRuleIdx as $idx) {
                foreach (array_keys($touches[$idx]) as $li) {
                    $compLineIndices[$li] = true;
                }
            }
            $compLineList = array_keys($compLineIndices);
            sort($compLineList, SORT_NUMERIC);
            $compLines = array_map(static fn (int $li): BasketLine => $lines[$li], $compLineList);

            $compKey = implode(',', array_map(static fn (RuleDefinition $r): string => (string) $r->campaign, $compRules));
            if (array_key_exists($compKey, $componentCache)) {
                $counters['cliqueComponentCacheHits']++;
                $compSol = $componentCache[$compKey];
            } else {
                $counters['cliqueComponentsSolved']++;
                $compSol = self::solveOverlappingLinearComponent($compLines, $compRules, $counters);
                $componentCache[$compKey] = $compSol;
            }
            if ($compSol === null) {
                return null;
            }

            foreach ($compRuleIdx as $localJ => $globalJ) {
                $repetitions[$globalJ] = $compSol->repetitions[$localJ];
                $exactBenefits[$globalJ] = $compSol->exactBenefitBps[$localJ];
                $totalExact = ExactMath::checkedAdd($totalExact, $compSol->exactBenefitBps[$localJ], ExactMath::MAX_TAKA_BPS);
                foreach ($compLineList as $localI => $globalI) {
                    $qualCounts[$globalI][$globalJ] = $compSol->qualCounts[$localI][$localJ];
                    $rewardCounts[$globalI][$globalJ] = $compSol->rewardCounts[$localI][$localJ];
                }
            }
        }

        // Verify total assigned units per line never exceed quantity and every rule has > 0 benefit.
        foreach ($exactBenefits as $b) {
            if ($b <= 0) {
                return null;
            }
        }
        $totalAssigned = 0;
        for ($i = 0; $i < $lineCount; $i++) {
            $used = array_sum($qualCounts[$i]) + array_sum($rewardCounts[$i]);
            if ($used > $lines[$i]->quantity) {
                throw PricingException::invariant('Line unit capacity exceeded during clique assembly.');
            }
            $totalAssigned += $used;
        }
        if ($totalAssigned > $totalUnits) {
            throw PricingException::invariant('Basket unit capacity exceeded.');
        }

        return new MerchandiseSolution(
            rules: $cliqueMerch,
            repetitions: $repetitions,
            exactBenefitBps: $exactBenefits,
            qualCounts: $qualCounts,
            rewardCounts: $rewardCounts,
            totalExactBps: $totalExact,
        );
    }

    /**
     * Exact solver for an overlapping linear connected component of 2 or 3 merchandise rules
     * using exact concave binary search on repetition counts + FlowSolver.
     *
     * @param  list<BasketLine>  $lines
     * @param  list<RuleDefinition>  $rules
     * @param  array{standaloneRuleSolves: int, standaloneFlowSolves: int, standaloneSpendScans: int, cliqueComponentsSolved: int, cliqueComponentCacheHits: int, overlappingSearchFlowSolves: int, overlappingLexFlowSolves: int}  $counters
     */
    private static function solveOverlappingLinearComponent(array $lines, array $rules, array &$counters): ?MerchandiseSolution
    {
        $p = count($rules);
        $lineCount = count($lines);
        $compUnits = 0;
        foreach ($lines as $line) {
            $compUnits += $line->quantity;
        }

        // Precompute per-rule feasibility upper bounds on repetition count and static role metadata.
        $repIndices = [];
        $repMax = [];
        $minNonRepUnits = 0;

        for ($j = 0; $j < $p; $j++) {
            $rule = $rules[$j];
            if (! $rule->isLinearForOverlap()) {
                throw PricingException::invariant('Non-linear rule entered overlapping flow component.');
            }
            if ($rule->isRepeatable()) {
                $kCap = self::maxFeasibleRepsForRule($lines, $rule);
                if ($kCap <= 0) {
                    return null;
                }
                $repIndices[] = $j;
                $repMax[$j] = $kCap;
            } else {
                $minNonRepUnits += max(1, $rule->quantity);
            }
        }

        // Tighten repetition upper bounds by total available component units minus other rules' minimum units.
        foreach ($repIndices as $j) {
            $otherMin = $minNonRepUnits;
            foreach ($repIndices as $other) {
                if ($other !== $j) {
                    $otherMin += $rules[$other]->minUnitsPerRepetition();
                }
            }
            $avail = $compUnits - $otherMin;
            if ($avail < $rules[$j]->minUnitsPerRepetition()) {
                return null;
            }
            $repMax[$j] = min($repMax[$j], intdiv($avail, $rules[$j]->minUnitsPerRepetition()));
        }

        // Precompute role weights (shared across all repetition evaluations).
        /** @var list<array{type: string, ruleIdx: int, weights: array<int, int>}> $roleSpecs */
        $roleSpecs = [];
        $lineHasPercent = array_fill(0, $lineCount, false);

        for ($j = 0; $j < $p; $j++) {
            $rule = $rules[$j];
            if ($rule->type === 'bxgy') {
                $qW = [];
                $rW = [];
                foreach ($lines as $i => $line) {
                    if ($rule->qualifier->matches($line)) {
                        $qW[$i] = 0;
                    }
                    if ($rule->reward->matches($line)) {
                        $rW[$i] = $rule->unitRewardBenefitBps($line);
                    }
                }
                $roleSpecs[] = ['type' => 'q', 'ruleIdx' => $j, 'weights' => $qW];
                $roleSpecs[] = ['type' => 'r', 'ruleIdx' => $j, 'weights' => $rW];
            } elseif ($rule->type === 'mix_match') {
                $rW = [];
                foreach ($lines as $i => $line) {
                    if ($rule->reward->matches($line)) {
                        $rW[$i] = $rule->unitRewardBenefitBps($line);
                    }
                }
                $roleSpecs[] = ['type' => 'm', 'ruleIdx' => $j, 'weights' => $rW];
            } else {
                // percent
                $rW = [];
                foreach ($lines as $i => $line) {
                    if ($rule->reward->matches($line)) {
                        $rW[$i] = $rule->unitRewardBenefitBps($line);
                        $lineHasPercent[$i] = true;
                    }
                }
                $roleSpecs[] = ['type' => 'p', 'ruleIdx' => $j, 'weights' => $rW];
            }
        }

        // Unused role: omit lines eligible for any active percent rule to enforce maximal-eligibility invariant.
        $uW = [];
        for ($i = 0; $i < $lineCount; $i++) {
            if (! $lineHasPercent[$i]) {
                $uW[$i] = 0;
            }
        }
        $roleSpecs[] = ['type' => 'u', 'ruleIdx' => -1, 'weights' => $uW];

        /** @var array<string, int> $memo */
        $memo = [];
        $evalBenefit = static function (array $reps) use ($lines, $rules, $roleSpecs, $compUnits, &$memo, &$counters): int {
            $key = implode(':', $reps);
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            $roles = self::buildRolesForReps($rules, $roleSpecs, $reps, $compUnits);
            $counters['overlappingSearchFlowSolves']++;
            $res = FlowSolver::solve($lines, $roles, false);

            return $memo[$key] = $res === null ? -1 : $res['benefit_bps'];
        };

        $rCount = count($repIndices);
        $bestReps = null;
        $bestBenefit = -1;
        $directFinal = null;

        $consider = static function (array $reps, int $benefit) use (&$bestReps, &$bestBenefit): void {
            if ($benefit <= 0) {
                return;
            }
            if ($benefit > $bestBenefit || ($benefit === $bestBenefit && $bestReps !== null && self::compareIntLists($reps, $bestReps) < 0)) {
                $bestBenefit = $benefit;
                $bestReps = $reps;
            }
        };

        if ($rCount === 0) {
            // Overlapping percent-only rules: single direct lex-refined FlowSolver call (no redundant search solve).
            $reps = array_fill(0, $p, 1);
            $roles = self::buildRolesForReps($rules, $roleSpecs, $reps, $compUnits);
            $counters['overlappingLexFlowSolves']++;
            $directFinal = FlowSolver::solve($lines, $roles, true);
            if ($directFinal === null || $directFinal['benefit_bps'] <= 0) {
                return null;
            }
            $bestReps = $reps;
            $bestBenefit = $directFinal['benefit_bps'];
        } elseif ($rCount === 1) {
            $j0 = $repIndices[0];
            $base = array_fill(0, $p, 1);
            [$kBest, $val] = self::binarySearchConcaveRep($j0, $repMax[$j0], $base, $evalBenefit);
            if ($val > 0) {
                $base[$j0] = $kBest;
                $consider($base, $val);
            }
        } elseif ($rCount === 2) {
            // Iterate smaller repetition cap, binary-search larger repetition cap.
            [$jSmall, $jLarge] = $repMax[$repIndices[0]] <= $repMax[$repIndices[1]]
                ? [$repIndices[0], $repIndices[1]]
                : [$repIndices[1], $repIndices[0]];
            $base = array_fill(0, $p, 1);
            for ($ks = 1; $ks <= $repMax[$jSmall]; $ks++) {
                $base[$jSmall] = $ks;
                $maxLarge = min(
                    $repMax[$jLarge],
                    intdiv(max(0, $compUnits - $minNonRepUnits - $ks * $rules[$jSmall]->minUnitsPerRepetition()), $rules[$jLarge]->minUnitsPerRepetition()),
                );
                if ($maxLarge < 1) {
                    break;
                }
                [$kl, $val] = self::binarySearchConcaveRep($jLarge, $maxLarge, $base, $evalBenefit);
                if ($val > 0) {
                    $cand = $base;
                    $cand[$jLarge] = $kl;
                    $consider($cand, $val);
                }
            }
        } else {
            // 3 overlapping repeatables: iterate two smaller caps, binary-search largest cap.
            $sortedRep = $repIndices;
            usort($sortedRep, static fn (int $a, int $b): int => [$repMax[$a], $a] <=> [$repMax[$b], $b]);
            [$j0, $j1, $j2] = $sortedRep;
            $base = array_fill(0, $p, 1);
            for ($k0 = 1; $k0 <= $repMax[$j0]; $k0++) {
                $base[$j0] = $k0;
                $remAfter0 = $compUnits - $minNonRepUnits - $k0 * $rules[$j0]->minUnitsPerRepetition();
                if ($remAfter0 < $rules[$j1]->minUnitsPerRepetition() + $rules[$j2]->minUnitsPerRepetition()) {
                    break;
                }
                $maxK1 = min($repMax[$j1], intdiv($remAfter0 - $rules[$j2]->minUnitsPerRepetition(), $rules[$j1]->minUnitsPerRepetition()));
                for ($k1 = 1; $k1 <= $maxK1; $k1++) {
                    $base[$j1] = $k1;
                    $remAfter1 = $remAfter0 - $k1 * $rules[$j1]->minUnitsPerRepetition();
                    $maxK2 = min($repMax[$j2], intdiv($remAfter1, $rules[$j2]->minUnitsPerRepetition()));
                    if ($maxK2 < 1) {
                        break;
                    }
                    [$k2, $val] = self::binarySearchConcaveRep($j2, $maxK2, $base, $evalBenefit);
                    if ($val > 0) {
                        $cand = $base;
                        $cand[$j2] = $k2;
                        $consider($cand, $val);
                    }
                }
            }
        }

        if ($bestReps === null || $bestBenefit <= 0) {
            return null;
        }

        if ($directFinal !== null) {
            $final = $directFinal;
        } else {
            // Single final FlowSolver run with exact complementary-slackness lexicographic refinement.
            $finalRoles = self::buildRolesForReps($rules, $roleSpecs, $bestReps, $compUnits);
            $counters['overlappingLexFlowSolves']++;
            $final = FlowSolver::solve($lines, $finalRoles, true);
            if ($final === null || $final['benefit_bps'] !== $bestBenefit) {
                throw PricingException::invariant('Final lexicographic flow solve disagreed with optimal benefit.');
            }
        }

        $qualCounts = array_fill(0, $lineCount, array_fill(0, $p, 0));
        $rewardCounts = array_fill(0, $lineCount, array_fill(0, $p, 0));
        $exactBenefits = array_fill(0, $p, 0);

        foreach ($roleSpecs as $rIdx => $spec) {
            $j = $spec['ruleIdx'];
            if ($j < 0) {
                continue;
            }
            for ($i = 0; $i < $lineCount; $i++) {
                $assigned = $final['flow'][$i][$rIdx];
                if ($assigned <= 0) {
                    continue;
                }
                if ($spec['type'] === 'q') {
                    $qualCounts[$i][$j] = $assigned;
                } else {
                    $rewardCounts[$i][$j] = $assigned;
                    $exactBenefits[$j] = ExactMath::checkedAdd(
                        $exactBenefits[$j],
                        $assigned * $spec['weights'][$i],
                        ExactMath::MAX_TAKA_BPS,
                    );
                }
            }
        }

        foreach ($exactBenefits as $b) {
            if ($b <= 0) {
                return null;
            }
        }

        return new MerchandiseSolution(
            rules: $rules,
            repetitions: $bestReps,
            exactBenefitBps: $exactBenefits,
            qualCounts: $qualCounts,
            rewardCounts: $rewardCounts,
            totalExactBps: $final['benefit_bps'],
        );
    }

    /**
     * Binary search for the smallest feasible k in [1..$kMax] maximizing concave $eval($reps).
     * Handles the possibility that feasible k is a contiguous sub-interval [1..$feasHi]
     * (where infeasible k returns -1).
     *
     * @param  list<int>  $baseReps
     * @param  callable(list<int>): int  $eval
     * @return array{int, int}
     */
    private static function binarySearchConcaveRep(int $j, int $kMax, array $baseReps, callable $eval): array
    {
        // Note: if k is feasible, any k' in [1..k] is also feasible in our flow polytope
        // because reducing a repeatable rule's demand frees units into unused/percent roles
        // (and all percent rules' lower bounds remain satisfied). Therefore feasible k is [1..feasHi].
        $at = static function (int $k) use ($j, $baseReps, $eval): int {
            $reps = $baseReps;
            $reps[$j] = $k;

            return $eval($reps);
        };

        if ($at(1) < 0) {
            return [1, -1];
        }
        if ($kMax === 1) {
            return [1, $at(1)];
        }

        $lo = 1;
        $hi = $kMax;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            $v1 = $at($mid);
            $v2 = $at($mid + 1);
            if ($v1 >= $v2) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return [$lo, $at($lo)];
    }

    /**
     * @param  list<RuleDefinition>  $rules
     * @param  list<array{type: string, ruleIdx: int, weights: array<int, int>}>  $roleSpecs
     * @param  list<int>  $reps
     * @return list<array{lo: int, hi: int, weights: array<int, int>}>
     */
    private static function buildRolesForReps(array $rules, array $roleSpecs, array $reps, int $compUnits): array
    {
        $roles = [];
        foreach ($roleSpecs as $spec) {
            $j = $spec['ruleIdx'];
            if ($spec['type'] === 'q') {
                $need = $reps[$j] * $rules[$j]->buyQuantity;
                $roles[] = ['lo' => $need, 'hi' => $need, 'weights' => $spec['weights']];
            } elseif ($spec['type'] === 'r') {
                $need = $reps[$j] * $rules[$j]->getQuantity;
                $roles[] = ['lo' => $need, 'hi' => $need, 'weights' => $spec['weights']];
            } elseif ($spec['type'] === 'm') {
                $need = $reps[$j] * $rules[$j]->bundleQuantity;
                $roles[] = ['lo' => $need, 'hi' => $need, 'weights' => $spec['weights']];
            } elseif ($spec['type'] === 'p') {
                $roles[] = ['lo' => max(1, $rules[$j]->quantity), 'hi' => $compUnits, 'weights' => $spec['weights']];
            } else {
                $roles[] = ['lo' => 0, 'hi' => $compUnits, 'weights' => $spec['weights']];
            }
        }

        return $roles;
    }

    /** @param list<BasketLine> $lines */
    private static function maxFeasibleRepsForRule(array $lines, RuleDefinition $rule): int
    {
        if ($rule->type === 'mix_match') {
            $n = 0;
            foreach ($lines as $line) {
                if ($rule->reward->matches($line)) {
                    $n += $line->quantity;
                }
            }

            return min($rule->maxRepetitions, intdiv($n, $rule->bundleQuantity));
        }

        $nQ = 0;
        $nR = 0;
        $nQR = 0;
        foreach ($lines as $line) {
            $isQ = $rule->qualifier->matches($line);
            $isR = $rule->reward->matches($line);
            if ($isQ && $isR) {
                $nQR += $line->quantity;
            } elseif ($isQ) {
                $nQ += $line->quantity;
            } elseif ($isR) {
                $nR += $line->quantity;
            }
        }

        return min(
            $rule->maxRepetitions,
            intdiv($nQ + $nQR, $rule->buyQuantity),
            intdiv($nR + $nQR, $rule->getQuantity),
            intdiv($nQ + $nR + $nQR, $rule->buyQuantity + $rule->getQuantity),
        );
    }

    /**
     * Select the exact optimal valid candidate for a specific delivery fee scenario (D5 / L1):
     * 1. total payable ASC (equivalently total whole-taka savings DESC)
     * 2. selected campaign count ASC (prefers fewer campaigns on identical whole-taka payable, protecting D2 caps)
     * 3. canonical rule priority DESC / stable campaign ID ASC lexicographically
     * 4. exact pre-rounding merchandise benefit bps DESC (never overrides fewer campaigns or priority/rule-ID ties)
     *
     * @param  list<BasketLine>  $lines
     * @param  array<string, MerchandiseSolution>  $merchSolutions
     * @param  array<int, RuleDefinition>  $qualifiedDelivery
     * @return array{merch: ?MerchandiseSolution, delivery: ?RuleDefinition}
     */
    private static function selectBestForFee(
        array $lines,
        int $gross,
        int $fee,
        array $merchSolutions,
        array $qualifiedDelivery,
        Compatibility $compat,
    ): array {
        $bestMerch = null;
        $bestDel = null;
        $bestTotal = $gross + $fee;
        $bestCount = 0;
        /** @var list<array{int, int}> $bestRuleKeys */
        $bestRuleKeys = [];
        $bestExactBps = 0;

        $consider = static function (?MerchandiseSolution $merch, ?RuleDefinition $del) use (
            $gross,
            $fee,
            &$bestMerch,
            &$bestDel,
            &$bestTotal,
            &$bestCount,
            &$bestRuleKeys,
            &$bestExactBps,
        ): void {
            $merchDisc = $merch !== null ? $merch->totalMerchandiseDiscountPoisha() : 0;
            $delDisc = $del !== null ? min($fee, $del->value) : 0;
            if ($del !== null && $delDisc <= 0) {
                return;
            }
            $total = $gross + $fee - $merchDisc - $delDisc;
            $selectedRules = $merch !== null ? $merch->rules : [];
            if ($del !== null) {
                $selectedRules[] = $del;
            }
            usort($selectedRules, static fn (RuleDefinition $a, RuleDefinition $b): int => [$b->priority, $a->campaign] <=> [$a->priority, $b->campaign]);
            $count = count($selectedRules);
            $ruleKeys = array_map(static fn (RuleDefinition $r): array => [-$r->priority, $r->campaign], $selectedRules);
            $exactBps = $merch !== null ? $merch->totalExactBps : 0;

            $better = false;
            if ($total < $bestTotal) {
                $better = true;
            } elseif ($total === $bestTotal) {
                if ($count < $bestCount) {
                    $better = true;
                } elseif ($count === $bestCount) {
                    $cmp = self::compareRuleKeyLists($ruleKeys, $bestRuleKeys);
                    if ($cmp < 0 || ($cmp === 0 && $exactBps > $bestExactBps)) {
                        $better = true;
                    }
                }
            }

            if ($better) {
                $bestMerch = $merch;
                $bestDel = $del;
                $bestTotal = $total;
                $bestCount = $count;
                $bestRuleKeys = $ruleKeys;
                $bestExactBps = $exactBps;
            }
        };

        // Delivery-only candidates
        foreach ($qualifiedDelivery as $delRule) {
            $consider(null, $delRule);
        }

        // Merchandise-only and Merchandise + compatible Delivery candidates
        foreach ($merchSolutions as $sol) {
            $consider($sol, null);
            foreach ($qualifiedDelivery as $delRule) {
                $allCompat = true;
                foreach ($sol->rules as $mRule) {
                    if (! $compat->areCompatible($mRule->campaign, $delRule->campaign)) {
                        $allCompat = false;
                        break;
                    }
                }
                if ($allCompat) {
                    $consider($sol, $delRule);
                }
            }
        }

        return ['merch' => $bestMerch, 'delivery' => $bestDel];
    }

    /**
     * Two-stage D1 allocation and compact contiguous ordinal segment builder:
     * Stage 1 allocates aggregate whole-taka merchandise discount to rules via largest remainder.
     * Stage 2 allocates each rule's whole-taka discount to its rewarded units via largest remainder
     * with canonical (sku_id, edition_id, ordinal) tie-breaking.
     *
     * @param  list<BasketLine>  $lines
     * @return array<string, mixed>
     */
    private static function materializeScenario(
        array $lines,
        int $gross,
        int $fee,
        ?MerchandiseSolution $merch,
        ?RuleDefinition $deliveryRule,
    ): array {
        $lineCount = count($lines);
        $deliverySaving = $deliveryRule !== null ? min($fee, $deliveryRule->value) : 0;
        $exactTotalBps = $merch !== null ? $merch->totalExactBps : 0;
        $totalDiscountTaka = ExactMath::ceilTakaBpsToTaka($exactTotalBps);
        $totalDiscount = ExactMath::poishaFromTaka($totalDiscountTaka);

        $selected = [];
        $campaignIds = [];

        /** @var list<int> $ruleDiscountTaka */
        $ruleDiscountTaka = [];
        /** @var list<list<int>> $unitBaseDiscTaka $unitBaseDiscTaka[$j][$i] */
        $unitBaseDiscTaka = [];
        /** @var list<list<int>> $unitExtraCount $unitExtraCount[$j][$i] */
        $unitExtraCount = [];

        if ($merch !== null) {
            $p = count($merch->rules);

            // Precompute 1-based start ordinal of each rule's reward segment on each line.
            // Segment ordinals are fully determined by MerchandiseSolution before taka rounding.
            /** @var list<list<int>> $rewardStartOrd $rewardStartOrd[$j][$i] */
            $rewardStartOrd = array_fill(0, $p, array_fill(0, $lineCount, 0));
            for ($i = 0; $i < $lineCount; $i++) {
                $ord = 1;
                for ($j = 0; $j < $p; $j++) {
                    $ord += $merch->qualCounts[$i][$j];
                    $rewardStartOrd[$j][$i] = $ord;
                    $ord += $merch->rewardCounts[$i][$j];
                }
            }

            // D1 / D5 two-stage whole-taka allocation conserving aggregate ceiling and per-campaign [floor, ceil] bounds:
            // - Round aggregate merchandise benefit upward once.
            // - Exact-integer campaigns (rem = 0) keep their exact whole-taka benefit untouched.
            // - Fractional campaigns (rem > 0) start at floor(E_j); the remaining whole taka are assigned
            //   by largest exact remainder DESC, breaking ties EXCLUSIVELY by stable unit identity
            //   (sku_id ASC, edition_id ASC, ordinal ASC) of the earliest unit receiving the incremental taka
            //   (never by campaign priority or campaign ID), preserving each campaign's [floor, ceil] bounds.
            // - Within each campaign, units receive proportional largest-remainder whole-taka allocation
            //   matching P4D NetPrice::allocate() identically (exact per-unit cap for bxgy(fixed)).
            // - Individual units are NOT independently promised [floor, ceil] bounds relative to standalone exact percentages.
            $leftRules = $totalDiscountTaka;
            $ruleRemainders = [];
            /** @var list<array{base: list<int>, extra: list<int>}> $floorAllocs */
            $floorAllocs = [];
            /** @var array<int, array{base: list<int>, extra: list<int>}> $ceilAllocs */
            $ceilAllocs = [];
            /** @var array<int, array{int, int, int}> $incrementalUnitKey */
            $incrementalUnitKey = [];
            /** @var list<list<int>> $rewardCountsByRule */
            $rewardCountsByRule = [];

            for ($j = 0; $j < $p; $j++) {
                $rCounts = [];
                for ($i = 0; $i < $lineCount; $i++) {
                    $rCounts[] = $merch->rewardCounts[$i][$j];
                }
                $rewardCountsByRule[$j] = $rCounts;

                $base = intdiv($merch->exactBenefitBps[$j], ExactMath::BPS_SCALE);
                $rem = $merch->exactBenefitBps[$j] % ExactMath::BPS_SCALE;
                $ruleDiscountTaka[$j] = $base;
                $leftRules -= $base;
                $floorAllocs[$j] = self::allocateRuleUnits($lines, $merch->rules[$j], $rCounts, $base);

                if ($rem > 0) {
                    $ruleRemainders[$j] = $rem;
                    $ceilAllocs[$j] = self::allocateRuleUnits($lines, $merch->rules[$j], $rCounts, $base + 1);
                    $incrementalUnitKey[$j] = self::earliestIncrementalUnit(
                        $lines,
                        $rCounts,
                        $rewardStartOrd[$j],
                        $floorAllocs[$j],
                        $ceilAllocs[$j],
                    );
                }
            }

            $remRuleOrder = array_keys($ruleRemainders);
            usort(
                $remRuleOrder,
                static fn (int $a, int $b): int => [$ruleRemainders[$b], $incrementalUnitKey[$a]] <=> [$ruleRemainders[$a], $incrementalUnitKey[$b]],
            );

            $tookCeil = array_fill(0, $p, false);
            foreach ($remRuleOrder as $j) {
                if ($leftRules <= 0) {
                    break;
                }
                $ruleDiscountTaka[$j]++;
                $tookCeil[$j] = true;
                $leftRules--;
            }
            if ($leftRules !== 0) {
                throw PricingException::invariant('Rule remainder distribution failed conservation.');
            }

            for ($j = 0; $j < $p; $j++) {
                $rule = $merch->rules[$j];
                $chosenAlloc = $tookCeil[$j] ? $ceilAllocs[$j] : $floorAllocs[$j];
                $unitBaseDiscTaka[$j] = $chosenAlloc['base'];
                $unitExtraCount[$j] = $chosenAlloc['extra'];

                $qUnits = 0;
                $rUnits = 0;
                for ($i = 0; $i < $lineCount; $i++) {
                    $qUnits += $merch->qualCounts[$i][$j];
                    $rUnits += $merch->rewardCounts[$i][$j];
                }

                $selected[] = [
                    'campaign' => $rule->campaign,
                    'version' => $rule->version,
                    'type' => $rule->type,
                    'scope' => 'merchandise',
                    'priority' => $rule->priority,
                    'coupon' => $rule->coupon !== null,
                    'repetitions' => $merch->repetitions[$j],
                    'qualifier_units' => $qUnits,
                    'reward_units' => $rUnits,
                    'exact_benefit_bps' => $merch->exactBenefitBps[$j],
                    'discount' => ExactMath::poishaFromTaka($ruleDiscountTaka[$j]),
                ];
                $campaignIds[] = $rule->campaign;
            }
        }

        // Agreed application order: merchandise rules first, then delivery rule.
        if ($deliveryRule !== null && $deliverySaving > 0) {
            $selected[] = [
                'campaign' => $deliveryRule->campaign,
                'version' => $deliveryRule->version,
                'type' => $deliveryRule->type,
                'scope' => 'delivery',
                'priority' => $deliveryRule->priority,
                'coupon' => $deliveryRule->coupon !== null,
                'repetitions' => 1,
                'qualifier_units' => 0,
                'reward_units' => 0,
                'exact_benefit_bps' => ExactMath::takaBps(ExactMath::takaFromPoisha($deliverySaving), ExactMath::BPS_SCALE),
                'discount' => $deliverySaving,
            ];
            $campaignIds[] = $deliveryRule->campaign;
        }

        sort($campaignIds, SORT_NUMERIC);

        // Build compact contiguous 1-based ordinal segments per line.
        $resultLines = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $segments = [];
            $nextOrd = 1;
            $lineDiscount = 0;
            $assignedTotal = 0;

            if ($merch !== null) {
                $p = count($merch->rules);
                for ($j = 0; $j < $p; $j++) {
                    $rule = $merch->rules[$j];
                    $qCnt = $merch->qualCounts[$i][$j];
                    if ($qCnt > 0) {
                        $segments[] = [
                            'from' => $nextOrd,
                            'qty' => $qCnt,
                            'unit_net' => $line->unitPrice,
                            'unit_discount' => 0,
                            'role' => 'qualifier',
                            'campaign' => $rule->campaign,
                            'version' => $rule->version,
                        ];
                        $nextOrd += $qCnt;
                        $assignedTotal += $qCnt;
                    }

                    $rCnt = $merch->rewardCounts[$i][$j];
                    if ($rCnt > 0) {
                        $baseDiscPoisha = ExactMath::poishaFromTaka($unitBaseDiscTaka[$j][$i]);
                        $extraCnt = $unitExtraCount[$j][$i];
                        if ($extraCnt > 0) {
                            $hiDisc = $baseDiscPoisha + ExactMath::POISHA_PER_TAKA;
                            $segments[] = [
                                'from' => $nextOrd,
                                'qty' => $extraCnt,
                                'unit_net' => $line->unitPrice - $hiDisc,
                                'unit_discount' => $hiDisc,
                                'role' => 'reward',
                                'campaign' => $rule->campaign,
                                'version' => $rule->version,
                            ];
                            $nextOrd += $extraCnt;
                            $lineDiscount = ExactMath::checkedAdd($lineDiscount, ExactMath::checkedMul($extraCnt, $hiDisc));
                        }
                        $remCnt = $rCnt - $extraCnt;
                        if ($remCnt > 0) {
                            $segments[] = [
                                'from' => $nextOrd,
                                'qty' => $remCnt,
                                'unit_net' => $line->unitPrice - $baseDiscPoisha,
                                'unit_discount' => $baseDiscPoisha,
                                'role' => 'reward',
                                'campaign' => $rule->campaign,
                                'version' => $rule->version,
                            ];
                            $nextOrd += $remCnt;
                            $lineDiscount = ExactMath::checkedAdd($lineDiscount, ExactMath::checkedMul($remCnt, $baseDiscPoisha));
                        }
                        $assignedTotal += $rCnt;
                    }
                }
            }

            $unused = $line->quantity - $assignedTotal;
            if ($unused > 0) {
                $segments[] = [
                    'from' => $nextOrd,
                    'qty' => $unused,
                    'unit_net' => $line->unitPrice,
                    'unit_discount' => 0,
                    'role' => 'unused',
                    'campaign' => null,
                    'version' => null,
                ];
            }

            $resultLines[] = [
                'sku' => $line->skuId,
                'edition' => $line->editionId,
                'qty' => $line->quantity,
                'unit_price' => $line->unitPrice,
                'gross' => $line->lineTotal,
                'discount' => $lineDiscount,
                'net' => $line->lineTotal - $lineDiscount,
                'segments' => $segments,
            ];
        }

        $net = $gross - $totalDiscount;
        $finalFee = $fee - $deliverySaving;

        return [
            'gross_fee' => $fee,
            'delivery' => $deliverySaving,
            'fee' => $finalFee,
            'discount' => $totalDiscount,
            'exact_discount_bps' => $exactTotalBps,
            'net' => $net,
            'total' => $net + $finalFee,
            'campaigns' => $campaignIds,
            'selected' => $selected,
            'lines' => $resultLines,
        ];
    }

    /**
     * Proportional whole-taka unit allocation for one rule (exact P4D NetPrice::allocate parity;
     * exact per-unit cap for bxgy(fixed)).
     *
     * @param  list<BasketLine>  $lines
     * @param  list<int>  $rewardCountsForRule
     * @return array{base: list<int>, extra: list<int>}
     */
    private static function allocateRuleUnits(
        array $lines,
        RuleDefinition $rule,
        array $rewardCountsForRule,
        int $ruleDiscountTaka,
    ): array {
        $lineCount = count($lines);
        $basePerLine = array_fill(0, $lineCount, 0);
        $extraPerLine = array_fill(0, $lineCount, 0);

        if ($rule->type === 'bxgy' && $rule->rewardType === 'fixed') {
            $capTaka = ExactMath::takaFromPoisha($rule->value);
            for ($i = 0; $i < $lineCount; $i++) {
                if ($rewardCountsForRule[$i] > 0) {
                    $basePerLine[$i] = min($lines[$i]->unitPriceTaka, $capTaka);
                }
            }

            return ['base' => $basePerLine, 'extra' => $extraPerLine];
        }

        $denomTaka = 0;
        for ($i = 0; $i < $lineCount; $i++) {
            $denomTaka += $rewardCountsForRule[$i] * $lines[$i]->unitPriceTaka;
        }
        $leftInRule = $ruleDiscountTaka;
        $lineRemainders = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $cnt = $rewardCountsForRule[$i];
            if ($cnt <= 0) {
                continue;
            }
            [$baseUnit, $remUnit] = ExactMath::mulDivMod($ruleDiscountTaka, $lines[$i]->unitPriceTaka, $denomTaka);
            $basePerLine[$i] = $baseUnit;
            $leftInRule -= $cnt * $baseUnit;
            if ($remUnit > 0) {
                $lineRemainders[$i] = $remUnit;
            }
        }
        $lineOrder = array_keys($lineRemainders);
        usort($lineOrder, static fn (int $a, int $b): int => [$lineRemainders[$b], $a] <=> [$lineRemainders[$a], $b]);
        foreach ($lineOrder as $i) {
            if ($leftInRule <= 0) {
                break;
            }
            $take = min($leftInRule, $rewardCountsForRule[$i]);
            $extraPerLine[$i] = $take;
            $leftInRule -= $take;
        }
        if ($leftInRule !== 0) {
            throw PricingException::invariant('Unit remainder distribution failed conservation.');
        }

        return ['base' => $basePerLine, 'extra' => $extraPerLine];
    }

    /**
     * Find the canonical earliest unit (sku_id, edition_id, 1-based ordinal) whose whole-taka
     * discount strictly increases when a fractional rule moves from floor(E_j) to ceil(E_j).
     *
     * @param  list<BasketLine>  $lines
     * @param  list<int>  $rewardCountsForRule
     * @param  list<int>  $rewardStartOrdForRule
     * @param  array{base: list<int>, extra: list<int>}  $floorAlloc
     * @param  array{base: list<int>, extra: list<int>}  $ceilAlloc
     * @return array{int, int, int}
     */
    private static function earliestIncrementalUnit(
        array $lines,
        array $rewardCountsForRule,
        array $rewardStartOrdForRule,
        array $floorAlloc,
        array $ceilAlloc,
    ): array {
        $lineCount = count($lines);
        for ($i = 0; $i < $lineCount; $i++) {
            $rCnt = $rewardCountsForRule[$i];
            if ($rCnt <= 0) {
                continue;
            }
            $bf = $floorAlloc['base'][$i];
            $ef = $floorAlloc['extra'][$i];
            $bc = $ceilAlloc['base'][$i];
            $ec = $ceilAlloc['extra'][$i];

            if ($bc > $bf) {
                if ($bc > $bf + 1 || $ef === 0 || $ec > 0) {
                    return [$lines[$i]->skuId, $lines[$i]->editionId, $rewardStartOrdForRule[$i]];
                }
                if ($ef < $rCnt) {
                    return [$lines[$i]->skuId, $lines[$i]->editionId, $rewardStartOrdForRule[$i] + $ef];
                }
            } elseif ($bc === $bf && $ec > $ef) {
                return [$lines[$i]->skuId, $lines[$i]->editionId, $rewardStartOrdForRule[$i] + $ef];
            }
        }

        throw PricingException::invariant('Failed to locate incremental unit for fractional rule rounding.');
    }

    /**
     * @param  array<mixed>  $fees
     * @return list<int>
     */
    private static function validateFees(array $fees, int $gross): array
    {
        if (! array_is_list($fees) || count($fees) < 1 || count($fees) > 2) {
            throw PricingException::invalid('fees', 'Expected 1 or 2 delivery fee scenarios.');
        }
        $out = [];
        foreach ($fees as $fee) {
            if (! is_int($fee) || $fee < 0 || $fee % ExactMath::POISHA_PER_TAKA !== 0 || $fee > ExactMath::MAX_AMOUNT - $gross) {
                throw PricingException::invalid('fees', 'Delivery fee must be a bounded whole-taka poisha amount.');
            }
            $out[] = $fee;
        }
        sort($out, SORT_NUMERIC);

        return $out;
    }

    private static function validateCoupon(?string $couponDigest): void
    {
        if ($couponDigest !== null && preg_match('/\A[0-9a-f]{64}\z/', $couponDigest) !== 1) {
            throw PricingException::invalid('coupon', 'Coupon must be null or a 64-character lowercase hex HMAC digest.');
        }
    }

    /** @param ?array<mixed> $availability */
    private static function validateAvailability(?array $availability): void
    {
        if ($availability === null) {
            return;
        }
        foreach ($availability as $cid => $isAvailable) {
            if (! is_int($cid) || $cid <= 0 || ! is_bool($isAvailable)) {
                throw PricingException::invalid('availability', 'Campaign availability map must use positive integer keys and boolean values.');
            }
        }
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    private static function compareIntLists(array $a, array $b): int
    {
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }

        return count($a) <=> count($b);
    }

    /**
     * @param  list<array{int, int}>  $a
     * @param  list<array{int, int}>  $b
     */
    private static function compareRuleKeyLists(array $a, array $b): int
    {
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            $cmp = $a[$i] <=> $b[$i];
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        return count($a) <=> count($b);
    }

    /**
     * Materialize override scenarios for either a live bdt-net-v4 override or a preserved bdt-net-v5 amendment.
     *
     * @param  array{
     *     lines: list<BasketLine>,
     *     gross: int,
     *     sortedFees: list<int>,
     *     compat: Compatibility,
     *     allRulesById: array<int, RuleDefinition>,
     *     merchSolutions: array<string, MerchandiseSolution>,
     *     qualifiedDelivery: array<int, RuleDefinition>
     * }  $state
     * @param  ?array<mixed>  $availability
     * @return list<array<string, mixed>>
     */
    private static function materializeOverrideScenarios(
        array $state,
        OverrideRequest $override,
        string $nowUtc,
        ?string $couponDigest,
        ?array $availability,
    ): array {
        $lines = $state['lines'];
        $gross = $state['gross'];
        $sortedFees = $state['sortedFees'];
        $proposedScenarios = [];

        if ($override->isAlternative()) {
            $reqMerch = [];
            $reqDel = [];
            foreach ($override->campaigns as $cid) {
                $rule = $state['allRulesById'][$cid] ?? null;
                if ($rule === null) {
                    throw PricingException::invalid('override_unknown_campaign', 'Selected alternative offer does not exist or is not published.');
                }
                if ($availability !== null && ($availability[$cid] ?? false) !== true) {
                    throw PricingException::conflict('override_capacity_exhausted', 'Offer limit reached. Contact the customer and agree new terms.');
                }
                if (! $rule->isActiveAt($nowUtc)) {
                    throw PricingException::invalid('override_expired', 'Selected alternative offer is outside its active schedule.');
                }
                if (! $rule->matchesCoupon($couponDigest)) {
                    throw PricingException::invalid('override_coupon_ineligible', 'Selected alternative offer requires a matching coupon code.');
                }
                if ($rule->isDelivery()) {
                    $reqDel[] = $rule;
                } else {
                    $reqMerch[] = $rule;
                }
            }

            if (count($reqDel) > 1 || count($reqMerch) > Workload::MAX_STACK_MERCHANDISE_RULES) {
                throw PricingException::invalid('override_incompatible', 'Selected offers exceed permitted stacking limits.');
            }
            $reqCount = count($override->campaigns);
            for ($i = 0; $i < $reqCount; $i++) {
                for ($j = $i + 1; $j < $reqCount; $j++) {
                    if (! $state['compat']->areCompatible($override->campaigns[$i], $override->campaigns[$j])) {
                        throw PricingException::invalid('override_incompatible', 'Selected offers are not mutually compatible.');
                    }
                }
            }

            $chosenMerch = null;
            if ($reqMerch !== []) {
                usort($reqMerch, static fn (RuleDefinition $a, RuleDefinition $b): int => [$b->priority, $a->campaign] <=> [$a->priority, $b->campaign]);
                $key = implode(',', array_map(static fn (RuleDefinition $r): string => (string) $r->campaign, $reqMerch));
                $chosenMerch = $state['merchSolutions'][$key] ?? null;
                if ($chosenMerch === null) {
                    throw PricingException::invalid('override_ineligible', 'Selected alternative offer is not eligible for this basket.');
                }
            }

            $chosenDel = null;
            if ($reqDel !== []) {
                $delCid = $reqDel[0]->campaign;
                $chosenDel = $state['qualifiedDelivery'][$delCid] ?? null;
                if ($chosenDel === null) {
                    throw PricingException::invalid('override_ineligible', 'Selected alternative delivery offer is not eligible for this basket.');
                }
                foreach ($sortedFees as $fee) {
                    if (min($fee, $chosenDel->value) <= 0) {
                        throw PricingException::invalid('override_zone_resolution_required', 'Resolve delivery zone before applying this delivery offer.');
                    }
                }
            }

            foreach ($sortedFees as $fee) {
                $proposedScenarios[] = self::materializeScenario($lines, $gross, $fee, $chosenMerch, $chosenDel);
            }

            return $proposedScenarios;
        }

        $disc = $override->discretionaryDiscount;
        if ($disc === null || $disc < 0 || $disc > $gross || $disc % ExactMath::POISHA_PER_TAKA !== 0) {
            throw PricingException::invalid('override_discount_bounds', 'Discretionary discount must be a whole-taka amount between zero and the eligible merchandise subtotal.');
        }
        $discLines = self::materializeDiscretionaryLines($lines, $gross, $disc);
        $exactBps = ExactMath::takaBps(ExactMath::takaFromPoisha($disc), ExactMath::BPS_SCALE);
        $net = ExactMath::checkedSub($gross, $disc);
        foreach ($sortedFees as $fee) {
            $proposedScenarios[] = [
                'gross_fee' => $fee,
                'delivery' => 0,
                'fee' => $fee,
                'discount' => $disc,
                'exact_discount_bps' => $exactBps,
                'net' => $net,
                'total' => ExactMath::checkedAdd($net, $fee),
                'campaigns' => [],
                'selected' => [],
                'lines' => $discLines,
            ];
        }

        return $proposedScenarios;
    }

    /**
     * Match each target gross delivery fee to an unused scenario index in a prior/origin revision.
     *
     * @param  list<array<string, mixed>>  $sourceScenarios
     * @param  list<int>  $targetFees
     * @return list<int>
     */
    private static function matchScenariosByFees(array $sourceScenarios, array $targetFees): array
    {
        $used = [];
        $matched = [];
        foreach ($targetFees as $fee) {
            $found = null;
            foreach ($sourceScenarios as $idx => $scen) {
                if (! isset($used[$idx]) && (int) ($scen['gross_fee'] ?? -1) === $fee) {
                    $found = $idx;
                    $used[$idx] = true;
                    break;
                }
            }
            if ($found === null) {
                throw PricingException::invariant('Preserved fee scenario is absent from prior revision.');
            }
            $matched[] = $found;
        }

        return $matched;
    }

    /**
     * Check whether re-evaluating origin_applicable on the amended basket yields an equivalent
     * historical full-offer comparison (same winning campaigns, merchandise discount, delivery
     * benefit, and per-line allocations on original items, with zero discount on added lines).
     *
     * @param  list<array<string, mixed>>  $histScenarios
     * @param  list<array<string, mixed>>  $originAutoScenarios
     */
    private static function isHistoricalAutomaticEquivalent(array $histScenarios, array $originAutoScenarios): bool
    {
        if (count($histScenarios) !== count($originAutoScenarios)) {
            return false;
        }
        foreach ($histScenarios as $idx => $hScen) {
            $oScen = $originAutoScenarios[$idx];
            if (($hScen['campaigns'] ?? null) !== ($oScen['campaigns'] ?? null)
                || ($hScen['selected'] ?? null) !== ($oScen['selected'] ?? null)
                || ($hScen['discount'] ?? null) !== ($oScen['discount'] ?? null)
                || ($hScen['exact_discount_bps'] ?? null) !== ($oScen['exact_discount_bps'] ?? null)
                || ($hScen['delivery'] ?? null) !== ($oScen['delivery'] ?? null)) {
                return false;
            }
            $origByKey = [];
            foreach ($oScen['lines'] as $oLine) {
                $origByKey[(int) $oLine['sku'].':'.(int) $oLine['edition']] = $oLine;
            }
            $seenOrig = [];
            foreach ($hScen['lines'] as $hLine) {
                $key = (int) $hLine['sku'].':'.(int) $hLine['edition'];
                if (isset($origByKey[$key])) {
                    $oLine = $origByKey[$key];
                    $seenOrig[$key] = true;
                    if ((int) $hLine['qty'] === (int) $oLine['qty']) {
                        if ((int) $hLine['discount'] !== (int) $oLine['discount']
                            || $hLine['segments'] !== $oLine['segments']) {
                            return false;
                        }
                    } elseif ((int) $oLine['discount'] !== 0 || (int) $hLine['discount'] !== 0) {
                        return false;
                    }
                } elseif ((int) $hLine['discount'] !== 0) {
                    return false;
                }
            }
            foreach ($origByKey as $key => $oLine) {
                if (! isset($seenOrig[$key]) && (int) $oLine['discount'] !== 0) {
                    return false;
                }
            }
        }

        return true;
    }
}
