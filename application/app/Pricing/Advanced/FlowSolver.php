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

        // Source -> Lines
        for ($i = 0; $i < $lineCount; $i++) {
            $addEdge($src, $lineBase + $i, $lines[$i]->quantity, 0);
        }

        // Lines -> Roles (cost = -weight so min-cost maximizes exact benefit)
        /** @var list<array<int, int>> $lineRoleEdge */
        $lineRoleEdge = array_fill(0, $lineCount, []);
        $roleMinCost = array_fill(0, $roleCount, 0);
        $roleHasEdge = array_fill(0, $roleCount, false);

        for ($r = 0; $r < $roleCount; $r++) {
            $roleNode = $roleBase + $r;
            foreach ($roles[$r]['weights'] as $i => $weight) {
                $edgeCost = -$weight;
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

        // DAG initial potentials: every forward edge has reduced cost >= 0.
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
            'benefit_bps' => -$totalCost,
            'flow' => $flow,
        ];
    }

    /**
     * Successive shortest paths with dense Dijkstra + Edmonds-Karp clamped Johnson potentials.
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
            $dist = array_fill(0, $nodeCount, PHP_INT_MAX);
            $visited = array_fill(0, $nodeCount, false);
            $parentNode = array_fill(0, $nodeCount, -1);
            $parentEdge = array_fill(0, $nodeCount, -1);
            $dist[$src] = 0;

            for ($step = 0; $step < $nodeCount; $step++) {
                $u = -1;
                $best = PHP_INT_MAX;
                for ($v = 0; $v < $nodeCount; $v++) {
                    if (! $visited[$v] && $dist[$v] < $best) {
                        $best = $dist[$v];
                        $u = $v;
                    }
                }
                if ($u === -1 || $u === $sink) {
                    break;
                }
                $visited[$u] = true;
                $piU = $pi[$u];
                $distU = $dist[$u];
                foreach ($adj[$u] as $e) {
                    if ($cap[$e] <= 0) {
                        continue;
                    }
                    $v = $to[$e];
                    if ($visited[$v]) {
                        continue;
                    }
                    $rc = $cost[$e] + $piU - $pi[$v];
                    $cand = $distU + $rc;
                    if ($cand < $dist[$v]) {
                        $dist[$v] = $cand;
                        $parentNode[$v] = $u;
                        $parentEdge[$v] = $e;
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

            $delta = $need - $pushed;
            $cur = $sink;
            $pathCost = 0;
            while ($cur !== $src) {
                $e = $parentEdge[$cur];
                if ($cap[$e] < $delta) {
                    $delta = $cap[$e];
                }
                $pathCost += $cost[$e];
                $cur = $parentNode[$cur];
            }

            $cur = $sink;
            while ($cur !== $src) {
                $e = $parentEdge[$cur];
                $cap[$e] -= $delta;
                $cap[$e ^ 1] += $delta;
                $cur = $parentNode[$cur];
            }

            $pushed += $delta;
            $totalCost += $delta * $pathCost;
        }

        return $totalCost;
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
