<?php

declare(strict_types=1);

// Reproducible pinned-runtime benchmark suite for P4E1 (bdt-net-v3).
// Run inside the pinned container:
//   docker compose run --rm --no-deps check php tests/advanced-pricing-benchmark.php

require __DIR__.'/../vendor/autoload.php';

use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\EvaluationMetrics;
use App\Pricing\Advanced\RuleDefinition;
use App\Pricing\Advanced\Workload;

/**
 * @return list<array<string, mixed>>
 */
function buildBasket(int $rows, int $totalUnits, bool $equalPrices = false): array
{
    $collections = ['Sets', 'Tops', 'Knits', 'Acc'];
    $lines = [];
    $baseQty = intdiv($totalUnits, $rows);
    $rem = $totalUnits % $rows;
    for ($i = 1; $i <= $rows; $i++) {
        $qty = $baseQty + ($i <= $rem ? 1 : 0);
        // Prime-offset distinct whole-taka prices to stress fractional rounding and flow costs
        $price = $equalPrices ? 120000 : ((500 + (($i * 37) % 199) * 13) * 100);
        $lines[] = [
            'sku_id' => $i,
            'edition_id' => 100 + $i,
            'product_id' => (($i - 1) % 25) + 1,
            'collection' => $collections[($i - 1) % 4],
            'quantity' => $qty,
            'unit_price' => $price,
            'line_total' => $qty * $price,
        ];
    }

    return $lines;
}

$quick = in_array('--quick', $argv ?? [], true);

/**
 * @param  callable(): mixed  $fn
 * @return array{min_ms: float, median_ms: float, p95_ms: float, max_ms: float, result: mixed}
 */
function measure(string $id, callable $fn, int $runs = 15, int $warmup = 2, bool $quick = false): array
{
    if ($quick) {
        $runs = 1;
        $warmup = 0;
    }
    $result = null;
    for ($w = 0; $w < $warmup; $w++) {
        $result = $fn();
    }
    $samples = [];
    for ($r = 0; $r < $runs; $r++) {
        $t0 = hrtime(true);
        $result = $fn();
        $samples[] = (hrtime(true) - $t0) / 1e6;
    }
    sort($samples, SORT_NUMERIC);
    $mid = intdiv($runs, 2);
    $median = $runs % 2 === 1 ? $samples[$mid] : ($samples[$mid - 1] + $samples[$mid]) / 2.0;
    $p95Idx = (int) ceil(0.95 * $runs) - 1;
    fwrite(STDERR, sprintf("[%s] median=%.3fms p95=%.3fms max=%.3fms (runs=%d)\n", $id, $median, $samples[$p95Idx], $samples[$runs - 1], $runs));

    return [
        'min_ms' => round($samples[0], 3),
        'median_ms' => round($median, 3),
        'p95_ms' => round($samples[$p95Idx], 3),
        'max_ms' => round($samples[$runs - 1], 3),
        'result' => $result,
    ];
}

/**
 * @param  array<string, mixed>  $scenario
 */
function countSegments(array $scenario): int
{
    $total = 0;
    foreach ($scenario['lines'] as $line) {
        $total += count($line['segments']);
    }

    return $total;
}

$nowUtc = '2026-12-15 12:00:00';
$fees = [8000, 12000];
$rowsOut = [];

