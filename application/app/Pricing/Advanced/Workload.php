<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Exact publication-time and evaluation-time workload validator.
// Designed for P4E2 publication guards to reject unsupported compatibility
// graphs and repetition combinations before they can reach production quotes.
final class Workload
{
    // Preserves existing Inverno technical boundaries without shrinking general basket limits.
    public const MAX_BASKET_ROWS = BasketLine::MAX_ROWS;

    public const MAX_BASKET_UNITS = BasketLine::MAX_UNITS;

    public const MAX_PUBLISHED_CAMPAIGNS = 32;

    // Supported exact stacking and solver complexity limits (calibrated by pinned PHP 8.4.28 benchmarks
    // so worst-case 100-row / 9,999-unit baskets stay bounded well within A07 checkout latency targets).
    public const MAX_STACK_MERCHANDISE_RULES = 3;

    public const MAX_COMPATIBLE_COMBINATIONS = 64;

    public const MAX_FLOW_SOLVES = 128;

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

        $count = count($rules);
        if ($count > self::MAX_PUBLISHED_CAMPAIGNS) {
            $violations[] = [
                'code' => 'max_published_campaigns',
                'message' => 'Active published campaign count exceeds the 32-campaign technical limit.',
            ];

            return new WorkloadReport(false, $count, 0, 0, 0, [], $violations, self::limits());
        }

        // Verify the compatibility object covers this exact rule set.
        if (count($compatibility->adjacency) !== $count || array_diff_key($compatibility->adjacency, $byId) !== []) {
            throw PricingException::invalid('compatibility_mismatch', 'Compatibility graph does not match the supplied rule set.');
        }

        // Canonical order: priority DESC, campaign ASC.
        $ordered = $rules;
        usort($ordered, static fn (RuleDefinition $a, RuleDefinition $b): int => [$b->priority, $a->campaign] <=> [$a->priority, $b->campaign]);

        $compatibleCombinations = 0;
        $maxStackMerchandise = 0;
        $estimatedFlowSolves = 0;
        $cliques = [];
        /** @var array<string, bool> $countedMerchSubsets */
        $countedMerchSubsets = [];
        $aborted = false;

        $candidates = array_keys($ordered);
        $extend = function (array $cliqueIndices, int $merchCount, array $cand) use (
            &$extend,
            &$compatibleCombinations,
            &$maxStackMerchandise,
            &$estimatedFlowSolves,
            &$cliques,
            &$countedMerchSubsets,
            &$violations,
            &$aborted,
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
                            if ($cost > self::MAX_FLOW_SOLVES - $estimatedFlowSolves) {
                                $estimatedFlowSolves = self::MAX_FLOW_SOLVES + 1;
                                $violations[] = [
                                    'code' => 'max_flow_solves',
                                    'message' => 'Worst-case exact solver workload exceeds maximum of '.self::MAX_FLOW_SOLVES.' flow evaluations.',
                                ];
                                $aborted = true;

                                return;
                            }
                            $estimatedFlowSolves += $cost;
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

        return new WorkloadReport(
            valid: $violations === [],
            publishedCampaigns: $count,
            compatibleCombinations: $compatibleCombinations,
            maxStackMerchandise: $maxStackMerchandise,
            estimatedFlowSolves: $estimatedFlowSolves,
            cliques: $cliques,
            violations: $violations,
            limits: self::limits(),
        );
    }

    /**
     * Exact worst-case Min-Cost Max-Flow solve count for one compatible clique,
     * decomposing merchandise rules into static-overlap connected components.
     *
     * @param  list<RuleDefinition>  $cliqueRules
     */
    public static function cliqueFlowSolves(array $cliqueRules): int
    {
        $merch = array_values(array_filter($cliqueRules, static fn (RuleDefinition $r): bool => $r->isMerchandise()));
        $mCount = count($merch);
        if ($mCount <= 1) {
            // Single merchandise rule (plus optional delivery) is solved directly in O(L log L), 0 flow solves.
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
                // Statically disjoint component solved independently in O(L log L).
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
            // Overlapping percent-only rules: 1 Min-Cost Max-Flow solve.
            return 1;
        }
        if ($rCount === 1) {
            // 1 repeatable + percent(s): exact concave binary search on k.
            return self::binarySearchEvalBudget($caps[0]);
        }
        if ($rCount === 2) {
            // 2 overlapping repeatables: iterate smaller cap, binary-search larger cap.
            $outer = $caps[0];
            $inner = self::binarySearchEvalBudget($caps[1]);

            return self::mulSaturated($outer, $inner);
        }

        // 3 overlapping repeatables: iterate two smaller caps, binary-search largest cap.
        $outer = self::mulSaturated($caps[0], $caps[1]);
        $inner = self::binarySearchEvalBudget($caps[2]);

        return self::mulSaturated($outer, $inner);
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

    private static function addSaturated(int $a, int $b): int
    {
        $cap = self::MAX_FLOW_SOLVES + 1;
        if ($a >= $cap || $b >= $cap || $a > $cap - $b) {
            return $cap;
        }

        return $a + $b;
    }

    private static function mulSaturated(int $a, int $b): int
    {
        $cap = self::MAX_FLOW_SOLVES + 1;
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if ($a >= $cap || $b >= $cap || $a > intdiv($cap, $b)) {
            return $cap;
        }

        return $a * $b;
    }
}
