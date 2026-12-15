<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Internal immutable solution for a selected set of mutually compatible merchandise rules.
// Rules are ordered canonically by (priority DESC, campaign ASC).
final readonly class MerchandiseSolution
{
    /**
     * @param  list<RuleDefinition>  $rules
     * @param  list<int>  $repetitions  Per-rule repetition counts (>= 1), aligned with $rules.
     * @param  list<int>  $exactBenefitBps  Per-rule exact benefit in taka-bps (> 0), aligned with $rules.
     * @param  list<list<int>>  $qualCounts  $qualCounts[$lineIdx][$ruleIdx] = qualifier unit count.
     * @param  list<list<int>>  $rewardCounts  $rewardCounts[$lineIdx][$ruleIdx] = reward unit count.
     * @param  int  $totalExactBps  Exact sum of $exactBenefitBps.
     */
    public function __construct(
        public array $rules,
        public array $repetitions,
        public array $exactBenefitBps,
        public array $qualCounts,
        public array $rewardCounts,
        public int $totalExactBps,
    ) {}

    public function totalMerchandiseDiscountPoisha(): int
    {
        return ExactMath::poishaFromTaka(ExactMath::ceilTakaBpsToTaka($this->totalExactBps));
    }
}
