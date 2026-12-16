<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Exact publication-time and evaluation-time workload validator.
// Enforces conservative, measurable upper bounds covering:
// - published campaign count (32)
// - stacked merchandise rules per combination (3, +1 delivery = 4)
// - compatible multi-rule combinations (64)
// - total Min-Cost Max-Flow solves across standalone BxGy reconstruction,
//   overlapping search evaluations, and final lexicographic reconstruction (128)
// - cumulative standalone BxGy minimum-spend scan repetitions (256)
// - exact immutable rule-version and rule-definition binding to Compatibility.
final class Workload
{
    // Preserves existing Inverno technical boundaries without shrinking general basket limits.
    public const MAX_BASKET_ROWS = BasketLine::MAX_ROWS;

    public const MAX_BASKET_UNITS = BasketLine::MAX_UNITS;

    public const MAX_PUBLISHED_CAMPAIGNS = 32;

    // Supported exact stacking and solver complexity limits (calibrated by pinned PHP 8.4.28 benchmarks
    // so worst-case 100-row / 9,999-unit baskets stay bounded within conservative checkout targets).
    public const MAX_STACK_MERCHANDISE_RULES = 3;

    public const MAX_COMPATIBLE_COMBINATIONS = 64;

    public const MAX_FLOW_SOLVES = 128;

    public const MAX_STANDALONE_SPEND_BXGY_SCANS = 256;

    /** @return array<string, int> */
    public static function limits(): array
    {
        return [
            'max_basket_rows' => self::MAX_BASKET_ROWS,
            'max_basket_units' => self::MAX_BASKET_UNITS,
            'max_published_campaigns' => self::MAX_PUBLISHED_CAMPAIGNS,
            'max_stack_merchandise_rules' => self::MAX_STACK_MERCHANDISE_RULES,
            'max_compatible_combinations' => self::MAX_COMPATIBLE_COMBINATIONS,
            'max_flow_solves' => self::MAX_FLOW_SOLVES,
            'max_standalone_spend_bxgy_scans' => self::MAX_STANDALONE_SPEND_BXGY_SCANS,
        ];
    }

    /** @param list<RuleDefinition> $rules */
    public static function assertValid(array $rules, Compatibility $compatibility): WorkloadReport
    {
        $report = self::analyze($rules, $compatibility);
        if (! $report->valid) {
            $first = $report->violations[0];
            throw PricingException::workload($first['code'], $first['message']);
        }

        return $report;
    }

