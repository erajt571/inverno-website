<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

// Genuinely independent brute-force reference oracle for small baskets (<= 8 units).
// Expands every basket into individual physical units and exhaustively enumerates
// all rule subsets and per-unit role assignments without reusing ANY production
// solver, flow network, binary search, or segment-allocation code.
final class BruteForceOracle
{
    public const MAX_UNITS = 8;

    /**
     * @param  list<array<string, mixed>>  $rawLines
     * @param  list<int>  $fees
     * @param  list<array<string, mixed>>  $rawRules
     * @param  list<array{int, int}>  $compatPairs
     * @param  ?array<int, bool>  $availability
     * @return list<array<string, mixed>>
     */
    public static function evaluate(
        array $rawLines,
        array $fees,
        array $rawRules,
        array $compatPairs = [],
        string $nowUtc = '',
        ?string $couponDigest = null,
        ?array $availability = null,
    ): array {
        $lines = $rawLines;
        usort($lines, static fn (array $a, array $b): int => [$a['sku_id'], $a['edition_id']] <=> [$b['sku_id'], $b['edition_id']]);

        // Expand into explicit individual physical units U[0..N-1].
        $units = [];
        $gross = 0;
        foreach ($lines as $line) {
            for ($ord = 1; $ord <= $line['quantity']; $ord++) {
                $units[] = [
                    'sku' => $line['sku_id'],
                    'edition' => $line['edition_id'],
                    'product' => $line['product_id'],
                    'collection' => $line['collection'] ?? null,
                    'ordinal' => $ord,
                    'price' => $line['unit_price'],
                ];
                $gross += $line['unit_price'];
            }
        }
        $n = count($units);
        if ($n === 0 || $n > self::MAX_UNITS) {
            throw new RuntimeException("Oracle supports 1..8 units; received $n.");
        }

        $sortedFees = $fees;
        sort($sortedFees, SORT_NUMERIC);

        // Build raw symmetric compatibility lookup.
        $compat = [];
        foreach ($compatPairs as [$a, $b]) {
            $compat[$a][$b] = true;
            $compat[$b][$a] = true;
        }

        // Filter active rules independently.
        $active = [];
        foreach ($rawRules as $rule) {
            $cid = $rule['campaign'];
            if ($availability !== null && ($availability[$cid] ?? false) !== true) {
                continue;
            }
            $start = $rule['start'] ?? null;
            $end = $rule['end'] ?? null;
            if (($start !== null && $nowUtc < $start) || ($end !== null && $nowUtc >= $end)) {
                continue;
            }
            $ruleCoupon = $rule['coupon'] ?? null;
            if ($ruleCoupon !== null && ($couponDigest === null || ! hash_equals($ruleCoupon, $couponDigest))) {
                continue;
            }
            $active[] = $rule;
        }
        usort($active, static fn (array $a, array $b): int => [($b['priority'] ?? 0), $a['campaign']] <=> [($a['priority'] ?? 0), $b['campaign']]);

        $rCount = count($active);
        if ($rCount > 16) {
            throw new RuntimeException('Oracle active rule count exceeds brute-force bound.');
        }

        // Precompute valid subsets of active rules (exhaustive 2^rCount enumeration).
        $validSubsets = [];
        $totalMasks = 1 << $rCount;
        for ($mask = 0; $mask < $totalMasks; $mask++) {
            $subset = [];
            for ($i = 0; $i < $rCount; $i++) {
                if (($mask & (1 << $i)) !== 0) {
                    $subset[] = $active[$i];
                }
            }
            // Check mutual pairwise compatibility and <= 1 delivery rule.
            $ok = true;
            $delCount = 0;
            $sLen = count($subset);
            for ($a = 0; $a < $sLen; $a++) {
                if ($subset[$a]['type'] === 'delivery') {
                    $delCount++;
                }
                for ($b = $a + 1; $b < $sLen; $b++) {
                    if (! isset($compat[$subset[$a]['campaign']][$subset[$b]['campaign']])) {
                        $ok = false;
                        break 2;
                    }
                }
            }
            if ($ok && $delCount <= 1) {
                $validSubsets[] = $subset;
            }
        }

        // Precompute optimal per-unit assignment for every unique merchandise subset (fee-independent).
        $merchBestByKey = [];
        foreach ($validSubsets as $subset) {
            $merch = array_values(array_filter($subset, static fn (array $r): bool => $r['type'] !== 'delivery'));
            if ($merch === []) {
                continue;
            }
            $key = implode(',', array_map(static fn (array $r): string => (string) $r['campaign'], $merch));
            if (array_key_exists($key, $merchBestByKey)) {
                continue;
            }
            $merchBestByKey[$key] = self::bruteForceMerchSubset($units, $merch);
        }

        // Evaluate each fee scenario by comparing all valid subsets directly.
        $results = [];
        foreach ($sortedFees as $fee) {
            $best = [
                'total' => $gross + $fee,
                'count' => 0,
                'rule_keys' => [],
                'exact_bps' => 0,
                'reps' => [],
                'assign' => array_fill(0, $n, 0),
                'merch_rules' => [],
                'rule_bps' => [],
                'delivery_rule' => null,
                'delivery_saving' => 0,
            ];

            foreach ($validSubsets as $subset) {
                if ($subset === []) {
                    continue;
                }
                $merch = [];
                $delRule = null;
                foreach ($subset as $r) {
                    if ($r['type'] === 'delivery') {
                        $delRule = $r;
                    } else {
                        $merch[] = $r;
                    }
                }

                $delSaving = 0;
                if ($delRule !== null) {
                    if (! self::deliveryQualifies($units, $delRule)) {
                        continue;
                    }
                    $delSaving = min($fee, $delRule['value']);
                    if ($delSaving <= 0) {
                        continue;
                    }
                }

                $merchSol = null;
                if ($merch !== []) {
                    $key = implode(',', array_map(static fn (array $r): string => (string) $r['campaign'], $merch));
                    $merchSol = $merchBestByKey[$key] ?? null;
                    if ($merchSol === null) {
                        continue;
                    }
                }

                $exactBps = $merchSol !== null ? $merchSol['exact_bps'] : 0;
                $merchDisc = $exactBps > 0 ? intdiv($exactBps + 9999, 10000) * 100 : 0;
                $total = $gross + $fee - $merchDisc - $delSaving;

                $ruleKeys = array_map(static fn (array $r): array => [-($r['priority'] ?? 0), $r['campaign']], $subset);
                $cand = [
                    'total' => $total,
                    'count' => count($subset),
                    'rule_keys' => $ruleKeys,
                    'exact_bps' => $exactBps,
                    'reps' => $merchSol !== null ? $merchSol['reps'] : [],
                    'assign' => $merchSol !== null ? $merchSol['assign'] : array_fill(0, $n, 0),
                    'merch_rules' => $merch,
                    'rule_bps' => $merchSol !== null ? $merchSol['rule_bps'] : [],
                    'delivery_rule' => $delRule,
                    'delivery_saving' => $delSaving,
                ];

                if (self::isBetterScenarioCandidate($cand, $best)) {
                    $best = $cand;
                }
            }

            $results[] = self::buildUnitTruth($units, $gross, $fee, $best);
        }

        return $results;
    }