// B1: Representative storefront checkout (5 rows, 12 units, 8 published campaigns, 2 fee scenarios)
$b1Lines = buildBasket(5, 12);
$b1Rules = [
    RuleDefinition::fromArray([
        'campaign' => 1, 'version' => 1, 'name' => 'Bolero+Top 80%', 'priority' => 20,
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 8000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 3,
        'qualifier' => ['collections' => ['Sets']],
        'reward' => ['collections' => ['Tops']],
    ]),
    RuleDefinition::fromArray([
        'campaign' => 2, 'version' => 1, 'name' => 'Mix3 Knits 20%', 'priority' => 15,
        'type' => 'mix_match', 'reward_type' => 'percent', 'value' => 2000,
        'bundle_quantity' => 3, 'max_repetitions' => 3, 'collections' => ['Knits'],
    ]),
    RuleDefinition::fromArray([
        'campaign' => 3, 'version' => 1, 'name' => 'Acc 15%', 'priority' => 10,
        'type' => 'percent', 'value' => 1500, 'collections' => ['Acc'],
    ]),
    RuleDefinition::fromArray([
        'campaign' => 4, 'version' => 1, 'name' => 'Storewide 10%', 'priority' => 5,
        'type' => 'percent', 'value' => 1000,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 5, 'version' => 1, 'name' => 'Spend 2000 -250', 'priority' => 5,
        'type' => 'fixed', 'value' => 25000, 'spend' => 200000,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 6, 'version' => 1, 'name' => 'Free Inside Del', 'priority' => 10,
        'type' => 'delivery', 'value' => 8000, 'spend' => 100000,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 7, 'version' => 1, 'name' => 'Free All Del', 'priority' => 12,
        'type' => 'delivery', 'value' => 12000, 'spend' => 300000,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 8, 'version' => 1, 'name' => 'BOGO Fixed 500', 'priority' => 8,
        'type' => 'bxgy', 'reward_type' => 'fixed', 'value' => 50000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 2,
    ]),
];
$b1Compat = Compatibility::fromPairs([[1, 2], [1, 3], [2, 3], [1, 6], [2, 6], [3, 6], [1, 7], [2, 7], [3, 7]], $b1Rules);
$b1Rep = Workload::assertValid($b1Rules, $b1Compat);
$m1 = measure('B1', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b1Lines, $fees, $b1Rules, $b1Compat, $nowUtc), 50, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r1 */
$r1 = $m1['result'];
$rowsOut[] = [
    'id' => 'B1', 'label' => 'Representative storefront (5 rows, 12 units, 8 campaigns)',
    'median_ms' => $m1['median_ms'], 'p95_ms' => $m1['p95_ms'], 'max_ms' => $m1['max_ms'],
    'flow_budget' => $b1Rep->estimatedFlowSolves, 'actual_flows' => $r1['metrics']->totalFlowSolves,
    'combos' => $b1Rep->compatibleCombinations,
    'segments' => countSegments($r1['price']->data['scenarios'][0]), 'json_bytes' => strlen($r1['price']->encode()),
];

// B2: Max basket (100 rows, 9,999 units), 32 published campaigns (disjoint BxGy high-rep + simple + delivery)
$b2Lines = buildBasket(100, 9999);
$b2Rules = [];
for ($c = 1; $c <= 32; $c++) {
    if ($c <= 8) {
        $b2Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "BxGy-$c", 'priority' => $c,
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 1500 + $c * 200,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 4999,
            'qualifier' => ['collections' => [['Sets', 'Tops', 'Knits', 'Acc'][($c - 1) % 4]]],
            'reward' => ['collections' => [['Sets', 'Tops', 'Knits', 'Acc'][$c % 4]]],
        ]);
    } elseif ($c <= 16) {
        $b2Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "Mix-$c", 'priority' => $c,
            'type' => 'mix_match', 'reward_type' => $c % 2 === 0 ? 'percent' : 'fixed',
            'value' => $c % 2 === 0 ? 1200 : 25000, 'bundle_quantity' => 3, 'max_repetitions' => 3333,
            'collections' => [['Sets', 'Tops', 'Knits', 'Acc'][$c % 4]],
        ]);
    } elseif ($c <= 28) {
        $b2Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "Simple-$c", 'priority' => $c,
            'type' => $c % 2 === 0 ? 'percent' : 'fixed',
            'value' => $c % 2 === 0 ? 1000 : 50000,
        ]);
    } else {
        $b2Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "Del-$c", 'priority' => $c,
            'type' => 'delivery', 'value' => 8000 + ($c - 29) * 2000,
        ]);
    }
}
$b2Compat = Compatibility::fromPairs([[1, 29], [2, 29], [9, 30], [10, 31], [17, 32]], $b2Rules);
$b2Rep = Workload::assertValid($b2Rules, $b2Compat);
$m2 = measure('B2', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b2Lines, $fees, $b2Rules, $b2Compat, $nowUtc), 15, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r2 */
$r2 = $m2['result'];
$rowsOut[] = [
    'id' => 'B2', 'label' => 'Max basket (100 rows, 9999 units, 32 campaigns, K=4999)',
    'median_ms' => $m2['median_ms'], 'p95_ms' => $m2['p95_ms'], 'max_ms' => $m2['max_ms'],
    'flow_budget' => $b2Rep->estimatedFlowSolves, 'actual_flows' => $r2['metrics']->totalFlowSolves,
    'combos' => $b2Rep->compatibleCombinations,
    'segments' => countSegments($r2['price']->data['scenarios'][0]), 'json_bytes' => strlen($r2['price']->encode()),
];