    /** @param list<RuleDefinition> $rules */
    public static function analyze(array $rules, Compatibility $compatibility): WorkloadReport
    {
        $violations = [];
        $byId = [];
        foreach ($rules as $rule) {
            if (isset($byId[$rule->campaign])) {
                throw PricingException::invalid('duplicate_campaign', "Duplicate campaign {$rule->campaign} in rule set.");
            }
            $byId[$rule->campaign] = $rule;
        }

        // Verify the compatibility object was validated against this exact rule set,
        // immutable versions, and canonical rule definitions (never IDs alone).
        $compatibility->assertMatchesRules($rules);

        $count = count($rules);
        if ($count > self::MAX_PUBLISHED_CAMPAIGNS) {
            $violations[] = [
                'code' => 'max_published_campaigns',
                'message' => 'Active published campaign count exceeds the 32-campaign technical limit.',
            ];

            return new WorkloadReport(false, $count, 0, 0, 0, 0, 0, 0, [], $violations, self::limits());
        }

        // Account for standalone exact solver work (computed once per campaign, fee-independent):
        // - Every standalone bxgy rule executes at most 1 lexicographic FlowSolver reconstruction.
        // - Every standalone bxgy rule with spend > 0 may scan up to its effective repetition cap.
        $standaloneFlowSolves = 0;
        $standaloneSpendScans = 0;
        foreach ($rules as $rule) {
            if ($rule->type === 'bxgy') {
                $standaloneFlowSolves++;
                if ($rule->spend > 0) {
                    $effCap = min($rule->maxRepetitions, intdiv(self::MAX_BASKET_UNITS, $rule->minUnitsPerRepetition()));
                    $standaloneSpendScans = self::addSaturated($standaloneSpendScans, $effCap, self::MAX_STANDALONE_SPEND_BXGY_SCANS + 1);
                }
            }
        }

        if ($standaloneSpendScans > self::MAX_STANDALONE_SPEND_BXGY_SCANS) {
            $violations[] = [
                'code' => 'max_standalone_spend_bxgy_scans',
                'message' => 'Minimum-spend Buy X Get Y repetition workload exceeds maximum of '.self::MAX_STANDALONE_SPEND_BXGY_SCANS.' cumulative repetitions across active campaigns.',
            ];

            return new WorkloadReport(false, $count, 0, 0, $standaloneFlowSolves, 0, $standaloneFlowSolves, $standaloneSpendScans, [], $violations, self::limits());
        }

        // Canonical order: priority DESC, campaign ASC.
        $ordered = $rules;
        usort($ordered, static fn (RuleDefinition $a, RuleDefinition $b): int => [$b->priority, $a->campaign] <=> [$a->priority, $b->campaign]);

        $compatibleCombinations = 0;
        $maxStackMerchandise = 0;
        $overlappingFlowSolves = 0;
        $cliques = [];
        /** @var array<string, bool> $countedMerchSubsets */
        $countedMerchSubsets = [];
        $aborted = false;

        $candidates = array_keys($ordered);
        $extend = function (array $cliqueIndices, int $merchCount, array $cand) use (
            &$extend,
            &$compatibleCombinations,
            &$maxStackMerchandise,
            &$overlappingFlowSolves,
            &$cliques,
            &$countedMerchSubsets,
            &$violations,
            &$aborted,
            $standaloneFlowSolves,
            $ordered,
            $compatibility,
        ): void {
            $candCount = count($cand);
            for ($pos = 0; $pos < $candCount; $pos++) {
                if ($aborted) {
                    return;
                }
                $idx = $cand[$pos];
                $rule = $ordered[$idx];
                $nextMerch = $merchCount + ($rule->isMerchandise() ? 1 : 0);
                if ($nextMerch > $maxStackMerchandise) {
                    $maxStackMerchandise = $nextMerch;
                }
                if ($nextMerch > self::MAX_STACK_MERCHANDISE_RULES) {
                    $violations[] = [
                        'code' => 'max_stack_merchandise_rules',
                        'message' => 'Compatible merchandise stack exceeds maximum of '.self::MAX_STACK_MERCHANDISE_RULES.' merchandise rules.',
                    ];
                    $aborted = true;

                    return;
                }

                $nextClique = [...$cliqueIndices, $idx];
                if (count($nextClique) >= 2) {
                    $compatibleCombinations++;
                    if ($compatibleCombinations > self::MAX_COMPATIBLE_COMBINATIONS) {
                        $violations[] = [
                            'code' => 'max_compatible_combinations',
                            'message' => 'Compatible promotion combinations exceed maximum of '.self::MAX_COMPATIBLE_COMBINATIONS.'.',
                        ];
                        $aborted = true;

                        return;
                    }

                    $cliqueRules = array_map(static fn (int $i): RuleDefinition => $ordered[$i], $nextClique);
                    // Deduplicate unique merchandise subsets across delivery variants (AdvancedEvaluator solves each once).
                    $merchOnly = array_values(array_filter($cliqueRules, static fn (RuleDefinition $r): bool => $r->isMerchandise()));
                    if (count($merchOnly) >= 2) {
                        $merchKey = implode(',', array_map(static fn (RuleDefinition $r): string => (string) $r->campaign, $merchOnly));
                        if (! isset($countedMerchSubsets[$merchKey])) {
                            $countedMerchSubsets[$merchKey] = true;
                            $cost = self::cliqueFlowSolves($merchOnly);
                            $remainingBudget = self::MAX_FLOW_SOLVES - $standaloneFlowSolves - $overlappingFlowSolves;
                            if ($cost > $remainingBudget) {
                                $overlappingFlowSolves = self::MAX_FLOW_SOLVES - $standaloneFlowSolves + 1;
                                $violations[] = [
                                    'code' => 'max_flow_solves',
                                    'message' => 'Worst-case exact solver workload exceeds maximum of '.self::MAX_FLOW_SOLVES.' flow evaluations (including standalone and lexicographic reconstruction).',
                                ];
                                $aborted = true;

                                return;
                            }
                            $overlappingFlowSolves += $cost;
                        }
                    }
                    $cliques[] = array_map(static fn (RuleDefinition $r): int => $r->campaign, $cliqueRules);
                }

                $nextCand = [];
                for ($j = $pos + 1; $j < $candCount; $j++) {
                    $otherIdx = $cand[$j];
                    if ($compatibility->areCompatible($rule->campaign, $ordered[$otherIdx]->campaign)) {
                        $nextCand[] = $otherIdx;
                    }
                }
                if ($nextCand !== []) {
                    $extend($nextClique, $nextMerch, $nextCand);
                }
            }
        };

        $extend([], 0, $candidates);

        $estimatedFlowSolves = $standaloneFlowSolves + $overlappingFlowSolves;

        return new WorkloadReport(
            valid: $violations === [],
            publishedCampaigns: $count,
            compatibleCombinations: $compatibleCombinations,
            maxStackMerchandise: $maxStackMerchandise,
            standaloneFlowSolves: $standaloneFlowSolves,
            overlappingFlowSolves: $overlappingFlowSolves,
            estimatedFlowSolves: $estimatedFlowSolves,
            standaloneSpendScans: $standaloneSpendScans,
            cliques: $cliques,
            violations: $violations,
            limits: self::limits(),
        );
    }

