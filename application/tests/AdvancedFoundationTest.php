<?php

declare(strict_types=1);

namespace Tests;

use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\BasketLine;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\ExactMath;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use App\Pricing\Advanced\Scope;
use App\Pricing\Advanced\Workload;
use PHPUnit\Framework\TestCase;

final class AdvancedFoundationTest extends TestCase
{
    /** @return array<string, mixed> */
    private function rawLine(int $sku = 1, int $edition = 10, int $product = 4, ?string $collection = 'A', int $qty = 1, int $price = 120000): array
    {
        return [
            'sku_id' => $sku,
            'edition_id' => $edition,
            'product_id' => $product,
            'collection' => $collection,
            'quantity' => $qty,
            'unit_price' => $price,
            'line_total' => $qty * $price,
        ];
    }

    /** @param array<string, mixed> $extra */
    private function rule(int $campaign, string $type, int $value, array $extra = []): RuleDefinition
    {
        return RuleDefinition::fromArray([
            'campaign' => $campaign,
            'version' => 1,
            'name' => "Campaign $campaign",
            'type' => $type,
            'value' => $value,
        ] + $extra);
    }

    public function test_exact_math_large_rational_and_overflow_guards(): void
    {
        // Exact D1 ceiling rounding in taka-bps
        self::assertSame(0, ExactMath::ceilTakaBpsToTaka(0));
        self::assertSame(179, ExactMath::ceilTakaBpsToTaka(1190 * 1500));
        self::assertSame(67, ExactMath::ceilTakaBpsToTaka(333 * 1000 + 333 * 1000));

        // 94-bit intermediate product (matches NetPrice large rational bound)
        $a = 50000000000001; // 5e13 + 1 taka
        $b = 30000000000000; // 3e13 taka
        $d = 60000000000000; // 6e13 taka
        [$q, $r] = ExactMath::mulDivMod($a, $b, $d);
        self::assertSame(25000000000000, $q);
        self::assertSame(30000000000000, $r);

        // Large proper fraction comparison exceeding 64-bit cross-product
        $denA = 90071992547409;
        $denB = 90071992547408;
        self::assertSame(-1, ExactMath::compareProperFractions(45035996273704, $denA, 45035996273704, $denB));
        self::assertSame(1, ExactMath::compareProperFractions(45035996273705, $denA, 45035996273704, $denB));
        self::assertSame(0, ExactMath::compareProperFractions(1, 3, 30000000000000, 90000000000000));

        $this->expectException(PricingException::class);
        ExactMath::checkedAdd(ExactMath::MAX_AMOUNT, 100);
    }

    public function test_basket_line_normalization_bounds_and_rejections(): void
    {
        $normalized = BasketLine::normalizeAll([
            $this->rawLine(sku: 5, edition: 2, qty: 2, price: 80000),
            $this->rawLine(sku: 1, edition: 9, qty: 3, price: 120000),
            $this->rawLine(sku: 1, edition: 4, qty: 1, price: 50000),
        ]);
        self::assertSame([[1, 4], [1, 9], [5, 2]], array_map(fn (BasketLine $l): array => [$l->skuId, $l->editionId], $normalized['lines']));
        self::assertSame(6, $normalized['totalUnits']);
        self::assertSame(570000, $normalized['gross']);

        // Exact 100-row, 9,999-unit boundary succeeds
        $maxLines = [];
        for ($i = 1; $i <= 100; $i++) {
            $qty = $i === 1 ? 9900 : 1;
            $maxLines[] = $this->rawLine(sku: $i, edition: 1, qty: $qty, price: 10000);
        }
        $maxRes = BasketLine::normalizeAll($maxLines);
        self::assertCount(100, $maxRes['lines']);
        self::assertSame(9999, $maxRes['totalUnits']);

        // 10,000 units rejected
        $tooManyUnits = [$this->rawLine(sku: 1, qty: 9999), $this->rawLine(sku: 2, qty: 1)];
        try {
            BasketLine::normalizeAll($tooManyUnits);
            self::fail('Expected 10,000 units to be rejected.');
        } catch (PricingException $e) {
            self::assertSame('basket_quantity', $e->codeKey);
        }

        // 101 rows rejected
        $tooManyRows = [];
        for ($i = 1; $i <= 101; $i++) {
            $tooManyRows[] = $this->rawLine(sku: $i);
        }
        try {
            BasketLine::normalizeAll($tooManyRows);
            self::fail('Expected 101 rows to be rejected.');
        } catch (PricingException $e) {
            self::assertSame('basket_rows', $e->codeKey);
        }

        // Duplicate (sku, edition) rejected
        try {
            BasketLine::normalizeAll([$this->rawLine(sku: 1, edition: 10), $this->rawLine(sku: 1, edition: 10)]);
            self::fail('Expected duplicate line rejection.');
        } catch (PricingException $e) {
            self::assertSame('duplicate_line', $e->codeKey);
        }

        // Fractional poisha unit price rejected
        try {
            BasketLine::normalizeAll([$this->rawLine(price: 119050)]);
            self::fail('Expected fractional unit price rejection.');
        } catch (PricingException $e) {
            self::assertSame('basket_price', $e->codeKey);
        }
    }