// B3: Max basket (100 rows, 9,999 units), single overlapping BxGy K=4,999 (spend=0)
$b3Rules = [
    RuleDefinition::fromArray([
        'campaign' => 1, 'version' => 1, 'name' => 'Overlap BxGy 4999',
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 4999,
        'qualifier' => ['collections' => ['Sets', 'Tops', 'Knits']],
        'reward' => ['collections' => ['Tops', 'Knits', 'Acc']],
    ]),
];
$b3Rep = Workload::assertValid($b3Rules, Compatibility::none($b3Rules));
$m3 = measure('B3', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b2Lines, $fees, $b3Rules, null, $nowUtc), 20, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r3 */
$r3 = $m3['result'];
$rowsOut[] = [
    'id' => 'B3', 'label' => 'Single overlapping BxGy (100 rows, 9999 units, K=4999, spend=0)',
    'median_ms' => $m3['median_ms'], 'p95_ms' => $m3['p95_ms'], 'max_ms' => $m3['max_ms'],
    'flow_budget' => $b3Rep->estimatedFlowSolves, 'actual_flows' => $r3['metrics']->totalFlowSolves,
    'combos' => 0,
    'segments' => countSegments($r3['price']->data['scenarios'][0]), 'json_bytes' => strlen($r3['price']->encode()),
];

// B4: Adversarial max basket (100 rows, 9,999 units), single overlapping BxGy WITH ACTIVE spend > 0 scan at exact K=256 boundary.
// Both pool has exactly 256 units (price ~2,000), Q_only has cheap units (~100), R_only has medium units (~1,800),
// so unconstrained optimum at k=256 fails spend=700,000 BDT and forces the spend-constrained scan + lex reconstruction.
$b4Lines = [];
for ($i = 1; $i <= 100; $i++) {
    if ($i <= 33) {
        $col = 'Sets'; // Q_only
        $qty = $i === 1 ? 3043 : 100;
        $price = (100 + $i) * 100;
    } elseif ($i <= 65) {
        $col = 'Tops'; // Both (32 lines * 8 = 256 units total!)
        $qty = 8;
        $price = (2000 + $i) * 100;
    } else {
        $col = 'Knits'; // R_only (35 lines = 3,500 units)
        $qty = 100;
        $price = (1800 + $i) * 100;
    }
    $b4Lines[] = [
        'sku_id' => $i, 'edition_id' => 100 + $i, 'product_id' => (($i - 1) % 25) + 1,
        'collection' => $col, 'quantity' => $qty, 'unit_price' => $price, 'line_total' => $qty * $price,
    ];
}
$b4Rules = [
    RuleDefinition::fromArray([
        'campaign' => 1, 'version' => 1, 'name' => 'Overlap BxGy Spend 256',
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 256,
        'spend' => 70000000, // 700,000 BDT forces swapping Both from R->Q so unconstrained peak fails spend!
        'qualifier' => ['collections' => ['Sets', 'Tops']],
        'reward' => ['collections' => ['Tops', 'Knits']],
    ]),
];
$b4Rep = Workload::assertValid($b4Rules, Compatibility::none($b4Rules));
$m4 = measure('B4', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b4Lines, $fees, $b4Rules, null, $nowUtc), 10, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r4 */
$r4 = $m4['result'];
$rowsOut[] = [
    'id' => 'B4', 'label' => 'Adversarial binding spend BxGy at K=256 boundary (100x9999)',
    'median_ms' => $m4['median_ms'], 'p95_ms' => $m4['p95_ms'], 'max_ms' => $m4['max_ms'],
    'flow_budget' => $b4Rep->estimatedFlowSolves, 'actual_flows' => $r4['metrics']->totalFlowSolves,
    'spend_scan_budget' => $b4Rep->standaloneSpendScans, 'actual_spend_scans' => $r4['metrics']->standaloneSpendScans,
    'combos' => $b4Rep->compatibleCombinations,
    'segments' => countSegments($r4['price']->data['scenarios'][0]), 'json_bytes' => strlen($r4['price']->encode()),
];

