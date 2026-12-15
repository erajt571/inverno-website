<?php

declare(strict_types=1);

namespace Tests;

use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use App\Pricing\Advanced\Workload;
use App\Pricing\NetPrice;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BruteForceOracle;

final class AdvancedEvaluatorTest extends TestCase
{
    public const ORACLE_SEED = 20261215;

    public const ORACLE_SCENARIOS = 1500;

    /** @return array<string, mixed> */
    private function line(
        int $sku,
        int $price,
        int $qty = 1,
        int $edition = 10,
        ?int $product = null,
        ?string $collection = 'A',
    ): array {
        return [
            'sku_id' => $sku,
            'edition_id' => $edition,
            'product_id' => $product ?? $sku,
            'collection' => $collection,
            'quantity' => $qty,
            'unit_price' => $price,
            'line_total' => $qty * $price,
        ];
    }

    /**
     * Expand compact bdt-net-v3 segments of one scenario into flat per-unit rows for oracle comparison.
     *
     * @param  array<string, mixed>  $scenario
     * @return list<array<string, mixed>>
     */
    private function flattenScenarioUnits(array $scenario): array
    {
        $units = [];
        foreach ($scenario['lines'] as $line) {
            foreach ($line['segments'] as $seg) {
                for ($offset = 0; $offset < $seg['qty']; $offset++) {
                    $units[] = [
                        'sku' => $line['sku'],
                        'edition' => $line['edition'],
                        'ordinal' => $seg['from'] + $offset,
                        'unit_net' => $seg['unit_net'],
                        'unit_discount' => $seg['unit_discount'],
                        'role' => $seg['role'],
                        'campaign' => $seg['campaign'],
                        'version' => $seg['version'],
                    ];
                }
            }
        }

        return $units;
    }

    /**
     * Assert full exact equality between AdvancedEvaluator and independent BruteForceOracle.
     *
     * @param  list<array<string, mixed>>  $rawLines
     * @param  list<int>  $fees
     * @param  list<array<string, mixed>>  $rawRules
     * @param  list<array{int, int}>  $compatPairs
     * @param  ?array<int, bool>  $availability
     */
    private function assertMatchesOracle(
        array $rawLines,
        array $fees,
        array $rawRules,
        array $compatPairs = [],
        string $nowUtc = '',
        ?string $couponDigest = null,
        ?array $availability = null,
        string $label = '',
    ): AdvancedPrice {
        $rules = array_map(static fn (array $r): RuleDefinition => RuleDefinition::fromArray($r), $rawRules);
        $compat = $compatPairs === [] ? Compatibility::none($rules) : Compatibility::fromPairs($compatPairs, $rules);

        $actual = AdvancedEvaluator::evaluate($rawLines, $fees, $rules, $compat, $nowUtc, $couponDigest, $availability);
        $expected = BruteForceOracle::evaluate($rawLines, $fees, $rawRules, $compatPairs, $nowUtc, $couponDigest, $availability);

        self::assertCount(count($expected), $actual->data['scenarios'], "Scenario count mismatch ($label)");

        foreach ($expected as $idx => $exp) {
            $act = $actual->data['scenarios'][$idx];
            self::assertSame($exp['gross_fee'], $act['gross_fee'], "gross_fee mismatch ($label #$idx)");
            self::assertSame($exp['delivery'], $act['delivery'], "delivery mismatch ($label #$idx)");
            self::assertSame($exp['fee'], $act['fee'], "fee mismatch ($label #$idx)");
            self::assertSame($exp['discount'], $act['discount'], "discount mismatch ($label #$idx)");
            self::assertSame($exp['exact_discount_bps'], $act['exact_discount_bps'], "exact_discount_bps mismatch ($label #$idx)");
            self::assertSame($exp['net'], $act['net'], "net mismatch ($label #$idx)");
            self::assertSame($exp['total'], $act['total'], "total mismatch ($label #$idx)");
            self::assertSame($exp['campaigns'], $act['campaigns'], "campaigns mismatch ($label #$idx)");
            self::assertSame($exp['units'], $this->flattenScenarioUnits($act), "per-unit allocation mismatch ($label #$idx)");
        }

        return $actual;
    }

    public function test_explicit_case_1_bdt_1190_at_15_percent_off(): void
    {
        $lines = [$this->line(1, 119000)];
        $rules = [[
            'campaign' => 1, 'version' => 1, 'name' => '15% Off',
            'type' => 'percent', 'value' => 1500,
        ]];

        $price = $this->assertMatchesOracle($lines, [0, 8000], $rules, label: 'case1');
        self::assertSame(101100, $price->data['scenarios'][0]['net']);
        self::assertSame(17900, $price->data['scenarios'][0]['discount']);
        self::assertSame(101100, $price->data['scenarios'][0]['total']);
        self::assertSame(109100, $price->data['scenarios'][1]['total']);
    }

    public function test_explicit_case_2_bdt_1_fixed_across_three_equal_units(): void
    {
        $lines = [$this->line(2, 119000, 1), $this->line(1, 119000, 2)];
        $rules = [[
            'campaign' => 1, 'version' => 1, 'name' => 'BDT 1 Off',
            'type' => 'fixed', 'value' => 100,
        ]];

        $price = $this->assertMatchesOracle($lines, [0], $rules, label: 'case2');
        $s0 = $price->data['scenarios'][0];
        self::assertSame(100, $s0['discount']);
        $units = $this->flattenScenarioUnits($s0);
        self::assertSame([100, 0, 0], array_column($units, 'unit_discount'));
        self::assertSame([118900, 119000, 119000], array_column($units, 'unit_net'));
    }

    public function test_explicit_case_3_bdt_1200_qualifier_plus_bdt_800_reward_80_percent_off(): void
    {
        $lines = [
            $this->line(1, 120000, 1, product: 101, collection: 'Sets'),
            $this->line(2, 80000, 1, product: 202, collection: 'Tops'),
        ];
        $rules = [[
            'campaign' => 10, 'version' => 1, 'name' => 'Bolero + Second Item 80% Off',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 8000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 3,
            'qualifier' => ['products' => [101]],
            'reward' => ['products' => [202]],
        ]];

        $price = $this->assertMatchesOracle($lines, [8000], $rules, label: 'case3');
        $s0 = $price->data['scenarios'][0];
        self::assertSame(64000, $s0['discount']);
        self::assertSame(136000, $s0['net']); // BDT 1,360 merchandise payable
        self::assertSame(144000, $s0['total']); // + BDT 80 delivery separate
        self::assertSame([10], $s0['campaigns']);
    }

    public function test_explicit_case_4_two_bdt_1200_eligible_pieces_second_80_percent_off(): void
    {
        $lines = [$this->line(1, 120000, 2, product: 101, collection: 'Sets')];
        $rules = [[
            'campaign' => 11, 'version' => 1, 'name' => 'Second Piece 80% Off',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 8000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 5,
            'qualifier' => ['collections' => ['Sets']],
            'reward' => ['collections' => ['Sets']],
        ]];

        $price = $this->assertMatchesOracle($lines, [0], $rules, label: 'case4');
        $s0 = $price->data['scenarios'][0];
        self::assertSame(96000, $s0['discount']);
        self::assertSame(144000, $s0['net']); // BDT 1,440 merchandise payable
        // Piece #1 qualifies at BDT 1,200; piece #2 is rewarded at BDT 240.
        $segs = $s0['lines'][0]['segments'];
        self::assertCount(2, $segs);
        self::assertSame('qualifier', $segs[0]['role']);
        self::assertSame(120000, $segs[0]['unit_net']);
        self::assertSame('reward', $segs[1]['role']);
        self::assertSame(24000, $segs[1]['unit_net']);
    }