    public function test_scope_matching_and_sound_static_disjointness(): void
    {
        $line = BasketLine::normalizeAll([$this->rawLine(sku: 12, product: 4, collection: 'Knits')])['lines'][0];

        $included = Scope::fromArray(['collections' => ['Knits'], 'exclude_skus' => [99]]);
        $excluded = Scope::fromArray(['collections' => ['Knits'], 'exclude_skus' => [12]]);
        self::assertTrue($included->matches($line));
        self::assertFalse($excluded->matches($line));

        // Provably disjoint scopes
        self::assertTrue(Scope::fromArray(['collections' => ['Sweaters']])->staticallyDisjointFrom(Scope::fromArray(['collections' => ['Tops']])));
        self::assertTrue(Scope::fromArray(['products' => [1, 2]])->staticallyDisjointFrom(Scope::fromArray(['products' => [3, 4]])));
        self::assertTrue(Scope::fromArray(['skus' => [10]])->staticallyDisjointFrom(Scope::fromArray(['skus' => [20]])));
        self::assertTrue(Scope::fromArray(['collections' => ['Sale']])->staticallyDisjointFrom(Scope::fromArray(['exclude_collections' => ['Sale']])));

        // Potentially overlapping scopes conservatively return false
        self::assertFalse(Scope::fromArray(['products' => [1]])->staticallyDisjointFrom(Scope::fromArray(['collections' => ['Tops']])));
        self::assertFalse(Scope::all()->staticallyDisjointFrom(Scope::fromArray(['products' => [1]])));
    }