// B5: Max basket (100 rows, 9,999 units), overlapping 3-merch + 1-delivery (BxGy K=4999 + 2x Percent + Delivery)
$b5Rules = [
    RuleDefinition::fromArray([
        'campaign' => 1, 'version' => 1, 'name' => 'BxGy 4999', 'priority' => 20,
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 4999,
        'qualifier' => ['collections' => ['Sets', 'Tops']],
        'reward' => ['collections' => ['Tops', 'Knits']],
    ]),
    RuleDefinition::fromArray([
        'campaign' => 2, 'version' => 1, 'name' => 'Pct 15%', 'priority' => 15,
        'type' => 'percent', 'value' => 1500, 'quantity' => 10, 'collections' => ['Tops', 'Knits', 'Acc'],
    ]),
    RuleDefinition::fromArray([
        'campaign' => 3, 'version' => 1, 'name' => 'Pct 12%', 'priority' => 10,
        'type' => 'percent', 'value' => 1200, 'quantity' => 5, 'collections' => ['Sets', 'Acc'],
    ]),
    RuleDefinition::fromArray([
        'campaign' => 4, 'version' => 1, 'name' => 'Free Del', 'priority' => 5,
        'type' => 'delivery', 'value' => 12000,
    ]),
];
$b5Compat = Compatibility::fromPairs([[1, 2], [1, 3], [2, 3], [1, 4], [2, 4], [3, 4]], $b5Rules);
$b5Rep = Workload::assertValid($b5Rules, $b5Compat);
$m5 = measure('B5', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b2Lines, $fees, $b5Rules, $b5Compat, $nowUtc), 10, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r5 */
$r5 = $m5['result'];
$rowsOut[] = [
    'id' => 'B5', 'label' => '3-merch + 1-del overlapping (BxGy K=4999 + 2xPct + Del, 100x9999)',
    'median_ms' => $m5['median_ms'], 'p95_ms' => $m5['p95_ms'], 'max_ms' => $m5['max_ms'],
    'flow_budget' => $b5Rep->estimatedFlowSolves, 'actual_flows' => $r5['metrics']->totalFlowSolves,
    'combos' => $b5Rep->compatibleCombinations,
    'segments' => countSegments($r5['price']->data['scenarios'][0]), 'json_bytes' => strlen($r5['price']->encode()),
];

// B6: Permitted upper boundary — 2 overlapping BxGy repeatables near MAX_FLOW_SOLVES=128 (K1=6, K2=500 -> 2 + 115 = 117 solves)
$b6Rules = [
    RuleDefinition::fromArray([
        'campaign' => 1, 'version' => 1, 'name' => 'BxGy-1', 'priority' => 20,
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 6000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 6,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 2, 'version' => 1, 'name' => 'BxGy-2', 'priority' => 10,
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 4500,
        'buy_quantity' => 2, 'get_quantity' => 1, 'max_repetitions' => 500,
    ]),
];
$b6Compat = Compatibility::fromPairs([[1, 2]], $b6Rules);
$b6Rep = Workload::assertValid($b6Rules, $b6Compat);
$m6 = measure('B6', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b2Lines, $fees, $b6Rules, $b6Compat, $nowUtc), 5, 1, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r6 */
$r6 = $m6['result'];
$rowsOut[] = [
    'id' => 'B6', 'label' => 'Boundary: 2 overlapping BxGy (K1=6, K2=500, 100x9999)',
    'median_ms' => $m6['median_ms'], 'p95_ms' => $m6['p95_ms'], 'max_ms' => $m6['max_ms'],
    'flow_budget' => $b6Rep->estimatedFlowSolves, 'actual_flows' => $r6['metrics']->totalFlowSolves,
    'combos' => $b6Rep->compatibleCombinations,
    'segments' => countSegments($r6['price']->data['scenarios'][0]), 'json_bytes' => strlen($r6['price']->encode()),
];