    public function test_explicit_case_5_and_6_adversarial_overlaps_and_greedy_counterexamples(): void
    {
        // Counterexample A: Single BxGy with overlapping Q={A,B}, R={A,C}.
        // Greedy Q-first picks expensive A(1000) as qualifier leaving C(400) as reward -> 200 off.
        // Optimal assigns B(800) as qualifier and A(1000) as reward -> 500 off.
        $linesA = [
            $this->line(1, 100000, 1, product: 1),
            $this->line(2, 80000, 1, product: 2),
            $this->line(3, 40000, 1, product: 3),
        ];
        $rulesA = [[
            'campaign' => 1, 'version' => 1, 'name' => 'Overlap BxGy',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
            'qualifier' => ['products' => [1, 2]],
            'reward' => ['products' => [1, 3]],
        ]];
        $pA = $this->assertMatchesOracle($linesA, [0], $rulesA, label: 'greedy-A');
        self::assertSame(50000, $pA->data['scenarios'][0]['discount']);

        // Counterexample B: Maximizing repetition count HURTS customer savings!
        // Buy 2 Get 1 at 50% off, max_repetitions=2.
        // k=2 forces A(10000) into qualifiers leaving E(200)+F(200) -> 200 off.
        // Optimal k=1 uses D+B as qualifiers and A(10000) as reward -> 5000 off!
        $linesB = [
            $this->line(1, 1000000, 1, product: 1), // Both
            $this->line(2, 20000, 2, product: 2),   // Both
            $this->line(3, 20000, 1, product: 3),   // Q_only
            $this->line(4, 20000, 2, product: 4),   // R_only
        ];
        $rulesB = [[
            'campaign' => 2, 'version' => 1, 'name' => 'Non-monotonic Reps',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
            'buy_quantity' => 2, 'get_quantity' => 1, 'max_repetitions' => 2,
            'qualifier' => ['products' => [1, 2, 3]],
            'reward' => ['products' => [1, 2, 4]],
        ]];
        $pB = $this->assertMatchesOracle($linesB, [0], $rulesB, label: 'greedy-B');
        self::assertSame(500000, $pB->data['scenarios'][0]['discount']);
        self::assertSame(1, $pB->data['scenarios'][0]['selected'][0]['repetitions']);

        // Counterexample C: Priority-ordered greedy stacking fails!
        // R1 (prio 10): Buy 1 from {1,2}, Get 1 from {3} at 50% off.
        // R2 (prio 5, compatible): 40% off {1}.
        // Greedy assigns R1 first using SKU 1 as qualifier leaving nothing for R2 -> 400 off.
        // Optimal assigns SKU 2 as R1 qualifier, SKU 3 as R1 reward (400), SKU 1 to R2 (400) -> 800 off!
        $linesC = [
            $this->line(1, 100000, 1, product: 1),
            $this->line(2, 100000, 1, product: 2),
            $this->line(3, 80000, 1, product: 3),
        ];
        $rulesC = [
            [
                'campaign' => 1, 'version' => 1, 'name' => 'R1', 'priority' => 10,
                'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
                'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
                'qualifier' => ['products' => [1, 2]],
                'reward' => ['products' => [3]],
            ],
            [
                'campaign' => 2, 'version' => 1, 'name' => 'R2', 'priority' => 5,
                'type' => 'percent', 'value' => 4000, 'products' => [1],
            ],
        ];
        $pC = $this->assertMatchesOracle($linesC, [0], $rulesC, [[1, 2]], label: 'greedy-C');
        self::assertSame(80000, $pC->data['scenarios'][0]['discount']);
        self::assertSame([1, 2], $pC->data['scenarios'][0]['campaigns']);

        // Counterexample D: Highest-rate-per-unit greedy fails under min_quantity threshold!
        // R1: 20% off {1,2,3}, min qty 2. R2 (compatible): 50% off {2,3}, min qty 1.
        // Basket: 1=2000, 2=600, 3=600.
        // Greedy gives {2,3} to R2 (600 off), starving R1 -> 600 off.
        // Optimal gives 3 to R2 (300 off) and {1,2} to R1 (20% of 2600 = 520 off) -> 820 off!
        $linesD = [
            $this->line(1, 200000, 1, product: 1),
            $this->line(2, 60000, 1, product: 2),
            $this->line(3, 60000, 1, product: 3),
        ];
        $rulesD = [
            ['campaign' => 1, 'version' => 1, 'name' => 'R1', 'priority' => 10, 'type' => 'percent', 'value' => 2000, 'quantity' => 2, 'products' => [1, 2, 3]],
            ['campaign' => 2, 'version' => 1, 'name' => 'R2', 'priority' => 5, 'type' => 'percent', 'value' => 5000, 'quantity' => 1, 'products' => [2, 3]],
        ];
        $pD = $this->assertMatchesOracle($linesD, [0], $rulesD, [[1, 2]], label: 'greedy-D');
        self::assertSame(82000, $pD->data['scenarios'][0]['discount']);

        // Adversarial BxGy with spend > 0 where naive unconstrained optimum violates spend!
        // Q_only={1:500}, Both={2:1200}, R_only={3:1000}, Buy 1 Get 1 50% off, spend=2000.
        // Unconstrained optimal picks R=1200, Q=500 -> sum=1700 < 2000 (invalid).
        // Optimal valid picks R=1000, Q=1200 -> sum=2200 >= 2000 -> 500 off!
        $linesE = [
            $this->line(1, 50000, 1, product: 1),
            $this->line(2, 120000, 1, product: 2),
            $this->line(3, 100000, 1, product: 3),
        ];
        $rulesE = [[
            'campaign' => 5, 'version' => 1, 'name' => 'Spend BxGy',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
            'spend' => 200000,
            'qualifier' => ['products' => [1, 2]],
            'reward' => ['products' => [2, 3]],
        ]];
        $pE = $this->assertMatchesOracle($linesE, [0], $rulesE, label: 'bxgy-spend');
        self::assertSame(50000, $pE->data['scenarios'][0]['discount']);

        // Adversarial BxGy with spend > 0 binding tie-break on equal fixed reward:
        // Two qualifying units {1:300, 2:900}, two reward units {3:500, 4:500}, fixed 200 off reward, spend=1300.
        // Without spend, lex tie-break picks Q=1(300) + R=3(500) -> sum=800 < 1300 (invalid).
        // With spend=1300, exact reconstruction must pick Q=2(900) + R=3(500) -> sum=1400 >= 1300, benefit=200!
        $linesF = [
            $this->line(1, 30000, 1, product: 1),
            $this->line(2, 90000, 1, product: 2),
            $this->line(3, 50000, 1, product: 3),
            $this->line(4, 50000, 1, product: 4),
        ];
        $rulesF = [[
            'campaign' => 6, 'version' => 1, 'name' => 'Spend Tie BxGy',
            'type' => 'bxgy', 'reward_type' => 'fixed', 'value' => 20000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
            'spend' => 130000,
            'qualifier' => ['products' => [1, 2]],
            'reward' => ['products' => [3, 4]],
        ]];
        $pF = $this->assertMatchesOracle($linesF, [0], $rulesF, label: 'bxgy-spend-lex');
        self::assertSame(20000, $pF->data['scenarios'][0]['discount']);
    }

    public function test_explicit_case_7_stacking_fractional_percentages_aggregate_d1_rounding(): void
    {
        // Two compatible 10% offers on BDT 333 + BDT 333:
        // Exact sum = 33.30 + 33.30 = 66.60 -> rounded UP ONCE = BDT 67 (NOT ceil(33.30)+ceil(33.30) = BDT 68!).
        $lines = [
            $this->line(1, 33300, 1, product: 1, collection: 'A'),
            $this->line(2, 33300, 1, product: 2, collection: 'B'),
        ];
        $rules = [
            ['campaign' => 1, 'version' => 1, 'name' => '10% A', 'priority' => 10, 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => '10% B', 'priority' => 5, 'type' => 'percent', 'value' => 1000, 'collections' => ['B']],
        ];

        $price = $this->assertMatchesOracle($lines, [0], $rules, [[1, 2]], label: 'case7-pair');
        $s0 = $price->data['scenarios'][0];
        self::assertSame(666000, $s0['exact_discount_bps']);
        self::assertSame(6700, $s0['discount']); // 67 BDT, NOT 68!
        self::assertSame(59900, $s0['net']);
        // Stable unit identity (SKU 1 < SKU 2) governs the extra taka -> SKU 1 gets 34 BDT, SKU 2 gets 33 BDT.
        self::assertSame([3400, 3300], array_column($s0['selected'], 'discount'));
        self::assertSame(29900, $s0['lines'][0]['net']);
        self::assertSame(30000, $s0['lines'][1]['net']);

        // Three compatible 10% offers on BDT 101 each: 10.10 * 3 = 30.30 -> BDT 31 (NOT 33!).
        $lines3 = [
            $this->line(1, 10100, 1, product: 1, collection: 'A'),
            $this->line(2, 10100, 1, product: 2, collection: 'B'),
            $this->line(3, 10100, 1, product: 3, collection: 'C'),
        ];
        $rules3 = [
            ['campaign' => 1, 'version' => 1, 'name' => 'A', 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => 'B', 'type' => 'percent', 'value' => 1000, 'collections' => ['B']],
            ['campaign' => 3, 'version' => 1, 'name' => 'C', 'type' => 'percent', 'value' => 1000, 'collections' => ['C']],
        ];
        $p3 = $this->assertMatchesOracle($lines3, [0], $rules3, [[1, 2], [1, 3], [2, 3]], label: 'case7-triple');
        self::assertSame(303000, $p3->data['scenarios'][0]['exact_discount_bps']);
        self::assertSame(3100, $p3->data['scenarios'][0]['discount']);

        // Exact integer rule + fractional rule: integer rule must keep its exact discount (640),
        // fractional rule receives the single rounding taka (33.30 -> 34).
        $linesMix = [
            $this->line(1, 120000, 1, product: 1, collection: 'Sets'),
            $this->line(2, 80000, 1, product: 2, collection: 'Tops'),
            $this->line(3, 33300, 1, product: 3, collection: 'Acc'),
        ];
        $rulesMix = [
            [
                'campaign' => 1, 'version' => 1, 'name' => 'BxGy 80%', 'priority' => 20,
                'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 8000,
                'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
                'qualifier' => ['collections' => ['Sets']],
                'reward' => ['collections' => ['Tops']],
            ],
            [
                'campaign' => 2, 'version' => 1, 'name' => 'Acc 10%', 'priority' => 10,
                'type' => 'percent', 'value' => 1000, 'collections' => ['Acc'],
            ],
        ];
        $pMix = $this->assertMatchesOracle($linesMix, [0], $rulesMix, [[1, 2]], label: 'case7-int-plus-frac');
        self::assertSame(67400, $pMix->data['scenarios'][0]['discount']);
        self::assertSame([64000, 3400], array_column($pMix->data['scenarios'][0]['selected'], 'discount'));

        // Parsimony under rounding: R1 gives 15.15 -> 16 alone; R2 adds 0.10 -> 15.25 -> STILL 16!
        // Single campaign R1 must win so R2's D2 campaign cap is not wasted for 0 extra customer savings.
        $linesPars = [
            $this->line(1, 10100, 1, product: 1, collection: 'A'),
            $this->line(2, 1000, 1, product: 2, collection: 'B'),
        ];
        $rulesPars = [
            ['campaign' => 1, 'version' => 1, 'name' => '15% A', 'type' => 'percent', 'value' => 1500, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => '1% B', 'type' => 'percent', 'value' => 100, 'collections' => ['B']],
        ];
        $pPars = $this->assertMatchesOracle($linesPars, [0], $rulesPars, [[1, 2]], label: 'case7-parsimony');
        self::assertSame(1600, $pPars->data['scenarios'][0]['discount']);
        self::assertSame([1], $pPars->data['scenarios'][0]['campaigns']);
    }

