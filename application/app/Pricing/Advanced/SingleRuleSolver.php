<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Exact polynomial-time solver for any single merchandise promotion rule
// (percent, fixed, mix_match, bxgy) on up to 100 rows and 9,999 units.
final class SingleRuleSolver
{
    /**
     * Solve a single merchandise rule on canonical sorted basket lines.
     * Returns null when the rule cannot qualify or provides zero benefit.
     *
     * @param  list<BasketLine>  $lines
     * @param  array{standaloneFlowSolves: int, standaloneSpendScans: int}|null  $metrics
     */
    public static function solve(array $lines, RuleDefinition $rule, ?array &$metrics = null): ?MerchandiseSolution
    {
        if (! $rule->isMerchandise()) {
            throw PricingException::invariant('SingleRuleSolver accepts merchandise rules only.');
        }

        return match ($rule->type) {
            'percent', 'fixed' => self::solveSimple($lines, $rule),
            'mix_match' => self::solveMixMatch($lines, $rule),
            'bxgy' => self::solveBxGy($lines, $rule, $metrics),
            default => throw PricingException::invariant("Unsupported merchandise rule type {$rule->type}."),
        };
    }

    /** @param list<BasketLine> $lines */
    private static function solveSimple(array $lines, RuleDefinition $rule): ?MerchandiseSolution
    {
        $lineCount = count($lines);
        $qualCounts = array_fill(0, $lineCount, [0]);
        $rewardCounts = array_fill(0, $lineCount, [0]);
        $eligibleQty = 0;
        $eligibleAmount = 0;

        foreach ($lines as $i => $line) {
            if ($rule->reward->matches($line)) {
                $rewardCounts[$i][0] = $line->quantity;
                $eligibleQty += $line->quantity;
                $eligibleAmount = ExactMath::checkedAdd($eligibleAmount, $line->lineTotal);
            }
        }

        if ($eligibleQty === 0 || $eligibleQty < $rule->quantity || $eligibleAmount < $rule->spend) {
            return null;
        }

        $eligibleTaka = ExactMath::takaFromPoisha($eligibleAmount);
        $exactBps = $rule->type === 'percent'
            ? ExactMath::takaBps($eligibleTaka, $rule->value)
            : ExactMath::takaBps(min($eligibleTaka, ExactMath::takaFromPoisha($rule->value)), ExactMath::BPS_SCALE);

        if ($exactBps <= 0) {
            return null;
        }

        return new MerchandiseSolution(
            rules: [$rule],
            repetitions: [1],
            exactBenefitBps: [$exactBps],
            qualCounts: $qualCounts,
            rewardCounts: $rewardCounts,
            totalExactBps: $exactBps,
        );
    }