    public function test_rule_definition_validation_p4d_interop_and_dhaka_window(): void
    {
        $digest = hash('sha256', 'synthetic-coupon-digest');
        $startUtc = RuleDefinition::dhakaToUtc('2026-12-15T00:00');
        $endUtc = RuleDefinition::dhakaToUtc('2026-12-16T00:00');
        self::assertSame('2026-12-14 18:00:00', $startUtc);
        self::assertSame('2026-12-15 18:00:00', $endUtc);

        $p4dRule = RuleDefinition::fromP4d([
            'campaign' => 7,
            'version' => 2,
            'name' => 'Winter 15%',
            'type' => 'percent',
            'value' => 1500,
            'spend' => 100000,
            'quantity' => 1,
            'priority' => 5,
            'coupon' => $digest,
            'start' => $startUtc,
            'end' => $endUtc,
            'products' => [4],
            'skus' => [],
            'collections' => [],
            'exclude_products' => [],
            'exclude_skus' => [9],
            'exclude_collections' => [],
        ]);
        self::assertFalse($p4dRule->isActiveAt('2026-12-14 17:59:59'));
        self::assertTrue($p4dRule->isActiveAt('2026-12-14 18:00:00'));
        self::assertFalse($p4dRule->isActiveAt('2026-12-15 18:00:00'));
        self::assertTrue($p4dRule->matchesCoupon($digest));
        self::assertFalse($p4dRule->matchesCoupon(null));

        $bxgy = RuleDefinition::fromArray([
            'campaign' => 8,
            'version' => 1,
            'name' => 'Bolero + Top 80%',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 3,
            'qualifier' => ['products' => [1]],
            'reward' => ['products' => [2]],
        ]);
        self::assertTrue($bxgy->isRepeatable());
        self::assertTrue($bxgy->isLinearForOverlap());

        // Reject raw non-hex coupon strings
        try {
            $this->rule(1, 'percent', 1500, ['coupon' => 'RAW-CODE']);
            self::fail('Expected raw coupon string rejection.');
        } catch (PricingException $e) {
            self::assertSame('coupon', $e->codeKey);
        }

        // Reject invalid mix_match bundle_quantity < 2
        try {
            RuleDefinition::fromArray([
                'campaign' => 9,
                'version' => 1,
                'name' => 'Bad Mix',
                'type' => 'mix_match',
                'reward_type' => 'percent',
                'value' => 1000,
                'bundle_quantity' => 1,
                'max_repetitions' => 2,
            ]);
            self::fail('Expected bundle_quantity < 2 rejection.');
        } catch (PricingException $e) {
            self::assertSame('bundle_quantity', $e->codeKey);
        }
    }