    /**
     * Exhaustively enumerate ALL per-unit role assignments assign[0..N-1] for a fixed merchandise subset.
     *
     * @param  list<array<string, mixed>>  $units
     * @param  list<array<string, mixed>>  $merch
     * @return array{exact_bps: int, rule_bps: list<int>, reps: list<int>, assign: list<int>}|null
     */
    private static function bruteForceMerchSubset(array $units, array $merch): ?array
    {
        $n = count($units);
        $p = count($merch);
        $unusedCode = 2 * $p;

        // Precompute per-unit allowed role codes.
        $allowedPerUnit = [];
        for ($u = 0; $u < $n; $u++) {
            $codes = [];
            $matchedSimple = false;
            for ($j = 0; $j < $p; $j++) {
                $r = $merch[$j];
                if ($r['type'] === 'bxgy') {
                    if (self::matchesScope($r['qualifier'] ?? [], $units[$u])) {
                        $codes[] = 2 * $j;
                    }
                    if (self::matchesScope($r['reward'] ?? [], $units[$u])) {
                        $codes[] = 2 * $j + 1;
                    }
                } else {
                    if (self::matchesScope($r, $units[$u])) {
                        $codes[] = 2 * $j + 1;
                        if ($r['type'] === 'percent' || $r['type'] === 'fixed') {
                            $matchedSimple = true;
                        }
                    }
                }
            }
            if (! $matchedSimple) {
                $codes[] = $unusedCode;
            }
            $allowedPerUnit[] = $codes;
        }

        $best = null;
        $assign = array_fill(0, $n, $unusedCode);

        $dfs = static function (int $u) use (&$dfs, &$assign, &$best, $n, $units, $merch, $allowedPerUnit): void {
            if ($u === $n) {
                $eval = self::evaluateAssignment($units, $merch, $assign);
                if ($eval === null) {
                    return;
                }
                if ($best === null || self::isBetterMerchAssignment($eval, $best)) {
                    $best = $eval;
                }

                return;
            }
            foreach ($allowedPerUnit[$u] as $code) {
                $assign[$u] = $code;
                $dfs($u + 1);
            }
        };

        $dfs(0);

        return $best;
    }

