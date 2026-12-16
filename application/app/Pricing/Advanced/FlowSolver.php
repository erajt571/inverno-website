<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

// Exact 2-stage Min-Cost Max-Flow solver with DAG initial potentials, Johnson
// potential updates, and complementary-slackness lexicographic refinement.
// Solves compressed bipartite line-to-role transportation (L <= 100, R <= 7, N <= 9999)
// in 100% exact 64-bit signed integer arithmetic (zero floating point, zero big-M).
final class FlowSolver
{
    /**
     * @param  list<BasketLine>  $lines
     * @param  list<array{lo: int, hi: int, weights: array<int, int>}>  $roles
     * @return array{benefit_bps: int, flow: list<list<int>>}|null
     */
    public static function solve(array $lines, array $roles, bool $refineLex = true): ?array
    {
        ExactMath::assert64Bit();

        $lineCount = count($lines);
        $roleCount = count($roles);
        if ($lineCount === 0 || $roleCount === 0) {
            return null;
        }

        $totalSupply = 0;
        foreach ($lines as $line) {
            $totalSupply += $line->quantity;
        }

        $reqDemand = 0;
        $maxCap = 0;
        foreach ($roles as $role) {
            if ($role['lo'] < 0 || $role['hi'] < $role['lo']) {
                return null;
            }
            $reqDemand += $role['lo'];
            $maxCap += $role['hi'];
        }
        if ($reqDemand > $totalSupply || $maxCap < $totalSupply) {
            return null;
        }

        $src = 0;
        $lineBase = 1;
        $roleBase = 1 + $lineCount;
        $tReq = 1 + $lineCount + $roleCount;
        $tOpt = 2 + $lineCount + $roleCount;
        $nodeCount = 3 + $lineCount + $roleCount;

        /** @var list<int> $to */
        $to = [];
        /** @var list<int> $cap */
        $cap = [];
        /** @var list<int> $cost */
        $cost = [];
        /** @var list<list<int>> $adj */
        $adj = array_fill(0, $nodeCount, []);

        $addEdge = static function (int $u, int $v, int $c, int $w) use (&$to, &$cap, &$cost, &$adj): int {
            $e = count($to);
            $to[] = $v;
            $cap[] = $c;
            $cost[] = $w;
            $adj[$u][] = $e;

            $to[] = $u;
            $cap[] = 0;
            $cost[] = -$w;
            $adj[$v][] = $e + 1;

            return $e;
        };

        // Line-level Stage-2 dual offset: for each line i, let M_opt[i] = max weight w(i, r)
        // among flexible roles (hi[r] > lo[r], i.e. percent or unused). Shifting every edge
        // (i -> r) by +M_opt[i] adds the exact constant sum(qty[i] * M_opt[i]) to every feasible
        // flow and makes EVERY line's best Stage-2 role have cost 0 (zero fragmentation in Stage 2).
        $lineOptW = array_fill(0, $lineCount, 0);
        for ($r = 0; $r < $roleCount; $r++) {
            if ($roles[$r]['hi'] <= $roles[$r]['lo']) {
                continue;
            }
            foreach ($roles[$r]['weights'] as $i => $weight) {
                if ($weight > $lineOptW[$i]) {
                    $lineOptW[$i] = $weight;
                }
            }
        }
        $totalOffset = 0;
        for ($i = 0; $i < $lineCount; $i++) {
            $totalOffset += $lines[$i]->quantity * $lineOptW[$i];
        }

        // Source -> Lines
        for ($i = 0; $i < $lineCount; $i++) {
            $addEdge($src, $lineBase + $i, $lines[$i]->quantity, 0);
        }

        // Lines -> Roles (shifted cost = M_opt[i] - weight)
        /** @var list<array<int, int>> $lineRoleEdge */
        $lineRoleEdge = array_fill(0, $lineCount, []);
        $roleMinCost = array_fill(0, $roleCount, 0);
        $roleHasEdge = array_fill(0, $roleCount, false);

        for ($r = 0; $r < $roleCount; $r++) {
            $roleNode = $roleBase + $r;
            foreach ($roles[$r]['weights'] as $i => $weight) {
                $edgeCost = $lineOptW[$i] - $weight;
                $e = $addEdge($lineBase + $i, $roleNode, $lines[$i]->quantity, $edgeCost);
                $lineRoleEdge[$i][$r] = $e;
                if (! $roleHasEdge[$r] || $edgeCost < $roleMinCost[$r]) {
                    $roleMinCost[$r] = $edgeCost;
                    $roleHasEdge[$r] = true;
                }
            }
        }

        // Roles -> T_REQ (mandatory lower bounds)
        /** @var list<int> $reqEdges */
        $reqEdges = [];
        $tReqMin = 0;
        $hasReq = false;
        for ($r = 0; $r < $roleCount; $r++) {
            if ($roles[$r]['lo'] > 0) {
                $reqEdges[] = $addEdge($roleBase + $r, $tReq, $roles[$r]['lo'], 0);
                if (! $hasReq || $roleMinCost[$r] < $tReqMin) {
                    $tReqMin = $roleMinCost[$r];
                    $hasReq = true;
                }
            }
        }

        // Exact O(E) DAG initial potentials: every forward edge has reduced cost >= 0.
        $pi = array_fill(0, $nodeCount, 0);
        for ($r = 0; $r < $roleCount; $r++) {
            $pi[$roleBase + $r] = $roleMinCost[$r];
        }
        $pi[$tReq] = $tReqMin;

        $totalCost = 0;

        // Stage 1: Satisfy all mandatory lower bounds (Source -> T_REQ)
        if ($reqDemand > 0) {
            $stage1Cost = self::augment($src, $tReq, $reqDemand, $nodeCount, $adj, $to, $cap, $cost, $pi);
            if ($stage1Cost === null) {
                return null;
            }
            $totalCost += $stage1Cost;
        }

        // Freeze T_REQ so mandatory lower bounds can never be violated in Stage 2 or refinement.
        foreach ($reqEdges as $e) {
            $cap[$e] = 0;
            $cap[$e ^ 1] = 0;
        }

        // Stage 2: Push remaining supply into flexible upper bounds (Source -> T_OPT)
        $optDemand = $totalSupply - $reqDemand;
        $tOptMin = 0;
        $hasOpt = false;
        for ($r = 0; $r < $roleCount; $r++) {
            $extra = $roles[$r]['hi'] - $roles[$r]['lo'];
            if ($extra > 0) {
                $addEdge($roleBase + $r, $tOpt, $extra, 0);
                $rp = $pi[$roleBase + $r];
                if (! $hasOpt || $rp < $tOptMin) {
                    $tOptMin = $rp;
                    $hasOpt = true;
                }
            }
        }
        $pi[$tOpt] = $tOptMin;

        if ($optDemand > 0) {
            $stage2Cost = self::augment($src, $tOpt, $optDemand, $nodeCount, $adj, $to, $cap, $cost, $pi);
            if ($stage2Cost === null) {
                return null;
            }
            $totalCost += $stage2Cost;
        }

        if ($refineLex) {
            self::refineLexicographically(
                $lineCount,
                $roleCount,
                $lineBase,
                $roleBase,
                $src,
                $tReq,
                $nodeCount,
                $lineRoleEdge,
                $adj,
                $to,
                $cap,
                $cost,
                $pi,
            );
        }

        // Read exact flow matrix flow[$lineIdx][$roleIdx]
        $flow = [];
        for ($i = 0; $i < $lineCount; $i++) {
            $row = array_fill(0, $roleCount, 0);
            foreach ($lineRoleEdge[$i] as $r => $e) {
                $row[$r] = $cap[$e ^ 1];
            }
            $flow[] = $row;
        }

        return [
            'benefit_bps' => $totalOffset - $totalCost,
            'flow' => $flow,
        ];
    }