    public function test_compatibility_and_workload_validation_guards(): void
    {
        $r1 = $this->rule(1, 'percent', 1000, ['collections' => ['Sweaters']]);
        $r2 = $this->rule(2, 'fixed', 20000, ['collections' => ['Tops'], 'spend' => 50000]);
        $r3 = $this->rule(3, 'delivery', 8000);
        $r4 = $this->rule(4, 'delivery', 12000);
        $r5 = $this->rule(5, 'fixed', 10000); // Storewide overlapping with r1

        // Disjoint fixed/spend + percent + delivery is valid
        $validCompat = Compatibility::fromPairs([[1, 2], [1, 3], [2, 3]], [$r1, $r2, $r3]);
        $report = Workload::assertValid([$r1, $r2, $r3], $validCompat);
        self::assertTrue($report->valid);
        self::assertSame(4, $report->compatibleCombinations); // (1,2), (1,3), (2,3), (1,2,3)
        self::assertSame(0, $report->estimatedFlowSolves); // statically disjoint!

        // Asymmetric compatibility rejected
        try {
            Compatibility::fromAdjacency([1 => [2], 2 => []], [$r1, $r2]);
            self::fail('Expected asymmetric compatibility rejection.');
        } catch (PricingException $e) {
            self::assertSame('compatibility_asymmetric', $e->codeKey);
        }

        // Delivery + delivery rejected
        try {
            Compatibility::fromPairs([[3, 4]], [$r3, $r4]);
            self::fail('Expected delivery+delivery rejection.');
        } catch (PricingException $e) {
            self::assertSame('delivery_delivery_conflict', $e->codeKey);
        }

        // Overlapping fixed + percent rejected
        try {
            Compatibility::fromPairs([[1, 5]], [$r1, $r5]);
            self::fail('Expected overlapping fixed/percent rejection.');
        } catch (PricingException $e) {
            self::assertSame('overlapping_nonlinear_stack', $e->codeKey);
        }

        // 4 mutually compatible merchandise rules rejected (> MAX_STACK_MERCHANDISE_RULES = 3)
        $fourMerch = [
            $this->rule(1, 'percent', 1000),
            $this->rule(2, 'percent', 1000),
            $this->rule(3, 'percent', 1000),
            $this->rule(4, 'percent', 1000),
        ];
        $k4 = Compatibility::fromPairs([[1, 2], [1, 3], [1, 4], [2, 3], [2, 4], [3, 4]], $fourMerch);
        $k4Report = Workload::analyze($fourMerch, $k4);
        self::assertFalse($k4Report->valid);
        self::assertSame('max_stack_merchandise_rules', $k4Report->violations[0]['code']);

        // Adversarial K_32 graph rejected fast via fail-fast bound
        $thirtyTwo = [];
        $allPairs = [];
        for ($i = 1; $i <= 32; $i++) {
            $thirtyTwo[] = $this->rule($i, 'percent', 1000);
            for ($j = $i + 1; $j <= 32; $j++) {
                $allPairs[] = [$i, $j];
            }
        }
        $t0 = hrtime(true);
        $k32Report = Workload::analyze($thirtyTwo, Compatibility::fromPairs($allPairs, $thirtyTwo));
        $elapsedMs = (hrtime(true) - $t0) / 1e6;
        self::assertFalse($k32Report->valid);
        self::assertLessThan(200.0, $elapsedMs);

        // 33 campaigns rejected (> 32 published technical boundary)
        $thirtyThree = [...$thirtyTwo, $this->rule(33, 'percent', 1000)];
        $r33 = Workload::analyze($thirtyThree, Compatibility::none($thirtyThree));
        self::assertFalse($r33->valid);
        self::assertSame('max_published_campaigns', $r33->violations[0]['code']);

        // Exact MAX_FLOW_SOLVES=128 boundary (honest accounting: standalone + overlapping search + final lex):
        // 3 overlapping repeatables (K=2, 3, 16) -> 2 standalone + (7 + 19 + 28 + 55) = 111 valid;
        // raising K3 to 17 -> 2 + (7 + 23 + 34 + 67) = 133 rejected.
        $bxOkA = RuleDefinition::fromArray([
            'campaign' => 1, 'version' => 1, 'name' => 'OkA', 'type' => 'bxgy',
            'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 2,
        ]);
        $bxOkB = RuleDefinition::fromArray([
            'campaign' => 2, 'version' => 1, 'name' => 'OkB', 'type' => 'bxgy',
            'reward_type' => 'fixed', 'value' => 40000, 'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 3,
        ]);
        $mixOkC = RuleDefinition::fromArray([
            'campaign' => 3, 'version' => 1, 'name' => 'OkC', 'type' => 'mix_match',
            'reward_type' => 'percent', 'value' => 2500, 'bundle_quantity' => 2, 'max_repetitions' => 16,
        ]);
        $okBoundary = Workload::analyze([$bxOkA, $bxOkB, $mixOkC], Compatibility::fromPairs([[1, 2], [1, 3], [2, 3]], [$bxOkA, $bxOkB, $mixOkC]));
        self::assertTrue($okBoundary->valid);
        self::assertSame(2, $okBoundary->standaloneFlowSolves);
        self::assertSame(109, $okBoundary->overlappingFlowSolves);
        self::assertSame(111, $okBoundary->estimatedFlowSolves);

        $mixOverC = RuleDefinition::fromArray([
            'campaign' => 3, 'version' => 1, 'name' => 'OverC', 'type' => 'mix_match',
            'reward_type' => 'percent', 'value' => 2500, 'bundle_quantity' => 2, 'max_repetitions' => 17,
        ]);
        $overBoundary = Workload::analyze([$bxOkA, $bxOkB, $mixOverC], Compatibility::fromPairs([[1, 2], [1, 3], [2, 3]], [$bxOkA, $bxOkB, $mixOverC]));
        self::assertFalse($overBoundary->valid);
        self::assertSame('max_flow_solves', $overBoundary->violations[0]['code']);

        // Exact 128 valid vs 129 rejected including standalone BxGy flow solves:
        // Two overlapping BxGy (K=6, 512) = 2 + (6*19 + 1) = 117, plus 11 standalone BxGy = exact 128.
        $b128 = [
            RuleDefinition::fromArray([
                'campaign' => 1, 'version' => 1, 'name' => 'B1', 'type' => 'bxgy',
                'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 6,
            ]),
            RuleDefinition::fromArray([
                'campaign' => 2, 'version' => 1, 'name' => 'B2', 'type' => 'bxgy',
                'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 512,
            ]),
        ];
        for ($c = 3; $c <= 13; $c++) {
            $b128[] = RuleDefinition::fromArray([
                'campaign' => $c, 'version' => 1, 'name' => "Standalone$c", 'type' => 'bxgy',
                'reward_type' => 'percent', 'value' => 2000, 'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 10,
            ]);
        }
        $rep128 = Workload::analyze($b128, Compatibility::fromPairs([[1, 2]], $b128));
        self::assertTrue($rep128->valid);
        self::assertSame(13, $rep128->standaloneFlowSolves);
        self::assertSame(115, $rep128->overlappingFlowSolves);
        self::assertSame(128, $rep128->estimatedFlowSolves);

        $b129 = [...$b128, RuleDefinition::fromArray([
            'campaign' => 14, 'version' => 1, 'name' => 'Standalone14', 'type' => 'bxgy',
            'reward_type' => 'percent', 'value' => 2000, 'buy_quantity' => 1, 'get_quantity' => 1, 'max_repetitions' => 10,
        ])];
        $rep129 = Workload::analyze($b129, Compatibility::fromPairs([[1, 2]], $b129));
        self::assertFalse($rep129->valid);
        self::assertSame('max_flow_solves', $rep129->violations[0]['code']);

        // Standalone BxGy minimum-spend scan workload guard: exact 256 valid, 257 rejected.
        $spendOk = [
            RuleDefinition::fromArray([
                'campaign' => 1, 'version' => 1, 'name' => 'SpendBxGy1', 'type' => 'bxgy',
                'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 1, 'get_quantity' => 1,
                'max_repetitions' => 200, 'spend' => 100000,
            ]),
            RuleDefinition::fromArray([
                'campaign' => 2, 'version' => 1, 'name' => 'SpendBxGy2', 'type' => 'bxgy',
                'reward_type' => 'fixed', 'value' => 20000, 'buy_quantity' => 1, 'get_quantity' => 1,
                'max_repetitions' => 56, 'spend' => 50000,
            ]),
        ];
        $spendOkReport = Workload::analyze($spendOk, Compatibility::none($spendOk));
        self::assertTrue($spendOkReport->valid);
        self::assertSame(256, $spendOkReport->standaloneSpendScans);
        self::assertSame(2, $spendOkReport->standaloneFlowSolves);

        $spendOver = [
            $spendOk[0],
            RuleDefinition::fromArray([
                'campaign' => 2, 'version' => 1, 'name' => 'SpendBxGy2Over', 'type' => 'bxgy',
                'reward_type' => 'fixed', 'value' => 20000, 'buy_quantity' => 1, 'get_quantity' => 1,
                'max_repetitions' => 57, 'spend' => 50000,
            ]),
        ];
        $spendOverReport = Workload::analyze($spendOver, Compatibility::none($spendOver));
        self::assertFalse($spendOverReport->valid);
        self::assertSame('max_standalone_spend_bxgy_scans', $spendOverReport->violations[0]['code']);

        // R2: Compatibility graph validated against earlier version or definition MUST NOT authorize updated rules!
        $v1Rules = [
            $this->rule(1, 'percent', 1000),
            $this->rule(2, 'percent', 1500),
        ];
        $v1Compat = Compatibility::fromPairs([[1, 2]], $v1Rules);
        self::assertTrue(Workload::analyze($v1Rules, $v1Compat)->valid);

        // Updated version 2 of campaign 2 changes type to incompatible storewide fixed rule
        $v2Rules = [
            $v1Rules[0],
            RuleDefinition::fromArray(['campaign' => 2, 'version' => 2, 'name' => 'Campaign 2 v2', 'type' => 'fixed', 'value' => 20000]),
        ];
        try {
            Workload::analyze($v2Rules, $v1Compat);
            self::fail('Expected Compatibility version mismatch to be rejected.');
        } catch (PricingException $e) {
            self::assertSame('compatibility_version_mismatch', $e->codeKey);
        }

        // Even with forged identical version number, mutated definition MUST be rejected via fingerprint binding
        $forgedSameVersion = [
            $v1Rules[0],
            $this->rule(2, 'fixed', 20000, ['version' => 1]),
        ];
        try {
            Workload::analyze($forgedSameVersion, $v1Compat);
            self::fail('Expected Compatibility definition mismatch to be rejected.');
        } catch (PricingException $e) {
            self::assertSame('compatibility_definition_mismatch', $e->codeKey);
        }
    }