    /**
     * Independently validate and score one concrete per-unit assignment assign[0..N-1].
     *
     * @param  list<array<string, mixed>>  $units
     * @param  list<array<string, mixed>>  $merch
     * @param  list<int>  $assign
     * @return array{exact_bps: int, rule_bps: list<int>, reps: list<int>, assign: list<int>}|null
     */
    private static function evaluateAssignment(array $units, array $merch, array $assign): ?array
    {
        $n = count($units);
        $p = count($merch);

        $qUnits = array_fill(0, $p, []);
        $rUnits = array_fill(0, $p, []);
        for ($u = 0; $u < $n; $u++) {
            $code = $assign[$u];
            $j = intdiv($code, 2);
            if ($j >= $p) {
                continue;
            }
            if ($code % 2 === 0) {
                $qUnits[$j][] = $u;
            } else {
                $rUnits[$j][] = $u;
            }
        }

        $ruleBps = [];
        $reps = [];
        $totalBps = 0;

        for ($j = 0; $j < $p; $j++) {
            $r = $merch[$j];
            $qs = $qUnits[$j];
            $rs = $rUnits[$j];
            $qCnt = count($qs);
            $rCnt = count($rs);
            $spend = $r['spend'] ?? 0;

            if ($r['type'] === 'percent') {
                if ($qCnt !== 0 || $rCnt === 0 || $rCnt < ($r['quantity'] ?? 0)) {
                    return null;
                }
                $sub = 0;
                foreach ($rs as $u) {
                    $sub += $units[$u]['price'];
                }
                if ($sub < $spend) {
                    return null;
                }
                $bps = intdiv($sub, 100) * $r['value'];
                $rep = 1;
            } elseif ($r['type'] === 'fixed') {
                if ($qCnt !== 0 || $rCnt === 0 || $rCnt < ($r['quantity'] ?? 0)) {
                    return null;
                }
                $sub = 0;
                foreach ($rs as $u) {
                    $sub += $units[$u]['price'];
                }
                if ($sub < $spend) {
                    return null;
                }
                $bps = intdiv(min($sub, $r['value']), 100) * 10000;
                $rep = 1;
            } elseif ($r['type'] === 'mix_match') {
                $m = $r['bundle_quantity'];
                if ($qCnt !== 0 || $rCnt === 0 || $rCnt % $m !== 0) {
                    return null;
                }
                $rep = intdiv($rCnt, $m);
                if ($rep > $r['max_repetitions']) {
                    return null;
                }
                $sub = 0;
                foreach ($rs as $u) {
                    $sub += $units[$u]['price'];
                }
                if ($sub < $spend) {
                    return null;
                }
                $bps = $r['reward_type'] === 'percent'
                    ? intdiv($sub, 100) * $r['value']
                    : intdiv(min($sub, $rep * $r['value']), 100) * 10000;
            } else {
                // bxgy
                $x = $r['buy_quantity'];
                $y = $r['get_quantity'];
                if ($qCnt === 0 || $rCnt === 0 || $qCnt % $x !== 0 || $rCnt % $y !== 0) {
                    return null;
                }
                $rep = intdiv($qCnt, $x);
                if ($rep !== intdiv($rCnt, $y) || $rep > $r['max_repetitions']) {
                    return null;
                }
                $qrSub = 0;
                foreach ($qs as $u) {
                    $qrSub += $units[$u]['price'];
                }
                $bps = 0;
                foreach ($rs as $u) {
                    $price = $units[$u]['price'];
                    $qrSub += $price;
                    $bps += $r['reward_type'] === 'percent'
                        ? intdiv($price, 100) * $r['value']
                        : intdiv(min($price, $r['value']), 100) * 10000;
                }
                if ($qrSub < $spend) {
                    return null;
                }
            }

            if ($bps <= 0) {
                return null;
            }
            $ruleBps[] = $bps;
            $reps[] = $rep;
            $totalBps += $bps;
        }

        return [
            'exact_bps' => $totalBps,
            'rule_bps' => $ruleBps,
            'reps' => $reps,
            'assign' => $assign,
        ];
    }