// B7: Permitted upper boundary — 3 overlapping repeatables near MAX_FLOW_SOLVES=128 (K=2,3,16 -> 111 solves incl. standalone + lex)
$b7Rules = [
    RuleDefinition::fromArray([
        'campaign' => 1, 'version' => 1, 'name' => 'BxGy-A', 'priority' => 30,
        'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5500,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 2,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 2, 'version' => 1, 'name' => 'BxGy-B', 'priority' => 20,
        'type' => 'bxgy', 'reward_type' => 'fixed', 'value' => 40000,
        'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 3,
    ]),
    RuleDefinition::fromArray([
        'campaign' => 3, 'version' => 1, 'name' => 'Mix-C', 'priority' => 10,
        'type' => 'mix_match', 'reward_type' => 'percent', 'value' => 2500,
        'bundle_quantity' => 2, 'max_repetitions' => 16,
    ]),
];
$b7Compat = Compatibility::fromPairs([[1, 2], [1, 3], [2, 3]], $b7Rules);
$b7Rep = Workload::assertValid($b7Rules, $b7Compat);
$m7 = measure('B7', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b2Lines, $fees, $b7Rules, $b7Compat, $nowUtc), 5, 1, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r7 */
$r7 = $m7['result'];
$rowsOut[] = [
    'id' => 'B7', 'label' => 'Boundary: 3 overlapping repeatables (K=2,3,16, 100x9999)',
    'median_ms' => $m7['median_ms'], 'p95_ms' => $m7['p95_ms'], 'max_ms' => $m7['max_ms'],
    'flow_budget' => $b7Rep->estimatedFlowSolves, 'actual_flows' => $r7['metrics']->totalFlowSolves,
    'combos' => $b7Rep->compatibleCombinations,
    'segments' => countSegments($r7['price']->data['scenarios'][0]), 'json_bytes' => strlen($r7['price']->encode()),
];

// B8: Adversarial equal-price degeneracy (all 100 lines BDT 1,200 -> maximum tight-edge tie-break stress)
$b8Lines = buildBasket(100, 9999, true);
$m8 = measure('B8', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b8Lines, $fees, $b5Rules, $b5Compat, $nowUtc), 10, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r8 */
$r8 = $m8['result'];
$rowsOut[] = [
    'id' => 'B8', 'label' => 'Equal-price degeneracy tie-break stress (100x9999, 3-merch+del)',
    'median_ms' => $m8['median_ms'], 'p95_ms' => $m8['p95_ms'], 'max_ms' => $m8['max_ms'],
    'flow_budget' => $b5Rep->estimatedFlowSolves, 'actual_flows' => $r8['metrics']->totalFlowSolves,
    'combos' => $b5Rep->compatibleCombinations,
    'segments' => countSegments($r8['price']->data['scenarios'][0]), 'json_bytes' => strlen($r8['price']->encode()),
];