    public function test_canonical_advanced_price_verification_and_partial_return_slicing(): void
    {
        $norm = BasketLine::normalizeAll([$this->rawLine(sku: 1, edition: 10, qty: 3, price: 120000)]);
        $data = [
            'version' => AdvancedPrice::VERSION,
            'currency' => 'BDT',
            'coupon' => null,
            'gross' => 360000,
            'applicable' => [['campaign' => 1, 'version' => 2]],
            'compatibility' => ['version' => null, 'pairs' => []],
            'scenarios' => [
                [
                    'gross_fee' => 8000,
                    'delivery' => 0,
                    'fee' => 8000,
                    'discount' => 96000,
                    'exact_discount_bps' => 9600000,
                    'net' => 264000,
                    'total' => 272000,
                    'campaigns' => [1],
                    'selected' => [
                        [
                            'campaign' => 1,
                            'version' => 2,
                            'type' => 'bxgy',
                            'scope' => 'merchandise',
                            'priority' => 10,
                            'coupon' => false,
                            'repetitions' => 1,
                            'qualifier_units' => 1,
                            'reward_units' => 1,
                            'exact_benefit_bps' => 9600000,
                            'discount' => 96000,
                        ],
                    ],
                    'lines' => [
                        [
                            'sku' => 1,
                            'edition' => 10,
                            'qty' => 3,
                            'unit_price' => 120000,
                            'gross' => 360000,
                            'discount' => 96000,
                            'net' => 264000,
                            'segments' => [
                                ['from' => 1, 'qty' => 1, 'unit_net' => 120000, 'unit_discount' => 0, 'role' => 'qualifier', 'campaign' => 1, 'version' => 2],
                                ['from' => 2, 'qty' => 1, 'unit_net' => 24000, 'unit_discount' => 96000, 'role' => 'reward', 'campaign' => 1, 'version' => 2],
                                ['from' => 3, 'qty' => 1, 'unit_net' => 120000, 'unit_discount' => 0, 'role' => 'unused', 'campaign' => null, 'version' => null],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $price = AdvancedPrice::fromData($data, $norm['lines']);
        self::assertSame([1], $price->selectedCampaigns());
        self::assertSame(64, strlen($price->seal()));
        self::assertSame(272000, $price->totals()['total_min']);

        // Partial acceptance & partial return slicing without averaging
        $line = $price->data['scenarios'][0]['lines'][0];
        self::assertSame(120000, AdvancedPrice::sliceLine($line, 0, 1)); // ordinal 1 (qualifier)
        self::assertSame(144000, AdvancedPrice::sliceLine($line, 0, 2)); // ordinals 1..2 (qualifier + reward)
        self::assertSame(24000, AdvancedPrice::sliceLine($line, 1, 1)); // ordinal 2 (reward)
        self::assertSame(240000, AdvancedPrice::sliceRanges($line, [[0, 1], [2, 1]])); // non-contiguous ordinals 1 and 3
        self::assertSame(264000, AdvancedPrice::sliceLine($line, 0, 3));

        $details = AdvancedPrice::unitDetails($line, 0, 2);
        self::assertCount(2, $details);
        self::assertSame('qualifier', $details[0]['role']);
        self::assertSame('reward', $details[1]['role']);
        self::assertSame(96000, $details[1]['unit_discount']);

        // Tampered conservation rejected
        $tampered = $data;
        $tampered['scenarios'][0]['lines'][0]['segments'][1]['unit_net'] = 24100;
        $this->expectException(PricingException::class);
        AdvancedPrice::fromData($tampered, $norm['lines']);
    }
}