    /**
     * Independently compute exact per-unit net allocations on flat units U[0..N-1].
     *
     * @param  list<array<string, mixed>>  $units
     * @param  array<string, mixed>  $best
     * @return array<string, mixed>
     */
    private static function buildUnitTruth(array $units, int $gross, int $fee, array $best): array
    {
        $n = count($units);
        $merch = $best['merch_rules'];
        $p = count($merch);
        $exactBps = $best['exact_bps'];
        $totalDiscTaka = $exactBps > 0 ? intdiv($exactBps + 9999, 10000) : 0;
        $totalDisc = $totalDiscTaka * 100;

        // Allocate whole-taka discounts across individual flat units U[0..N-1] directly:
        // - Exact-integer rules keep their exact benefit.
        // - Fractional rules are ranked by largest exact remainder DESC, breaking ties
        //   EXCLUSIVELY by the smallest flat unit index u (canonical sku, edition, ordinal)
        //   whose whole-taka discount increases when the rule goes from floor to ceil.
        $allocateFlatRule = static function (array $r, array $rIdx, int $targetTaka) use ($units): array {
            $out = [];
            if ($r['type'] === 'bxgy' && $r['reward_type'] === 'fixed') {
                $cap = intdiv($r['value'], 100);
                foreach ($rIdx as $u) {
                    $out[$u] = min(intdiv($units[$u]['price'], 100), $cap);
                }

                return $out;
            }
            $denom = 0;
            foreach ($rIdx as $u) {
                $denom += intdiv($units[$u]['price'], 100);
            }
            $left = $targetTaka;
            $uRems = [];
            foreach ($rIdx as $u) {
                $priceTaka = intdiv($units[$u]['price'], 100);
                $prod = $targetTaka * $priceTaka;
                $base = intdiv($prod, $denom);
                $rem = $prod % $denom;
                $out[$u] = $base;
                $left -= $base;
                if ($rem > 0) {
                    $uRems[$u] = $rem;
                }
            }
            $uOrder = array_keys($uRems);
            usort($uOrder, static fn (int $a, int $b): int => [$uRems[$b], $a] <=> [$uRems[$a], $b]);
            foreach ($uOrder as $u) {
                if ($left <= 0) {
                    break;
                }
                $out[$u]++;
                $left--;
            }

            return $out;
        };

        $ruleDiscTaka = array_fill(0, $p, 0);
        $unitDiscTaka = array_fill(0, $n, 0);
        if ($p > 0) {
            $left = $totalDiscTaka;
            $rems = [];
            $floorMaps = [];
            $ceilMaps = [];
            $incUnitIdx = [];
            $rIdxByRule = [];

            for ($j = 0; $j < $p; $j++) {
                $rCode = 2 * $j + 1;
                $rIdx = [];
                for ($u = 0; $u < $n; $u++) {
                    if ($best['assign'][$u] === $rCode) {
                        $rIdx[] = $u;
                    }
                }
                $rIdxByRule[$j] = $rIdx;

                $floor = intdiv($best['rule_bps'][$j], 10000);
                $rem = $best['rule_bps'][$j] % 10000;
                $ruleDiscTaka[$j] = $floor;
                $left -= $floor;
                $floorMaps[$j] = $allocateFlatRule($merch[$j], $rIdx, $floor);

                if ($rem > 0) {
                    $rems[$j] = $rem;
                    $ceilMaps[$j] = $allocateFlatRule($merch[$j], $rIdx, $floor + 1);
                    $firstInc = $n;
                    foreach ($rIdx as $u) {
                        if ($ceilMaps[$j][$u] > $floorMaps[$j][$u]) {
                            $firstInc = $u;
                            break;
                        }
                    }
                    $incUnitIdx[$j] = $firstInc;
                }
            }

            $order = array_keys($rems);
            usort($order, static fn (int $a, int $b): int => [$rems[$b], $incUnitIdx[$a]] <=> [$rems[$a], $incUnitIdx[$b]]);
            $tookCeil = array_fill(0, $p, false);
            foreach ($order as $j) {
                if ($left <= 0) {
                    break;
                }
                $ruleDiscTaka[$j]++;
                $tookCeil[$j] = true;
                $left--;
            }

            for ($j = 0; $j < $p; $j++) {
                $chosen = $tookCeil[$j] ? $ceilMaps[$j] : $floorMaps[$j];
                foreach ($rIdxByRule[$j] as $u) {
                    $unitDiscTaka[$u] = $chosen[$u];
                }
            }
        }

        $unitResults = [];
        for ($u = 0; $u < $n; $u++) {
            $code = $best['assign'][$u];
            $j = intdiv($code, 2);
            $role = $j >= $p ? 'unused' : ($code % 2 === 0 ? 'qualifier' : 'reward');
            $cid = $j < $p ? $merch[$j]['campaign'] : null;
            $ver = $j < $p ? $merch[$j]['version'] : null;
            $disc = $unitDiscTaka[$u] * 100;
            $unitResults[] = [
                'sku' => $units[$u]['sku'],
                'edition' => $units[$u]['edition'],
                'ordinal' => $units[$u]['ordinal'],
                'unit_net' => $units[$u]['price'] - $disc,
                'unit_discount' => $disc,
                'role' => $role,
                'campaign' => $cid,
                'version' => $ver,
            ];
        }

        $campaigns = array_map(static fn (array $r): int => $r['campaign'], $merch);
        if ($best['delivery_rule'] !== null) {
            $campaigns[] = $best['delivery_rule']['campaign'];
        }
        sort($campaigns, SORT_NUMERIC);

        return [
            'gross_fee' => $fee,
            'delivery' => $best['delivery_saving'],
            'fee' => $fee - $best['delivery_saving'],
            'discount' => $totalDisc,
            'exact_discount_bps' => $exactBps,
            'net' => $gross - $totalDisc,
            'total' => $best['total'],
            'campaigns' => $campaigns,
            'units' => $unitResults,
        ];
    }