    /** @param list<BasketLine> $lines */
    private static function solveMixMatch(array $lines, RuleDefinition $rule): ?MerchandiseSolution
    {
        $lineCount = count($lines);
        $eligibleIdx = [];
        $eligibleQty = 0;

        foreach ($lines as $i => $line) {
            if ($rule->reward->matches($line)) {
                $eligibleIdx[] = $i;
                $eligibleQty += $line->quantity;
            }
        }

        $kTop = min($rule->maxRepetitions, intdiv($eligibleQty, $rule->bundleQuantity));
        if ($kTop <= 0) {
            return null;
        }

        // Both percent and fixed mix_match strictly increase benefit as k increases
        // (unit prices >= 1 taka and value >= 1), so k = kTop is uniquely optimal.
        $needUnits = $kTop * $rule->bundleQuantity;

        // Sort eligible lines by price DESC, canonical index ASC to compute max achievable subtotal.
        $byPriceDesc = $eligibleIdx;
        usort($byPriceDesc, static fn (int $a, int $b): int => [$lines[$b]->unitPriceTaka, $a] <=> [$lines[$a]->unitPriceTaka, $b]);

        $maxSubtotalTaka = self::topSumTaka($lines, $byPriceDesc, $needUnits);
        $spendTaka = ExactMath::takaFromPoisha($rule->spend);
        if ($maxSubtotalTaka < $spendTaka) {
            return null;
        }

        $qualCounts = array_fill(0, $lineCount, [0]);
        $rewardCounts = array_fill(0, $lineCount, [0]);

        if ($rule->rewardType === 'percent') {
            $exactBps = ExactMath::takaBps($maxSubtotalTaka, $rule->value);
            if ($exactBps <= 0) {
                return null;
            }
            // Highest prices required; among ties at boundary price, lowest canonical index wins.
            $rem = $needUnits;
            foreach ($byPriceDesc as $i) {
                if ($rem === 0) {
                    break;
                }
                $take = min($rem, $lines[$i]->quantity);
                $rewardCounts[$i][0] = $take;
                $rem -= $take;
            }

            return new MerchandiseSolution(
                rules: [$rule],
                repetitions: [$kTop],
                exactBenefitBps: [$exactBps],
                qualCounts: $qualCounts,
                rewardCounts: $rewardCounts,
                totalExactBps: $exactBps,
            );
        }

        // D6 fixed mix-and-match aggregate semantics:
        // aggregate benefit = min(combined_selected_eligible_subtotal, kTop * value),
        // with NO individual per-bundle cap. Promotion Creator and customer terms must disclose
        // this aggregate-group cap accurately.
        $capTaka = ExactMath::checkedMul($kTop, ExactMath::takaFromPoisha($rule->value), ExactMath::MAX_TAKA);
        $optTaka = min($maxSubtotalTaka, $capTaka);
        if ($optTaka <= 0) {
            return null;
        }
        $reqTaka = max($spendTaka, $optTaka);

        // Find the exact lexicographically earliest $needUnits units with subtotal >= $reqTaka.
        // Maintain a remaining eligible pool in canonical line order.
        $remUnits = $needUnits;
        $remReq = $reqTaka;
        $eligCount = count($eligibleIdx);

        for ($pos = 0; $pos < $eligCount && $remUnits > 0; $pos++) {
            $i = $eligibleIdx[$pos];
            $lineQty = $lines[$i]->quantity;
            $linePrice = $lines[$i]->unitPriceTaka;

            $suffixIdx = array_slice($eligibleIdx, $pos + 1);
            $suffixUnits = 0;
            foreach ($suffixIdx as $s) {
                $suffixUnits += $lines[$s]->quantity;
            }
            $suffixDesc = $suffixIdx;
            usort($suffixDesc, static fn (int $a, int $b): int => [$lines[$b]->unitPriceTaka, $a] <=> [$lines[$a]->unitPriceTaka, $b]);

            $minTake = max(0, $remUnits - $suffixUnits);
            $maxTake = min($lineQty, $remUnits);

            // f(c) = c * linePrice + topSum(suffix, remUnits - c) is discrete concave in c.
            // Its peak occurs where suffix has cPeak units with price > linePrice:
            // specifically, let higher = count of suffix units with price > linePrice;
            // we want suffix to take as many of those higher-priced units as possible,
            // so peak is at cPeak = clamp(remUnits - higher, minTake, maxTake).
            $higherInSuffix = 0;
            foreach ($suffixIdx as $s) {
                if ($lines[$s]->unitPriceTaka > $linePrice) {
                    $higherInSuffix += $lines[$s]->quantity;
                }
            }
            $cPeak = max($minTake, min($maxTake, $remUnits - $higherInSuffix));

            // On [cPeak, maxTake], f(c) is monotonically non-increasing; binary search maximum feasible c.
            $lo = $cPeak;
            $hi = $maxTake;
            $bestTake = $cPeak;
            while ($lo <= $hi) {
                $mid = intdiv($lo + $hi, 2);
                $achievable = $mid * $linePrice + self::topSumTaka($lines, $suffixDesc, $remUnits - $mid);
                if ($achievable >= $remReq) {
                    $bestTake = $mid;
                    $lo = $mid + 1;
                } else {
                    $hi = $mid - 1;
                }
            }

            $rewardCounts[$i][0] = $bestTake;
            $remUnits -= $bestTake;
            $remReq = max(0, $remReq - $bestTake * $linePrice);
        }

        $exactBps = ExactMath::takaBps($optTaka, ExactMath::BPS_SCALE);

        return new MerchandiseSolution(
            rules: [$rule],
            repetitions: [$kTop],
            exactBenefitBps: [$exactBps],
            qualCounts: $qualCounts,
            rewardCounts: $rewardCounts,
            totalExactBps: $exactBps,
        );
    }

    /**
     * @param  list<BasketLine>  $lines
     * @param  array{standaloneFlowSolves: int, standaloneSpendScans: int}|null  $metrics
     */
    private static function solveBxGy(array $lines, RuleDefinition $rule, ?array &$metrics = null): ?MerchandiseSolution
    {
        $lineCount = count($lines);
        $qOnly = [];
        $rOnly = [];
        $both = [];
        $nQ = 0;
        $nR = 0;
        $nQR = 0;

        foreach ($lines as $i => $line) {
            $isQ = $rule->qualifier->matches($line);
            $isR = $rule->reward->matches($line);
            if ($isQ && $isR) {
                $both[] = $i;
                $nQR += $line->quantity;
            } elseif ($isQ) {
                $qOnly[] = $i;
                $nQ += $line->quantity;
            } elseif ($isR) {
                $rOnly[] = $i;
                $nR += $line->quantity;
            }
        }

        $x = $rule->buyQuantity;
        $y = $rule->getQuantity;
        $kTop = min(
            $rule->maxRepetitions,
            intdiv($nQ + $nQR, $x),
            intdiv($nR + $nQR, $y),
            intdiv($nQ + $nR + $nQR, $x + $y),
        );
        if ($kTop <= 0) {
            return null;
        }

        $spendTaka = ExactMath::takaFromPoisha($rule->spend);

        if ($spendTaka === 0) {
            // Fast O(log K * log N) exact concave binary search for smallest optimal k.
            $bothPref = self::buildBenefitPrefix($lines, $both, $rule);
            $rOnlyPref = self::buildBenefitPrefix($lines, $rOnly, $rule);

            $evalK = static function (int $k) use ($x, $y, $nQ, $nR, $nQR, $bothPref, $rOnlyPref): int {
                $rNeed = $k * $y;
                $mMin = max(0, $rNeed - $nR);
                $mMax = min($rNeed, $nQR, $nQ + $nQR - $k * $x);
                if ($mMin > $mMax) {
                    return -1;
                }

                // Maximize concave f(m) = prefixB(m) + prefixR(rNeed - m) on [mMin, mMax].
                $lo = $mMin;
                $hi = $mMax;
                while ($lo < $hi) {
                    $mid = intdiv($lo + $hi, 2);
                    $v1 = self::prefixLookup($bothPref, $mid) + self::prefixLookup($rOnlyPref, $rNeed - $mid);
                    $v2 = self::prefixLookup($bothPref, $mid + 1) + self::prefixLookup($rOnlyPref, $rNeed - $mid - 1);
                    if ($v1 >= $v2) {
                        $hi = $mid;
                    } else {
                        $lo = $mid + 1;
                    }
                }

                return self::prefixLookup($bothPref, $lo) + self::prefixLookup($rOnlyPref, $rNeed - $lo);
            };

            // Discrete concave in k: binary search smallest k maximizing evalK(k).
            $lo = 1;
            $hi = $kTop;
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($evalK($mid) >= $evalK($mid + 1)) {
                    $hi = $mid;
                } else {
                    $lo = $mid + 1;
                }
            }
            $bestK = $lo;
            $bestBenefit = $evalK($bestK);
            if ($bestBenefit <= 0) {
                return null;
            }

            // Reconstruct the exact lexicographically optimal (Q, R) assignment via FlowSolver.
            $sol = self::solveBxGyAtKWithFlow($lines, $rule, $bestK, $metrics);
            if ($sol === null || $sol->totalExactBps !== $bestBenefit) {
                throw PricingException::invariant('BxGy flow reconstruction disagreed with exact concave bound.');
            }

            return $sol;
        }

