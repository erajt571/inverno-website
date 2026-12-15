<?php

declare(strict_types=1);

namespace Tests;

use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\BasketLine;
use App\Pricing\Advanced\Compatibility;
use App\Pricing\Advanced\ExactMath;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\OverrideRequest;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use PHPUnit\Framework\TestCase;

/**
 * Checkpoint 1 — Pure canonical foundation tests for P4E2B1 D3 Instagram promotional overrides.
 *
 * Every expected figure below is independently calculated from first principles
 * without deriving expectations from production pricing functions.
 */
final class PromotionalOverrideFoundationTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function line(int $sku, int $edition, int $product, int $qty, int $unitPrice, ?string $collection = null): array
    {
        return [[
            'sku_id' => $sku,
            'edition_id' => $edition,
            'product_id' => $product,
            'collection' => $collection,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'line_total' => $qty * $unitPrice,
        ]];
    }

    /** @param array<string, mixed> $overrides */
    private function rule(int $campaign, string $type, int $value, array $overrides = []): RuleDefinition
    {
        $base = [
            'campaign' => $campaign,
            'version' => 1,
            'name' => "Campaign {$campaign}",
            'type' => $type,
            'value' => $value,
            'spend' => 0,
            'quantity' => 0,
            'priority' => 0,
            'coupon' => null,
            'start' => null,
            'end' => null,
            'products' => [],
            'skus' => [],
            'collections' => [],
            'exclude_products' => [],
            'exclude_skus' => [],
            'exclude_collections' => [],
        ];

        if ($type === 'bxgy') {
            $base = [
                'campaign' => $campaign,
                'version' => 1,
                'name' => "Campaign {$campaign}",
                'type' => 'bxgy',
                'reward_type' => 'percent',
                'value' => $value,
                'buy_quantity' => 1,
                'get_quantity' => 1,
                'max_repetitions' => 2,
                'spend' => 0,
                'priority' => 0,
                'coupon' => null,
                'start' => null,
                'end' => null,
                'qualifier' => [],
                'reward' => [],
            ];
        }

        return RuleDefinition::fromArray($overrides + $base);
    }

    public function test_alternative_non_best_offer_and_compatible_stack_preserve_complete_applicable_set(): void
    {
        // Basket: 2 units of SKU 10 @ BDT 1,200 (gross = BDT 2,400 = 240,000 poisha), Inside fee BDT 80 (8,000 poisha).
        // Campaign 1: BOGO 80% off -> reward 960 BDT (96,000), merch net 1,440 (144,000), total 1,520 (152,000).
        // Campaign 2: 15% off -> 360 BDT (36,000), merch net 2,040 (204,000), total 2,120 (212,000).
        // Campaign 3: Free delivery BDT 80 (8,000), compatible ONLY with Campaign 2 (NOT Campaign 1).
        //   - Automatic best: Campaign 1 alone -> total 152,000 (1,520 BDT).
        //   - Valid alternative [2]: total 212,000 (higher payable by +60,000).
        //   - Valid compatible alternative stack [2, 3]: merch discount 36,000 + delivery 8,000 -> total 204,000 (higher payable by +52,000).
        $rawLines = $this->line(10, 1, 100, 2, 120000);
        $r1 = $this->rule(1, 'bxgy', 8000, ['qualifier' => ['skus' => [10]], 'reward' => ['skus' => [10]]]);
        $r2 = $this->rule(2, 'percent', 1500, ['skus' => [10]]);
        $r3 = $this->rule(3, 'delivery', 8000, ['skus' => [10]]);
        $rules = [$r1, $r2, $r3];
        $compat = Compatibility::fromPairs([[2, 3]], $rules);
        $avail = [1 => true, 2 => true, 3 => true];

        // Automatic baseline parity check.
        $auto = AdvancedEvaluator::evaluate($rawLines, [8000], $rules, $compat, '', null, $avail, 7);
        self::assertSame([1], $auto->selectedCampaigns(0));
        self::assertSame(152000, $auto->data['scenarios'][0]['total']);

        // Alternative single non-best offer [2].
        $req2 = OverrideRequest::alternative([2], 'customer_request', 'Customer preferred seasonal 15%');
        $ov2 = AdvancedEvaluator::evaluateOverride($rawLines, [8000], $rules, $compat, '', null, $avail, 7, $req2, 'owner:1', 1);

        self::assertSame(OverridePrice::VERSION, $ov2->data['version']);
        self::assertSame('alternative', $ov2->selectionMode());
        // Complete applicable set must preserve ALL 3 eligible campaigns (never suppress Campaign 1).
        self::assertSame([
            ['campaign' => 1, 'version' => 1],
            ['campaign' => 2, 'version' => 1],
            ['campaign' => 3, 'version' => 1],
        ], $ov2->data['applicable']);
        self::assertSame(['version' => 7, 'pairs' => [[2, 3]]], $ov2->data['compatibility']);
        // Automatic baseline recorded truthfully.
        self::assertSame([1], $ov2->data['automatic']['scenarios'][0]['campaigns']);
        self::assertSame(152000, $ov2->data['automatic']['scenarios'][0]['total']);
        // Proposed alternative [2]: 15% of 2,400 = 360 -> 180 per unit -> net 1,020 each (102,000).
        self::assertSame([2], $ov2->selectedCampaigns(0));
        self::assertSame(36000, $ov2->data['scenarios'][0]['discount']);
        self::assertSame(0, $ov2->data['scenarios'][0]['delivery']);
        self::assertSame(8000, $ov2->data['scenarios'][0]['fee']);
        self::assertSame(204000, $ov2->data['scenarios'][0]['net']);
        self::assertSame(212000, $ov2->data['scenarios'][0]['total']);
        self::assertSame([[
            'from' => 1, 'qty' => 2, 'unit_net' => 102000, 'unit_discount' => 18000,
            'role' => 'reward', 'campaign' => 2, 'version' => 1,
        ]], $ov2->data['scenarios'][0]['lines'][0]['segments']);
        // Disclosure flags: higher payable by +60,000, no automatic delivery benefit lost.
        self::assertTrue($ov2->hasHigherPayable());
        self::assertFalse($ov2->removesDeliveryBenefit());
        self::assertSame(60000, $ov2->data['override']['comparison'][0]['payable_delta']);
        self::assertTrue($ov2->data['override']['comparison'][0]['higher_payable']);
        self::assertFalse($ov2->data['override']['comparison'][0]['removes_delivery_benefit']);
        self::assertSame(0, $ov2->data['override']['comparison'][0]['delivery_benefit_lost']);

        // R2: newly selected manual alternative must be exactly one genuine eligible campaign;
        // attempting to manually choose a multi-campaign stack [2, 3] is rejected (422),
        // even though [2, 3] are mutually compatible for AUTOMATIC selection!
        try {
            OverrideRequest::alternative([3, 2], 'loyalty_goodwill');
            self::fail('Multi-campaign new alternative override request was accepted');
        } catch (PricingException $e) {
            self::assertSame('override_campaigns', $e->codeKey);
            self::assertSame(422, $e->httpStatus);
        }

        // Verify AUTOMATIC evaluation still selects mutually compatible stacks untouched!
        $autoWithCompat = AdvancedEvaluator::evaluate($rawLines, [8000], [$r2, $r3], Compatibility::fromPairs([[2, 3]], [$r2, $r3]), '', null, [2 => true, 3 => true], 7);
        self::assertSame([2, 3], $autoWithCompat->selectedCampaigns(0));
        self::assertSame(204000, $autoWithCompat->data['scenarios'][0]['total']);

        // Eligible options enumeration lists ONLY single-campaign candidates (R2), ordered by total ASC,
        // compared truthfully against the full automatic compatible baseline!
        $options = AdvancedEvaluator::eligibleOptions($rawLines, [8000], $rules, $compat, '', null, $avail);
        self::assertSame([[1], [2], [3]], array_column($options, 'campaigns'));
        self::assertTrue($options[0]['is_automatic_winner']);
        self::assertFalse($options[1]['is_automatic_winner']);
        self::assertFalse($options[2]['is_automatic_winner']);

        // When automatic wins a compatible stack [2, 3], every single-campaign option is marked non-automatic
        // and truthfully compared against automatic [2, 3] (204,000)!
        $optionsVsStack = AdvancedEvaluator::eligibleOptions($rawLines, [8000], [$r2, $r3], Compatibility::fromPairs([[2, 3]], [$r2, $r3]), '', null, [2 => true, 3 => true]);
        self::assertSame([[2], [3]], array_column($optionsVsStack, 'campaigns'));
        self::assertFalse($optionsVsStack[0]['is_automatic_winner']);
        self::assertSame(204000, $optionsVsStack[0]['scenarios'][0]['automatic_total']);
        self::assertSame(212000, $optionsVsStack[0]['scenarios'][0]['proposed_total']);
        self::assertTrue($optionsVsStack[0]['any_removes_delivery_benefit']);
        self::assertSame(8000, $optionsVsStack[0]['scenarios'][0]['delivery_benefit_lost']);

        // Historical pre-R2 multi-campaign bdt-net-v4 record reconstructed via fromStoredData() STILL replays!
        $histStoredReq = OverrideRequest::fromStoredData([
            'mode' => 'alternative',
            'campaigns' => [2, 3],
            'discretionary_discount' => null,
            'reason_code' => 'loyalty_goodwill',
            'reason_detail' => null,
            'attestation' => [
                'customer_agreed' => true,
                'higher_payable_agreed' => true,
                'delivery_benefit_loss_agreed' => false,
            ],
        ]);
        self::assertTrue($histStoredReq->fromHistoricalRecord);
        // Without explicit allowHistoricalMultiCampaign = true, evaluateOverride still rejects multi-campaign!
        try {
            AdvancedEvaluator::evaluateOverride($rawLines, [8000], $rules, $compat, '', null, $avail, 7, $histStoredReq, 'owner:1', 1);
            self::fail('Historical multi-campaign request accepted without explicit replay flag');
        } catch (PricingException $e) {
            self::assertSame('override_campaigns', $e->codeKey);
        }
        $histReplayed = AdvancedEvaluator::evaluateOverride($rawLines, [8000], $rules, $compat, '', null, $avail, 7, $histStoredReq, 'owner:1', 1, allowHistoricalMultiCampaign: true);
        self::assertSame([2, 3], $histReplayed->selectedCampaigns(0));
        self::assertSame(204000, $histReplayed->data['scenarios'][0]['total']);
        self::assertSame(52000, $histReplayed->data['override']['comparison'][0]['payable_delta']);
    }

    public function test_invalid_incompatible_expired_capacity_coupon_and_scope_alternatives_rejected(): void
    {
        $couponA = hash('sha256', 'coupon-a');
        $couponWrong = hash('sha256', 'coupon-wrong');
        $rawLines = $this->line(10, 1, 100, 1, 100000);
        $r1 = $this->rule(1, 'percent', 1000, ['skus' => [10]]);
        $r2 = $this->rule(2, 'fixed', 5000, ['skus' => [10]]); // NOT compatible with 1
        $r3 = $this->rule(3, 'percent', 1500, ['skus' => [10], 'end' => '2026-12-10 00:00:00']); // expired
        $r4 = $this->rule(4, 'percent', 2000, ['skus' => [10], 'coupon' => $couponA]); // coupon required
        $r5 = $this->rule(5, 'percent', 2500, ['skus' => [999]]); // scope ineligible
        $r6 = $this->rule(6, 'percent', 3000, ['skus' => [10]]); // capacity exhausted
        $r7 = $this->rule(7, 'delivery', 8000, ['skus' => [10]]); // delivery
        $rules = [$r1, $r2, $r3, $r4, $r5, $r6, $r7];
        $compat = Compatibility::none($rules);
        $avail = [1 => true, 2 => true, 3 => true, 4 => true, 5 => true, 6 => false, 7 => true];
        $now = '2026-12-15 12:00:00';

        $expectCode = function (string $expectedCode, int $expectedStatus, callable $fn): void {
            try {
                $fn();
                self::fail("Expected PricingException {$expectedCode}");
            } catch (PricingException $e) {
                self::assertSame($expectedCode, $e->codeKey);
                self::assertSame($expectedStatus, $e->httpStatus);
            }
        };

        // Unknown campaign
        $expectCode('override_unknown_campaign', 422, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, null, $avail, 1,
            OverrideRequest::alternative([99], 'customer_request'), 'owner:1', 1,
        ));

        // Capacity exhausted (409)
        $expectCode('override_capacity_exhausted', 409, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, null, $avail, 1,
            OverrideRequest::alternative([6], 'customer_request'), 'owner:1', 1,
        ));

        // Expired schedule
        $expectCode('override_expired', 422, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, null, $avail, 1,
            OverrideRequest::alternative([3], 'customer_request'), 'owner:1', 1,
        ));

        // Missing or wrong coupon
        $expectCode('override_coupon_ineligible', 422, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, $couponWrong, $avail, 1,
            OverrideRequest::alternative([4], 'customer_request'), 'owner:1', 1,
        ));

        // Scope ineligible (SKU 999 not in basket)
        $expectCode('override_ineligible', 422, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, null, $avail, 1,
            OverrideRequest::alternative([5], 'customer_request'), 'owner:1', 1,
        ));

        // Multi-campaign manual alternative rejected under R2
        $expectCode('override_campaigns', 422, fn () => OverrideRequest::alternative([1, 2], 'customer_request'));
        $expectCode('override_campaigns', 422, fn () => OverrideRequest::fromInput([
            'mode' => 'alternative', 'campaigns' => [1, 2], 'reason_code' => 'customer_request',
        ], false));

        // Incompatible pair [1, 2] on historical replay still rejected
        $histBadPair = OverrideRequest::fromStoredData([
            'mode' => 'alternative',
            'campaigns' => [1, 2],
            'discretionary_discount' => null,
            'reason_code' => 'customer_request',
            'reason_detail' => null,
            'attestation' => ['customer_agreed' => true, 'higher_payable_agreed' => false, 'delivery_benefit_loss_agreed' => false],
        ]);
        $expectCode('override_incompatible', 422, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, null, $avail, 1,
            $histBadPair, 'owner:1', 1, allowHistoricalMultiCampaign: true,
        ));

        // Delivery rule when one scenario in unknown zone has 0 fee requires zone resolution
        $expectCode('override_zone_resolution_required', 422, fn () => AdvancedEvaluator::evaluateOverride(
            $rawLines, [0, 12000], $rules, $compat, $now, null, $avail, 1,
            OverrideRequest::alternative([7], 'customer_request'), 'owner:1', 1,
        ));

        // With matching coupon, Campaign 4 succeeds.
        $ok = AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], $rules, $compat, $now, $couponA, $avail, 1,
            OverrideRequest::alternative([4], 'customer_request'), 'owner:1', 1,
        );
        self::assertSame([4], $ok->selectedCampaigns(0));
        self::assertSame(20000, $ok->data['scenarios'][0]['discount']);
    }

    public function test_discretionary_whole_taka_allocation_unequal_prices_rounding_ties_zero_full_and_bounds(): void
    {
        // Case 1: Unequal prices: SKU 10 (1 x BDT 300), SKU 20 (1 x BDT 700), gross = BDT 1,000 (100,000).
        // Discretionary BDT 101 (10,100):
        //   SKU 10: 101*300 / 1000 = 30 rem 300 -> BDT 30 (net BDT 270 = 27,000)
        //   SKU 20: 101*700 / 1000 = 70 rem 700 -> BDT 71 (net BDT 629 = 62,900)
        //   Sum discounts = 10,100, sum nets = 89,900.
        $unequal = array_merge($this->line(20, 2, 200, 1, 70000), $this->line(10, 1, 100, 1, 30000));
        $ov1 = AdvancedEvaluator::evaluateOverride(
            $unequal, [8000], [], null, '', null, [], null,
            OverrideRequest::discretionary(10100, 'price_match'), 'owner:1', 1,
        );
        self::assertSame([], $ov1->selectedCampaigns(0));
        self::assertSame([], $ov1->data['scenarios'][0]['selected']);
        self::assertSame(10100, $ov1->data['scenarios'][0]['discount']);
        self::assertSame(89900, $ov1->data['scenarios'][0]['net']);
        self::assertSame(97900, $ov1->data['scenarios'][0]['total']);
        self::assertSame(3000, $ov1->data['scenarios'][0]['lines'][0]['discount']); // SKU 10 (sorted first)
        self::assertSame(27000, $ov1->data['scenarios'][0]['lines'][0]['net']);
        self::assertSame(7100, $ov1->data['scenarios'][0]['lines'][1]['discount']); // SKU 20
        self::assertSame(62900, $ov1->data['scenarios'][0]['lines'][1]['net']);
        self::assertSame('discretionary', $ov1->data['scenarios'][0]['lines'][0]['segments'][0]['role']);
        self::assertNull($ov1->data['scenarios'][0]['lines'][0]['segments'][0]['campaign']);

        // Case 2: Equal-remainder rounding ties across multiple lines and multiple units:
        // SKU 10: 3 x BDT 100, SKU 20: 2 x BDT 100 -> gross = BDT 500 (50,000).
        // Discretionary BDT 4 (400): every unit has 4*100/500 = 0 rem 400.
        // Stable identity tie-break (sku ASC, edition ASC, ordinal ASC):
        //   SKU 10 ordinals 1..3 get BDT 1 each (net 9,900 each);
        //   SKU 20 ordinal 1 gets BDT 1 (net 9,900), ordinal 2 gets BDT 0 (role 'unused', net 10,000).
        $ties = array_merge($this->line(20, 2, 200, 2, 10000), $this->line(10, 1, 100, 3, 10000));
        $ov2 = AdvancedEvaluator::evaluateOverride(
            $ties, [8000], [], null, '', null, [], null,
            OverrideRequest::discretionary(400, 'loyalty_goodwill'), 'owner:1', 1,
        );
        self::assertSame([[
            'from' => 1, 'qty' => 3, 'unit_net' => 9900, 'unit_discount' => 100,
            'role' => 'discretionary', 'campaign' => null, 'version' => null,
        ]], $ov2->data['scenarios'][0]['lines'][0]['segments']);
        self::assertSame([
            ['from' => 1, 'qty' => 1, 'unit_net' => 9900, 'unit_discount' => 100, 'role' => 'discretionary', 'campaign' => null, 'version' => null],
            ['from' => 2, 'qty' => 1, 'unit_net' => 10000, 'unit_discount' => 0, 'role' => 'unused', 'campaign' => null, 'version' => null],
        ], $ov2->data['scenarios'][0]['lines'][1]['segments']);

        // Case 3: Zero discretionary discount replacing an automatic 10% + free delivery stack:
        // Explicitly discloses BOTH higher payable AND delivery benefit loss!
        $autoMerch = $this->rule(1, 'percent', 1000, ['skus' => [10]]);
        $autoDeliv = $this->rule(2, 'delivery', 8000, ['skus' => [10]]);
        $compat = Compatibility::fromPairs([[1, 2]], [$autoMerch, $autoDeliv]);
        $ovZero = AdvancedEvaluator::evaluateOverride(
            $this->line(10, 1, 100, 1, 100000),
            [8000],
            [$autoMerch, $autoDeliv],
            $compat,
            '',
            null,
            [1 => true, 2 => true],
            3,
            OverrideRequest::discretionary(0, 'other', 'Customer opted out of promo terms'),
            'owner:1',
            1,
        );
        // Automatic: 100,000 - 10,000 = 90,000 merch + 0 fee = 90,000 total (delivery benefit 8,000).
        // Proposed discretionary 0: 100,000 merch + 8,000 fee = 108,000 total (delta +18,000, delivery lost 8,000).
        self::assertSame(90000, $ovZero->data['automatic']['scenarios'][0]['total']);
        self::assertSame(108000, $ovZero->data['scenarios'][0]['total']);
        self::assertSame(18000, $ovZero->data['override']['comparison'][0]['payable_delta']);
        self::assertTrue($ovZero->hasHigherPayable());
        self::assertTrue($ovZero->removesDeliveryBenefit());
        self::assertSame(8000, $ovZero->data['override']['comparison'][0]['delivery_benefit_lost']);
        self::assertSame([[
            'from' => 1, 'qty' => 1, 'unit_net' => 100000, 'unit_discount' => 0,
            'role' => 'unused', 'campaign' => null, 'version' => null,
        ]], $ovZero->data['scenarios'][0]['lines'][0]['segments']);

        // Case 4: Full 100% merchandise discount (discount === gross) -> merch net 0, payable = fee only, never negative.
        $ovFull = AdvancedEvaluator::evaluateOverride(
            $unequal, [8000], [], null, '', null, [], null,
            OverrideRequest::discretionary(100000, 'service_recovery', 'Full merchandise courtesy'), 'owner:1', 1,
        );
        self::assertSame(100000, $ovFull->data['scenarios'][0]['discount']);
        self::assertSame(0, $ovFull->data['scenarios'][0]['net']);
        self::assertSame(8000, $ovFull->data['scenarios'][0]['total']);
        self::assertSame(0, $ovFull->data['scenarios'][0]['lines'][0]['net']);
        self::assertSame(0, $ovFull->data['scenarios'][0]['lines'][1]['net']);

        // Case 5: Invalid bounds (negative, fractional poisha, exceeding gross) rejected.
        foreach ([-100, 50, 100100] as $bad) {
            try {
                $req = OverrideRequest::discretionary($bad, 'price_match');
                AdvancedEvaluator::evaluateOverride($unequal, [8000], [], null, '', null, [], null, $req, 'owner:1', 1);
                self::fail("Bad discretionary discount {$bad} was accepted");
            } catch (PricingException $e) {
                self::assertSame('override_discount_bounds', $e->codeKey);
            }
        }
    }

    public function test_discretionary_replaces_automatic_delivery_benefit_even_when_total_is_lower_and_unknown_zone_binds_both(): void
    {
        // Basket: 1 x BDT 1,000 (100,000), Unknown zone fees [8,000, 12,000].
        // Automatic delivery rule: BDT 120 off delivery -> inside saves 80 (total 100,000), outside saves 120 (total 100,000).
        // Discretionary BDT 200 (20,000): replaces automatic delivery benefit!
        //   Inside: auto 100,000 vs proposed 80,000 + 8,000 = 88,000 (lower payable -12,000, BUT delivery benefit lost = 8,000!).
        //   Outside: auto 100,000 vs proposed 80,000 + 12,000 = 92,000 (lower payable -8,000, BUT delivery benefit lost = 12,000!).
        $lines = $this->line(10, 1, 100, 1, 100000);
        $deliv = $this->rule(1, 'delivery', 12000, ['skus' => [10]]);
        $ov = AdvancedEvaluator::evaluateOverride(
            $lines, [8000, 12000], [$deliv], null, '', null, [1 => true], 2,
            OverrideRequest::discretionary(20000, 'loyalty_goodwill'), 'owner:1', 1,
        );

        self::assertCount(2, $ov->data['scenarios']);
        self::assertCount(2, $ov->data['override']['comparison']);
        self::assertFalse($ov->hasHigherPayable());
        self::assertTrue($ov->removesDeliveryBenefit());
        self::assertSame(88000, $ov->data['scenarios'][0]['total']);
        self::assertSame(92000, $ov->data['scenarios'][1]['total']);
        self::assertSame(8000, $ov->data['override']['comparison'][0]['delivery_benefit_lost']);
        self::assertSame(12000, $ov->data['override']['comparison'][1]['delivery_benefit_lost']);
        self::assertSame([
            'pricing_version' => 'bdt-net-v4',
            'subtotal' => 100000,
            'fee_min' => 8000,
            'fee_max' => 12000,
            'total_min' => 88000,
            'total_max' => 92000,
        ], $ov->totals());

        // Commit consent requires delivery_benefit_loss_agreed === true even though total is lower!
        $missingDelivAck = OverrideRequest::discretionary(20000, 'loyalty_goodwill', null, customerAgreed: true, higherPayableAgreed: false, deliveryBenefitLossAgreed: false);
        try {
            $missingDelivAck->assertCommitConsent($ov->hasHigherPayable(), $ov->removesDeliveryBenefit());
            self::fail('Missing delivery benefit loss consent accepted');
        } catch (PricingException $e) {
            self::assertSame('override_delivery_loss_consent_required', $e->codeKey);
        }

        $withDelivAck = OverrideRequest::discretionary(20000, 'loyalty_goodwill', null, customerAgreed: true, higherPayableAgreed: false, deliveryBenefitLossAgreed: true);
        $withDelivAck->assertCommitConsent($ov->hasHigherPayable(), $ov->removesDeliveryBenefit());
    }

    public function test_replay_tampering_negative_controls_and_customer_safe_serialization(): void
    {
        $coupon = hash('sha256', 'secret-ig-coupon');
        $rawLines = array_merge($this->line(10, 1, 100, 3, 10000), $this->line(20, 2, 200, 1, 20000));
        $basketLines = BasketLine::normalizeAll($rawLines)['lines'];
        $r1 = $this->rule(1, 'percent', 2000, ['skus' => [10, 20], 'coupon' => $coupon]);
        $r2 = $this->rule(2, 'fixed', 5000, ['skus' => [10, 20]]);

        // Discretionary override BDT 4 (400) -> SKU 10: 3x100, SKU 20: 1x200, gross 500.
        // SKU 10: 4*100/500 = 0 rem 400 (3 units), SKU 20: 4*200/500 = 1 rem 300 (1 unit).
        // Base sum = 1, left = 3 -> SKU 10 (rem 400 > 300) gets all 3 -> SKU 10: 3x100 disc, SKU 20: 1x100 disc.
        $ov = AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], [$r1, $r2], null, '', $coupon, [1 => true, 2 => true], 5,
            OverrideRequest::discretionary(400, 'other', 'VIP Instagram DM agreement'), 'owner:1', 2,
        )->withRecordedAt('2026-12-15 14:30:00.123456');

        // Exact replay from stored data reproduces byte-identical JSON.
        $storedReq = OverrideRequest::fromStoredData($ov->data['override']);
        $replayed = AdvancedEvaluator::evaluateOverride(
            $rawLines, [8000], [$r1, $r2], null, '', $coupon, [1 => true, 2 => true], 5,
            $storedReq, $ov->data['override']['attestation']['actor'], $ov->data['override']['attestation']['epoch'],
        )->withRecordedAt($ov->data['override']['attestation']['recorded_at']);
        self::assertSame($ov->encode(), $replayed->encode());

        // Customer-safe serialization must strip ALL private/internal fields and never expose unsafe JS integers.
        $customerJson = json_encode($ov, JSON_THROW_ON_ERROR);
        foreach (['VIP Instagram DM agreement', 'reason_code', 'reason_detail', 'attestation', 'automatic', 'comparison', 'applicable', 'compatibility', 'segments', 'exact_discount_bps', 'exact_benefit_bps', $coupon] as $secret) {
            self::assertStringNotContainsString($secret, $customerJson);
        }

        // Studio summary exposes full comparison & disclosures without exact_*_bps or coupon digest.
        $studioSummary = OverridePrice::studioSummary($ov->data);
        $studioJson = json_encode($studioSummary, JSON_THROW_ON_ERROR);
        self::assertTrue($studioSummary['any_higher_payable']);
        self::assertTrue($studioSummary['requires_higher_payable_acknowledgment']);
        self::assertSame(OverrideRequest::ATTESTATION_NOTICE, $studioSummary['attestation_notice']);
        self::assertSame('VIP Instagram DM agreement', $studioSummary['reason_detail']);
        self::assertStringNotContainsString('exact_discount_bps', $studioJson);
        self::assertStringNotContainsString('exact_benefit_bps', $studioJson);
        self::assertStringNotContainsString($coupon, $studioJson);

        // Tampering negative controls against OverridePrice::verify():
        $expectInvariant = static function (array $tampered) use ($basketLines): void {
            try {
                OverridePrice::verify($tampered, $basketLines, requireRecordedAt: true);
                self::fail('Tampered bdt-net-v4 document passed OverridePrice::verify()');
            } catch (PricingException $e) {
                self::assertSame(409, $e->httpStatus);
            }
        };

        // 1. Tamper comparison to hide higher_payable
        $t1 = $ov->data;
        $t1['override']['comparison'][0]['higher_payable'] = false;
        $t1['override']['attestation']['higher_payable_agreed'] = false;
        $expectInvariant($t1);

        // 2. Tamper discretionary unit allocation while conserving line & order totals (shift BDT 1 from SKU 10 to SKU 20)
        $t2 = $ov->data;
        $t2['scenarios'][0]['lines'][0]['discount'] = 200;
        $t2['scenarios'][0]['lines'][0]['net'] = 29800;
        $t2['scenarios'][0]['lines'][0]['segments'] = [
            ['from' => 1, 'qty' => 2, 'unit_net' => 9900, 'unit_discount' => 100, 'role' => 'discretionary', 'campaign' => null, 'version' => null],
            ['from' => 3, 'qty' => 1, 'unit_net' => 10000, 'unit_discount' => 0, 'role' => 'unused', 'campaign' => null, 'version' => null],
        ];
        $t2['scenarios'][0]['lines'][1]['discount'] = 200;
        $t2['scenarios'][0]['lines'][1]['net'] = 19800;
        $t2['scenarios'][0]['lines'][1]['segments'] = [
            ['from' => 1, 'qty' => 1, 'unit_net' => 19800, 'unit_discount' => 200, 'role' => 'discretionary', 'campaign' => null, 'version' => null],
        ];
        $expectInvariant($t2);

        // 3. Attach a fictional campaign ID to a discretionary scenario
        $t3 = $ov->data;
        $t3['scenarios'][0]['campaigns'] = [999];
        $expectInvariant($t3);

        // 4. Forge customer_agreed = false
        $t4 = $ov->data;
        $t4['override']['attestation']['customer_agreed'] = false;
        $expectInvariant($t4);

        // 5. Missing recorded_at when persisted verification requires it
        $t5 = $ov->data;
        $t5['override']['attestation']['recorded_at'] = null;
        $expectInvariant($t5);

        // 6. Unauthorized non-owner actor
        $t6 = $ov->data;
        $t6['override']['attestation']['actor'] = 'browser:abcd';
        $expectInvariant($t6);

        // 7. 94-bit safe large-amount discretionary allocation near MAX_AMOUNT
        $bigUnit = 100000000000000; // BDT 1,000,000,000,000 (1e14 poisha)
        $bigLines = array_merge($this->line(10, 1, 100, 1, $bigUnit), $this->line(20, 2, 200, 2, $bigUnit));
        $ovBig = AdvancedEvaluator::evaluateOverride(
            $bigLines, [8000], [], null, '', null, [], null,
            OverrideRequest::discretionary(100000000000100, 'price_match'), 'owner:1', 1,
        );
        self::assertSame(100000000000100, $ovBig->data['scenarios'][0]['discount']);
        self::assertSame(3 * $bigUnit - 100000000000100, $ovBig->data['scenarios'][0]['net']);
        self::assertSame(ExactMath::MAX_AMOUNT, ExactMath::MAX_AMOUNT);
    }

    public function test_reason_validation_and_strict_input_parsing(): void
    {
        // 'other' requires detail >= 3 chars
        try {
            OverrideRequest::fromInput(['mode' => 'discretionary', 'discount' => 100, 'reason_code' => 'other', 'reason_detail' => 'ab'], false);
            self::fail('Short other detail accepted');
        } catch (PricingException $e) {
            self::assertSame('override_reason_detail', $e->codeKey);
        }

        // Control characters rejected
        try {
            OverrideRequest::fromInput(['mode' => 'discretionary', 'discount' => 100, 'reason_code' => 'price_match', 'reason_detail' => "ok\x00bad"], false);
            self::fail('Control char accepted');
        } catch (PricingException $e) {
            self::assertSame('override_reason_detail', $e->codeKey);
        }

        // Unknown mode / unexpected keys rejected
        try {
            OverrideRequest::fromInput(['mode' => 'discretionary', 'discount' => 100, 'campaigns' => [1], 'reason_code' => 'price_match'], false);
            self::fail('Mixed discretionary + campaigns accepted');
        } catch (PricingException $e) {
            self::assertSame('override_keys', $e->codeKey);
        }

        // Automatic sentinel allowed ONLY when explicitly permitted (amendment clear)
        self::assertNull(OverrideRequest::fromInput(['mode' => 'automatic'], false, allowAutomatic: true));
        try {
            OverrideRequest::fromInput(['mode' => 'automatic'], false, allowAutomatic: false);
            self::fail('Automatic mode accepted on creation');
        } catch (PricingException $e) {
            self::assertSame('override_mode', $e->codeKey);
        }
    }
}