// B9: 32 published campaigns at exact MAX_COMPATIBLE_COMBINATIONS = 64 on 100 rows / 9,999 units
$b9Rules = [];
for ($c = 1; $c <= 32; $c++) {
    if ($c <= 16) {
        $b9Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "Pct-$c", 'priority' => $c,
            'type' => 'percent', 'value' => 800 + $c * 100,
        ]);
    } elseif ($c <= 28) {
        $b9Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "Bx-$c", 'priority' => $c,
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 3000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 5,
            'qualifier' => ['collections' => [['Sets', 'Tops', 'Knits', 'Acc'][$c % 4]]],
            'reward' => ['collections' => [['Sets', 'Tops', 'Knits', 'Acc'][($c + 1) % 4]]],
        ]);
    } else {
        $b9Rules[] = RuleDefinition::fromArray([
            'campaign' => $c, 'version' => 1, 'name' => "Del-$c", 'priority' => $c,
            'type' => 'delivery', 'value' => 8000 + ($c - 29) * 1000,
        ]);
    }
}
// Build 16 disjoint triangles of (percent, percent, delivery) -> 16 * 4 = 64? Wait: build exactly 64 cliques:
// 16 pairs of (1..16 with delivery 29..32): 16*4 = 64 exact pairs (all valid, 0 flow solves for merch+del),
// plus replace 8 of them with 8 overlapping merch pairs -> still 64 cliques!
$b9Pairs = [];
for ($i = 1; $i <= 14; $i++) {
    for ($d = 29; $d <= 32; $d++) {
        $b9Pairs[] = [$i, $d]; // 56 merch+delivery pairs
    }
}
// Add 8 overlapping merch pairs (1,2), (3,4), (5,6), (7,8), (9,10), (11,12), (13,14) -> wait, adding (1,2) also adds (1,2,29..32)!
// So add 8 non-delivery-linked overlapping merch pairs (15,16) plus 7 disjoint pairs of (17..28) -> total 64 exact cliques.
$b9Pairs[] = [15, 16];
$b9Pairs[] = [17, 29];
$b9Pairs[] = [18, 29];
$b9Pairs[] = [19, 30];
$b9Pairs[] = [20, 30];
$b9Pairs[] = [21, 31];
$b9Pairs[] = [22, 31];
$b9Pairs[] = [23, 32];
$b9Compat = Compatibility::fromPairs($b9Pairs, $b9Rules);
$b9Rep = Workload::assertValid($b9Rules, $b9Compat);
$m9 = measure('B9', static fn (): array => AdvancedEvaluator::evaluateWithMetrics($b2Lines, $fees, $b9Rules, $b9Compat, $nowUtc), 10, 2, $quick);
/** @var array{price: AdvancedPrice, metrics: EvaluationMetrics} $r9 */
$r9 = $m9['result'];
$rowsOut[] = [
    'id' => 'B9', 'label' => 'Boundary: 32 campaigns, 64 compatible combos (100x9999)',
    'median_ms' => $m9['median_ms'], 'p95_ms' => $m9['p95_ms'], 'max_ms' => $m9['max_ms'],
    'flow_budget' => $b9Rep->estimatedFlowSolves, 'actual_flows' => $r9['metrics']->totalFlowSolves,
    'combos' => $b9Rep->compatibleCombinations,
    'segments' => countSegments($r9['price']->data['scenarios'][0]), 'json_bytes' => strlen($r9['price']->encode()),
];

// B10: Adversarial K_32 publication guard rejection latency
$k32Rules = [];
$k32Pairs = [];
for ($i = 1; $i <= 32; $i++) {
    $k32Rules[] = RuleDefinition::fromArray([
        'campaign' => $i, 'version' => 1, 'name' => "K$i", 'type' => 'percent', 'value' => 1000,
    ]);
    for ($j = $i + 1; $j <= 32; $j++) {
        $k32Pairs[] = [$i, $j];
    }
}
$k32Compat = Compatibility::fromPairs($k32Pairs, $k32Rules);
$m10 = measure('B10', static fn (): bool => Workload::analyze($k32Rules, $k32Compat)->valid, 50, 2, $quick);
$rowsOut[] = [
    'id' => 'B10', 'label' => 'Adversarial K_32 workload guard fail-fast rejection',
    'median_ms' => $m10['median_ms'], 'p95_ms' => $m10['p95_ms'], 'max_ms' => $m10['max_ms'],
    'flow_budget' => -1, 'combos' => -1, 'segments' => 0, 'json_bytes' => 0,
];

// B11: Adversarial high-repetition spend BxGy guard rejection (K=4,999, spend>0 -> fail-fast rejected)
$advSpendRule = [RuleDefinition::fromArray([
    'campaign' => 1, 'version' => 1, 'name' => 'AdvSpend4999', 'type' => 'bxgy',
    'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 1, 'get_quantity' => 1,
    'max_repetitions' => 4999, 'spend' => 100000000,
])];
$advSpendCompat = Compatibility::none($advSpendRule);
$m11 = measure('B11', static fn (): bool => Workload::analyze($advSpendRule, $advSpendCompat)->valid, 50, 2, $quick);
$rowsOut[] = [
    'id' => 'B11', 'label' => 'Adversarial spend-BxGy K=4999 workload guard fail-fast rejection',
    'median_ms' => $m11['median_ms'], 'p95_ms' => $m11['p95_ms'], 'max_ms' => $m11['max_ms'],
    'flow_budget' => -1, 'combos' => -1, 'segments' => 0, 'json_bytes' => 0,
];

$summary = [
    'php_version' => PHP_VERSION,
    'os' => PHP_OS_FAMILY.' '.php_uname('m'),
    'peak_memory_real_mb' => round(memory_get_peak_usage(false) / 1048576, 2),
    'peak_memory_alloc_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
    'workload_limits' => Workload::limits(),
    'benchmarks' => $rowsOut,
];

echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
