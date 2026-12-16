<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Actual instrumented solver execution counts captured during one AdvancedEvaluator::evaluateWithMetrics() call.
// Enables mechanical proof that actual runtime execution stays within WorkloadReport conservative upper bounds
// and verifies genuine fee-independent computation reuse across delivery scenarios.
final readonly class EvaluationMetrics
{
    public int $totalFlowSolves;

    public int $overlappingFlowSolves;

    public function __construct(
        public int $standaloneRuleSolves,
        public int $standaloneFlowSolves,
        public int $standaloneSpendScans,
        public int $cliqueComponentsSolved,
        public int $cliqueComponentCacheHits,
        public int $overlappingSearchFlowSolves,
        public int $overlappingLexFlowSolves,
        public int $feeScenariosEvaluated,
        public WorkloadReport $workloadReport,
    ) {
        $this->overlappingFlowSolves = $overlappingSearchFlowSolves + $overlappingLexFlowSolves;
        $this->totalFlowSolves = $standaloneFlowSolves + $this->overlappingFlowSolves;
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        return [
            'standalone_rule_solves' => $this->standaloneRuleSolves,
            'standalone_flow_solves' => $this->standaloneFlowSolves,
            'standalone_spend_scans' => $this->standaloneSpendScans,
            'clique_components_solved' => $this->cliqueComponentsSolved,
            'clique_component_cache_hits' => $this->cliqueComponentCacheHits,
            'overlapping_search_flow_solves' => $this->overlappingSearchFlowSolves,
            'overlapping_lex_flow_solves' => $this->overlappingLexFlowSolves,
            'overlapping_flow_solves' => $this->overlappingFlowSolves,
            'total_flow_solves' => $this->totalFlowSolves,
            'fee_scenarios_evaluated' => $this->feeScenariosEvaluated,
            'budget_standalone_flow_solves' => $this->workloadReport->standaloneFlowSolves,
            'budget_overlapping_flow_solves' => $this->workloadReport->overlappingFlowSolves,
            'budget_total_flow_solves' => $this->workloadReport->estimatedFlowSolves,
            'budget_standalone_spend_scans' => $this->workloadReport->standaloneSpendScans,
        ];
    }
}