    /**
     * Exact worst-case Min-Cost Max-Flow solve count for one compatible clique,
     * decomposing merchandise rules into static-overlap connected components and
     * accounting for BOTH search evaluations and final lexicographic reconstruction.
     *
     * @param  list<RuleDefinition>  $cliqueRules
     */
    public static function cliqueFlowSolves(array $cliqueRules): int
    {
        $merch = array_values(array_filter($cliqueRules, static fn (RuleDefinition $r): bool => $r->isMerchandise()));
        $mCount = count($merch);
        if ($mCount <= 1) {
            return 0;
        }

        // Build static overlap connected components among the merchandise rules in this clique.
        $visited = array_fill(0, $mCount, false);
        $totalFlowSolves = 0;

        for ($start = 0; $start < $mCount; $start++) {
            if ($visited[$start]) {
                continue;
            }
            $component = [];
            $queue = [$start];
            $visited[$start] = true;
            while ($queue !== []) {
                $cur = array_shift($queue);
                $component[] = $merch[$cur];
                for ($next = 0; $next < $mCount; $next++) {
                    if (! $visited[$next] && ! $merch[$cur]->staticallyDisjointFrom($merch[$next])) {
                        $visited[$next] = true;
                        $queue[] = $next;
                    }
                }
            }

            if (count($component) <= 1) {
                continue;
            }

            $totalFlowSolves = self::addSaturated($totalFlowSolves, self::componentFlowSolves($component));
        }

        return $totalFlowSolves;
    }

    /** @param list<RuleDefinition> $component */
    private static function componentFlowSolves(array $component): int
    {
        $caps = [];
        foreach ($component as $rule) {
            if ($rule->isRepeatable()) {
                $caps[] = min($rule->maxRepetitions, intdiv(self::MAX_BASKET_UNITS, $rule->minUnitsPerRepetition()));
            }
        }
        sort($caps, SORT_NUMERIC);
        $rCount = count($caps);

        if ($rCount === 0) {
            // Overlapping percent-only rules: 1 direct lex-refined Min-Cost Max-Flow solve.
            return 1;
        }
        if ($rCount === 1) {
            // 1 repeatable + percent(s): exact concave binary search + 1 final lex reconstruction solve.
            return self::addSaturated(self::binarySearchEvalBudget($caps[0]), 1);
        }
        if ($rCount === 2) {
            // 2 overlapping repeatables: iterate smaller cap, binary-search larger cap + 1 final lex solve.
            $search = self::mulSaturated($caps[0], self::binarySearchEvalBudget($caps[1]));

            return self::addSaturated($search, 1);
        }

        // 3 overlapping repeatables: iterate two smaller caps, binary-search largest cap + 1 final lex solve.
        $outer = self::mulSaturated($caps[0], $caps[1]);
        $search = self::mulSaturated($outer, self::binarySearchEvalBudget($caps[2]));

        return self::addSaturated($search, 1);
    }

    // Worst-case flow evaluations needed to binary-search the smallest maximum of a
    // discrete concave function on [1..kMax] (2 evaluations per bisection step, at most ceil(log2(kMax)) steps + 1).
    private static function binarySearchEvalBudget(int $kMax): int
    {
        if ($kMax <= 1) {
            return 1;
        }
        $steps = 0;
        $n = $kMax - 1;
        while ($n > 0) {
            $steps++;
            $n >>= 1;
        }

        return min($kMax, 2 * $steps + 1);
    }

    private static function addSaturated(int $a, int $b, int $cap = self::MAX_FLOW_SOLVES + 1): int
    {
        if ($a >= $cap || $b >= $cap || $a > $cap - $b) {
            return $cap;
        }

        return $a + $b;
    }

    private static function mulSaturated(int $a, int $b, int $cap = self::MAX_FLOW_SOLVES + 1): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if ($a >= $cap || $b >= $cap || $a > intdiv($cap, $b)) {
            return $cap;
        }

        return $a * $b;
    }
}