        // spend > 0: first test the exact unconstrained optimum (O(log K * log N));
        // if it already meets $spendTaka, it is provably globally optimal (with zero linear scan).
        $bothPref = self::buildBenefitAndPricePrefix($lines, $both, $rule);
        $rOnlyPref = self::buildBenefitAndPricePrefix($lines, $rOnly, $rule);
        $qOnlyPref = self::buildPricePrefix($lines, $qOnly);

        $evalUnconstrainedK = static function (int $k) use ($x, $y, $nQ, $nR, $nQR, $bothPref, $rOnlyPref): array {
            $rNeed = $k * $y;
            $mMin = max(0, $rNeed - $nR);
            $mMax = min($rNeed, $nQR, $nQ + $nQR - $k * $x);
            $lo = $mMin;
            $hi = $mMax;
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                $v1 = self::bpBenefitLookup($bothPref, $mid) + self::bpBenefitLookup($rOnlyPref, $rNeed - $mid);
                $v2 = self::bpBenefitLookup($bothPref, $mid + 1) + self::bpBenefitLookup($rOnlyPref, $rNeed - $mid - 1);
                if ($v1 >= $v2) {
                    $hi = $mid;
                } else {
                    $lo = $mid + 1;
                }
            }

            return ['benefit' => self::bpBenefitLookup($bothPref, $lo) + self::bpBenefitLookup($rOnlyPref, $rNeed - $lo), 'm' => $lo];
        };

        $uLo = 1;
        $uHi = $kTop;
        while ($uLo < $uHi) {
            $mid = intdiv($uLo + $uHi, 2);
            if ($evalUnconstrainedK($mid)['benefit'] >= $evalUnconstrainedK($mid + 1)['benefit']) {
                $uHi = $mid;
            } else {
                $uLo = $mid + 1;
            }
        }
        if ($metrics !== null) {
            $metrics['standaloneSpendScans']++;
        }
        $unconstrainedBest = self::bestBxGyWithSpend($uLo * $x, $uLo * $y, $nQ, $nR, $nQR, $spendTaka, $bothPref, $rOnlyPref, $qOnlyPref);
        $uOpt = $evalUnconstrainedK($uLo);

        $bestK = 0;
        $bestBenefit = 0;
        $bestM = 0;

        if ($unconstrainedBest !== null && $unconstrainedBest['benefit'] === $uOpt['benefit']) {
            // Unconstrained global optimum satisfies spend -> guaranteed globally optimal and smallest k!
            $bestK = $uLo;
            $bestBenefit = $unconstrainedBest['benefit'];
            $bestM = $unconstrainedBest['m'];
        } else {
            // Spend actively constrains k: exact scan over feasible k in [1..kTop],
            // reusing the already-evaluated $uLo and pruning k whose unconstrained ceiling <= $bestBenefit.
            for ($k = 1; $k <= $kTop; $k++) {
                if ($k === $uLo) {
                    $res = $unconstrainedBest;
                } else {
                    if ($bestBenefit > 0) {
                        $upper = $evalUnconstrainedK($k)['benefit'];
                        if ($upper <= $bestBenefit) {
                            if ($k > $uLo) {
                                break;
                            }

                            continue;
                        }
                    }
                    if ($metrics !== null) {
                        $metrics['standaloneSpendScans']++;
                    }
                    $res = self::bestBxGyWithSpend($k * $x, $k * $y, $nQ, $nR, $nQR, $spendTaka, $bothPref, $rOnlyPref, $qOnlyPref);
                }
                if ($res !== null && $res['benefit'] > $bestBenefit) {
                    $bestBenefit = $res['benefit'];
                    $bestK = $k;
                    $bestM = $res['m'];
                }
            }
        }

        if ($bestK === 0 || $bestBenefit <= 0) {
            return null;
        }

        // Fast path: check whether the unconstrained lexicographically smallest assignment at bestK already satisfies spend.
        $unconstrained = self::solveBxGyAtKWithFlow($lines, $rule, $bestK, $metrics);
        if ($unconstrained !== null && $unconstrained->totalExactBps === $bestBenefit) {
            $qrTaka = 0;
            foreach ($lines as $i => $line) {
                $used = $unconstrained->qualCounts[$i][0] + $unconstrained->rewardCounts[$i][0];
                $qrTaka += $used * $line->unitPriceTaka;
            }
            if ($qrTaka >= $spendTaka) {
                return $unconstrained;
            }
        }

        // Spend constraint actively binds tie-breaking: exact line-by-line lexicographic reconstruction
        // anchored on the known feasible witness at ($bestK, $bestM).
        return self::reconstructBxGyWithSpendLex($lines, $rule, $bestK, $bestM, $bestBenefit, $spendTaka);
    }

    /**
     * @param  list<BasketLine>  $lines
     * @param  array{standaloneFlowSolves: int, standaloneSpendScans: int}|null  $metrics
     */
    private static function solveBxGyAtKWithFlow(array $lines, RuleDefinition $rule, int $k, ?array &$metrics = null): ?MerchandiseSolution
    {
        if ($metrics !== null) {
            $metrics['standaloneFlowSolves']++;
        }
        $qWeights = [];
        $rWeights = [];
        $uWeights = [];
        foreach ($lines as $i => $line) {
            if ($rule->qualifier->matches($line)) {
                $qWeights[$i] = 0;
            }
            if ($rule->reward->matches($line)) {
                $rWeights[$i] = $rule->unitRewardBenefitBps($line);
            }
            $uWeights[$i] = 0;
        }

        $totalUnits = 0;
        foreach ($lines as $line) {
            $totalUnits += $line->quantity;
        }

        $qNeed = $k * $rule->buyQuantity;
        $rNeed = $k * $rule->getQuantity;
        $roles = [
            ['lo' => $qNeed, 'hi' => $qNeed, 'weights' => $qWeights],
            ['lo' => $rNeed, 'hi' => $rNeed, 'weights' => $rWeights],
            ['lo' => 0, 'hi' => $totalUnits, 'weights' => $uWeights],
        ];

        $res = FlowSolver::solve($lines, $roles, true);
        if ($res === null || $res['benefit_bps'] <= 0) {
            return null;
        }

        $qualCounts = [];
        $rewardCounts = [];
        foreach ($res['flow'] as $row) {
            $qualCounts[] = [$row[0]];
            $rewardCounts[] = [$row[1]];
        }

        return new MerchandiseSolution(
            rules: [$rule],
            repetitions: [$k],
            exactBenefitBps: [$res['benefit_bps']],
            qualCounts: $qualCounts,
            rewardCounts: $rewardCounts,
            totalExactBps: $res['benefit_bps'],
        );
    }

    /**
     * Exact maximum benefit at fixed (qNeed, rNeed) subject to sum(Q U R) >= spendTaka.
     * For fixed m = |R intersect Both|, taking top-price units simultaneously maximizes
     * both benefit(R) and sum(Q U R), and both are discrete concave in m.
     *
     * @param  array{counts: list<int>, benefitSums: list<int>, benefits: list<int>, priceSums: list<int>, prices: list<int>, total: int}  $bothPref
     * @param  array{counts: list<int>, benefitSums: list<int>, benefits: list<int>, priceSums: list<int>, prices: list<int>, total: int}  $rOnlyPref
     * @param  array{counts: list<int>, priceSums: list<int>, prices: list<int>, total: int}  $qOnlyPref
     * @return array{benefit: int, m: int}|null
     */
    private static function bestBxGyWithSpend(
        int $qNeed,
        int $rNeed,
        int $nQ,
        int $nR,
        int $nQR,
        int $spendTaka,
        array $bothPref,
        array $rOnlyPref,
        array $qOnlyPref,
    ): ?array {
        $mMin = max(0, $rNeed - $nR);
        $mMax = min($rNeed, $nQR, $nQ + $nQR - $qNeed);
        if ($mMin > $mMax) {
            return null;
        }

        $benefitAt = static fn (int $m): int => self::bpBenefitLookup($bothPref, $m) + self::bpBenefitLookup($rOnlyPref, $rNeed - $m);

        $spendAt = static function (int $m) use ($qNeed, $rNeed, $nQ, $nQR, $bothPref, $rOnlyPref, $qOnlyPref): int {
            $rOnlyPrice = self::bpPriceLookup($rOnlyPref, $rNeed - $m);
            // Maximize price of qNeed units chosen from Q_only U (Both \ top m of Both),
            // equivalently maximize (top (m + qb) of Both) + (top (qNeed - qb) of Q_only)
            // over qb in [max(0, qNeed - nQ), min(qNeed, nQR - m)].
            $qbMin = max(0, $qNeed - $nQ);
            $qbMax = min($qNeed, $nQR - $m);
            $lo = $qbMin;
            $hi = $qbMax;
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                $v1 = self::bpPriceLookup($bothPref, $m + $mid) + self::pricePrefixLookup($qOnlyPref, $qNeed - $mid);
                $v2 = self::bpPriceLookup($bothPref, $m + $mid + 1) + self::pricePrefixLookup($qOnlyPref, $qNeed - $mid - 1);
                if ($v1 >= $v2) {
                    $hi = $mid;
                } else {
                    $lo = $mid + 1;
                }
            }

            return $rOnlyPrice + self::bpPriceLookup($bothPref, $m + $lo) + self::pricePrefixLookup($qOnlyPref, $qNeed - $lo);
        };

        // Fast check: maximize concave benefitAt(m) first; if unconstrained peak mB satisfies spend, return immediately!
        $bLo = $mMin;
        $bHi = $mMax;
        while ($bLo < $bHi) {
            $mid = intdiv($bLo + $bHi, 2);
            if ($benefitAt($mid) >= $benefitAt($mid + 1)) {
                $bHi = $mid;
            } else {
                $bLo = $mid + 1;
            }
        }
        if ($spendAt($bLo) >= $spendTaka) {
            return ['benefit' => $benefitAt($bLo), 'm' => $bLo];
        }

        // 1. Find peak mS of concave spendAt(m) on [mMin, mMax].
        $lo = $mMin;
        $hi = $mMax;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($spendAt($mid) >= $spendAt($mid + 1)) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }
        $mS = $lo;
        if ($spendAt($mS) < $spendTaka) {
            return null;
        }

        // 2. Find feasible interval [feasLo, feasHi] where spendAt(m) >= spendTaka.
        $l = $mMin;
        $r = $mS;
        $feasLo = $mS;
        while ($l <= $r) {
            $mid = intdiv($l + $r, 2);
            if ($spendAt($mid) >= $spendTaka) {
                $feasLo = $mid;
                $r = $mid - 1;
            } else {
                $l = $mid + 1;
            }
        }

        $l = $mS;
        $r = $mMax;
        $feasHi = $mS;
        while ($l <= $r) {
            $mid = intdiv($l + $r, 2);
            if ($spendAt($mid) >= $spendTaka) {
                $feasHi = $mid;
                $l = $mid + 1;
            } else {
                $r = $mid - 1;
            }
        }

        // 3. Maximize concave benefitAt(m) over the feasible interval [feasLo, feasHi].
        $lo = $feasLo;
        $hi = $feasHi;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($benefitAt($mid) >= $benefitAt($mid + 1)) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }

        return ['benefit' => $benefitAt($lo), 'm' => $lo];
    }

    /**
     * Exact lexicographic reconstruction for bxgy with binding spend > 0.
     * Uses exact suffix feasibility anchored on a known feasible witness so each line's
     * max feasible q_i and r_i are found monotonically via binary search.
     *
     * @param  list<BasketLine>  $lines
     */
    private static function reconstructBxGyWithSpendLex(
        array $lines,
        RuleDefinition $rule,
        int $k,
        int $initM,
        int $targetBenefit,
        int $targetSpend,
    ): MerchandiseSolution {
        $lineCount = count($lines);
        $qNeed = $k * $rule->buyQuantity;
        $rNeed = $k * $rule->getQuantity;

        // Build initial valid witness assignment matching ($k, $initM).
        [$witQ, $witR] = self::buildWitnessFromM($lines, $rule, $qNeed, $rNeed, $initM);

        $qualCounts = array_fill(0, $lineCount, [0]);
        $rewardCounts = array_fill(0, $lineCount, [0]);
        $remQ = $qNeed;
        $remR = $rNeed;
        $remB = $targetBenefit;
        $remS = $targetSpend;

        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];
            $isQ = $rule->qualifier->matches($line);
            $isR = $rule->reward->matches($line);
            $price = $line->unitPriceTaka;
            $bUnit = $isR ? $rule->unitRewardBenefitBps($line) : 0;

            // Suffix lines i+1 .. lineCount-1 (with line i's remaining capacity handled explicitly).
            $suffix = array_slice($lines, $i + 1);

            // Step A: maximize q_i in [witQ[i], min(line.qty, remQ)]
            $qChosen = 0;
            if ($isQ && $remQ > 0) {
                $lo = $witQ[$i];
                $hi = min($line->quantity, $remQ);
                $bestQ = $lo;
                $bestWitness = null;

                while ($lo <= $hi) {
                    $mid = intdiv($lo + $hi, 2);
                    $remLineQty = $line->quantity - $mid;
                    $check = self::checkSuffixWithPartialLine(
                        $line,
                        $remLineQty,
                        false,
                        $isR,
                        $suffix,
                        $rule,
                        $remQ - $mid,
                        $remR,
                        $remB,
                        max(0, $remS - $mid * $price),
                    );
                    if ($check !== null) {
                        $bestQ = $mid;
                        $bestWitness = $check;
                        $lo = $mid + 1;
                    } else {
                        $hi = $mid - 1;
                    }
                }
                $qChosen = $bestQ;
                if ($bestWitness !== null) {
                    $witR[$i] = $bestWitness['partialR'];
                    foreach ($bestWitness['sufQ'] as $offset => $val) {
                        $witQ[$i + 1 + $offset] = $val;
                    }
                    foreach ($bestWitness['sufR'] as $offset => $val) {
                        $witR[$i + 1 + $offset] = $val;
                    }
                }
            }

            $qualCounts[$i][0] = $qChosen;
            $remQ -= $qChosen;
            $remS = max(0, $remS - $qChosen * $price);

            // Step B: maximize r_i in [witR[i], min(line.qty - qChosen, remR)]
            $rChosen = 0;
            if ($isR && $remR > 0 && $line->quantity - $qChosen > 0) {
                $lo = $witR[$i];
                $hi = min($line->quantity - $qChosen, $remR);
                $bestR = $lo;
                $bestWitness = null;

                while ($lo <= $hi) {
                    $mid = intdiv($lo + $hi, 2);
                    $check = self::checkSuffixWithPartialLine(
                        $line,
                        0,
                        false,
                        false,
                        $suffix,
                        $rule,
                        $remQ,
                        $remR - $mid,
                        max(0, $remB - $mid * $bUnit),
                        max(0, $remS - $mid * $price),
                    );
                    if ($check !== null) {
                        $bestR = $mid;
                        $bestWitness = $check;
                        $lo = $mid + 1;
                    } else {
                        $hi = $mid - 1;
                    }
                }
                $rChosen = $bestR;
                if ($bestWitness !== null) {
                    foreach ($bestWitness['sufQ'] as $offset => $val) {
                        $witQ[$i + 1 + $offset] = $val;
                    }
                    foreach ($bestWitness['sufR'] as $offset => $val) {
                        $witR[$i + 1 + $offset] = $val;
                    }
                }
            }

            $rewardCounts[$i][0] = $rChosen;
            $remR -= $rChosen;
            $remB = max(0, $remB - $rChosen * $bUnit);
            $remS = max(0, $remS - $rChosen * $price);
        }

        if ($remQ !== 0 || $remR !== 0 || $remB !== 0 || $remS !== 0) {
            throw PricingException::invariant('BxGy spend lexicographic reconstruction failed to conserve constraints.');
        }

        return new MerchandiseSolution(
            rules: [$rule],
            repetitions: [$k],
            exactBenefitBps: [$targetBenefit],
            qualCounts: $qualCounts,
            rewardCounts: $rewardCounts,
            totalExactBps: $targetBenefit,
        );
    }

    /**
     * Check if remaining suffix (plus optional leftover R-only capacity on current line)
     * can achieve benefit >= $needB and spend >= $needS with ($qNeed, $rNeed).
     *
     * @param  list<BasketLine>  $suffix
     * @return array{partialR: int, sufQ: list<int>, sufR: list<int>}|null
     */
    private static function checkSuffixWithPartialLine(
        BasketLine $currentLine,
        int $partialQty,
        bool $partialQ,
        bool $partialR,
        array $suffix,
        RuleDefinition $rule,
        int $qNeed,
        int $rNeed,
        int $needB,
        int $needS,
    ): ?array {
        $qOnly = [];
        $rOnly = [];
        $both = [];
        $nQ = 0;
        $nR = 0;
        $nQR = 0;

        // Index 0..count($suffix)-1 are suffix lines; index -1 represents partial currentLine if $partialQty > 0.
        $items = [];
        foreach ($suffix as $idx => $line) {
            $isQ = $rule->qualifier->matches($line);
            $isR = $rule->reward->matches($line);
            $items[$idx] = [
                'qty' => $line->quantity,
                'price' => $line->unitPriceTaka,
                'benefit' => $isR ? $rule->unitRewardBenefitBps($line) : 0,
            ];
            if ($isQ && $isR) {
                $both[] = $idx;
                $nQR += $line->quantity;
            } elseif ($isQ) {
                $qOnly[] = $idx;
                $nQ += $line->quantity;
            } elseif ($isR) {
                $rOnly[] = $idx;
                $nR += $line->quantity;
            }
        }

        if ($partialQty > 0 && ($partialQ || $partialR)) {
            $items[-1] = [
                'qty' => $partialQty,
                'price' => $currentLine->unitPriceTaka,
                'benefit' => $partialR ? $rule->unitRewardBenefitBps($currentLine) : 0,
            ];
            if ($partialQ && $partialR) {
                $both[] = -1;
                $nQR += $partialQty;
            } elseif ($partialQ) {
                $qOnly[] = -1;
                $nQ += $partialQty;
            } else {
                $rOnly[] = -1;
                $nR += $partialQty;
            }
        }

        if ($qNeed > $nQ + $nQR || $rNeed > $nR + $nQR || $qNeed + $rNeed > $nQ + $nR + $nQR) {
            return null;
        }

        $bothPref = self::buildItemBPPrefix($items, $both);
        $rOnlyPref = self::buildItemBPPrefix($items, $rOnly);
        $qOnlyPref = self::buildItemPricePrefix($items, $qOnly);

        $res = self::bestBxGyWithSpend($qNeed, $rNeed, $nQ, $nR, $nQR, $needS, $bothPref, $rOnlyPref, $qOnlyPref);
        if ($res === null || $res['benefit'] < $needB) {
            return null;
        }

        // Extract witness counts for partial line (-1) and suffix lines (0..count($suffix)-1).
        $m = $res['m'];
        $sufCount = count($suffix);
        $sufQ = array_fill(0, $sufCount, 0);
        $sufR = array_fill(0, $sufCount, 0);
        $partR = 0;

        $bothSorted = $both;
        usort($bothSorted, static fn (int $a, int $b): int => [$items[$b]['price'], $a] <=> [$items[$a]['price'], $b]);
        $rOnlySorted = $rOnly;
        usort($rOnlySorted, static fn (int $a, int $b): int => [$items[$b]['price'], $a] <=> [$items[$a]['price'], $b]);
        $qOnlySorted = $qOnly;
        usort($qOnlySorted, static fn (int $a, int $b): int => [$items[$b]['price'], $a] <=> [$items[$a]['price'], $b]);

        // Assign top m of Both to R, leaving remainder of Both for Q pool.
        $rem = $m;
        $bothRemForQ = [];
        foreach ($bothSorted as $idx) {
            $take = min($rem, $items[$idx]['qty']);
            if ($take > 0) {
                if ($idx === -1) {
                    $partR += $take;
                } else {
                    $sufR[$idx] += $take;
                }
                $rem -= $take;
            }
            $left = $items[$idx]['qty'] - $take;
            if ($left > 0) {
                $bothRemForQ[] = ['idx' => $idx, 'qty' => $left, 'price' => $items[$idx]['price']];
            }
        }

        // Assign top (rNeed - m) of R_only to R.
        $rem = $rNeed - $m;
        foreach ($rOnlySorted as $idx) {
            if ($rem === 0) {
                break;
            }
            $take = min($rem, $items[$idx]['qty']);
            if ($idx === -1) {
                $partR += $take;
            } else {
                $sufR[$idx] += $take;
            }
            $rem -= $take;
        }

        // Assign top qNeed of Q_only U (Both \ R) by price DESC to Q.
        $qPool = $bothRemForQ;
        foreach ($qOnlySorted as $idx) {
            $qPool[] = ['idx' => $idx, 'qty' => $items[$idx]['qty'], 'price' => $items[$idx]['price']];
        }
        usort($qPool, static fn (array $a, array $b): int => [$b['price'], $a['idx']] <=> [$a['price'], $b['idx']]);

        $rem = $qNeed;
        foreach ($qPool as $entry) {
            if ($rem === 0) {
                break;
            }
            $take = min($rem, $entry['qty']);
            if ($entry['idx'] >= 0) {
                $sufQ[$entry['idx']] += $take;
            }
            $rem -= $take;
        }

        return ['partialR' => $partR, 'sufQ' => $sufQ, 'sufR' => $sufR];
    }

    /**
     * Build a feasible witness (witQ, witR) at fixed ($qNeed, $rNeed, $m) on full basket lines.
     *
     * @param  list<BasketLine>  $lines
     * @return array{list<int>, list<int>}
     */
    private static function buildWitnessFromM(array $lines, RuleDefinition $rule, int $qNeed, int $rNeed, int $m): array
    {
        $n = count($lines);
        $witQ = array_fill(0, $n, 0);
        $witR = array_fill(0, $n, 0);

        $both = [];
        $rOnly = [];
        $qOnly = [];
        foreach ($lines as $i => $line) {
            $isQ = $rule->qualifier->matches($line);
            $isR = $rule->reward->matches($line);
            if ($isQ && $isR) {
                $both[] = $i;
            } elseif ($isQ) {
                $qOnly[] = $i;
            } elseif ($isR) {
                $rOnly[] = $i;
            }
        }

        usort($both, static fn (int $a, int $b): int => [$lines[$b]->unitPriceTaka, $a] <=> [$lines[$a]->unitPriceTaka, $b]);
        usort($rOnly, static fn (int $a, int $b): int => [$lines[$b]->unitPriceTaka, $a] <=> [$lines[$a]->unitPriceTaka, $b]);

        $rem = $m;
        $qPool = [];
        foreach ($both as $i) {
            $take = min($rem, $lines[$i]->quantity);
            $witR[$i] = $take;
            $rem -= $take;
            $left = $lines[$i]->quantity - $take;
            if ($left > 0) {
                $qPool[] = ['idx' => $i, 'qty' => $left, 'price' => $lines[$i]->unitPriceTaka];
            }
        }

        $rem = $rNeed - $m;
        foreach ($rOnly as $i) {
            if ($rem === 0) {
                break;
            }
            $take = min($rem, $lines[$i]->quantity);
            $witR[$i] = $take;
            $rem -= $take;
        }

        foreach ($qOnly as $i) {
            $qPool[] = ['idx' => $i, 'qty' => $lines[$i]->quantity, 'price' => $lines[$i]->unitPriceTaka];
        }
        usort($qPool, static fn (array $a, array $b): int => [$b['price'], $a['idx']] <=> [$a['price'], $b['idx']]);

        $rem = $qNeed;
        foreach ($qPool as $entry) {
            if ($rem === 0) {
                break;
            }
            $take = min($rem, $entry['qty']);
            $witQ[$entry['idx']] += $take;
            $rem -= $take;
        }

        return [$witQ, $witR];
    }

    /**
     * @param  list<BasketLine>  $lines
     * @param  list<int>  $sortedDescIndices
     */
    private static function topSumTaka(array $lines, array $sortedDescIndices, int $count): int
    {
        $sum = 0;
        $rem = $count;
        foreach ($sortedDescIndices as $i) {
            if ($rem === 0) {
                break;
            }
            $take = min($rem, $lines[$i]->quantity);
            $sum += $take * $lines[$i]->unitPriceTaka;
            $rem -= $take;
        }

        return $sum;
    }

    /**
     * @param  list<BasketLine>  $lines
     * @param  list<int>  $indices
     * @return array{counts: list<int>, sums: list<int>, vals: list<int>, total: int}
     */
    private static function buildBenefitPrefix(array $lines, array $indices, RuleDefinition $rule): array
    {
        $rows = [];
        foreach ($indices as $i) {
            $rows[] = ['qty' => $lines[$i]->quantity, 'val' => $rule->unitRewardBenefitBps($lines[$i])];
        }
        usort($rows, static fn (array $a, array $b): int => $b['val'] <=> $a['val']);

        $counts = [0];
        $sums = [0];
        $vals = [];
        $cumQ = 0;
        $cumS = 0;
        foreach ($rows as $row) {
            $cumQ += $row['qty'];
            $cumS += $row['qty'] * $row['val'];
            $counts[] = $cumQ;
            $sums[] = $cumS;
            $vals[] = $row['val'];
        }

        return ['counts' => $counts, 'sums' => $sums, 'vals' => $vals, 'total' => $cumQ];
    }

    /** @param array{counts: list<int>, sums: list<int>, vals: list<int>, total: int} $pref */
    private static function prefixLookup(array $pref, int $k): int
    {
        if ($k <= 0) {
            return 0;
        }
        $counts = $pref['counts'];
        $lo = 0;
        $hi = count($counts) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($counts[$mid] <= $k) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $rem = $k - $counts[$lo];

        return $pref['sums'][$lo] + ($rem > 0 ? $rem * $pref['vals'][$lo] : 0);
    }

    /**
     * @param  list<BasketLine>  $lines
     * @param  list<int>  $indices
     * @return array{counts: list<int>, benefitSums: list<int>, benefits: list<int>, priceSums: list<int>, prices: list<int>, total: int}
     */
    private static function buildBenefitAndPricePrefix(array $lines, array $indices, RuleDefinition $rule): array
    {
        $items = [];
        foreach ($indices as $i) {
            $items[$i] = [
                'qty' => $lines[$i]->quantity,
                'price' => $lines[$i]->unitPriceTaka,
                'benefit' => $rule->unitRewardBenefitBps($lines[$i]),
            ];
        }

        return self::buildItemBPPrefix($items, $indices);
    }

    /**
     * @param  array<int, array{qty: int, price: int, benefit: int}>  $items
     * @param  list<int>  $indices
     * @return array{counts: list<int>, benefitSums: list<int>, benefits: list<int>, priceSums: list<int>, prices: list<int>, total: int}
     */
    private static function buildItemBPPrefix(array $items, array $indices): array
    {
        $rows = [];
        foreach ($indices as $i) {
            $rows[] = $items[$i];
        }
        // Sort by price DESC (which also sorts by benefit DESC since benefit is non-decreasing in price).
        usort($rows, static fn (array $a, array $b): int => [$b['price'], $b['benefit']] <=> [$a['price'], $a['benefit']]);

        $counts = [0];
        $bSums = [0];
        $pSums = [0];
        $benefits = [];
        $prices = [];
        $cumQ = 0;
        $cumB = 0;
        $cumP = 0;

        foreach ($rows as $row) {
            $cumQ += $row['qty'];
            $cumB += $row['qty'] * $row['benefit'];
            $cumP += $row['qty'] * $row['price'];
            $counts[] = $cumQ;
            $bSums[] = $cumB;
            $pSums[] = $cumP;
            $benefits[] = $row['benefit'];
            $prices[] = $row['price'];
        }

        return ['counts' => $counts, 'benefitSums' => $bSums, 'benefits' => $benefits, 'priceSums' => $pSums, 'prices' => $prices, 'total' => $cumQ];
    }

    /**
     * @param  list<BasketLine>  $lines
     * @param  list<int>  $indices
     * @return array{counts: list<int>, priceSums: list<int>, prices: list<int>, total: int}
     */
    private static function buildPricePrefix(array $lines, array $indices): array
    {
        $items = [];
        foreach ($indices as $i) {
            $items[$i] = ['qty' => $lines[$i]->quantity, 'price' => $lines[$i]->unitPriceTaka, 'benefit' => 0];
        }

        return self::buildItemPricePrefix($items, $indices);
    }

    /**
     * @param  array<int, array{qty: int, price: int, benefit: int}>  $items
     * @param  list<int>  $indices
     * @return array{counts: list<int>, priceSums: list<int>, prices: list<int>, total: int}
     */
    private static function buildItemPricePrefix(array $items, array $indices): array
    {
        $rows = [];
        foreach ($indices as $i) {
            $rows[] = $items[$i];
        }
        usort($rows, static fn (array $a, array $b): int => $b['price'] <=> $a['price']);

        $counts = [0];
        $pSums = [0];
        $prices = [];
        $cumQ = 0;
        $cumP = 0;
        foreach ($rows as $row) {
            $cumQ += $row['qty'];
            $cumP += $row['qty'] * $row['price'];
            $counts[] = $cumQ;
            $pSums[] = $cumP;
            $prices[] = $row['price'];
        }

        return ['counts' => $counts, 'priceSums' => $pSums, 'prices' => $prices, 'total' => $cumQ];
    }

    /** @param array{counts: list<int>, benefitSums: list<int>, benefits: list<int>, priceSums: list<int>, prices: list<int>, total: int} $pref */
    private static function bpBenefitLookup(array $pref, int $k): int
    {
        if ($k <= 0) {
            return 0;
        }
        $lo = self::findBucket($pref['counts'], $k);
        $rem = $k - $pref['counts'][$lo];

        return $pref['benefitSums'][$lo] + ($rem > 0 ? $rem * $pref['benefits'][$lo] : 0);
    }

    /** @param array{counts: list<int>, benefitSums: list<int>, benefits: list<int>, priceSums: list<int>, prices: list<int>, total: int} $pref */
    private static function bpPriceLookup(array $pref, int $k): int
    {
        if ($k <= 0) {
            return 0;
        }
        $lo = self::findBucket($pref['counts'], $k);
        $rem = $k - $pref['counts'][$lo];

        return $pref['priceSums'][$lo] + ($rem > 0 ? $rem * $pref['prices'][$lo] : 0);
    }

    /** @param array{counts: list<int>, priceSums: list<int>, prices: list<int>, total: int} $pref */
    private static function pricePrefixLookup(array $pref, int $k): int
    {
        if ($k <= 0) {
            return 0;
        }
        $lo = self::findBucket($pref['counts'], $k);
        $rem = $k - $pref['counts'][$lo];

        return $pref['priceSums'][$lo] + ($rem > 0 ? $rem * $pref['prices'][$lo] : 0);
    }

    /** @param list<int> $counts */
    private static function findBucket(array $counts, int $k): int
    {
        $lo = 0;
        $hi = count($counts) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($counts[$mid] <= $k) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
    }
}
