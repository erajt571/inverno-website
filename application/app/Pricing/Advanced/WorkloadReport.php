<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

final readonly class WorkloadReport
{
    /**
     * @param  list<list<int>>  $cliques  Compatible multi-rule campaign ID cliques (size >= 2).
     * @param  list<array{code: string, message: string}>  $violations
     * @param  array<string, int>  $limits
     */
    public function __construct(
        public bool $valid,
        public int $publishedCampaigns,
        public int $compatibleCombinations,
        public int $maxStackMerchandise,
        public int $standaloneFlowSolves,
        public int $overlappingFlowSolves,
        public int $estimatedFlowSolves,
        public int $standaloneSpendScans,
        public array $cliques,
        public array $violations,
        public array $limits,
    ) {}
}