    /**
     * Primal-dual Min-Cost Max-Flow: inline binary-heap Dijkstra with clamped Johnson
     * potentials, followed by ZKW tight-edge blocking-flow DFS pushing all lines along
     * zero-reduced-cost paths in each phase.
     *
     * @param  list<list<int>>  $adj
     * @param  list<int>  $to
     * @param  array<int, int>  $cap
     * @param  list<int>  $cost
     * @param  array<int, int>  $pi
     */
    private static function augment(
        int $src,
        int $sink,
        int $need,
        int $nodeCount,
        array $adj,
        array $to,
        array &$cap,
        array $cost,
        array &$pi,
    ): ?int {
        $pushed = 0;
        $totalCost = 0;

        while ($pushed < $need) {
            // Inline binary min-heap Dijkstra on reduced costs rc >= 0.
            $dist = array_fill(0, $nodeCount, PHP_INT_MAX);
            $dist[$src] = 0;
            $hDist = [0];
            $hNode = [$src];
            $hSize = 1;

            while ($hSize > 0) {
                $dU = $hDist[0];
                $u = $hNode[0];
                $hSize--;
                if ($hSize > 0) {
                    $lastD = $hDist[$hSize];
                    $lastN = $hNode[$hSize];
                    $idx = 0;
                    while (true) {
                        $left = ($idx << 1) + 1;
                        if ($left >= $hSize) {
                            break;
                        }
                        $right = $left + 1;
                        $small = ($right < $hSize && $hDist[$right] < $hDist[$left]) ? $right : $left;
                        if ($lastD <= $hDist[$small]) {
                            break;
                        }
                        $hDist[$idx] = $hDist[$small];
                        $hNode[$idx] = $hNode[$small];
                        $idx = $small;
                    }
                    $hDist[$idx] = $lastD;
                    $hNode[$idx] = $lastN;
                }

                if ($dU > $dist[$u]) {
                    continue;
                }
                if ($u === $sink) {
                    break;
                }

                $piU = $pi[$u];
                foreach ($adj[$u] as $e) {
                    if ($cap[$e] <= 0) {
                        continue;
                    }
                    $v = $to[$e];
                    $cand = $dU + $cost[$e] + $piU - $pi[$v];
                    if ($cand < $dist[$v]) {
                        $dist[$v] = $cand;
                        $pos = $hSize++;
                        while ($pos > 0) {
                            $parent = ($pos - 1) >> 1;
                            if ($hDist[$parent] <= $cand) {
                                break;
                            }
                            $hDist[$pos] = $hDist[$parent];
                            $hNode[$pos] = $hNode[$parent];
                            $pos = $parent;
                        }
                        $hDist[$pos] = $cand;
                        $hNode[$pos] = $v;
                    }
                }
            }

            $sinkDist = $dist[$sink];
            if ($sinkDist === PHP_INT_MAX) {
                return null;
            }

            // Clamped potential update preserves rc >= 0 on ALL residual edges (reachable and unreachable).
            for ($v = 0; $v < $nodeCount; $v++) {
                $pi[$v] += $dist[$v] < $sinkDist ? $dist[$v] : $sinkDist;
            }

            // Dinic level-graph blocking flow over tight (rc === 0) edges.
            // Strict level progression ($level[$v] === $level[$u] + 1) eliminates zero-cost cycles
            // with zero closure allocations and guaranteed polynomial phase time.
            $pathUnitCost = $pi[$sink] - $pi[$src];
            $phasePushed = 0;

            while ($pushed + $phasePushed < $need) {
                $level = array_fill(0, $nodeCount, -1);
                $level[$src] = 0;
                $queue = [$src];
                $qHead = 0;

                while ($qHead < count($queue)) {
                    $u = $queue[$qHead++];
                    if ($u === $sink) {
                        continue;
                    }
                    $piU = $pi[$u];
                    $nextLvl = $level[$u] + 1;
                    foreach ($adj[$u] as $e) {
                        if ($cap[$e] <= 0) {
                            continue;
                        }
                        $v = $to[$e];
                        if ($level[$v] !== -1 || ($cost[$e] + $piU - $pi[$v]) !== 0) {
                            continue;
                        }
                        $level[$v] = $nextLvl;
                        $queue[] = $v;
                    }
                }

                if ($level[$sink] === -1) {
                    break;
                }

                $iter = array_fill(0, $nodeCount, 0);
                while ($pushed + $phasePushed < $need) {
                    $f = self::dinicDfs(
                        $src,
                        $sink,
                        $need - $pushed - $phasePushed,
                        $adj,
                        $to,
                        $cap,
                        $cost,
                        $pi,
                        $level,
                        $iter,
                    );
                    if ($f <= 0) {
                        break;
                    }
                    $phasePushed += $f;
                }
            }

            if ($phasePushed === 0) {
                return null;
            }

            $pushed += $phasePushed;
            $totalCost += $phasePushed * $pathUnitCost;
        }

        return $totalCost;
    }