    /**
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $unit
     */
    private static function matchesScope(array $scope, array $unit): bool
    {
        $exSkus = $scope['exclude_skus'] ?? [];
        $exProds = $scope['exclude_products'] ?? [];
        $exCols = $scope['exclude_collections'] ?? [];
        if (in_array($unit['sku'], $exSkus, true)
            || in_array($unit['product'], $exProds, true)
            || ($unit['collection'] !== null && in_array($unit['collection'], $exCols, true))) {
            return false;
        }
        $skus = $scope['skus'] ?? [];
        $prods = $scope['products'] ?? [];
        $cols = $scope['collections'] ?? [];
        if ($skus === [] && $prods === [] && $cols === []) {
            return true;
        }

        return in_array($unit['sku'], $skus, true)
            || in_array($unit['product'], $prods, true)
            || ($unit['collection'] !== null && in_array($unit['collection'], $cols, true));
    }

    /**
     * @param  list<array<string, mixed>>  $units
     * @param  array<string, mixed>  $rule
     */
    private static function deliveryQualifies(array $units, array $rule): bool
    {
        $qty = 0;
        $amount = 0;
        foreach ($units as $u) {
            if (self::matchesScope($rule, $u)) {
                $qty++;
                $amount += $u['price'];
            }
        }

        return $qty > 0 && $qty >= ($rule['quantity'] ?? 0) && $amount >= ($rule['spend'] ?? 0);
    }

    /**
     * @param  array{exact_bps: int, rule_bps: list<int>, reps: list<int>, assign: list<int>}  $a
     * @param  array{exact_bps: int, rule_bps: list<int>, reps: list<int>, assign: list<int>}  $b
     */
    private static function isBetterMerchAssignment(array $a, array $b): bool
    {
        if ($a['exact_bps'] !== $b['exact_bps']) {
            return $a['exact_bps'] > $b['exact_bps'];
        }
        $repCmp = self::lexCmp($a['reps'], $b['reps']);
        if ($repCmp !== 0) {
            return $repCmp < 0;
        }

        return self::lexCmp($a['assign'], $b['assign']) < 0;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function isBetterScenarioCandidate(array $a, array $b): bool
    {
        if ($a['total'] !== $b['total']) {
            return $a['total'] < $b['total'];
        }
        if ($a['count'] !== $b['count']) {
            return $a['count'] < $b['count'];
        }
        $n = min(count($a['rule_keys']), count($b['rule_keys']));
        for ($i = 0; $i < $n; $i++) {
            $cmp = $a['rule_keys'][$i] <=> $b['rule_keys'][$i];
            if ($cmp !== 0) {
                return $cmp < 0;
            }
        }
        if (count($a['rule_keys']) !== count($b['rule_keys'])) {
            return count($a['rule_keys']) < count($b['rule_keys']);
        }

        return $a['exact_bps'] > $b['exact_bps'];
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    private static function lexCmp(array $a, array $b): int
    {
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }

        return count($a) <=> count($b);
    }
}