    public function test_r1_mandatory_reversed_priority_and_unit_identity_rounding_regressions(): void
    {
        // Mandatory R1 regression:
        // Two disjoint compatible 10% promotions on SKU 1 (BDT 333) and SKU 2 (BDT 333).
        // SKU 2's campaign has HIGHER priority than SKU 1's campaign (and test all 4 priority/ID combinations).
        // Aggregate exact benefit = 66.60 -> effective discount = BDT 67.
        // Stable unit identity (SKU 1 < SKU 2) MUST govern the extra taka, NOT campaign priority or ID!
        $pairLines = [
            $this->line(1, 33300, 1, product: 1, collection: 'A'),
            $this->line(2, 33300, 1, product: 2, collection: 'B'),
        ];

        $priorityIdConfigs = [
            ['cidA' => 1, 'prioA' => 5, 'cidB' => 2, 'prioB' => 20],  // SKU 2 higher priority, higher ID
            ['cidA' => 2, 'prioA' => 5, 'cidB' => 1, 'prioB' => 20],  // SKU 2 higher priority AND lower ID
            ['cidA' => 2, 'prioA' => 20, 'cidB' => 1, 'prioB' => 5],  // SKU 1 higher priority, higher ID
            ['cidA' => 1, 'prioA' => 20, 'cidB' => 2, 'prioB' => 5],  // SKU 1 higher priority, lower ID
            ['cidA' => 9, 'prioA' => 10, 'cidB' => 3, 'prioB' => 10], // Equal priority, SKU 2 lower ID
        ];

        foreach ($priorityIdConfigs as $idx => $cfg) {
            $rules = [
                ['campaign' => $cfg['cidA'], 'version' => 1, 'name' => '10% A', 'priority' => $cfg['prioA'], 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
                ['campaign' => $cfg['cidB'], 'version' => 1, 'name' => '10% B', 'priority' => $cfg['prioB'], 'type' => 'percent', 'value' => 1000, 'collections' => ['B']],
            ];
            $price = $this->assertMatchesOracle($pairLines, [0], $rules, [[$cfg['cidA'], $cfg['cidB']]], label: "r1-pair-$idx");
            $s0 = $price->data['scenarios'][0];
            self::assertSame(666000, $s0['exact_discount_bps']);
            self::assertSame(6700, $s0['discount']);
            self::assertSame(59900, $s0['net']);
            // SKU 1 MUST always get BDT 34 off (net BDT 299) and SKU 2 BDT 33 off (net BDT 300).
            self::assertSame(3400, $s0['lines'][0]['discount'], "SKU 1 must receive extra taka (config #$idx)");
            self::assertSame(29900, $s0['lines'][0]['net']);
            self::assertSame(3300, $s0['lines'][1]['discount'], "SKU 2 must receive floor taka (config #$idx)");
            self::assertSame(30000, $s0['lines'][1]['net']);

            // Shuffled input order produces identical unit net prices
            $perm = $this->assertMatchesOracle(
                array_reverse($pairLines),
                [0],
                array_reverse($rules),
                [[$cfg['cidB'], $cfg['cidA']]],
                label: "r1-pair-perm-$idx",
            );
            self::assertSame($price->encode(), $perm->encode());
        }

        // Differing group sizes and rates with EQUAL rule remainder (0.30 each), SKU 2 higher priority:
        // SKU 1 (qty 3 @ BDT 111 = BDT 333) @ 10% -> exact 33.30 (rem 0.30), incremental unit (SKU 1, ord 1)
        // SKU 2 (qty 1 @ BDT 222 = BDT 222) @ 15% -> exact 33.30 (rem 0.30), incremental unit (SKU 2, ord 1)
        $diffGroupLines = [
            $this->line(1, 11100, 3, product: 1, collection: 'A'),
            $this->line(2, 22200, 1, product: 2, collection: 'B'),
        ];
        $diffGroupRules = [
            ['campaign' => 5, 'version' => 1, 'name' => '10% A', 'priority' => 1, 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 1, 'version' => 1, 'name' => '15% B', 'priority' => 99, 'type' => 'percent', 'value' => 1500, 'collections' => ['B']],
        ];
        $dg = $this->assertMatchesOracle($diffGroupLines, [0], $diffGroupRules, [[1, 5]], label: 'r1-diff-group');
        $dgs = $dg->data['scenarios'][0];
        self::assertSame(6700, $dgs['discount']);
        // SKU 1 ord 1 gets 12 BDT, ords 2..3 get 11 BDT (total 34); SKU 2 gets 33 BDT.
        self::assertSame(3400, $dgs['lines'][0]['discount']);
        self::assertSame(9900, AdvancedPrice::sliceLine($dgs['lines'][0], 0, 1));  // 111 - 12 = 99
        self::assertSame(10000, AdvancedPrice::sliceLine($dgs['lines'][0], 1, 1)); // 111 - 11 = 100
        self::assertSame(3300, $dgs['lines'][1]['discount']);

        // Multi-line rule where earliest SKU is exact integer (100 @ 10% = 10.00):
        // Rule A (prio 99) covers SKU 1 (100) + SKU 3 (333) @ 10% -> exact 43.30, incremental unit is SKU 3 (NOT SKU 1!).
        // Rule B (prio 1) covers SKU 2 (333) @ 10% -> exact 33.30, incremental unit is SKU 2.
        // Because SKU 2 < SKU 3, SKU 2 MUST receive the extra taka!
        $multiLines = [
            $this->line(1, 10000, 1, product: 1, collection: 'A'),
            $this->line(2, 33300, 1, product: 2, collection: 'B'),
            $this->line(3, 33300, 1, product: 3, collection: 'A'),
        ];
        $multiRules = [
            ['campaign' => 1, 'version' => 1, 'name' => '10% A', 'priority' => 99, 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => '10% B', 'priority' => 1, 'type' => 'percent', 'value' => 1000, 'collections' => ['B']],
        ];
        $ml = $this->assertMatchesOracle($multiLines, [0], $multiRules, [[1, 2]], label: 'r1-multiline-inc');
        $mls = $ml->data['scenarios'][0];
        self::assertSame(7700, $mls['discount']); // 43.30 + 33.30 = 76.60 -> 77
        self::assertSame(1000, $mls['lines'][0]['discount']); // SKU 1: 10
        self::assertSame(3400, $mls['lines'][1]['discount']); // SKU 2: 34 (wins incremental tie vs SKU 3!)
        self::assertSame(3300, $mls['lines'][2]['discount']); // SKU 3: 33

        // Unequal rule remainders: larger remainder wins regardless of SKU order or priority
        // SKU 1 = BDT 332 @ 10% (33.20, rem 0.20, prio 99) vs SKU 2 = BDT 334 @ 10% (33.40, rem 0.40, prio 1)
        $uneqLines = [
            $this->line(1, 33200, 1, product: 1, collection: 'A'),
            $this->line(2, 33400, 1, product: 2, collection: 'B'),
        ];
        $uneqRules = [
            ['campaign' => 1, 'version' => 1, 'name' => '10% A', 'priority' => 99, 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => '10% B', 'priority' => 1, 'type' => 'percent', 'value' => 1000, 'collections' => ['B']],
        ];
        $ue = $this->assertMatchesOracle($uneqLines, [0], $uneqRules, [[1, 2]], label: 'r1-unequal-rem');
        self::assertSame(3300, $ue->data['scenarios'][0]['lines'][0]['discount']);
        self::assertSame(3400, $ue->data['scenarios'][0]['lines'][1]['discount']);

        // Three compatible fractional rules with L=2 extra taka and reversed priorities (prio 30 on SKU 3, 20 on SKU 2, 10 on SKU 1):
        // 3 * (104 @ 10% = 10.40) = 31.20 -> 32; floors = 30, L = 2 -> SKU 1 and SKU 2 get 11, SKU 3 gets 10.
        $tripleLines = [
            $this->line(1, 10400, 1, product: 1, collection: 'A'),
            $this->line(2, 10400, 1, product: 2, collection: 'B'),
            $this->line(3, 10400, 1, product: 3, collection: 'C'),
        ];
        $tripleRules = [
            ['campaign' => 30, 'version' => 1, 'name' => 'A', 'priority' => 10, 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 20, 'version' => 1, 'name' => 'B', 'priority' => 20, 'type' => 'percent', 'value' => 1000, 'collections' => ['B']],
            ['campaign' => 10, 'version' => 1, 'name' => 'C', 'priority' => 30, 'type' => 'percent', 'value' => 1000, 'collections' => ['C']],
        ];
        $tr = $this->assertMatchesOracle($tripleLines, [0], $tripleRules, [[10, 20], [10, 30], [20, 30]], label: 'r1-triple-rev');
        self::assertSame(3200, $tr->data['scenarios'][0]['discount']);
        self::assertSame([1100, 1100, 1000], array_column($tr->data['scenarios'][0]['lines'], 'discount'));

        // Overlapping heterogeneous same-SKU stack (BxGy 31% + Percent 11% on same SKU 1 qty 3 @ BDT 310):
        // BxGy 31% on 1 unit = 96.10 (rem 0.10); Percent 11% on 1 unit = 34.10 (rem 0.10);
        // Combined = 130.20 -> BDT 131 (strictly beats Percent alone 102.30 -> 103 and BxGy alone 96.10 -> 97).
        // When BxGy has higher priority (ord 1=qual, ord 2=BxGy reward, ord 3=Pct reward): ord 2 gets 97, ord 3 gets 34.
        $sameSkuLines = [$this->line(1, 31000, 3, product: 1, collection: 'A')];
        $sameSkuRulesA = [
            [
                'campaign' => 2, 'version' => 1, 'name' => 'BxGy 31%', 'priority' => 20,
                'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 3100,
                'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
                'qualifier' => ['collections' => ['A']], 'reward' => ['collections' => ['A']],
            ],
            ['campaign' => 1, 'version' => 1, 'name' => 'Pct 11%', 'priority' => 5, 'type' => 'percent', 'value' => 1100, 'collections' => ['A']],
        ];
        $ssA = $this->assertMatchesOracle($sameSkuLines, [0], $sameSkuRulesA, [[1, 2]], label: 'r1-same-sku-overlap-A');
        $ssLineA = $ssA->data['scenarios'][0]['lines'][0];
        self::assertSame(13100, $ssLineA['discount']);
        self::assertSame(31000, AdvancedPrice::sliceLine($ssLineA, 0, 1)); // ord 1 qualifier
        self::assertSame(21300, AdvancedPrice::sliceLine($ssLineA, 1, 1)); // ord 2 BxGy reward gets extra taka (310 - 97 = 213)
        self::assertSame(27600, AdvancedPrice::sliceLine($ssLineA, 2, 1)); // ord 3 Pct reward gets floor (310 - 34 = 276)

        // When Percent has higher priority (ord 1=Pct reward, ord 2=BxGy qual, ord 3=BxGy reward): ord 1 gets 35, ord 3 gets 96.
        $sameSkuRulesB = [
            [
                'campaign' => 2, 'version' => 1, 'name' => 'BxGy 31%', 'priority' => 5,
                'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 3100,
                'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 1,
                'qualifier' => ['collections' => ['A']], 'reward' => ['collections' => ['A']],
            ],
            ['campaign' => 1, 'version' => 1, 'name' => 'Pct 11%', 'priority' => 20, 'type' => 'percent', 'value' => 1100, 'collections' => ['A']],
        ];
        $ssB = $this->assertMatchesOracle($sameSkuLines, [0], $sameSkuRulesB, [[1, 2]], label: 'r1-same-sku-overlap-B');
        $ssLineB = $ssB->data['scenarios'][0]['lines'][0];
        self::assertSame(13100, $ssLineB['discount']);
        self::assertSame(27500, AdvancedPrice::sliceLine($ssLineB, 0, 1)); // ord 1 Pct reward gets extra taka (310 - 35 = 275)
        self::assertSame(31000, AdvancedPrice::sliceLine($ssLineB, 1, 1)); // ord 2 qualifier
        self::assertSame(21400, AdvancedPrice::sliceLine($ssLineB, 2, 1)); // ord 3 BxGy reward gets floor (310 - 96 = 214)
    }

    public function test_r2_instrumented_workload_bounds_reuse_and_version_binding(): void
    {
        // 1. Overlapping percent-only pair uses 1 direct lex solve (0 search + 1 lex = 1 == budget 1).
        $pctLines = [
            $this->line(1, 100000, 2, product: 1, collection: 'A'),
            $this->line(2, 80000, 2, product: 2, collection: 'A'),
        ];
        $pctRules = [
            RuleDefinition::fromArray(['campaign' => 1, 'version' => 1, 'name' => 'P1', 'priority' => 10, 'type' => 'percent', 'value' => 1500, 'quantity' => 1, 'collections' => ['A']]),
            RuleDefinition::fromArray(['campaign' => 2, 'version' => 1, 'name' => 'P2', 'priority' => 5, 'type' => 'percent', 'value' => 2000, 'quantity' => 1, 'collections' => ['A']]),
        ];
        $pctCompat = Compatibility::fromPairs([[1, 2]], $pctRules);
        $pctOneFee = AdvancedEvaluator::evaluateWithMetrics($pctLines, [8000], $pctRules, $pctCompat);
        $pctTwoFees = AdvancedEvaluator::evaluateWithMetrics($pctLines, [8000, 12000], $pctRules, $pctCompat);

        self::assertSame(0, $pctOneFee['metrics']->standaloneFlowSolves);
        self::assertSame(0, $pctOneFee['metrics']->overlappingSearchFlowSolves);
        self::assertSame(1, $pctOneFee['metrics']->overlappingLexFlowSolves);
        self::assertSame(1, $pctOneFee['metrics']->totalFlowSolves);
        self::assertSame(1, $pctOneFee['metrics']->workloadReport->estimatedFlowSolves);
        // Fee-independent reuse: 2 delivery scenarios execute the exact same flow solve count as 1 scenario!
        self::assertSame($pctOneFee['metrics']->totalFlowSolves, $pctTwoFees['metrics']->totalFlowSolves);
        self::assertSame(2, $pctTwoFees['metrics']->feeScenariosEvaluated);

        // 2. Overlapping BxGy + Percent + Delivery + disjoint Percent: verify standalone + search + lex + component reuse!
        $mixLines = [
            $this->line(1, 120000, 4, product: 1, collection: 'A'),
            $this->line(2, 80000, 4, product: 2, collection: 'B'),
        ];
        $mixRules = [
            RuleDefinition::fromArray([
                'campaign' => 1, 'version' => 1, 'name' => 'BxGy', 'priority' => 20,
                'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
                'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 4,
                'qualifier' => ['collections' => ['A']], 'reward' => ['collections' => ['A']],
            ]),
            RuleDefinition::fromArray(['campaign' => 2, 'version' => 1, 'name' => 'PctA', 'priority' => 10, 'type' => 'percent', 'value' => 1500, 'collections' => ['A']]),
            RuleDefinition::fromArray(['campaign' => 3, 'version' => 1, 'name' => 'PctB', 'priority' => 5, 'type' => 'percent', 'value' => 1000, 'collections' => ['B']]),
            RuleDefinition::fromArray(['campaign' => 4, 'version' => 1, 'name' => 'Del', 'priority' => 1, 'type' => 'delivery', 'value' => 8000]),
        ];
        $mixCompat = Compatibility::fromPairs([[1, 2], [1, 3], [2, 3], [1, 4], [2, 4], [3, 4]], $mixRules);
        $mixRes = AdvancedEvaluator::evaluateWithMetrics($mixLines, [8000, 12000], $mixRules, $mixCompat);
        $m = $mixRes['metrics'];
        self::assertSame(1, $m->standaloneFlowSolves);
        self::assertGreaterThanOrEqual(1, $m->overlappingLexFlowSolves);
        // Clique {1, 2, 3} decomposes at runtime into {1, 2} + {3}, reusing cached component {1, 2}!
        self::assertGreaterThanOrEqual(1, $m->cliqueComponentCacheHits);
        self::assertLessThanOrEqual($m->workloadReport->estimatedFlowSolves, $m->totalFlowSolves);
        self::assertLessThanOrEqual(Workload::MAX_FLOW_SOLVES, $m->workloadReport->estimatedFlowSolves);

        // 3. Standalone BxGy spend > 0 instrumentation never exceeds standaloneSpendScans budget.
        $spendRule = RuleDefinition::fromArray([
            'campaign' => 10, 'version' => 1, 'name' => 'SpendBxGy', 'type' => 'bxgy',
            'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 1, 'get_quantity' => 1,
            'max_repetitions' => 3, 'spend' => 250000,
            'qualifier' => ['collections' => ['A', 'B']], 'reward' => ['collections' => ['A', 'B']],
        ]);
        $spendRes = AdvancedEvaluator::evaluateWithMetrics($mixLines, [8000], [$spendRule]);
        self::assertLessThanOrEqual($spendRes['metrics']->workloadReport->standaloneSpendScans, $spendRes['metrics']->standaloneSpendScans);
        self::assertSame(1, $spendRes['metrics']->standaloneFlowSolves);

        // 4. AdvancedEvaluator rejects Compatibility bound to an older campaign version or mutated definition.
        $updatedPctRules = [
            $pctRules[0],
            RuleDefinition::fromArray(['campaign' => 2, 'version' => 2, 'name' => 'P2v2', 'priority' => 5, 'type' => 'fixed', 'value' => 20000, 'collections' => ['A']]),
        ];
        try {
            AdvancedEvaluator::evaluate($pctLines, [8000], $updatedPctRules, $pctCompat);
            self::fail('Expected stale Compatibility version to be rejected by AdvancedEvaluator.');
        } catch (PricingException $e) {
            self::assertSame('compatibility_version_mismatch', $e->codeKey);
        }
    }

    public function test_explicit_case_8_overflow_malformed_and_availability_guards(): void
    {
        // Overflow: gross + fee > Funds::MAX rejected
        $bigLines = [$this->line(1, 3000000000000000, 2)];
        try {
            AdvancedEvaluator::evaluate($bigLines, [4000000000000000], []);
            self::fail('Expected fee+gross overflow rejection.');
        } catch (PricingException $e) {
            self::assertSame('fees', $e->codeKey);
        }

        // Scheduled rule evaluated with empty timestamp rejected
        $sched = RuleDefinition::fromArray([
            'campaign' => 1, 'version' => 1, 'name' => 'Scheduled',
            'type' => 'percent', 'value' => 1000,
            'start' => RuleDefinition::dhakaToUtc('2026-12-15T00:00'),
        ]);
        try {
            AdvancedEvaluator::evaluate([$this->line(1, 100000)], [0], [$sched], null, '');
            self::fail('Expected missing nowUtc rejection.');
        } catch (PricingException $e) {
            self::assertSame('now_utc', $e->codeKey);
        }

        // D2 availability map is fail-closed and never mutated, returning each selected campaign once regardless of repetitions
        $bxgy = RuleDefinition::fromArray([
            'campaign' => 7, 'version' => 3, 'name' => 'Repeated BxGy',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 5,
        ]);
        $availability = [7 => true, 9 => false];
        $copy = $availability;
        $price = AdvancedEvaluator::evaluate([$this->line(1, 100000, 6)], [0], [$bxgy], null, '', null, $availability);
        self::assertSame($copy, $availability);
        self::assertSame(3, $price->data['scenarios'][0]['selected'][0]['repetitions']);
        self::assertSame([7], $price->selectedCampaigns(0)); // Campaign 7 returned ONCE despite 3 repetitions!

        // Unavailable campaign excluded (fail-closed when false or omitted from explicit map)
        $closedFalse = AdvancedEvaluator::evaluate([$this->line(1, 100000, 6)], [0], [$bxgy], null, '', null, [7 => false]);
        self::assertSame([], $closedFalse->selectedCampaigns(0));
        self::assertSame(0, $closedFalse->data['scenarios'][0]['discount']);

        $closedOmitted = AdvancedEvaluator::evaluate([$this->line(1, 100000, 6)], [0], [$bxgy], null, '', null, [99 => true]);
        self::assertSame([], $closedOmitted->selectedCampaigns(0));
    }

    public function test_explicit_case_9_permutation_and_repeated_evaluation_invariance(): void
    {
        $lines = [
            $this->line(3, 80000, 2, edition: 20, product: 30, collection: 'Tops'),
            $this->line(1, 120000, 2, edition: 10, product: 10, collection: 'Sets'),
            $this->line(2, 55500, 1, edition: 15, product: 20, collection: 'Acc'),
        ];
        $rules = [
            RuleDefinition::fromArray([
                'campaign' => 1, 'version' => 1, 'name' => 'BxGy', 'priority' => 10,
                'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 8000,
                'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 2,
                'qualifier' => ['collections' => ['Sets']],
                'reward' => ['collections' => ['Tops']],
            ]),
            RuleDefinition::fromArray([
                'campaign' => 2, 'version' => 2, 'name' => 'Acc 15%', 'priority' => 5,
                'type' => 'percent', 'value' => 1500, 'collections' => ['Acc'],
            ]),
            RuleDefinition::fromArray([
                'campaign' => 3, 'version' => 1, 'name' => 'Free Del', 'priority' => 1,
                'type' => 'delivery', 'value' => 12000, 'spend' => 100000,
            ]),
        ];

        $compat1 = Compatibility::fromPairs([[1, 2], [1, 3], [2, 3]], $rules);
        $baseline = AdvancedEvaluator::evaluate($lines, [12000, 8000], $rules, $compat1);
        $baselineJson = $baseline->encode();
        $baselineSeal = $baseline->seal();

        // Repeated evaluation produces byte-identical JSON and seal
        $repeat = AdvancedEvaluator::evaluate($lines, [12000, 8000], $rules, $compat1);
        self::assertSame($baselineJson, $repeat->encode());
        self::assertSame($baselineSeal, $repeat->seal());

        // Permuted lines, rules, fees and compatibility pairs produce byte-identical JSON and seal
        $permLines = [$lines[2], $lines[0], $lines[1]];
        $permRules = [$rules[2], $rules[0], $rules[1]];
        $compat2 = Compatibility::fromPairs([[3, 2], [2, 1], [3, 1]], $permRules);
        $permuted = AdvancedEvaluator::evaluate($permLines, [8000, 12000], $permRules, $compat2);
        self::assertSame($baselineJson, $permuted->encode());
        self::assertSame($baselineSeal, $permuted->seal());
    }

    public function test_p4d_simple_rule_parity_without_modifying_p4d_behavior(): void
    {
        $coupon = hash('sha256', 'p4d-parity-coupon');
        $startUtc = RuleDefinition::dhakaToUtc('2026-12-15T00:00');
        $endUtc = RuleDefinition::dhakaToUtc('2026-12-16T00:00');

        $cases = [
            // BDT 1,190 at 15%
            [
                [$this->line(1, 119000, 1)],
                [0, 8000],
                [['campaign' => 1, 'version' => 1, 'name' => '15%', 'type' => 'percent', 'value' => 1500, 'spend' => 0, 'quantity' => 0, 'priority' => 0, 'coupon' => null, 'start' => null, 'end' => null, 'products' => [], 'skus' => [], 'collections' => [], 'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => []]],
                '',
                null,
            ],
            // Fractional proportional allocation across 3 different prices (14, 15, 72 at 10%)
            [
                [$this->line(1, 1400, 1), $this->line(2, 1500, 1), $this->line(3, 7200, 1)],
                [8000, 12000],
                [['campaign' => 1, 'version' => 1, 'name' => '10%', 'type' => 'percent', 'value' => 1000, 'spend' => 0, 'quantity' => 0, 'priority' => 0, 'coupon' => null, 'start' => null, 'end' => null, 'products' => [], 'skus' => [], 'collections' => [], 'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => []]],
                '',
                null,
            ],
            // Best single per zone with priority & campaign tie-breaking + coupon + Dhaka schedule
            [
                [$this->line(1, 119000, 2, collection: 'A'), $this->line(2, 80000, 1, collection: 'B')],
                [12000, 8000],
                [
                    ['campaign' => 3, 'version' => 1, 'name' => 'Del', 'type' => 'delivery', 'value' => 20000, 'spend' => 0, 'quantity' => 0, 'priority' => 0, 'coupon' => null, 'start' => $startUtc, 'end' => $endUtc, 'products' => [], 'skus' => [], 'collections' => [], 'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => []],
                    ['campaign' => 2, 'version' => 1, 'name' => 'Fix2', 'type' => 'fixed', 'value' => 9900, 'spend' => 0, 'quantity' => 0, 'priority' => 1, 'coupon' => $coupon, 'start' => $startUtc, 'end' => $endUtc, 'products' => [], 'skus' => [], 'collections' => ['A'], 'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => []],
                    ['campaign' => 1, 'version' => 1, 'name' => 'Fix1', 'type' => 'fixed', 'value' => 9900, 'spend' => 0, 'quantity' => 0, 'priority' => 0, 'coupon' => null, 'start' => $startUtc, 'end' => $endUtc, 'products' => [], 'skus' => [], 'collections' => ['A'], 'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => []],
                ],
                '2026-12-14 18:00:00',
                $coupon,
            ],
            // Large rational near Funds::MAX
            [
                [$this->line(1, 3000000000000000, 2)],
                [0],
                [['campaign' => 2, 'version' => 1, 'name' => 'Large', 'type' => 'fixed', 'value' => 5000000000000100, 'spend' => 0, 'quantity' => 0, 'priority' => 0, 'coupon' => null, 'start' => null, 'end' => null, 'products' => [], 'skus' => [], 'collections' => [], 'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => []]],
                '',
                null,
            ],
        ];

        foreach ($cases as $idx => [$lines, $fees, $p4dRules, $now, $code]) {
            $legacy = NetPrice::best($lines, $fees, $p4dRules, $now, $code);
            $advRules = array_map(static fn (array $r): RuleDefinition => RuleDefinition::fromP4d($r), $p4dRules);
            $advanced = AdvancedEvaluator::evaluate($lines, $fees, $advRules, null, $now, $code);

            self::assertSame($legacy->fees(), $advanced->fees(), "P4D parity fees #$idx");
            self::assertSame($legacy->totals()['subtotal'], $advanced->totals()['subtotal'], "P4D parity subtotal #$idx");
            self::assertSame($legacy->totals()['fee_min'], $advanced->totals()['fee_min'], "P4D parity fee_min #$idx");
            self::assertSame($legacy->totals()['fee_max'], $advanced->totals()['fee_max'], "P4D parity fee_max #$idx");
            self::assertSame($legacy->totals()['total_min'], $advanced->totals()['total_min'], "P4D parity total_min #$idx");
            self::assertSame($legacy->totals()['total_max'], $advanced->totals()['total_max'], "P4D parity total_max #$idx");

            foreach ($legacy->data['scenarios'] as $sIdx => $legS) {
                $advS = $advanced->data['scenarios'][$sIdx];
                self::assertSame($legS['discount'], $advS['discount'], "P4D parity discount #$idx/$sIdx");
                self::assertSame($legS['delivery'], $advS['delivery'], "P4D parity delivery #$idx/$sIdx");
                self::assertSame($legS['net'], $advS['net'], "P4D parity net #$idx/$sIdx");
                $expectedCampaigns = $legS['campaign'] === null ? [] : [$legS['campaign']];
                self::assertSame($expectedCampaigns, $advS['campaigns'], "P4D parity campaign #$idx/$sIdx");

                // Exact unit-by-unit net price parity with NetPrice::slice!
                foreach ($legS['units'] as $uIdx => $legRun) {
                    $advLine = $advS['lines'][$uIdx];
                    for ($ord = 0; $ord < $legRun['qty']; $ord++) {
                        self::assertSame(
                            NetPrice::slice($legRun, $ord, 1),
                            AdvancedPrice::sliceLine($advLine, $ord, 1),
                            "P4D parity unit #$idx/$sIdx/line$uIdx/ord$ord",
                        );
                    }
                }
            }
        }
    }

    public function test_partial_acceptance_and_returns_recover_exact_agreed_heterogeneous_values(): void
    {
        // 5 identical pieces of BDT 1,200 with Buy 1 Get 1 at 80% off (max 2 reps):
        // Ordinals 1..2: qualifiers @ 1,200; Ordinals 3..4: rewards @ 240; Ordinal 5: unused @ 1,200.
        // Total net = 2*1200 + 2*240 + 1*1200 = 4,080 (NOT 5 * 816 average!).
        $lines = [$this->line(1, 120000, 5, product: 101, collection: 'Sets')];
        $rules = [RuleDefinition::fromArray([
            'campaign' => 4, 'version' => 2, 'name' => 'BOGO 80%',
            'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 8000,
            'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 2,
        ])];

        $price = AdvancedEvaluator::evaluate($lines, [8000], $rules);
        $line = $price->data['scenarios'][0]['lines'][0];

        self::assertSame(408000, $line['net']);
        self::assertCount(3, $line['segments']);

        // Partial acceptance of 3 units (ordinals 1..3: 2 qualifiers + 1 reward) -> 1200+1200+240 = 2,640
        $accepted3 = AdvancedPrice::sliceLine($line, 0, 3);
        self::assertSame(264000, $accepted3);
        // Remaining 2 rejected/returning units (ordinals 4..5: 1 reward + 1 unused) -> 240+1200 = 1,440
        $returning2 = AdvancedPrice::sliceLine($line, 3, 2);
        self::assertSame(144000, $returning2);
        self::assertSame($line['net'], $accepted3 + $returning2); // exact conservation!

        // Later partial return claims on accepted units: Case 1 claims ordinal 1 (1,200), Case 2 claims ordinal 3 (240)
        self::assertSame(144000, AdvancedPrice::sliceRanges($line, [[0, 1], [2, 1]]));
        // Unit attribution details preserve campaign/version/role for S06 owner review
        $details = AdvancedPrice::unitDetails($line, 1, 3); // ordinals 2..4
        self::assertCount(2, $details);
        self::assertSame(['from' => 2, 'qty' => 1, 'unit_net' => 120000, 'unit_discount' => 0, 'role' => 'qualifier', 'campaign' => 4, 'version' => 2], $details[0]);
        self::assertSame(['from' => 3, 'qty' => 2, 'unit_net' => 24000, 'unit_discount' => 96000, 'role' => 'reward', 'campaign' => 4, 'version' => 2], $details[1]);
    }

    public function test_deterministic_seeded_oracle_differential_1500_scenarios(): void
    {
        $rng = new Randomizer(new Mt19937(self::ORACLE_SEED));
        $collections = ['A', 'B', 'C', null];
        $couponA = hash('sha256', 'oracle-coupon-a');
        $couponB = hash('sha256', 'oracle-coupon-b');
        $pricesPool = [10000, 10100, 15000, 33300, 40000, 50000, 77700, 80000, 100000, 119000, 120000, 150000, 250000];
        $bpsPool = [500, 1000, 1250, 1500, 2500, 3333, 5000, 8000, 10000];
        $fixedPool = [100, 5000, 10000, 25000, 50000, 150000];

        $nowUtc = '2026-12-15 12:00:00';
        $timePool = [
            [null, null],
            ['2026-12-15 00:00:00', '2026-12-16 00:00:00'], // active
            ['2026-12-15 12:00:00', '2026-12-15 18:00:00'], // exact inclusive start
            ['2026-12-15 06:00:00', '2026-12-15 12:00:00'], // exact exclusive end (inactive!)
            ['2026-12-15 12:00:01', null],                  // not yet started
        ];

        $stats = [
            'bxgy_selected' => 0,
            'mix_match_selected' => 0,
            'stacked_selected' => 0,
            'overlapping_merch_stack_selected' => 0,
            'triple_merch_stack_selected' => 0,
            'zero_price_unit' => 0,
            'repeated_apps' => 0,
            'delivery_selected' => 0,
            'bxgy_with_spend_selected' => 0,
            'fractional_aggregate_diff' => 0,
        ];

        for ($case = 1; $case <= self::ORACLE_SCENARIOS; $case++) {
            // Three stratified generator regimes to ensure thorough coverage of single, disjoint, and dense overlapping stacks.
            $regime = match (true) {
                $case % 10 === 0 => 'triple_stack',    // 10%: guaranteed active 3-merchandise overlapping/disjoint stacks
                $case % 5 <= 1 => 'overlapping_stack', // 30%: overlapping linear merch + delivery stacks
                $case % 5 === 2 => 'disjoint_stack',   // 20%: disjoint-collection stacks including fixed & spend > 0
                default => 'general_mixed',            // 40%: unconstrained mix of all types, schedules, coupons, availability
            };

            // 1. Generate random basket with 1..8 total units across 1..5 lines.
            $minUnits = match ($regime) {
                'triple_stack' => 5,
                'overlapping_stack' => 3,
                default => 1,
            };
            $targetUnits = $rng->getInt($minUnits, BruteForceOracle::MAX_UNITS);
            $lineCount = $rng->getInt($regime === 'triple_stack' ? 3 : min(2, $targetUnits), min(5, $targetUnits));
            $skuIds = $rng->shuffleArray([1, 2, 3, 4, 5, 6]);
            $rawLines = [];
            $rem = $targetUnits;
            for ($i = 0; $i < $lineCount; $i++) {
                $qty = ($i === $lineCount - 1) ? $rem : $rng->getInt(1, $rem - ($lineCount - 1 - $i));
                $rem -= $qty;
                $sku = $skuIds[$i];
                $prod = $rng->getInt(1, 4);
                $col = in_array($regime, ['disjoint_stack', 'triple_stack'], true)
                    ? ['A', 'B', 'C'][$i % 3]
                    : $collections[$rng->getInt(0, count($collections) - 1)];
                $price = $pricesPool[$rng->getInt(0, count($pricesPool) - 1)];
                $rawLines[] = $this->line($sku, $price, $qty, edition: $rng->getInt(1, 3), product: $prod, collection: $col);
            }

            // 2. Generate 1..2 fees.
            $feeChoices = [0, 8000, 12000, 15000];
            $fees = [$feeChoices[$rng->getInt(0, 3)]];
            if ($rng->getInt(0, 1) === 1) {
                $fees[] = $feeChoices[$rng->getInt(0, 3)];
            }

            // 3. Generate 2..5 rules according to regime.
            $ruleCount = match ($regime) {
                'triple_stack' => 4, // 3 active merch + 1 delivery
                'overlapping_stack' => $rng->getInt(3, 5),
                default => $rng->getInt(2, 5),
            };
            $rawRules = [];
            $ruleObjs = [];
            $usedCampaignIds = $rng->shuffleArray([1, 2, 3, 4, 5, 6, 7, 8]);

            for ($r = 0; $r < $ruleCount; $r++) {
                $cid = $usedCampaignIds[$r];
                $ver = $rng->getInt(1, 4);
                $priority = $rng->getInt(0, 3);
                $scheduleIdx = match ($regime) {
                    'triple_stack' => 0,
                    'general_mixed' => $rng->getInt(0, count($timePool) - 1),
                    default => $rng->getInt(0, 2),
                };
                [$start, $end] = $timePool[$scheduleIdx];
                $couponPick = $regime === 'general_mixed' ? $rng->getInt(0, 5) : ($regime === 'triple_stack' ? 9 : $rng->getInt(0, 9));
                $rCoupon = $couponPick === 0 ? $couponA : ($couponPick === 1 ? $couponB : null);

                if ($regime === 'triple_stack') {
                    $type = $r === 3 ? 'delivery' : match ($rng->getInt(0, 2)) {
                        0 => 'bxgy',
                        1 => 'mix_match',
                        default => 'percent',
                    };
                } elseif ($regime === 'overlapping_stack') {
                    // Linear-for-overlap types (percent, bxgy, mix_match(percent)) + delivery.
                    $typeRoll = $rng->getInt(0, 9);
                    $type = match (true) {
                        $typeRoll <= 3 => 'bxgy',
                        $typeRoll <= 5 => 'mix_match',
                        $typeRoll <= 8 => 'percent',
                        default => 'delivery',
                    };
                } else {
                    $typeRoll = $rng->getInt(0, 9);
                    $type = match (true) {
                        $typeRoll <= 2 => 'bxgy',
                        $typeRoll <= 4 => 'mix_match',
                        $typeRoll <= 6 => 'percent',
                        $typeRoll <= 7 => 'fixed',
                        default => 'delivery',
                    };
                }

                $scopeGen = static function () use ($rng, $regime, $r): array {
                    if ($regime === 'disjoint_stack') {
                        $cols = ['A', 'B', 'C'];

                        return ['collections' => [$cols[$r % 3]]];
                    }
                    if ($regime === 'triple_stack') {
                        // Mix single-collection and overlapping 2-collection scopes to trigger both disjoint & overlapping triple stacks.
                        $cols = ['A', 'B', 'C'];

                        return $rng->getInt(0, 1) === 0
                            ? ['collections' => [$cols[$r % 3]]]
                            : ['collections' => [$cols[$r % 3], $cols[($r + 1) % 3]]];
                    }
                    $mode = $rng->getInt(0, 4);
                    $s = [];
                    if ($mode === 1) {
                        $s['products'] = [$rng->getInt(1, 4), $rng->getInt(1, 4)];
                    } elseif ($mode === 2) {
                        $s['skus'] = [$rng->getInt(1, 6), $rng->getInt(1, 6), $rng->getInt(1, 6)];
                    } elseif ($mode === 3) {
                        $s['collections'] = [['A', 'B', 'C'][$rng->getInt(0, 2)]];
                    }
                    if ($rng->getInt(0, 4) === 0) {
                        $s['exclude_skus'] = [$rng->getInt(1, 6)];
                    }
                    if ($rng->getInt(0, 5) === 0) {
                        $s['exclude_collections'] = [['A', 'B', 'C'][$rng->getInt(0, 2)]];
                    }

                    return $s;
                };

                $base = [
                    'campaign' => $cid,
                    'version' => $ver,
                    'name' => "R$cid",
                    'type' => $type,
                    'priority' => $priority,
                    'coupon' => $rCoupon,
                    'start' => $start,
                    'end' => $end,
                ];

                $isOverlapRegime = in_array($regime, ['overlapping_stack', 'triple_stack'], true);

                if ($type === 'percent') {
                    $ruleArr = $base + $scopeGen() + [
                        'value' => $bpsPool[$rng->getInt(0, count($bpsPool) - 1)],
                        'quantity' => $isOverlapRegime ? $rng->getInt(0, 1) : $rng->getInt(0, 3),
                        'spend' => $isOverlapRegime ? 0 : ($rng->getInt(0, 3) === 0 ? $rng->getInt(1, 20) * 10000 : 0),
                    ];
                } elseif ($type === 'fixed') {
                    $ruleArr = $base + $scopeGen() + [
                        'value' => $fixedPool[$rng->getInt(0, count($fixedPool) - 1)],
                        'quantity' => $rng->getInt(0, 2),
                        'spend' => $rng->getInt(0, 2) === 0 ? $rng->getInt(1, 20) * 10000 : 0,
                    ];
                } elseif ($type === 'delivery') {
                    $ruleArr = $base + $scopeGen() + [
                        'value' => $fixedPool[$rng->getInt(0, count($fixedPool) - 1)],
                        'quantity' => $isOverlapRegime ? 0 : $rng->getInt(0, 2),
                        'spend' => $isOverlapRegime ? 0 : ($rng->getInt(0, 2) === 0 ? $rng->getInt(1, 15) * 10000 : 0),
                    ];
                } elseif ($type === 'bxgy') {
                    $rType = $rng->getInt(0, 2) <= 1 ? 'percent' : 'fixed';
                    $bx = $regime === 'triple_stack' ? 1 : $rng->getInt(1, 2);
                    $gy = $regime === 'triple_stack' ? 1 : $rng->getInt(1, 2);
                    $bxSpend = $isOverlapRegime
                        ? 0
                        : ($rng->getInt(0, 1) === 0 ? $rng->getInt(1, 10) * 10000 : 0);
                    $ruleArr = $base + [
                        'reward_type' => $rType,
                        'value' => $rType === 'percent' ? $bpsPool[$rng->getInt(0, count($bpsPool) - 1)] : $fixedPool[$rng->getInt(0, count($fixedPool) - 1)],
                        'buy_quantity' => $bx,
                        'get_quantity' => $gy,
                        'max_repetitions' => $rng->getInt(1, 3),
                        'spend' => $bxSpend,
                        'qualifier' => $scopeGen(),
                        'reward' => $scopeGen(),
                    ];
                } else {
                    // mix_match
                    $rType = $isOverlapRegime ? 'percent' : ($rng->getInt(0, 1) === 0 ? 'percent' : 'fixed');
                    $ruleArr = $base + $scopeGen() + [
                        'reward_type' => $rType,
                        'value' => $rType === 'percent' ? $bpsPool[$rng->getInt(0, count($bpsPool) - 1)] : $fixedPool[$rng->getInt(0, count($fixedPool) - 1)],
                        'bundle_quantity' => $regime === 'triple_stack' ? 2 : $rng->getInt(2, 3),
                        'max_repetitions' => $rng->getInt(1, 3),
                        'spend' => $isOverlapRegime ? 0 : ($rng->getInt(0, 3) === 0 ? $rng->getInt(1, 25) * 10000 : 0),
                    ];
                }

                $rawRules[] = $ruleArr;
                $ruleObjs[] = RuleDefinition::fromArray($ruleArr);
            }

            // 4. Generate valid random mutual compatibility edges respecting Compatibility & Workload contracts.
            $compatPairs = [];
            $edgeDensityDenom = $regime === 'general_mixed' ? 3 : 5;
            $edgeThreshold = $regime === 'triple_stack' ? 5 : ($regime === 'general_mixed' ? 0 : 3);
            for ($a = 0; $a < $ruleCount; $a++) {
                for ($b = $a + 1; $b < $ruleCount; $b++) {
                    if ($rng->getInt(0, $edgeDensityDenom - 1) > $edgeThreshold) {
                        continue;
                    }
                    $ra = $ruleObjs[$a];
                    $rb = $ruleObjs[$b];
                    if ($ra->isDelivery() && $rb->isDelivery()) {
                        continue;
                    }
                    if ($ra->isMerchandise() && $rb->isMerchandise() && ! $ra->staticallyDisjointFrom($rb)) {
                        if (! $ra->isLinearForOverlap() || ! $rb->isLinearForOverlap()) {
                            continue;
                        }
                    }
                    $candidatePairs = [...$compatPairs, [$ra->campaign, $rb->campaign]];
                    $candidateCompat = Compatibility::fromPairs($candidatePairs, $ruleObjs);
                    if (Workload::analyze($ruleObjs, $candidateCompat)->valid) {
                        $compatPairs = $candidatePairs;
                    }
                }
            }

            // 5. Random coupon input and D2 availability map.
            $inCouponRoll = $rng->getInt(0, 3);
            $inputCoupon = $inCouponRoll === 0 ? $couponA : ($inCouponRoll === 1 ? $couponB : null);

            $availability = null;
            if ($regime === 'general_mixed' && $rng->getInt(0, 1) === 0) {
                $availability = [];
                foreach ($ruleObjs as $ro) {
                    $availability[$ro->campaign] = $rng->getInt(0, 4) !== 0; // 80% available, 20% cap-full
                }
            }

            // 6. Compare production solver against independent brute-force oracle!
            $price = $this->assertMatchesOracle(
                $rawLines,
                $fees,
                $rawRules,
                $compatPairs,
                $nowUtc,
                $inputCoupon,
                $availability,
                "seed-case-$case($regime)",
            );

            // Track coverage stats so we prove the randomized suite actually exercised every path!
            $ruleByCid = [];
            foreach ($ruleObjs as $ro) {
                $ruleByCid[$ro->campaign] = $ro;
            }
            foreach ($price->data['scenarios'] as $sc) {
                if (count($sc['campaigns']) >= 2) {
                    $stats['stacked_selected']++;
                }
                if ($sc['delivery'] > 0) {
                    $stats['delivery_selected']++;
                }
                $merchSel = array_values(array_filter($sc['selected'], static fn (array $s): bool => $s['scope'] === 'merchandise'));
                if (count($merchSel) >= 2) {
                    $hasOverlap = false;
                    for ($x = 0; $x < count($merchSel); $x++) {
                        for ($y = $x + 1; $y < count($merchSel); $y++) {
                            if (! $ruleByCid[$merchSel[$x]['campaign']]->staticallyDisjointFrom($ruleByCid[$merchSel[$y]['campaign']])) {
                                $hasOverlap = true;
                                break 2;
                            }
                        }
                    }
                    if ($hasOverlap) {
                        $stats['overlapping_merch_stack_selected']++;
                    }
                    // Check whether aggregate D1 rounding strictly differed from independent per-rule ceiling!
                    $indepCeilSum = 0;
                    foreach ($merchSel as $ms) {
                        $indepCeilSum += intdiv($ms['exact_benefit_bps'] + 9999, 10000) * 100;
                    }
                    if ($indepCeilSum > $sc['discount']) {
                        $stats['fractional_aggregate_diff']++;
                    }
                }
                if (count($merchSel) >= 3) {
                    $stats['triple_merch_stack_selected']++;
                }
                foreach ($sc['selected'] as $sel) {
                    if ($sel['type'] === 'bxgy') {
                        $stats['bxgy_selected']++;
                        if ($ruleByCid[$sel['campaign']]->spend > 0) {
                            $stats['bxgy_with_spend_selected']++;
                        }
                    }
                    if ($sel['type'] === 'mix_match') {
                        $stats['mix_match_selected']++;
                    }
                    if ($sel['repetitions'] >= 2) {
                        $stats['repeated_apps']++;
                    }
                }
                foreach ($sc['lines'] as $rl) {
                    foreach ($rl['segments'] as $seg) {
                        if ($seg['unit_net'] === 0) {
                            $stats['zero_price_unit']++;
                        }
                    }
                }
            }

            // Every 50th case, also verify shuffled input permutation invariance!
            if ($case % 50 === 0) {
                $shuffledLines = $rng->shuffleArray($rawLines);
                $shuffledRules = $rng->shuffleArray($ruleObjs);
                $shuffledPairs = $rng->shuffleArray($compatPairs);
                $shuffledCompat = $shuffledPairs === [] ? Compatibility::none($shuffledRules) : Compatibility::fromPairs($shuffledPairs, $shuffledRules);
                $permPrice = AdvancedEvaluator::evaluate($shuffledLines, array_reverse($fees), $shuffledRules, $shuffledCompat, $nowUtc, $inputCoupon, $availability);
                self::assertSame($price->encode(), $permPrice->encode(), "Permutation mismatch on seed-case-$case");
            }
        }

        // Assert every major promotion class & edge condition was substantially exercised across the 1,500 cases.
        self::assertGreaterThan(200, $stats['bxgy_selected']);
        self::assertGreaterThan(150, $stats['mix_match_selected']);
        self::assertGreaterThan(250, $stats['stacked_selected']);
        self::assertGreaterThan(100, $stats['overlapping_merch_stack_selected']);
        self::assertGreaterThan(15, $stats['triple_merch_stack_selected']);
        self::assertGreaterThan(100, $stats['zero_price_unit']);
        self::assertGreaterThan(100, $stats['repeated_apps']);
        self::assertGreaterThan(150, $stats['delivery_selected']);
        self::assertGreaterThan(15, $stats['bxgy_with_spend_selected']);
        self::assertGreaterThan(15, $stats['fractional_aggregate_diff']);
    }

    public function test_d5_two_stage_rounding_campaign_bounds_p4d_parity_and_tie_break_order(): void
    {
        // 1. Audited Claude M2 example:
        // Campaign A: 3 x BDT 14 @ 10% = 4.20 exact (floor 4, ceil 5, rem 0.20)
        // Campaign B: 2 x BDT 29 @ 5%  = 2.90 exact (floor 2, ceil 3, rem 0.90)
        // Aggregate exact = 7.10 -> rounded UP once = BDT 8.
        // Stage 1 preserves each campaign's [floor, ceil] bounds: A gets 5, B gets 3 (NOT global 4+4 which violates B ceil 3).
        // Stage 2 distributes proportionally within each campaign: A -> [2, 2, 1], B -> [2, 1].
        $m2Lines = [
            $this->line(1, 1400, 3, product: 1, collection: 'A'),
            $this->line(2, 2900, 2, product: 2, collection: 'B'),
        ];
        $m2Rules = [
            ['campaign' => 1, 'version' => 1, 'name' => 'A 10%', 'priority' => 10, 'type' => 'percent', 'value' => 1000, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => 'B 5%', 'priority' => 5, 'type' => 'percent', 'value' => 500, 'collections' => ['B']],
        ];
        $m2 = $this->assertMatchesOracle($m2Lines, [0], $m2Rules, [[1, 2]], label: 'd5-m2');
        $m2s = $m2->data['scenarios'][0];
        self::assertSame(71000, $m2s['exact_discount_bps']);
        self::assertSame(800, $m2s['discount']);
        self::assertSame([500, 300], array_column($m2s['selected'], 'discount'));
        self::assertSame(
            [200, 200, 100, 200, 100],
            array_column($this->flattenScenarioUnits($m2s), 'unit_discount'),
        );

        // 2. D5 clarification: P4D proportional parity within a campaign without promising independent
        // per-unit [floor, ceil] bounds relative to standalone unit percentages.
        // [1, 1, 1, 1, 97] @ 10% -> exact 0.10*4 + 9.70 = 10.10 -> ceil = BDT 11 (campaign bounds [10, 11]).
        // Proportional largest remainder assigns [0, 0, 0, 0, 11] matching NetPrice::best() byte-for-byte
        // even though Unit 5 receives BDT 11 > ceil(9.70) = BDT 10.
        $p4dLines = [
            $this->line(1, 100, 4, product: 1, collection: 'A'),
            $this->line(2, 9700, 1, product: 2, collection: 'A'),
        ];
        $p4dRule = [
            'campaign' => 1, 'version' => 1, 'name' => '10% All', 'type' => 'percent', 'value' => 1000,
            'spend' => 0, 'quantity' => 0, 'priority' => 0, 'coupon' => null, 'start' => null, 'end' => null,
            'products' => [], 'skus' => [], 'collections' => [],
            'exclude_products' => [], 'exclude_skus' => [], 'exclude_collections' => [],
        ];
        $legacy = NetPrice::best($p4dLines, [0], [$p4dRule], '', null);
        $adv = $this->assertMatchesOracle($p4dLines, [0], [$p4dRule], label: 'd5-p4d-unit-bounds');
        self::assertSame(1100, $adv->data['scenarios'][0]['discount']);
        self::assertSame([0, 0, 0, 0, 1100], array_column($this->flattenScenarioUnits($adv->data['scenarios'][0]), 'unit_discount'));
        self::assertSame(NetPrice::slice($legacy->data['scenarios'][0]['units'][1], 0, 1), $adv->data['scenarios'][0]['lines'][1]['net']);
        self::assertSame(8600, $adv->data['scenarios'][0]['lines'][1]['net']); // 97 - 11 = 86

        // 3. D5 / L1 tie-break order on identical customer payable:
        // (a) Prefer fewer campaigns over higher unrounded exact benefit.
        $fewerLines = [
            $this->line(1, 10100, 1, product: 1, collection: 'A'),
            $this->line(2, 1000, 1, product: 2, collection: 'B'),
        ];
        $fewerRules = [
            ['campaign' => 1, 'version' => 1, 'name' => '15% A', 'priority' => 1, 'type' => 'percent', 'value' => 1500, 'collections' => ['A']],
            ['campaign' => 2, 'version' => 1, 'name' => '8% B', 'priority' => 99, 'type' => 'percent', 'value' => 800, 'collections' => ['B']],
        ];
        // Alone: R1 exact 15.15 -> 16. Stacked R1+R2: exact 15.15 + 0.80 = 15.95 -> still 16. Single R1 MUST win!
        $fewer = $this->assertMatchesOracle($fewerLines, [0], $fewerRules, [[1, 2]], label: 'd5-l1-fewer');
        self::assertSame(1600, $fewer->data['scenarios'][0]['discount']);
        self::assertSame([1], $fewer->data['scenarios'][0]['campaigns']);

        // (b) Equal payable & equal campaign count: higher priority wins over higher unrounded exact benefit.
        $prioLines = [$this->line(1, 15200, 1, product: 1, collection: 'A')];
        $prioRules = [
            ['campaign' => 2, 'version' => 1, 'name' => 'High Prio 10%', 'priority' => 10, 'type' => 'percent', 'value' => 1000],
            ['campaign' => 1, 'version' => 1, 'name' => 'Low Prio 10.5%', 'priority' => 5, 'type' => 'percent', 'value' => 1050],
        ];
        // Both produce exact BDT 16 off (15.20 vs 15.96 -> both ceil to 16). Campaign 2 MUST win by priority (10 > 5).
        $prio = $this->assertMatchesOracle($prioLines, [0], $prioRules, label: 'd5-l1-prio');
        self::assertSame(1600, $prio->data['scenarios'][0]['discount']);
        self::assertSame([2], $prio->data['scenarios'][0]['campaigns']);
        self::assertSame(152000, $prio->data['scenarios'][0]['exact_discount_bps']);

        // (c) Equal payable, equal campaign count & equal priority: lower campaign ID wins over higher unrounded exact benefit.
        $idRules = [
            ['campaign' => 1, 'version' => 1, 'name' => 'ID1 10%', 'priority' => 10, 'type' => 'percent', 'value' => 1000],
            ['campaign' => 2, 'version' => 1, 'name' => 'ID2 10.5%', 'priority' => 10, 'type' => 'percent', 'value' => 1050],
        ];
        $byId = $this->assertMatchesOracle($prioLines, [0], $idRules, label: 'd5-l1-id');
        self::assertSame(1600, $byId->data['scenarios'][0]['discount']);
        self::assertSame([1], $byId->data['scenarios'][0]['campaigns']);
        self::assertSame(152000, $byId->data['scenarios'][0]['exact_discount_bps']);
    }

    public function test_d6_mix_match_fixed_aggregate_cap_audited_example(): void
    {
        // Audited D6 example:
        // Unit prices BDT 1, 1, 1 and 297 (combined subtotal BDT 300), mix_match group size 2,
        // fixed benefit BDT 100 per qualifying group, max_repetitions >= 2.
        // Qualifying group count = 2 -> aggregate benefit = min(300, 2 * 100) = BDT 200 (net BDT 100),
        // NOT individual bundle cap BDT 102 (min(2,100) + min(298,100)).
        $lines = [
            $this->line(1, 100, 3, product: 1, collection: 'Mix'),
            $this->line(2, 29700, 1, product: 2, collection: 'Mix'),
        ];
        $rules = [[
            'campaign' => 1,
            'version' => 1,
            'name' => 'Mix 2 Save 100 Aggregate',
            'type' => 'mix_match',
            'reward_type' => 'fixed',
            'value' => 10000,
            'bundle_quantity' => 2,
            'max_repetitions' => 3,
            'collections' => ['Mix'],
        ]];

        // Pure non-persisted evaluator keeps nullable compatibility version support (M1 boundary).
        $price = $this->assertMatchesOracle($lines, [0], $rules, label: 'd6-audited');
        self::assertNull($price->data['compatibility']['version']);
        $s0 = $price->data['scenarios'][0];
        self::assertSame(2, $s0['selected'][0]['repetitions']);
        self::assertSame(20000, $s0['discount']); // BDT 200 aggregate benefit
        self::assertSame(10000, $s0['net']);      // BDT 100 payable
        self::assertSame(10000, $s0['total']);
        // Proportional allocation of BDT 200 across [1, 1, 1, 297]: [1, 1, 0, 198] -> nets [0, 0, 1, 99].
        self::assertSame([100, 100, 0, 19800], array_column($this->flattenScenarioUnits($s0), 'unit_discount'));
        self::assertSame([0, 0, 100, 9900], array_column($this->flattenScenarioUnits($s0), 'unit_net'));
    }
}