    /**
     * @param  list<list<int>>  $adj
     * @param  list<int>  $to
     * @param  array<int, int>  $cap
     * @param  list<int>  $cost
     * @param  array<int, int>  $pi
     * @param  list<int>  $level
     * @param  array<int, int>  $iter
     */
    private static function dinicDfs(
        int $u,
        int $sink,
        int $limit,
        array $adj,
        array $to,
        array &$cap,
        array $cost,
        array $pi,
        array $level,
        array &$iter,
    ): int {
        if ($u === $sink) {
            return $limit;
        }

        $sent = 0;
        $adjU = $adj[$u];
        $deg = count($adjU);
        $piU = $pi[$u];
        $wantLvl = $level[$u] + 1;

        for (; $iter[$u] < $deg; $iter[$u]++) {
            $e = $adjU[$iter[$u]];
            if ($cap[$e] <= 0) {
                continue;
            }
            $v = $to[$e];
            if ($level[$v] !== $wantLvl || ($cost[$e] + $piU - $pi[$v]) !== 0) {
                continue;
            }
            $allow = $limit - $sent;
            $f = self::dinicDfs($v, $sink, $cap[$e] < $allow ? $cap[$e] : $allow, $adj, $to, $cap, $cost, $pi, $level, $iter);
            if ($f > 0) {
                $cap[$e] -= $f;
                $cap[$e ^ 1] += $f;
                $sent += $f;
                if ($sent === $limit) {
                    return $sent;
                }
            }
        }

        return $sent;
    }

    /**
     * Exact lexicographic tie-breaking via complementary slackness:
     * for each (line i, role r) in canonical order, maximize flow[i][r] over
     * zero-reduced-cost cycles using only unlocked edges, then lock flow[i][r].
     *
     * @param  list<array<int, int>>  $lineRoleEdge
     * @param  list<list<int>>  $adj
     * @param  list<int>  $to
     * @param  array<int, int>  $cap
     * @param  list<int>  $cost
     * @param  array<int, int>  $pi
     */
    private static function refineLexicographically(
        int $lineCount,
        int $roleCount,
        int $lineBase,
        int $roleBase,
        int $src,
        int $tReq,
        int $nodeCount,
        array $lineRoleEdge,
        array $adj,
        array $to,
        array &$cap,
        array $cost,
        array $pi,
    ): void {
        $locked = array_fill(0, count($to), false);

        for ($i = 0; $i < $lineCount; $i++) {
            $lineNode = $lineBase + $i;
            for ($r = 0; $r < $roleCount; $r++) {
                if (! isset($lineRoleEdge[$i][$r])) {
                    continue;
                }
                $targetEdge = $lineRoleEdge[$i][$r];
                $roleNode = $roleBase + $r;

                // Only tight forward edges with residual capacity can increase flow[i][r] without losing benefit.
                if ($cap[$targetEdge] > 0 && ($cost[$targetEdge] + $pi[$lineNode] - $pi[$roleNode]) === 0) {
                    // Temporarily lock targetEdge and its reverse so BFS must find a non-trivial cycle
                    // returning to lineNode through a strictly higher unlocked role r_hi > r.
                    $locked[$targetEdge] = true;
                    $locked[$targetEdge ^ 1] = true;

                    while ($cap[$targetEdge] > 0) {
                        $visited = array_fill(0, $nodeCount, false);
                        $visited[$src] = true;
                        $visited[$tReq] = true;
                        $parentNode = array_fill(0, $nodeCount, -1);
                        $parentEdge = array_fill(0, $nodeCount, -1);

                        $queue = [$roleNode];
                        $qHead = 0;
                        $visited[$roleNode] = true;
                        $found = false;

                        while ($qHead < count($queue)) {
                            $u = $queue[$qHead++];
                            $piU = $pi[$u];
                            foreach ($adj[$u] as $e) {
                                if ($locked[$e] || $cap[$e] <= 0) {
                                    continue;
                                }
                                $v = $to[$e];
                                if ($visited[$v]) {
                                    continue;
                                }
                                if ($cost[$e] + $piU - $pi[$v] !== 0) {
                                    continue;
                                }
                                $visited[$v] = true;
                                $parentNode[$v] = $u;
                                $parentEdge[$v] = $e;
                                if ($v === $lineNode) {
                                    $found = true;
                                    break 2;
                                }
                                $queue[] = $v;
                            }
                        }

                        if (! $found) {
                            break;
                        }

                        $delta = $cap[$targetEdge];
                        $cur = $lineNode;
                        while ($cur !== $roleNode) {
                            $e = $parentEdge[$cur];
                            if ($cap[$e] < $delta) {
                                $delta = $cap[$e];
                            }
                            $cur = $parentNode[$cur];
                        }

                        $cap[$targetEdge] -= $delta;
                        $cap[$targetEdge ^ 1] += $delta;
                        $cur = $lineNode;
                        while ($cur !== $roleNode) {
                            $e = $parentEdge[$cur];
                            $cap[$e] -= $delta;
                            $cap[$e ^ 1] += $delta;
                            $cur = $parentNode[$cur];
                        }
                    }
                }

                // Permanently lock flow[i][r] before advancing to later roles/lines.
                $locked[$targetEdge] = true;
                $locked[$targetEdge ^ 1] = true;
            }
        }
    }
}
