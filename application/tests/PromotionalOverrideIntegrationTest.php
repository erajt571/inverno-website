<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Finance\RedxBook;
use App\Finance\Settlement;
use App\Finance\SettlementQueue;
use App\Identity\GuestSecret;
use App\Inventory\Inventory;
use App\Models\User;
use App\Orders\Channel;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\Requote;
use App\Orders\Zone;
use App\Pricing\Advanced\AdvancedEvaluator;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\OverrideRequest;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;

/**
 * Checkpoint 2 — End-to-end transactional, SQL trigger, D4 financial, concurrency, rollback,
 * retry, Studio HTTP, and customer-safe projection verification for P4E2B1 (all 20 mandatory areas).
 *
 * Every expected monetary value and unit allocation is computed independently from first principles.
 */
final class PromotionalOverrideIntegrationTest extends OrderTestCase
{
    /** @var list<int> */
    private array $campaigns = [];

    /** @var array<string,string> */
    private array $shopJar = [];

    private string $shopToken = '';

    private bool $advancedFlag = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->advancedFlag = true;
        config([
            'commerce.advanced_promotions' => true,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
            'app.index_shop' => true,
        ]);
    }

    public function refreshApplication(): void
    {
        parent::refreshApplication();
        if (isset($this->copy)) {
            config([
                'commerce.advanced_promotions' => $this->advancedFlag,
                'commerce.key' => 'base64:'.base64_encode($this->copy),
                'commerce.enabled' => true,
                'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
                'app.index_shop' => true,
            ]);
        }
    }

    protected function tearDown(): void
    {
        try {
            config(['commerce.advanced_promotions' => true]);
            if (DB::table('offer_compatibilities')->exists()) {
                Offers::setCompatibility($this->manual, random_bytes(32), []);
            }
            foreach ($this->campaigns as $cid) {
                $head = DB::table('offer_versions')->where('campaign', $cid)->orderByDesc('version')->first();
                if ($head && $head->state !== 'ended') {
                    Offers::changeAdvanced($this->manual, random_bytes(32), [
                        'action' => 'end',
                        'campaign' => (int) $head->campaign,
                        'version' => (int) $head->version,
                    ]);
                }
            }
        } finally {
            $this->campaigns = [];
            config(['commerce.advanced_promotions' => false, 'commerce.enabled' => false]);
            parent::tearDown();
        }
    }

    /**
     * @param  array<string,mixed>  $rule
     * @param  list<array{sku:int,quantity:int}>  $sampleItems
     * @return array<string,mixed>
     */
    private function publishAdvanced(array $rule, array $sampleItems, ?int $limit = null): array
    {
        $draft = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'draft', 'rule' => $rule, 'capacity' => $limit]);
        $this->campaigns[] = $draft['campaign'];
        $sample = ['zone' => 'inside', 'items' => $sampleItems] + $draft;
        $review = Offers::preview($this->manual, $sample);

        return Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'publish',
            'reviewed' => true,
            'fingerprint' => $review['fingerprint'],
        ] + $sample);
    }

    /**
     * @param  array<string,mixed>  $rule
     * @param  list<array{sku:int,quantity:int}>  $sampleItems
     * @return array<string,mixed>
     */
    private function publishSimple(array $rule, array $sampleItems, ?int $limit = null): array
    {
        $draft = Offers::change($this->manual, random_bytes(32), ['action' => 'draft', 'rule' => $rule, 'capacity' => $limit]);
        $this->campaigns[] = $draft['campaign'];
        $sample = ['zone' => 'inside', 'items' => $sampleItems] + $draft;
        $review = Offers::preview($this->manual, $sample);

        return Offers::change($this->manual, random_bytes(32), [
            'action' => 'publish',
            'reviewed' => true,
            'fingerprint' => $review['fingerprint'],
        ] + $sample);
    }

    private function order(string $ref): object
    {
        return DB::table('orders')->where('reference', $ref)->sole();
    }

    /** @param array<string,mixed> $extra
     * @return array<string,mixed> */
    private function command(string $ref, string $action, array $extra = []): array
    {
        $order = $this->order($ref);
        $finance = Ledger::read($order)->studio()['version'];

        return ['reference' => $ref, 'action' => $action, 'revision' => $order->revision, 'version' => $order->version, 'finance' => $finance] + $extra;
    }

    /** @param array<string,mixed> $data
     * @return TestResponse<Response> */
    private function desk(string $task, array $data, ?string $key = null, string $zone = 'inside'): TestResponse
    {
        $key ??= bin2hex(random_bytes(32));

        return $this->visit('/desk/'.$task, json_encode(compact('data', 'key', 'zone'), JSON_THROW_ON_ERROR));
    }

    /** @return TestResponse<Response> */
    private function shop(string $path, ?string $bytes = null, string $origin = 'https://shop.inverno.test'): TestResponse
    {
        $response = $this->call($bytes === null ? 'GET' : 'POST', 'https://shop.inverno.test'.$path, [], $this->shopJar, [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_X_CSRF_TOKEN' => $this->shopToken,
            'HTTP_X_FORWARDED_FOR' => '198.51.100.'.random_int(1, 250),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => $bytes === null ? 'text/html' : 'application/json',
        ], $bytes);
        $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        foreach ($response->headers->getCookies() as $cookie) {
            $this->shopJar[$cookie->getName()] = (string) $cookie->getValue();
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $m)) {
            $this->shopToken = $m[1];
        }

        return $response;
    }

    /** @param array<string,mixed> $second */
    private function race(callable $winner, array $second, string $expected = '409'): void
    {
        $peer = new Process([PHP_BINARY, __DIR__.'/lifecycle-worker.php']);
        $peer->setInput(json_encode($second + ['advanced' => true], JSON_THROW_ON_ERROR));
        $mainConn = (int) DB::scalar('SELECT CONNECTION_ID()');
        $peerConn = 0;

        DB::listen(function (QueryExecuted $event) use ($peer, &$peerConn) {
            if ($peer->isStarted() || ! preg_match('/^insert into .(order_events|stock_events|financial_events). /', $event->sql)) {
                return;
            }
            $peer->start();
            self::assertTrue($peer->waitUntil(fn ($type, $out) => str_contains($out, ':')));
            $peerConn = (int) $peer->getOutput();
            $limit = microtime(true) + 5;
            do {
                usleep(10000);
                $waiting = DB::table('information_schema.PROCESSLIST')->where('ID', $peerConn)
                    ->where('INFO', 'like', '%users%for update%')->exists();
            } while (! $waiting && microtime(true) < $limit);
            self::assertTrue($waiting, 'Peer connection did not contend on users FOR UPDATE lock.');
        });

        try {
            $winner();
            self::assertTrue($peer->isStarted(), 'Race peer never started.');
            $peer->wait();
            self::assertSame(0, $peer->getExitCode(), $peer->getErrorOutput());
            self::assertNotSame($mainConn, $peerConn);
            self::assertSame($peerConn.':'.$expected, trim($peer->getOutput()));
        } finally {
            if ($peer->isRunning()) {
                $peer->stop(1);
            }
        }
    }

    /** @return array<string,mixed> */
    private function contact(): array
    {
        return [
            'name' => 'Fixture Guest',
            'phone' => '01700-000 000',
            'district' => 'Sample',
            'area' => 'Example',
            'address' => 'Test Lane',
            'note' => 'Private fixture',
        ];
    }

    // -------------------------------------------------------------------------
    // Scenarios 1, 2, 3: Automatic parity, valid alternative offers/stacks,
    // invalid/incompatible/expired/capacity/coupon rejections, and D2 snapshot entitlement.
    // -------------------------------------------------------------------------
    public function test_automatic_parity_alternative_offers_rejections_and_d2_snapshot_entitlement(): void
    {
        $skuA = $this->piece(120000, 10); // BDT 1200
        $skuB = $this->piece(80000, 10);  // BDT 800
        $items = [['sku' => $skuA, 'quantity' => 2], ['sku' => $skuB, 'quantity' => 1]]; // Gross = 320000 (BDT 3200)

        // C1: BOGO 80% on A -> 96000 off (automatic winner!)
        $c1 = $this->publishAdvanced([
            'name' => 'BOGO 80 on A',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$skuA]],
            'reward' => ['skus' => [$skuA]],
        ], $items);
        // C2: 15% off all -> 48000 off (non-best alternative)
        $c2 = $this->publishSimple([
            'name' => 'Seasonal 15%',
            'type' => 'percent',
            'value' => 1500,
        ], $items, 2);
        // C3: Free inside delivery 8000 (compatible with C2 only)
        $c3 = $this->publishSimple([
            'name' => 'Free Inside Delivery',
            'type' => 'delivery',
            'value' => 8000,
        ], $items);
        // C4: Private coupon 10%
        $c4 = $this->publishSimple([
            'name' => 'VIP Coupon 10%',
            'type' => 'percent',
            'value' => 1000,
            'coupon' => 'VIP-ONLY-10',
        ], $items);
        // C5: Capacity 1 (will be exhausted by another order)
        $c5 = $this->publishSimple([
            'name' => 'Cap-1 5%',
            'type' => 'percent',
            'value' => 500,
        ], $items, 1);

        Offers::setCompatibility($this->manual, random_bytes(32), [[$c2['campaign'], $c3['campaign']]]);

        // 1. Website and default Instagram automatic pricing parity (byte-identical pricing JSON & totals).
        $webQuote = $this->orders->quote($this->web, $items, Zone::Inside);
        $igAutoQuote = $this->orders->quote($this->manual, $items, Zone::Inside);
        self::assertSame('bdt-net-v3', $webQuote->terms['pricing_version']);
        self::assertSame($webQuote->price->encode(), $igAutoQuote->price->encode());
        self::assertSame($webQuote->terms, $igAutoQuote->terms);
        // Automatic winner is C1 (96000 off + 8000 fee => total 232000).
        self::assertSame(232000, $igAutoQuote->terms['total_max']);

        // 2. R2: Attempting to manually select a multi-campaign stack [C2, C3] is rejected (422),
        // while AUTOMATIC evaluation still selects compatible stacks cleanly!
        $this->denied(422, fn () => $this->orders->quote($this->manual, $items, Zone::Inside, '', [
            'mode' => 'alternative',
            'campaigns' => [$c3['campaign'], $c2['campaign']],
            'reason_code' => 'customer_request',
        ]));
        // Automatic on SKU B alone (C1 doesn't apply to B) STILL selects compatible stack [C2, C3]!
        $autoStackQuote = $this->orders->quote($this->manual, [['sku' => $skuB, 'quantity' => 1]], Zone::Inside);
        self::assertSame('bdt-net-v3', $autoStackQuote->terms['pricing_version']);
        self::assertSame([$c2['campaign'], $c3['campaign']], $autoStackQuote->price->selectedCampaigns(0));
        // 800 - 120 (15%) + 0 fee (free delivery) = 680 BDT (68000).
        self::assertSame(68000, $autoStackQuote->terms['total_max']);

        // Valid single-campaign non-best alternative [C2]:
        // C2 = 15% of 3200 = 480 BDT (48000): SKU A (1200*15%=180 each -> 1020 net each), SKU B (800*15%=120 -> 680 net).
        // Delivery = 0 off -> fee = 8000. Total = 272000 + 8000 = 280000 (> automatic 232000 => higher_payable = true!).
        $ovReq = [
            'mode' => 'alternative',
            'campaigns' => [$c2['campaign']],
            'reason_code' => 'customer_request',
            'reason_detail' => 'Customer requested seasonal 15% offer',
        ];
        $altQuote = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovReq);
        self::assertInstanceOf(OverridePrice::class, $altQuote->price);
        self::assertSame(OverridePrice::VERSION, $altQuote->terms['pricing_version']);
        self::assertSame(320000, $altQuote->terms['subtotal']);
        self::assertSame(8000, $altQuote->terms['fee_max']);
        self::assertSame(280000, $altQuote->terms['total_max']);
        self::assertTrue($altQuote->price->hasHigherPayable());
        self::assertFalse($altQuote->price->removesDeliveryBenefit());
        // Authoritative applicable set preserves ALL eligible non-coupon campaigns (never suppresses C1).
        $appIds = array_column($altQuote->price->data['applicable'], 'campaign');
        self::assertContains($c1['campaign'], $appIds);
        self::assertContains($c2['campaign'], $appIds);
        self::assertContains($c3['campaign'], $appIds);
        // Exact per-unit allocations verified independently.
        $propScen = $altQuote->price->data['scenarios'][0];
        self::assertSame([$c2['campaign']], $propScen['campaigns']);
        self::assertSame(48000, $propScen['discount']);
        self::assertSame(0, $propScen['delivery']);
        self::assertSame(272000, $propScen['net']);
        self::assertSame(204000, $propScen['lines'][0]['net']); // 2 * 102000
        self::assertSame(68000, $propScen['lines'][1]['net']);  // 1 * 68000
        // Comparison against automatic C1: delta = 280000 - 232000 = +48000.
        $comp0 = $altQuote->price->data['override']['comparison'][0];
        self::assertSame(232000, $comp0['automatic_total']);
        self::assertSame(280000, $comp0['proposed_total']);
        self::assertSame(48000, $comp0['payable_delta']);
        self::assertTrue($comp0['higher_payable']);

        // 5. Higher-payable commit without higher_payable_agreed = true MUST be rejected (422).
        $this->denied(422, fn () => $this->orders->submit(
            $this->manual,
            random_bytes(32),
            $this->body($altQuote, [
                'items' => $items,
                'override' => $ovReq + ['customer_agreed' => true, 'higher_payable_agreed' => false],
            ]),
            Zone::Inside,
        ));

        // Save pending with explicit higher_payable_agreed = true -> succeeds, zero stock hold, zero D2 usage!
        $pendingRef = $this->orders->submit(
            $this->manual,
            random_bytes(32),
            $this->body($altQuote, [
                'items' => $items,
                'override' => $ovReq + ['customer_agreed' => true, 'higher_payable_agreed' => true],
            ]),
            Zone::Inside,
        )->reference;
        self::assertSame(0, (int) DB::table('reservations')->whereIn('sku_id', [$skuA, $skuB])->sum('quantity'));
        $listing = array_column(Offers::listing(), null, 'campaign');
        self::assertSame(0, $listing[$c2['campaign']]['used']);
        self::assertSame(0, $listing[$c3['campaign']]['used']);

        // 3. Invalid, incompatible, coupon-ineligible, capacity-exhausted, and expired/paused rejections:
        // Unknown campaign -> 422
        $this->denied(422, fn () => $this->orders->quote($this->manual, $items, Zone::Inside, '', [
            'mode' => 'alternative', 'campaigns' => [9999], 'reason_code' => 'customer_request',
        ]));
        // Incompatible pair [C1, C2] -> 422
        $this->denied(422, fn () => $this->orders->quote($this->manual, $items, Zone::Inside, '', [
            'mode' => 'alternative', 'campaigns' => [$c1['campaign'], $c2['campaign']], 'reason_code' => 'customer_request',
        ]));
        // Missing coupon for C4 -> 422
        $this->denied(422, fn () => $this->orders->quote($this->manual, $items, Zone::Inside, '', [
            'mode' => 'alternative', 'campaigns' => [$c4['campaign']], 'reason_code' => 'customer_request',
        ]));
        // With valid coupon for C4 -> succeeds! (10% of 320000 = 32000 off, total = 288000 + 8000 = 296000)
        $c4Quote = $this->orders->quote($this->manual, $items, Zone::Inside, 'VIP-ONLY-10', [
            'mode' => 'alternative', 'campaigns' => [$c4['campaign']], 'reason_code' => 'customer_request',
        ]);
        self::assertSame(296000, $c4Quote->terms['total_max']);

        // Exhaust C5 (cap = 1) with a confirmed order, then verify C5 alternative fails with 409!
        $c5Quote = $this->orders->quote($this->manual, [['sku' => $skuB, 'quantity' => 1]], Zone::Inside, '', [
            'mode' => 'alternative', 'campaigns' => [$c5['campaign']], 'reason_code' => 'customer_request',
        ]);
        $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($c5Quote, [
                'items' => [['sku' => $skuB, 'quantity' => 1]],
                'override' => [
                    'mode' => 'alternative', 'campaigns' => [$c5['campaign']], 'reason_code' => 'customer_request',
                    'customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true,
                ],
            ]),
            Zone::Inside,
        );
        $this->denied(409, fn () => $this->orders->quote($this->manual, $items, Zone::Inside, '', [
            'mode' => 'alternative', 'campaigns' => [$c5['campaign']], 'reason_code' => 'customer_request',
        ]));

        // D2 Snapshot entitlement: pause C2 AFTER pendingRef was saved ->
        // 1) New quote selecting C2 is rejected (422),
        // 2) Existing pendingRef STILL confirms AND preserves its exact sealed override on contact edit!
        Offers::change($this->manual, random_bytes(32), ['action' => 'pause'] + $c2);
        $this->denied(422, fn () => $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovReq));

        $flow = new Lifecycle;
        // Contact edit on pendingRef BEFORE confirm emits bdt-net-v5 preserving sealed [C2] without silent repricing!
        $contactEdit = $this->command($pendingRef, 'edit', [
            'items' => $items,
            'contact' => ['note' => 'Updated note after pause'] + $this->contact(),
        ]);
        $editPrev = $flow->preview($this->manual, $contactEdit);
        self::assertSame('preserved_override', $editPrev['proposal']['pricing_basis']['mode']);
        self::assertSame(PreservedOverridePrice::VERSION, $editPrev['proposal']['terms']['pricing_version']);
        self::assertSame(280000, $editPrev['proposal']['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $contactEdit + [
            'agreed' => true, 'fingerprint' => $editPrev['proposal']['fingerprint'],
        ]);

        // Confirm pendingRef even though C2 is now paused -> succeeds under D2 snapshot entitlement!
        $flow->perform($this->manual, random_bytes(32), $this->command($pendingRef, 'confirm'));
        self::assertSame('confirmed', $this->order($pendingRef)->status);
        self::assertSame(280000, Ledger::read($this->order($pendingRef))->summary()['total']);
        $listingAfter = array_column(Offers::listing(), null, 'campaign');
        self::assertSame(1, $listingAfter[$c2['campaign']]['used']);
        self::assertSame(0, $listingAfter[$c3['campaign']]['used']);
    }

    // -------------------------------------------------------------------------
    // Scenarios 4, 5, 6: Discretionary allocations (unequal, ties, zero, full, bounds),
    // delivery benefit removal disclosure, unknown-zone two-scenario binding & changed-zone behavior.
    // -------------------------------------------------------------------------
    public function test_discretionary_allocations_delivery_loss_disclosure_and_zone_workflows(): void
    {
        $sku700 = $this->piece(70000, 10);
        $sku1000 = $this->piece(100000, 10);

        // Automatic Free Delivery (8000 inside, 12000 outside -> 12000 cap).
        $freeDeliv = $this->publishSimple([
            'name' => 'Auto Free Delivery',
            'type' => 'delivery',
            'value' => 12000,
        ], [['sku' => $sku1000, 'quantity' => 1]]);

        // 4a. Unequal prices (700 + 1000 = 1700), discount 100 BDT (10000) -> 41 BDT + 59 BDT.
        $unequal = [['sku' => $sku700, 'quantity' => 1], ['sku' => $sku1000, 'quantity' => 1]];
        $disc100 = ['mode' => 'discretionary', 'discount' => 10000, 'reason_code' => 'price_match'];
        $qUnequal = $this->orders->quote($this->manual, $unequal, Zone::Inside, '', $disc100);
        // Automatic had total = 170000 + 0 = 170000 (delivery benefit 8000).
        // Discretionary gives 10000 merch off, removes 8000 delivery benefit => total = 160000 + 8000 = 168000!
        // Lower total (-2000), YET removes_delivery_benefit = true!
        self::assertSame(168000, $qUnequal->terms['total_max']);
        self::assertFalse($qUnequal->price->hasHigherPayable());
        self::assertTrue($qUnequal->price->removesDeliveryBenefit());
        self::assertSame(4100, $qUnequal->price->data['scenarios'][0]['lines'][0]['discount']);
        self::assertSame(5900, $qUnequal->price->data['scenarios'][0]['lines'][1]['discount']);

        // 5. Missing delivery_benefit_loss_agreed rejected (422) even though proposed total is LOWER!
        $this->denied(422, fn () => $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qUnequal, [
                'items' => $unequal,
                'override' => $disc100 + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => false],
            ]),
            Zone::Inside,
        ));
        // With delivery_benefit_loss_agreed = true -> commits cleanly and replays!
        $refUnequal = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qUnequal, [
                'items' => $unequal,
                'override' => $disc100 + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true],
            ]),
            Zone::Inside,
        )->reference;
        self::assertSame(168000, Ledger::read($this->order($refUnequal))->summary()['total']);

        // 4b. Rounding ties (3 * 1000 = 3000, 100 off -> 34, 33, 33), zero discount (0), full discount (300000), invalid bounds.
        $threeEqual = [['sku' => $sku1000, 'quantity' => 3]];
        $qTies = $this->orders->quote($this->manual, $threeEqual, Zone::Inside, '', ['mode' => 'discretionary', 'discount' => 10000, 'reason_code' => 'loyalty_goodwill']);
        $segs = $qTies->price->data['scenarios'][0]['lines'][0]['segments'];
        self::assertCount(2, $segs);
        self::assertSame(['from' => 1, 'qty' => 1, 'unit_net' => 96600, 'unit_discount' => 3400, 'role' => 'discretionary', 'campaign' => null, 'version' => null], $segs[0]);
        self::assertSame(['from' => 2, 'qty' => 2, 'unit_net' => 96700, 'unit_discount' => 3300, 'role' => 'discretionary', 'campaign' => null, 'version' => null], $segs[1]);

        $qZero = $this->orders->quote($this->manual, [['sku' => $sku1000, 'quantity' => 1]], Zone::Inside, '', ['mode' => 'discretionary', 'discount' => 0, 'reason_code' => 'customer_request']);
        self::assertSame(108000, $qZero->terms['total_max']);
        self::assertTrue($qZero->price->hasHigherPayable()); // auto was 100000, proposed is 108000
        self::assertTrue($qZero->price->removesDeliveryBenefit());
        $refZero = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qZero, [
                'items' => [['sku' => $sku1000, 'quantity' => 1]],
                'override' => [
                    'mode' => 'discretionary', 'discount' => 0, 'reason_code' => 'customer_request',
                    'customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true,
                ],
            ]),
            Zone::Inside,
        )->reference;
        self::assertSame(108000, Ledger::read($this->order($refZero))->summary()['total']);

        $qFull = $this->orders->quote($this->manual, [['sku' => $sku1000, 'quantity' => 1]], Zone::Inside, '', ['mode' => 'discretionary', 'discount' => 100000, 'reason_code' => 'service_recovery']);
        self::assertSame(8000, $qFull->terms['total_max']); // 0 merch + 8000 fee
        $refFull = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qFull, [
                'items' => [['sku' => $sku1000, 'quantity' => 1]],
                'override' => [
                    'mode' => 'discretionary', 'discount' => 100000, 'reason_code' => 'service_recovery',
                    'customer_agreed' => true, 'delivery_benefit_loss_agreed' => true,
                ],
            ]),
            Zone::Inside,
        )->reference;
        self::assertSame(8000, Ledger::read($this->order($refFull))->summary()['total']);

        // Invalid bounds rejected with 422: negative, non-whole-taka, > gross.
        foreach ([-100, 50, 100100] as $bad) {
            $this->denied(422, fn () => $this->orders->quote($this->manual, [['sku' => $sku1000, 'quantity' => 1]], Zone::Inside, '', [
                'mode' => 'discretionary', 'discount' => $bad, 'reason_code' => 'price_match',
            ]));
        }

        // 6. Unknown-zone two-scenario binding, resolving Unknown -> Inside, and changed Inside -> Outside!
        $unkItems = [['sku' => $sku1000, 'quantity' => 1]];
        $ovUnk = ['mode' => 'discretionary', 'discount' => 15000, 'reason_code' => 'loyalty_goodwill'];
        $qUnk = $this->orders->quote($this->manual, $unkItems, Zone::Unknown, '', $ovUnk);
        // Inside: 1000-150+80 = 930 BDT (93000); Outside: 1000-150+120 = 970 BDT (97000).
        self::assertSame(93000, $qUnk->terms['total_min']);
        self::assertSame(97000, $qUnk->terms['total_max']);
        self::assertCount(2, $qUnk->price->data['scenarios']);
        self::assertCount(2, $qUnk->price->data['override']['comparison']);

        // Direct confirmation on Zone::Unknown fails closed (409).
        $this->denied(409, fn () => $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qUnk, ['items' => $unkItems, 'override' => $ovUnk + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true]]),
            Zone::Unknown,
        ));

        // Pending save on Zone::Unknown binds both scenarios cleanly!
        $unkRef = $this->orders->submit(
            $this->manual,
            random_bytes(32),
            $this->body($qUnk, ['items' => $unkItems, 'override' => $ovUnk + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true]]),
            Zone::Unknown,
        )->reference;

        // Resolving Unknown -> Inside preserves exact sealed discretionary override!
        $flow = new Lifecycle;
        $resolve = $this->command($unkRef, 'edit', ['items' => $unkItems, 'zone' => 'inside']);
        $resolvePrev = $flow->preview($this->manual, $resolve);
        self::assertSame('preserved_override', $resolvePrev['proposal']['pricing_basis']['mode']);
        self::assertSame(93000, $resolvePrev['proposal']['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $resolve + ['agreed' => true, 'fingerprint' => $resolvePrev['proposal']['fingerprint']]);

        // Changing Inside -> Outside on existing discretionary override WITHOUT explicit new override or reprice fails closed (409)!
        $changeZone = $this->command($unkRef, 'edit', ['items' => $unkItems, 'zone' => 'outside']);
        $this->denied(409, fn () => $flow->preview($this->manual, $changeZone));

        // Explicit new override for Outside zone succeeds with renewed agreement!
        $changeZoneOv = $this->command($unkRef, 'edit', [
            'items' => $unkItems,
            'zone' => 'outside',
            'override' => $ovUnk,
        ]);
        $czPrev = $flow->preview($this->manual, $changeZoneOv);
        self::assertSame(97000, $czPrev['proposal']['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), [
            'agreed' => true,
            'fingerprint' => $czPrev['proposal']['fingerprint'],
            'override' => $ovUnk + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true],
        ] + $changeZoneOv);
        self::assertSame(97000, Ledger::read($this->order($unkRef))->summary()['total']);

        // Delivery-offer alternative when one unknown-zone fee is 0 requires zone resolution (422).
        DB::table('order_policy')->where('id', 1)->update(['inside' => 0, 'outside' => 12000]);
        $this->denied(422, fn () => $this->orders->quote($this->manual, $unkItems, Zone::Unknown, '', [
            'mode' => 'alternative', 'campaigns' => [$freeDeliv['campaign']], 'reason_code' => 'customer_request',
        ]));
        // Resolved to Outside (fee = 12000 > 0) -> succeeds!
        $qDelivOutside = $this->orders->quote($this->manual, $unkItems, Zone::Outside, '', [
            'mode' => 'alternative', 'campaigns' => [$freeDeliv['campaign']], 'reason_code' => 'customer_request',
        ]);
        self::assertSame(100000, $qDelivOutside->terms['total_max']);
    }

    // -------------------------------------------------------------------------
    // Scenarios 7, 8, 9, 10: Authorization/website/epoch/gate/consent rejection,
    // stale proposal rejection (price/stock/campaign/order/finance/tamper),
    // pending/direct/amendments (pending/confirmed/packed/dispatched),
    // unaffected allocation preservation vs no silent discretionary propagation.
    // -------------------------------------------------------------------------
    public function test_authorization_stale_proposals_amendments_and_preservation_guards(): void
    {
        $skuA = $this->piece(120000, 8);
        $skuB = $this->piece(60000, 8);
        $itemsA = [['sku' => $skuA, 'quantity' => 1]];

        $c1 = $this->publishSimple(['name' => 'A 20%', 'type' => 'percent', 'value' => 2000, 'skus' => [$skuA]], $itemsA);
        $c2 = $this->publishSimple(['name' => 'A 10%', 'type' => 'percent', 'value' => 1000, 'skus' => [$skuA]], $itemsA);

        // 7a. Website-origin quote & submit with override rejected (403).
        $ovDisc = ['mode' => 'discretionary', 'discount' => 10000, 'reason_code' => 'loyalty_goodwill'];
        $this->denied(403, fn () => $this->orders->quote($this->web, $itemsA, Zone::Inside, '', $ovDisc));
        $webQuote = $this->orders->quote($this->web, $itemsA, Zone::Inside);
        $this->denied(403, fn () => $this->orders->submit(
            $this->web,
            random_bytes(32),
            $this->body($webQuote, ['items' => $itemsA, 'override' => $ovDisc + ['customer_agreed' => true]]),
            Zone::Inside,
        ));

        // 7b. Website-origin order accessed by owner in Studio CANNOT receive promotional override (403).
        $webRef = $this->orders->submit($this->web, random_bytes(32), $this->body($webQuote, ['items' => $itemsA]), Zone::Inside)->reference;
        $flow = new Lifecycle;
        $this->denied(403, fn () => $flow->preview($this->manual, $this->command($webRef, 'edit', [
            'items' => $itemsA, 'override' => $ovDisc,
        ])));

        // 7c. Disabled gate rejects overrides (403).
        config(['commerce.advanced_promotions' => false]);
        try {
            $this->denied(403, fn () => $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovDisc));
        } finally {
            config(['commerce.advanced_promotions' => true]);
        }

        // 7d. Forged consent (customer_agreed: false) rejected (422).
        $qA = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovDisc);
        $this->denied(422, fn () => $this->orders->submit(
            $this->manual,
            random_bytes(32),
            $this->body($qA, ['items' => $itemsA, 'override' => $ovDisc + ['customer_agreed' => false, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        ));

        // 8a. Tampering with override discount/reason while reusing preview fingerprint -> Requote (409).
        try {
            $this->orders->submit(
                $this->manual,
                random_bytes(32),
                $this->body($qA, [
                    'items' => $itemsA,
                    'override' => ['mode' => 'discretionary', 'discount' => 20000, 'reason_code' => 'loyalty_goodwill', 'customer_agreed' => true, 'higher_payable_agreed' => true],
                ]),
                Zone::Inside,
            );
            self::fail('Tampered override discount accepted stale fingerprint');
        } catch (Requote $e) {
            self::assertSame(108000, $e->current->terms['total_max']);
        }

        // 8b. Stale proposal after SKU edition price change -> Requote (409).
        $skuPriceTest = $this->piece(90000, 5);
        $qPrice = $this->orders->quote($this->manual, [['sku' => $skuPriceTest, 'quantity' => 1]], Zone::Inside, '', $ovDisc);
        $prodPriceId = (int) DB::table('skus')->where('id', $skuPriceTest)->value('product_id');
        $this->publish($prodPriceId, 95000);
        try {
            $this->orders->submit(
                $this->manual,
                random_bytes(32),
                $this->body($qPrice, ['items' => [['sku' => $skuPriceTest, 'quantity' => 1]], 'override' => $ovDisc + ['customer_agreed' => true]]),
                Zone::Inside,
            );
            self::fail('Stale price quote accepted');
        } catch (Requote $e) {
            self::assertSame(93000, $e->current->terms['total_max']); // 950 - 100 + 80 = 930
        }

        // 8c. Stale proposal after campaign change -> Requote (409).
        $qCamp = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovDisc);
        $c3 = $this->publishSimple(['name' => 'A 25%', 'type' => 'percent', 'value' => 2500, 'skus' => [$skuA]], $itemsA);
        try {
            $this->orders->submit(
                $this->manual,
                random_bytes(32),
                $this->body($qCamp, ['items' => $itemsA, 'override' => $ovDisc + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
                Zone::Inside,
            );
            self::fail('Stale campaign quote accepted');
        } catch (Requote) {
            // Expected because automatic baseline / applicable set changed.
        }
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $c3);

        // 8d. Stale proposal after stock shortage -> 409.
        $skuLow = $this->piece(50000, 1);
        $qLow = $this->orders->quote($this->manual, [['sku' => $skuLow, 'quantity' => 1]], Zone::Inside, '', $ovDisc);
        $lowProd = (int) DB::table('skus')->where('id', $skuLow)->value('product_id');
        $lowProdRev = (int) DB::table('products')->where('id', $lowProd)->value('revision');
        $lowBal = Inventory::balances([$skuLow])[$skuLow];
        (new Inventory)->record(User::query()->findOrFail(1), 1, random_bytes(32), [
            'action' => 'correct', 'sku' => $skuLow, 'product' => $lowProd,
            'product_revision' => $lowProdRev, 'revision' => $lowBal->revision, 'quantity' => 0, 'note' => 'damaged',
        ]);
        $this->denied(409, fn () => $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qLow, ['items' => [['sku' => $skuLow, 'quantity' => 1]], 'override' => $ovDisc + ['customer_agreed' => true]]),
            Zone::Inside,
        ));

        // 9 & 10. Create confirmed order with alternative C2 (10% off A -> 108000 + 8000 = 116000; auto was C1 20% = 104000).
        $ovAltC2 = ['mode' => 'alternative', 'campaigns' => [$c2['campaign']], 'reason_code' => 'customer_request'];
        $qAlt = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovAltC2);
        $altRef = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qAlt, ['items' => $itemsA, 'override' => $ovAltC2 + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        self::assertSame(116000, Ledger::read($this->order($altRef))->summary()['total']);

        // 10a. Adding unrelated SKU B to alternative C2 preserves SKU A's C2 allocation & prices SKU B at gross!
        $itemsAB = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 1]];
        $addUnrelated = $this->command($altRef, 'edit', ['items' => $itemsAB]);
        $addPrev = $flow->preview($this->manual, $addUnrelated);
        self::assertSame('preserved_override_winners', $addPrev['proposal']['pricing_basis']['mode']);
        self::assertTrue($addPrev['proposal']['pricing_basis']['explicit_reprice_available']);
        self::assertSame([$c2['campaign']], $addPrev['proposal']['pricing_basis']['preserved_campaigns']);
        self::assertSame([$skuB], $addPrev['proposal']['pricing_basis']['unpriced_added_skus']);
        // 108000 (A at 10% off) + 60000 (B at gross) + 8000 fee = 176000!
        self::assertSame(176000, $addPrev['proposal']['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $addUnrelated + [
            'agreed' => true, 'fingerprint' => $addPrev['proposal']['fingerprint'],
        ]);
        self::assertSame(176000, Ledger::read($this->order($altRef))->summary()['total']);

        // 9. Pack -> edit on packed transitions packed -> confirmed, and can switch to discretionary override!
        $flow->perform($this->manual, random_bytes(32), $this->command($altRef, 'pack', ['checked' => true]));
        self::assertSame('packed', $this->order($altRef)->status);

        $discSwitch = ['mode' => 'discretionary', 'discount' => 30000, 'reason_code' => 'bundle_adjustment'];
        $packedEdit = $this->command($altRef, 'edit', ['items' => $itemsAB, 'override' => $discSwitch]);
        $packedPrev = $flow->preview($this->manual, $packedEdit);
        // Gross = 180000, disc = 30000 -> net = 150000 + 8000 = 158000.
        self::assertSame(158000, $packedPrev['proposal']['terms']['total_max']);

        // 8e. Record a financial receipt BEFORE committing packedEdit -> stale finance version rejected (409)!
        $flow->perform($this->manual, random_bytes(32), $this->command($altRef, 'receipt', [
            'amount' => 50000, 'method' => 'bkash', 'proof' => 'TX-1', 'verified' => true,
        ]));
        $this->denied(409, fn () => $flow->perform($this->manual, random_bytes(32), [
            'agreed' => true,
            'fingerprint' => $packedPrev['proposal']['fingerprint'],
            'override' => $discSwitch + ['customer_agreed' => true],
        ] + $packedEdit));

        // Fresh preview with updated finance version commits cleanly (`packed -> confirmed`)!
        $packedEditFresh = $this->command($altRef, 'edit', ['items' => $itemsAB, 'override' => $discSwitch]);
        $packedPrevFresh = $flow->preview($this->manual, $packedEditFresh);
        $flow->perform($this->manual, random_bytes(32), [
            'agreed' => true,
            'fingerprint' => $packedPrevFresh['proposal']['fingerprint'],
            'override' => $discSwitch + ['customer_agreed' => true],
        ] + $packedEditFresh);
        self::assertSame('confirmed', $this->order($altRef)->status);
        self::assertSame(158000, Ledger::read($this->order($altRef))->summary()['total']);

        // 10b. Adding a unit to a DISCRETIONARY order MUST FAIL CLOSED (409) — never silently propagate discretionary discount!
        $itemsABMore = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 2]];
        $this->denied(409, fn () => $flow->preview($this->manual, $this->command($altRef, 'edit', ['items' => $itemsABMore])));

        // Explicit clearing via override: {mode: 'automatic'} returns cleanly to live automatic pricing (C1 = 20% off A = 24000 off; total = 216000 + 8000 = 224000)!
        $clearEdit = $this->command($altRef, 'edit', ['items' => $itemsABMore, 'override' => ['mode' => 'automatic']]);
        $clearPrev = $flow->preview($this->manual, $clearEdit);
        self::assertSame('live_reprice', $clearPrev['proposal']['pricing_basis']['mode']);
        self::assertSame('automatic', $clearPrev['proposal']['selection_mode']);
        self::assertNull($clearPrev['proposal']['override']);
        self::assertSame(224000, $clearPrev['proposal']['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $clearEdit + [
            'agreed' => true, 'fingerprint' => $clearPrev['proposal']['fingerprint'],
        ]);
        self::assertSame(224000, Ledger::read($this->order($altRef))->summary()['total']);

        // 7e. Revoked owner epoch rejects both preview & mutation (401/403).
        $staleQuote = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovDisc);
        DB::table('users')->where('id', 1)->increment('epoch');
        try {
            $this->denied(403, fn () => $this->orders->submit(
                $this->manual,
                random_bytes(32),
                $this->body($staleQuote, ['items' => $itemsA, 'override' => $ovDisc + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
                Zone::Inside,
            ));
        } finally {
            DB::table('users')->where('id', 1)->update(['epoch' => 1]);
        }

        // Post-dispatch edit rejected (409).
        $flow->perform($this->manual, random_bytes(32), $this->command($altRef, 'pack', ['checked' => true]));
        $flow->perform($this->manual, random_bytes(32), $this->command($altRef, 'dispatch', ['tracking' => 'REDX-1', 'handed_over' => true]));
        $this->denied(409, fn () => $flow->preview($this->manual, $this->command($altRef, 'edit', ['items' => $itemsABMore, 'override' => $ovDisc])));
    }

    // -------------------------------------------------------------------------
    // Scenario 11: MariaDB SEAL_V4 and PHP Agreement::replay() tampering negative controls,
    // plus simple-only null compatibility historical replay stability.
    // -------------------------------------------------------------------------
    public function test_sql_and_php_tampering_negative_controls_and_null_compat_historical_replay(): void
    {
        $sku = $this->piece(100000, 10);
        $items = [['sku' => $sku, 'quantity' => 3]]; // Gross 300000

        // Create offers AND two fresh offer_compatibilities snapshots (so latest - 1 is strictly stale).
        $c1 = $this->publishSimple(['name' => 'Free Deliv', 'type' => 'delivery', 'value' => 8000], $items);
        $c2 = $this->publishSimple(['name' => '10% Off', 'type' => 'percent', 'value' => 1000], $items);
        $compat1 = Offers::setCompatibility($this->manual, random_bytes(32), [[$c1['campaign'], $c2['campaign']]])['version'];
        $compat2 = Offers::setCompatibility($this->manual, random_bytes(32), [[$c1['campaign'], $c2['campaign']]])['version'];
        self::assertSame($compat1 + 1, $compat2);

        // Create a valid v4 alternative order anchored to latest compat version to use as a canonical template for SQL tampering.
        $ovAlt = ['mode' => 'alternative', 'campaigns' => [$c2['campaign']], 'reason_code' => 'customer_request'];
        $qAlt = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovAlt);
        $validRef = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qAlt, ['items' => $items, 'override' => $ovAlt + ['customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $validRev = DB::table('order_revisions')->where('order_id', $this->order($validRef)->id)->where('revision', 1)->sole();
        $validDoc = json_decode($validRev->pricing, true, flags: JSON_THROW_ON_ERROR);
        $validLines = DB::table('order_lines')->where('revision_id', $validRev->id)->get()->map(fn ($r) => (array) $r)->all();

        // Also create a valid discretionary order (3 * 100000, 10000 off => 3400, 3300, 3300) for discretionary tampering & replay tests.
        $disc100 = ['mode' => 'discretionary', 'discount' => 10000, 'reason_code' => 'loyalty_goodwill'];
        $qDisc3 = $this->orders->quote($this->manual, $items, Zone::Inside, '', $disc100);
        $discRef = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qDisc3, ['items' => $items, 'override' => $disc100 + ['customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $discRev = DB::table('order_revisions')->where('order_id', $this->order($discRef)->id)->where('revision', 1)->sole();
        $discDoc = json_decode($discRev->pricing, true, flags: JSON_THROW_ON_ERROR);
        $discLines = DB::table('order_lines')->where('revision_id', $discRev->id)->get()->map(fn ($r) => (array) $r)->all();

        $editionId = (int) $validLines[0]['edition_id'];
        $productName = (string) $validLines[0]['name'];

        // Helper that attempts a direct SQL insert of a tampered bdt-net-v4 order_revisions + order_lines + order_seals
        // inside a real uncommitted 'order.pending' operation transaction and asserts MariaDB SEAL_V4 rejects it!
        $assertSqlRejects = function (string $source, array $doc, string $expectedError, ?string $agreedAtOverride = null) use ($sku, $editionId, $productName): void {
            DB::beginTransaction();
            try {
                $opId = hash('sha256', random_bytes(32));
                DB::table('operations')->insert([
                    'id' => $opId, 'request_digest' => hash('sha256', 'tamper'), 'action' => 'order.pending', 'result' => null,
                ]);
                $recordedAt = $agreedAtOverride ?? (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
                if ($agreedAtOverride === null && isset($doc['override']['attestation']['recorded_at']) && is_string($doc['override']['attestation']['recorded_at'])) {
                    $doc['override']['attestation']['recorded_at'] = $recordedAt;
                }
                $scen0 = $doc['scenarios'][0];
                $oid = DB::table('orders')->insertGetId([
                    'reference' => bin2hex(random_bytes(16)), 'source' => $source, 'status' => 'building', 'revision' => null,
                    'duplicate_key' => hash('sha256', random_bytes(16)), 'possible_duplicate' => false,
                ]);
                $rid = DB::table('order_revisions')->insertGetId([
                    'order_id' => $oid, 'revision' => 1, 'operation_id' => $opId, 'fingerprint' => hash('sha256', 'fp'),
                    'policy_version' => 1, 'terms' => 'Test terms', 'pricing_version' => OverridePrice::VERSION,
                    'contact' => Crypt::encryptString(json_encode($this->contact(), JSON_THROW_ON_ERROR)),
                    'phone_index' => hash('sha256', 'p'), 'zone' => 'inside', 'delivery_agreed' => 1,
                    'subtotal' => 300000, 'fee_min' => $scen0['fee'], 'fee_max' => $scen0['fee'],
                    'total_min' => $scen0['total'], 'total_max' => $scen0['total'],
                    'pricing' => json_encode($doc, JSON_THROW_ON_ERROR),
                    'agreed_at' => $recordedAt,
                ]);
                DB::table('order_lines')->insert([
                    'revision_id' => $rid, 'sku_id' => $sku, 'edition_id' => $editionId, 'name' => $productName,
                    'kind' => 'single', 'colour' => null, 'size' => null, 'quantity' => 3, 'unit_price' => 100000, 'line_total' => 300000,
                ]);
                DB::table('order_seals')->insert(['order_id' => $oid, 'revision' => 1, 'line_count' => 1]);
                self::fail("MariaDB SEAL_V4 accepted tampered bdt-net-v4 document (expected: {$expectedError}).");
            } catch (QueryException $e) {
                self::assertStringContainsString($expectedError, $e->getMessage());
            } finally {
                DB::rollBack();
            }
        };

        // 11a. Website-origin bdt-net-v4 rejected by MariaDB SEAL_V4.
        $assertSqlRejects('website', $validDoc, 'Instagram orders only');

        // 11b. Null compatibility.version when offer_compatibilities snapshot exists on rev 1 -> rejected by SQL!
        $nullCompatTamper = $validDoc;
        $nullCompatTamper['compatibility'] = ['version' => null, 'pairs' => []];
        $assertSqlRejects('instagram', $nullCompatTamper, 'Missing offer compatibility anchor');

        // 11c. Stale compatibility.version ($compat1 instead of latest $compat2) on rev 1 -> rejected by SQL!
        $staleCompatTamper = $validDoc;
        $staleCompatTamper['compatibility']['version'] = $compat1;
        $assertSqlRejects('instagram', $staleCompatTamper, 'Stale initial compatibility snapshot');

        // 11d. Suppressed compatibility pairs -> rejected by SQL!
        $suppressedPairs = $validDoc;
        $suppressedPairs['compatibility']['pairs'] = [];
        $assertSqlRejects('instagram', $suppressedPairs, 'Incomplete compatibility pairs');

        // 11e. Forged customer_agreed: false -> rejected by SQL!
        $forgedConsent = $validDoc;
        $forgedConsent['override']['attestation']['customer_agreed'] = false;
        $assertSqlRejects('instagram', $forgedConsent, 'Invalid override attestation');

        // 11f. Stale owner epoch -> rejected by SQL!
        $staleEpoch = $validDoc;
        $staleEpoch['override']['attestation']['epoch'] = 999;
        $assertSqlRejects('instagram', $staleEpoch, 'Unauthorized override operation');

        // 11g. Mismatched server timestamp -> rejected by SQL!
        $badTime = $validDoc;
        $badTime['override']['attestation']['recorded_at'] = '2026-01-01 00:00:00.000000';
        $assertSqlRejects('instagram', $badTime, 'Invalid override attestation timestamp', '2026-12-15 12:00:00.000000');

        // 11h. Concealed higher_payable -> rejected by SQL!
        $concealHigher = $validDoc;
        $concealHigher['override']['attestation']['higher_payable_agreed'] = false;
        $assertSqlRejects('instagram', $concealHigher, 'Invalid override comparison or consent disclosure');

        // 11i. Concealed delivery_benefit_loss -> rejected by SQL!
        $concealDeliv = $validDoc;
        $concealDeliv['override']['attestation']['delivery_benefit_loss_agreed'] = false;
        $assertSqlRejects('instagram', $concealDeliv, 'Invalid override comparison or consent disclosure');

        // 11j. Discretionary with fictional campaign or non-proportional unit allocation -> rejected by SQL!
        $fictionalCamp = $discDoc;
        $fictionalCamp['override']['campaigns'] = [$c2['campaign']];
        $assertSqlRejects('instagram', $fictionalCamp, 'Invalid discretionary override parameters');

        // Non-proportional discretionary allocation: 10000 off across 3 equal units of 100000 MUST be 3300..3400 each;
        // tampering to [10000, 0, 0] conserves the sum 10000 but violates proportional floor/ceil bounds in SQL!
        $nonProp = $discDoc;
        $nonProp['scenarios'][0]['lines'][0]['segments'] = [
            ['from' => 1, 'qty' => 1, 'unit_net' => 90000, 'unit_discount' => 10000, 'role' => 'discretionary', 'campaign' => null, 'version' => null],
            ['from' => 2, 'qty' => 2, 'unit_net' => 100000, 'unit_discount' => 0, 'role' => 'unused', 'campaign' => null, 'version' => null],
        ];
        $assertSqlRejects('instagram', $nonProp, 'Invalid discretionary unit segments');

        // 11k. PHP Agreement::replay() rejects subtle coherent tie-break swap ([33, 33, 34] instead of [34, 33, 33]) & website source!
        $tieSwap = $discDoc;
        $tieSwap['scenarios'][0]['lines'][0]['segments'] = [
            ['from' => 1, 'qty' => 2, 'unit_net' => 96700, 'unit_discount' => 3300, 'role' => 'discretionary', 'campaign' => null, 'version' => null],
            ['from' => 3, 'qty' => 1, 'unit_net' => 96600, 'unit_discount' => 3400, 'role' => 'discretionary', 'campaign' => null, 'version' => null],
        ];
        $fakeRev = clone $discRev;
        $fakeRev->pricing = json_encode($tieSwap, JSON_THROW_ON_ERROR);
        $this->denied(409, fn () => Agreement::replay($fakeRev, $discLines, 'instagram'));
        $this->denied(409, fn () => Agreement::replay($discRev, $discLines, 'website'));

        // Historical null-compatibility simple-only bdt-net-v4 revision STILL replays cleanly in PHP even after offer_compatibilities exists!
        $histPrice = AdvancedEvaluator::evaluateOverride(
            Agreement::scope($discLines),
            [8000],
            [],
            null,
            '',
            null,
            [],
            null,
            OverrideRequest::discretionary(10000, 'loyalty_goodwill'),
            'owner:1',
            1,
        )->withRecordedAt((string) $discRev->agreed_at);
        $histRev = clone $discRev;
        $histRev->pricing = $histPrice->encode();
        $replayedHist = Agreement::replay($histRev, $discLines, 'instagram');
        self::assertSame(4, $replayedHist['version']);
        self::assertSame('discretionary', $replayedHist['selection_mode']);
        self::assertSame(290000, $replayedHist['scenarios'][0]['lines'][$discLines[0]['id']]);
    }

    // -------------------------------------------------------------------------
    // Scenarios 12, 13, 14, 15: Campaign-cap replacement/restoration/non-consumption,
    // real two-connection concurrency races (last campaign slot + last stock unit),
    // atomic mid-transaction rollback, and exact committed retry.
    // -------------------------------------------------------------------------
    public function test_campaign_caps_concurrency_races_atomic_rollback_and_committed_retry(): void
    {
        $sku = $this->piece(100000, 10);
        $items = [['sku' => $sku, 'quantity' => 1]];

        $cA = $this->publishSimple(['name' => 'Cap A 10%', 'type' => 'percent', 'value' => 1000], $items, 1);
        $cB = $this->publishSimple(['name' => 'Cap B 15%', 'type' => 'percent', 'value' => 1500], $items, 1);
        $cWin = $this->publishSimple(['name' => 'Auto 20%', 'type' => 'percent', 'value' => 2000], $items);

        // 12a. Confirmed alternative A (cap 1) -> used(A) = 1.
        $ovA = ['mode' => 'alternative', 'campaigns' => [$cA['campaign']], 'reason_code' => 'customer_request'];
        $qA = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovA);
        $ref = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qA, ['items' => $items, 'override' => $ovA + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $used = static fn (int $cid): int => array_column(Offers::listing(), 'used', 'campaign')[$cid];
        self::assertSame(1, $used($cA['campaign']));
        self::assertSame(0, $used($cB['campaign']));

        // 12b. Edit confirmed order from alternative A -> alternative B replaces cap: used(A) = 0, used(B) = 1!
        $flow = new Lifecycle;
        $ovB = ['mode' => 'alternative', 'campaigns' => [$cB['campaign']], 'reason_code' => 'customer_request'];
        $editToB = $this->command($ref, 'edit', ['items' => $items, 'override' => $ovB]);
        $prevToB = $flow->preview($this->manual, $editToB);
        $editKey = random_bytes(32);
        $editRes = $flow->perform($this->manual, $editKey, [
            'agreed' => true, 'fingerprint' => $prevToB['proposal']['fingerprint'],
            'override' => $ovB + ['customer_agreed' => true, 'higher_payable_agreed' => true],
        ] + $editToB);
        self::assertSame(0, $used($cA['campaign']));
        self::assertSame(1, $used($cB['campaign']));

        // 15a. Exact committed retry of edit with same 32-byte key returns committed result without duplicate mutations!
        $revisionsBefore = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->count();
        $eventsBefore = DB::table('financial_events')->where('order_id', $this->order($ref)->id)->count();
        $outboxBefore = DB::table('outbox')->count();
        $editRetry = $flow->perform($this->manual, $editKey, [
            'agreed' => true, 'fingerprint' => $prevToB['proposal']['fingerprint'],
            'override' => $ovB + ['customer_agreed' => true, 'higher_payable_agreed' => true],
        ] + $editToB);
        self::assertSame($editRes, $editRetry);
        self::assertSame($revisionsBefore, DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->count());
        self::assertSame($eventsBefore, DB::table('financial_events')->where('order_id', $this->order($ref)->id)->count());
        self::assertSame($outboxBefore, DB::table('outbox')->count());

        // 12c. Edit confirmed order from alternative B -> discretionary releases B (used(B) = 0; discretionary consumes ZERO capacity!).
        $ovDisc = ['mode' => 'discretionary', 'discount' => 12000, 'reason_code' => 'loyalty_goodwill'];
        $editToDisc = $this->command($ref, 'edit', ['items' => $items, 'override' => $ovDisc]);
        $prevToDisc = $flow->preview($this->manual, $editToDisc);
        $flow->perform($this->manual, random_bytes(32), [
            'agreed' => true, 'fingerprint' => $prevToDisc['proposal']['fingerprint'],
            'override' => $ovDisc + ['customer_agreed' => true, 'higher_payable_agreed' => true],
        ] + $editToDisc);
        self::assertSame(0, $used($cB['campaign']));

        // 12d. Confirm new alternative B -> predispatch cancel restores used(B) = 0!
        $qB = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovB);
        $cancelRef = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qB, ['items' => $items, 'override' => $ovB + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        self::assertSame(1, $used($cB['campaign']));
        $flow->perform($this->manual, random_bytes(32), $this->command($cancelRef, 'cancel'));
        self::assertSame(0, $used($cB['campaign']));

        // 13a. Real two-connection MariaDB concurrency race on LAST CAMPAIGN SLOT (cA cap = 1)!
        $qRace1 = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovA);
        $bodyRace1 = $this->body($qRace1, ['items' => $items, 'override' => $ovA + ['customer_agreed' => true, 'higher_payable_agreed' => true]]);
        $bodyRace2 = $this->body($qRace1, ['items' => $items, 'override' => $ovA + ['customer_agreed' => true, 'higher_payable_agreed' => true]]);
        $this->race(
            fn () => $this->orders->createConfirmed($this->manual, random_bytes(32), $bodyRace1, Zone::Inside),
            ['action' => 'direct', 'body' => $bodyRace2, 'zone' => 'inside'],
            '409',
        );
        self::assertSame(1, $used($cA['campaign']));

        // 13b. Real two-connection MariaDB concurrency race on LAST STOCK UNIT (stock = 1)!
        $lastSku = $this->piece(80000, 1);
        $lastItems = [['sku' => $lastSku, 'quantity' => 1]];
        $qStock = $this->orders->quote($this->manual, $lastItems, Zone::Inside, '', $ovDisc);
        $bodyStock1 = $this->body($qStock, ['items' => $lastItems, 'override' => $ovDisc + ['customer_agreed' => true, 'higher_payable_agreed' => true]]);
        $bodyStock2 = $this->body($qStock, ['items' => $lastItems, 'override' => $ovDisc + ['customer_agreed' => true, 'higher_payable_agreed' => true]]);
        $this->race(
            fn () => $this->orders->createConfirmed($this->manual, random_bytes(32), $bodyStock1, Zone::Inside),
            ['action' => 'direct', 'body' => $bodyStock2, 'zone' => 'inside'],
            '409',
        );
        self::assertSame(1, (int) DB::table('reservations')->where('sku_id', $lastSku)->sum('quantity'));

        // 14. Atomic mid-transaction rollback on forced outbox trigger failure -> zero orphan state!
        $ordersBefore = DB::table('orders')->count();
        $resBefore = DB::table('reservations')->where('sku_id', $sku)->sum('quantity');
        $finBefore = DB::table('financial_events')->count();
        $opsBefore = DB::table('operations')->count();
        $outBefore = DB::table('outbox')->count();
        $qRollback = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovB);
        DB::unprepared("CREATE TRIGGER test_fail_override_outbox BEFORE INSERT ON outbox FOR EACH ROW BEGIN IF NEW.topic = 'order.confirm' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Simulated outbox failure'; END IF; END");
        try {
            $this->orders->createConfirmed(
                $this->manual,
                random_bytes(32),
                $this->body($qRollback, ['items' => $items, 'override' => $ovB + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
                Zone::Inside,
            );
            self::fail('Mid-transaction outbox failure did not abort transaction.');
        } catch (QueryException $e) {
            self::assertStringContainsString('Simulated outbox failure', $e->getMessage());
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS test_fail_override_outbox');
        }
        self::assertSame($ordersBefore, DB::table('orders')->count());
        self::assertSame($resBefore, DB::table('reservations')->where('sku_id', $sku)->sum('quantity'));
        self::assertSame($finBefore, DB::table('financial_events')->count());
        self::assertSame($opsBefore, DB::table('operations')->count());
        self::assertSame($outBefore, DB::table('outbox')->count());
        self::assertSame(0, $used($cB['campaign']));

        // 15b. Exact committed retry on direct creation survives price change, campaign pause, and stock depletion!
        $retrySku = $this->piece(100000, 1);
        $retryItems = [['sku' => $retrySku, 'quantity' => 1]];
        $qRetry = $this->orders->quote($this->manual, $retryItems, Zone::Inside, '', $ovB);
        $retryBody = $this->body($qRetry, ['items' => $retryItems, 'override' => $ovB + ['customer_agreed' => true, 'higher_payable_agreed' => true]]);
        $retryKey = random_bytes(32);
        $first = $this->orders->createConfirmed($this->manual, $retryKey, $retryBody, Zone::Inside);
        self::assertSame(1, $used($cB['campaign']));
        $countSnap = [
            'orders' => DB::table('orders')->count(),
            'res' => (int) DB::table('reservations')->where('sku_id', $retrySku)->sum('quantity'),
            'fin' => DB::table('financial_events')->count(),
            'outbox' => DB::table('outbox')->count(),
        ];
        // Mutate price and pause cB, then replay exact same key + body -> exact committed receipt, zero duplicates!
        $retryProd = (int) DB::table('skus')->where('id', $retrySku)->value('product_id');
        $this->publish($retryProd, 135000);
        Offers::change($this->manual, random_bytes(32), ['action' => 'pause'] + $cB);
        $second = $this->orders->createConfirmed($this->manual, $retryKey, $retryBody, Zone::Inside);
        self::assertSame($first->reference, $second->reference);
        self::assertSame($first->totalMax, $second->totalMax);
        self::assertSame($countSnap, [
            'orders' => DB::table('orders')->count(),
            'res' => (int) DB::table('reservations')->where('sku_id', $retrySku)->sum('quantity'),
            'fin' => DB::table('financial_events')->count(),
            'outbox' => DB::table('outbox')->count(),
        ]);
        self::assertSame(1, $used($cB['campaign']));
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $cWin);
    }

    // -------------------------------------------------------------------------
    // Scenarios 16, 17, 18: Downstream D4 RetainedPricing on actual selected alternative
    // vs discarded automatic winner, discretionary original-net partial acceptance & returns
    // conserving exact liability, replacement shipment isolation, fractional receipts/refunds,
    // and REDX settlement isolation.
    // -------------------------------------------------------------------------
    public function test_downstream_d4_alternative_vs_discretionary_returns_fractional_money_and_redx_isolation(): void
    {
        $sku = $this->piece(120000, 10);
        $items2 = [['sku' => $sku, 'quantity' => 2]]; // Gross = 240000

        // Automatic winner C1 = 50% off (120000 off -> total 120000 + 8000 = 128000), DISCARDED.
        // Selected alternative C2 = BOGO 80% on $sku (96000 off -> 120000 + 24000 = 144000 merch + 8000 = 152000).
        // Selected alternative C3 = 15% off (36000 off -> 102000 + 102000 = 204000 merch + 8000 = 212000).
        $c1 = $this->publishSimple(['name' => 'Auto 50% Discarded', 'type' => 'percent', 'value' => 5000, 'skus' => [$sku]], $items2);
        $c2 = $this->publishAdvanced([
            'name' => 'Alt BOGO 80%',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items2);
        $c3 = $this->publishSimple(['name' => 'Alt 15% Off', 'type' => 'percent', 'value' => 1500, 'skus' => [$sku]], $items2);

        $flow = new Lifecycle;
        $today = now('Asia/Dhaka')->toDateString();
        $nowLocal = now('Asia/Dhaka')->format('Y-m-d\TH:i');

        // 16a. Alternative C2 (BOGO 80%): dispatch -> deliver both (144000 + 8000 = 152000) ->
        // voluntary return of 1 unit with retained_basket uses C2 (BOGO lost -> retained 120000 -> credit 24000),
        // NOT discarded automatic C1 (which would have retained 60000 -> credit 60000)!
        $ovC2 = ['mode' => 'alternative', 'campaigns' => [$c2['campaign']], 'reason_code' => 'customer_request'];
        $qC2 = $this->orders->quote($this->manual, $items2, Zone::Inside, '', $ovC2);
        $refC2 = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qC2, ['items' => $items2, 'override' => $ovC2 + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'pack', ['checked' => true]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'dispatch', ['tracking' => 'ALT-BOGO', 'handed_over' => true]));
        $lineC2 = (int) DB::table('order_lines as l')->join('order_revisions as r', 'r.id', 'l.revision_id')
            ->where('r.order_id', $this->order($refC2)->id)->value('l.id');
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'outcome', [
            'day' => $today, 'fee' => 8000, 'verified' => true, 'agreed' => true,
            'lines' => [['line' => $lineC2, 'accepted' => 2, 'returning' => 0, 'missing' => 0]],
        ]));
        $reqC2 = $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'case', [
            'step' => 'request', 'case_no' => null, 'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $nowLocal, 'requested_at' => $nowLocal,
                'items' => [['line' => $lineC2, 'quantity' => 1]]],
        ]));
        $caseNoC2 = (int) $reqC2['entry'];
        $prevC2 = $flow->preview($this->manual, $this->command($refC2, 'case', [
            'step' => 'approve', 'case_no' => $caseNoC2, 'payload' => ['fee' => 0],
        ]));
        self::assertTrue($prevC2['advanced_promotional']);
        self::assertSame([$c2['campaign']], array_column($prevC2['options']['retained_basket']['promotion_adjustment']['sealed_winning_campaigns'], 'campaign'));
        // Retained 1 unit loses BOGO -> retained = 120000, credit = 144000 - 120000 = 24000!
        self::assertSame(120000, $prevC2['options']['retained_basket']['remaining_merchandise_liability']);
        self::assertSame(24000, $prevC2['options']['retained_basket']['credit']);
        // Original net of ordinal 1 (qualifier) is 120000!
        self::assertSame(120000, $prevC2['options']['original_net']['credit']);

        // Approve with retained_basket + authoritative fingerprint, then inspect returned unit to post credit!
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'case', [
            'step' => 'approve', 'case_no' => $caseNoC2, 'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket', 'fingerprint' => $prevC2['options']['retained_basket']['fingerprint']],
        ]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'case', [
            'step' => 'inspect', 'case_no' => $caseNoC2, 'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineC2, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]));
        self::assertSame(128000, Ledger::read($this->order($refC2))->summary()['total']); // 120000 retained merch + 8000 fee

        // Merchant-fault protection on alternative C2: returning remaining 1 unit for 'defect' allows full 120000 credit!
        $reqC2Def = $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'case', [
            'step' => 'request', 'case_no' => null, 'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'defect', 'received_at' => $nowLocal, 'requested_at' => $nowLocal,
                'items' => [['line' => $lineC2, 'quantity' => 1]]],
        ]));
        $caseNoC2Def = (int) $reqC2Def['entry'];
        $prevC2Def = $flow->preview($this->manual, $this->command($refC2, 'case', [
            'step' => 'approve', 'case_no' => $caseNoC2Def, 'payload' => ['fee' => 0],
        ]));
        self::assertSame(120000, $prevC2Def['options']['original_net']['credit']);
        self::assertTrue($prevC2Def['is_complete_return']);
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'case', [
            'step' => 'approve', 'case_no' => $caseNoC2Def, 'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net', 'fingerprint' => $prevC2Def['options']['original_net']['fingerprint']],
        ]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refC2, 'case', [
            'step' => 'inspect', 'case_no' => $caseNoC2Def, 'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineC2, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]));
        self::assertSame(8000, Ledger::read($this->order($refC2))->summary()['total']); // 0 merch + 8000 fee

        // 16b. Alternative C3 (15% off): partial delivery acceptance of 1 unit uses C3 (102000), NOT discarded C1 (60000) or C2 (120000)!
        $ovC3 = ['mode' => 'alternative', 'campaigns' => [$c3['campaign']], 'reason_code' => 'customer_request'];
        $qC3 = $this->orders->quote($this->manual, $items2, Zone::Inside, '', $ovC3);
        $refC3 = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qC3, ['items' => $items2, 'override' => $ovC3 + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $flow->perform($this->manual, random_bytes(32), $this->command($refC3, 'pack', ['checked' => true]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refC3, 'dispatch', ['tracking' => 'ALT-15', 'handed_over' => true]));
        $lineC3 = (int) DB::table('order_lines as l')->join('order_revisions as r', 'r.id', 'l.revision_id')
            ->where('r.order_id', $this->order($refC3)->id)->value('l.id');
        $outPrevC3 = $flow->preview($this->manual, $this->command($refC3, 'outcome', [
            'day' => $today, 'fee' => 8000,
            'lines' => [['line' => $lineC3, 'accepted' => 1, 'returning' => 1, 'missing' => 0]],
        ]));
        self::assertTrue($outPrevC3['advanced_promotional']);
        self::assertSame(102000, $outPrevC3['merchandise']);
        self::assertSame([$c3['campaign']], array_column($outPrevC3['promotion_adjustment']['sealed_winning_campaigns'], 'campaign'));
        $flow->perform($this->manual, random_bytes(32), $this->command($refC3, 'outcome', [
            'day' => $today, 'fee' => 8000, 'verified' => true, 'agreed' => true, 'fingerprint' => $outPrevC3['fingerprint'],
            'lines' => [['line' => $lineC3, 'accepted' => 1, 'returning' => 1, 'missing' => 0]],
        ]));
        self::assertSame(110000, Ledger::read($this->order($refC3))->summary()['total']);

        // 17 & 18. Discretionary partial acceptance, original-net returns conserving exact liability,
        // replacement isolation, fractional actual receipts/refunds, and REDX settlement isolation!
        $sku700 = $this->piece(70000, 10);
        $sku1000 = $this->piece(100000, 10);
        $skuRepl = $this->piece(130000, 5);
        $discItems = [['sku' => $sku700, 'quantity' => 1], ['sku' => $sku1000, 'quantity' => 2]]; // Gross = 270000
        // Discretionary 20000 off => A: 5200 off (net 64800), B#1: 7400 off (net 92600), B#2: 7400 off (net 92600). Total merch = 250000 + 8000 = 258000.
        $ovDisc200 = ['mode' => 'discretionary', 'discount' => 20000, 'reason_code' => 'loyalty_goodwill'];
        $qDisc = $this->orders->quote($this->manual, $discItems, Zone::Inside, '', $ovDisc200);
        self::assertSame(258000, $qDisc->terms['total_max']);
        $refDisc = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qDisc, ['items' => $discItems, 'override' => $ovDisc200 + ['customer_agreed' => true]]),
            Zone::Inside,
        )->reference;

        // 18a. Fractional advance receipt 50050 (BDT 500.50) before dispatch -> COD = 258000 - 50050 = 207950!
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'receipt', [
            'amount' => 50050, 'method' => 'bkash', 'proof' => 'ADV-500.50', 'verified' => true,
        ]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'pack', ['checked' => true]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'dispatch', [
            'tracking' => 'DISC-REDX', 'handed_over' => true, 'exact_agreed' => true,
        ]));
        $discOrderId = $this->order($refDisc)->id;
        self::assertSame(207950, (int) DB::table('parcels')->where('order_id', $discOrderId)->value('cod'));

        $discLines = DB::table('order_lines as l')->join('order_revisions as r', 'r.id', 'l.revision_id')
            ->where('r.order_id', $discOrderId)->orderBy('l.id')->pluck('l.id', 'l.sku_id')->all();
        $lineA = (int) $discLines[$sku700];
        $lineB = (int) $discLines[$sku1000];

        // 17a. Partial delivery acceptance: A (1 accepted) + B (1 accepted, 1 returning).
        // Exact original allocated nets: 64800 + 92600 = 157400 merch + 8000 fee = 165400! NO fictional retained-basket!
        $discOutPrev = $flow->preview($this->manual, $this->command($refDisc, 'outcome', [
            'day' => $today, 'fee' => 8000,
            'lines' => [
                ['line' => $lineA, 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $lineB, 'accepted' => 1, 'returning' => 1, 'missing' => 0],
            ],
        ]));
        self::assertFalse($discOutPrev['advanced_promotional']);
        self::assertNull($discOutPrev['promotion_adjustment']);
        self::assertSame(157400, $discOutPrev['merchandise']);
        self::assertSame(165400, $discOutPrev['total']);
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'outcome', [
            'day' => $today, 'fee' => 8000, 'verified' => true, 'agreed' => true,
            'lines' => [
                ['line' => $lineA, 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => $lineB, 'accepted' => 1, 'returning' => 1, 'missing' => 0],
            ],
        ]));
        self::assertSame(165400, Ledger::read($this->order($refDisc))->summary()['total']);

        // 18b. Courier collects remaining fractional COD 115350 (165400 - 50050 = 115350), and REDX settles deducting 8000 courier fee -> net payout 107350!
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'collection', [
            'amount' => 115350, 'verified' => true,
        ]));
        $summaryAfterColl = Ledger::read($this->order($refDisc))->summary();
        self::assertSame(165400, $summaryAfterColl['net']);
        self::assertSame(0, $summaryAfterColl['due']);
        $ourShipments = array_values(array_filter(SettlementQueue::page()['shipments'], static fn (array $s): bool => $s['order'] === $discOrderId));
        self::assertCount(1, $ourShipments);
        $batchLines = array_map(static fn (array $s): array => ['key' => $s['key'], 'finance' => $s['finance'], 'amount' => $s['remaining']], $ourShipments);
        Settlement::record($this->manual, random_bytes(32), [
            'kind' => 'batch', 'version' => RedxBook::read()->version, 'net' => 107350, 'fee' => 8000, 'lines' => $batchLines,
        ]);
        $bookAfter = RedxBook::read();
        // REDX courier fee (115350 - 107350 = 8000) NEVER increases customer debt!
        self::assertSame(165400, Ledger::read($this->order($refDisc))->summary()['total']);
        self::assertSame(0, Ledger::read($this->order($refDisc))->summary()['due']);
        self::assertSame(8000, $bookAfter->batches[$bookAfter->version]['fee']);

        // 17b. Discretionary return Case 1 (mind on B qty 1): rejects retained_basket (422), approves original_net = 92600!
        $c1Req = $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'request', 'case_no' => null, 'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'mind', 'received_at' => $nowLocal, 'requested_at' => $nowLocal,
                'items' => [['line' => $lineB, 'quantity' => 1]]],
        ]));
        $case1 = (int) $c1Req['entry'];
        $c1Prev = $flow->preview($this->manual, $this->command($refDisc, 'case', [
            'step' => 'approve', 'case_no' => $case1, 'payload' => ['fee' => 0],
        ]));
        self::assertFalse($c1Prev['advanced_promotional']);
        self::assertSame('original_net', $c1Prev['default_treatment']);
        $this->denied(422, fn () => $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'approve', 'case_no' => $case1, 'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'retained_basket'],
        ])));
        // Approve with original_net + replacement exchange (SKU repl = 130000 + fee 8000 = 138000; replacement isolated from original discount!).
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'approve', 'case_no' => $case1, 'verified' => true,
            'payload' => ['fee' => 8000, 'agreed' => true, 'treatment' => 'original_net', 'sku' => $skuRepl, 'quantity' => 1, 'price' => 130000],
        ]));
        // Receive returned B -> triggers case1 adjustment: 165400 - 92600 + 138000 = 210800!
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'inspect', 'case_no' => $case1, 'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineB, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]));
        self::assertSame(210800, Ledger::read($this->order($refDisc))->summary()['total']);

        // 17c. Return remaining accepted unit A (fit, qty 1) -> credit = exact 64800 (cumulative original merch 92600 + 64800 = 157400 extinguished to 0!).
        $c2Req = $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'request', 'case_no' => null, 'verified' => true,
            'payload' => ['source' => 'accepted', 'reason' => 'fit', 'received_at' => $nowLocal, 'requested_at' => $nowLocal,
                'items' => [['line' => $lineA, 'quantity' => 1]]],
        ]));
        $case2 = (int) $c2Req['entry'];
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'approve', 'case_no' => $case2, 'verified' => true,
            'payload' => ['fee' => 0, 'agreed' => true, 'treatment' => 'original_net'],
        ]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'case', [
            'step' => 'inspect', 'case_no' => $case2, 'verified' => true,
            'payload' => ['approved' => true, 'received' => true, 'items' => [['line' => $lineA, 'sellable' => 1, 'damaged' => 0, 'lost' => 0]]],
        ]));
        // Order total is now 210800 - 64800 = 146000 (original 8000 fee + replacement 138000; original merchandise = 0!).
        // Customer already paid 165400 => refund due = 165400 - 146000 = 19400!
        $summaryBeforeRefund = Ledger::read($this->order($refDisc))->summary();
        self::assertSame(146000, $summaryBeforeRefund['total']);
        self::assertSame(19400, $summaryBeforeRefund['refund']);

        // Fractional refund 9450 + 9950 = 19400 with exact_agreed = true -> refund due = 0!
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'refund', [
            'amount' => 9450, 'method' => 'bkash', 'proof' => 'RF-1', 'verified' => true, 'exact_agreed' => true, 'case_no' => $case2,
        ]));
        $flow->perform($this->manual, random_bytes(32), $this->command($refDisc, 'refund', [
            'amount' => 9950, 'method' => 'bkash', 'proof' => 'RF-2', 'verified' => true, 'exact_agreed' => true, 'case_no' => $case2,
        ]));
        self::assertSame(0, Ledger::read($this->order($refDisc))->summary()['refund']);

        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $c1);
        Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'end'] + $c2);
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $c3);
    }

    // -------------------------------------------------------------------------
    // Scenarios 19 & 20: Real synthetic HTTP integration through existing Studio routes
    // AND customer-safe read projections (GuestAccess + HTTP /order/status) without leakage.
    // -------------------------------------------------------------------------
    public function test_studio_http_routes_and_customer_safe_projections_without_private_leakage(): void
    {
        $sku = $this->piece(120000, 10);
        $items = [['sku' => $sku, 'quantity' => 1]];

        $cAuto = $this->publishSimple(['name' => 'Auto Free Ship', 'type' => 'delivery', 'value' => 8000], $items);
        $cAlt = $this->publishSimple(['name' => 'Private VIP 5%', 'type' => 'percent', 'value' => 500, 'coupon' => 'SYNTHETIC-VIP-05'], $items);

        $this->loginWith($this->device);

        // 19a. Studio /desk/quote automatic exposes override_options cleanly for P4E2B2.
        $autoResp = $this->desk('quote', ['items' => $items, 'contact' => $this->contact(), 'coupon' => 'SYNTHETIC-VIP-05'])
            ->assertOk()
            ->assertJsonPath('selection_mode', 'automatic')
            ->assertJsonPath('override', null)
            ->assertJsonPath('override_options.max_discretionary_discount', 120000)
            ->assertJsonPath('override_options.attestation_notice', OverrideRequest::ATTESTATION_NOTICE)
            ->assertDontSee('SYNTHETIC-VIP-05');
        self::assertNotEmpty($autoResp->json('override_options.eligible_alternatives'));

        // 19b. Studio /desk/quote with discretionary override returning full comparison & disclosures.
        $privateDetail = 'Private VIP DM negotiation';
        $ovDisc = [
            'mode' => 'discretionary',
            'discount' => 20000,
            'reason_code' => 'other',
            'reason_detail' => $privateDetail,
        ];
        $ovQuoteResp = $this->desk('quote', ['items' => $items, 'contact' => $this->contact(), 'override' => $ovDisc])
            ->assertOk()
            ->assertJsonPath('selection_mode', 'discretionary')
            ->assertJsonPath('terms.pricing_version', OverridePrice::VERSION)
            ->assertJsonPath('terms.total_max', 108000)
            ->assertJsonPath('override.any_higher_payable', false)
            ->assertJsonPath('override.any_removes_delivery_benefit', true)
            ->assertJsonPath('override.requires_delivery_benefit_loss_acknowledgment', true)
            ->assertJsonPath('override.reason_code', 'other')
            ->assertJsonPath('override.reason_detail', $privateDetail)
            ->assertJsonPath('override.comparison.0.automatic.total', 120000)
            ->assertJsonPath('override.comparison.0.proposed.total', 108000)
            ->assertJsonPath('override.comparison.0.delivery_benefit_lost', 8000);
        $fp = (string) $ovQuoteResp->json('fingerprint');

        // 19c. Studio /desk/pending rejects stale fingerprint with 409 + fresh quote payload!
        $this->desk('pending', [
            'items' => $items, 'contact' => $this->contact(), 'agreed' => true,
            'fingerprint' => str_repeat('a', 64),
            'override' => $ovDisc + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true],
        ])->assertStatus(409)
            ->assertJsonPath('reason', 'Review changed terms')
            ->assertJsonPath('quote.fingerprint', $fp)
            ->assertJsonPath('quote.override.any_removes_delivery_benefit', true);

        // 19d. Studio /desk/pending rejects missing delivery_benefit_loss_agreed with 422!
        $this->desk('pending', [
            'items' => $items, 'contact' => $this->contact(), 'agreed' => true, 'fingerprint' => $fp,
            'override' => $ovDisc + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => false],
        ])->assertStatus(422);

        // 19e. Studio /desk/direct creates confirmed discretionary override order cleanly!
        $directId = (int) $this->desk('direct', [
            'items' => $items, 'contact' => $this->contact(), 'agreed' => true, 'fingerprint' => $fp,
            'override' => $ovDisc + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true],
        ])->assertOk()->json('id');
        $directOrder = DB::table('orders')->find($directId);
        self::assertSame('confirmed', $directOrder->status);

        // 19f. Studio /desk/read exposes owner-only order.override summary!
        $this->desk('read', ['screen' => 'order', 'id' => $directId])
            ->assertOk()
            ->assertJsonPath('order.override.selection_mode', 'discretionary')
            ->assertJsonPath('order.override.reason_detail', $privateDetail)
            ->assertJsonPath('order.override.attestation.actor', 'owner:1');

        // 19g. Studio /desk/preview & /desk/change for editing override -> alternative CAlt with coupon!
        $editAlt = [
            'reference' => $directOrder->reference, 'action' => 'edit',
            'version' => $directOrder->version, 'revision' => $directOrder->revision,
            'finance' => Ledger::read($directOrder)->studio()['version'],
            'items' => $items, 'coupon' => 'SYNTHETIC-VIP-05',
            'override' => ['mode' => 'alternative', 'campaigns' => [$cAlt['campaign']], 'reason_code' => 'customer_request', 'reason_detail' => $privateDetail],
        ];
        $prevEdit = $this->desk('preview', $editAlt)
            ->assertOk()
            ->assertJsonPath('override.selection_mode', 'discretionary')
            ->assertJsonPath('proposal.selection_mode', 'alternative')
            ->assertJsonPath('proposal.override.any_higher_payable', true)
            ->assertJsonPath('proposal.override.any_removes_delivery_benefit', true)
            ->assertJsonPath('proposal.terms.total_max', 122000) // 1200 - 60 + 80 = 1220 (auto Free Ship was 1200)
            ->assertDontSee('SYNTHETIC-VIP-05');
        self::assertNotEmpty($prevEdit->json('proposal.override_options.eligible_alternatives'));

        $this->desk('change', [
            'agreed' => true,
            'fingerprint' => $prevEdit->json('proposal.fingerprint'),
            'override' => $editAlt['override'] + ['customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true],
        ] + $editAlt)->assertOk()->assertJsonPath('revision', 2);

        // 20. Customer-safe read projections: BOTH GuestAccess::status() AND real HTTP /order/status
        // expose exact agreed totals/discount/fee with ZERO leakage of private override reason, attestation,
        // automatic comparison, applicable, compatibility, segments, coupon, or unsafe bps integers!
        $linkUrl = (string) $this->desk('link', [
            'action' => 'copy', 'reference' => $directOrder->reference, 'epoch' => 1, 'revision' => 2, 'verified' => true,
        ])->assertOk()->json('link');
        $code = explode('#', $linkUrl, 2)[1];
        $guestAccess = new GuestAccess(new GuestSecret($this->copy));
        $session = $guestAccess->redeem($code);
        $statusPayload = GuestAccess::status($session);
        self::assertSame(122000, $statusPayload['max']);
        self::assertSame(6000, $statusPayload['price'][0]['discount']);
        self::assertSame(8000, $statusPayload['price'][0]['fee']);

        $statusJson = json_encode($statusPayload, JSON_THROW_ON_ERROR);
        foreach ([
            $privateDetail,
            'SYNTHETIC-VIP-05',
            'reason_code',
            'reason_detail',
            'attestation',
            'owner_attested',
            'automatic',
            'comparison',
            'applicable',
            'compatibility',
            'segments',
            'exact_discount_bps',
            'exact_benefit_bps',
            'higher_payable',
            'removes_delivery_benefit',
            'discretionary_discount',
            'selection_mode',
            'override',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $statusJson, "Customer GuestAccess::status leaked forbidden token: {$forbidden}");
        }

        // Also test real HTTP storefront guest status endpoint!
        $this->shop('/order')->assertOk();
        $this->shop('/order', json_encode(['code' => $code], JSON_THROW_ON_ERROR))->assertNoContent();
        $httpStatus = $this->shop('/order/status')->assertOk();
        $httpBody = (string) $httpStatus->getContent();
        self::assertStringContainsString('1,220', $httpBody);
        foreach ([$privateDetail, 'SYNTHETIC-VIP-05', 'reason_code', 'attestation', 'comparison', 'applicable', 'compatibility', 'exact_discount_bps', 'selection_mode'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $httpBody, "Customer HTTP /order/status leaked forbidden token: {$forbidden}");
        }

        // Also check GuestAccess::receipt() on a freshly created discretionary order!
        $discQuote2 = $this->orders->quote($this->manual, $items, Zone::Inside, '', $ovDisc);
        $receiptKey = random_bytes(32);
        $discReceipt = $this->orders->createConfirmed(
            $this->manual,
            $receiptKey,
            $this->body($discQuote2, ['items' => $items, 'override' => $ovDisc + ['customer_agreed' => true, 'delivery_benefit_loss_agreed' => true]]),
            Zone::Inside,
        );
        $receiptJson = json_encode($discReceipt, JSON_THROW_ON_ERROR);
        self::assertSame(108000, $discReceipt->totalMax);
        foreach ([$privateDetail, 'reason_code', 'attestation', 'comparison', 'applicable', 'compatibility', 'segments', 'exact_discount_bps', 'selection_mode', 'override'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $receiptJson, "Customer Receipt leaked forbidden token: {$forbidden}");
        }

        // Disabled gate rejects HTTP /desk/quote with override (403)!
        $this->advancedFlag = false;
        config(['commerce.advanced_promotions' => false]);
        try {
            $this->desk('quote', ['items' => $items, 'contact' => $this->contact(), 'override' => $ovDisc])->assertForbidden();
        } finally {
            $this->advancedFlag = true;
            config(['commerce.advanced_promotions' => true]);
        }

        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $cAuto);
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $cAlt);
    }

    // -------------------------------------------------------------------------
    // P4E2B2 Checkpoint 1 (R1): Mandatory regression example, truthful provenance,
    // origin/prior/historical/live comparison separation, changed owner epoch,
    // D4 downstream compatibility, and customer-safe bdt-net-v5 projections.
    // -------------------------------------------------------------------------
    public function test_r1_mandatory_regression_example_provenance_epoch_and_live_comparison(): void
    {
        // Mandatory R1 regression example:
        // - Product A: BDT 1,200 (120,000 poisha)
        // - Original eligible automatic campaign C1: 20% off A (BDT 240 off -> BDT 1,040 w/ BDT 80 delivery)
        // - Owner-selected alternative C2: 10% off A (BDT 120 off -> BDT 1,160 w/ BDT 80 delivery)
        // - Customer explicitly agrees to C2
        // - Add unrelated Product B: BDT 600 (60,000 poisha), Delivery: BDT 80 (8,000 poisha)
        // - Preserved agreed payable: BDT 1,760 (176,000)
        // - Equivalent historical full-offer comparison (C1 remains applicable to A): BDT 1,640 (164,000)
        // - Restricted C2-only calculation MUST NOT be presented as an equivalent full automatic quote of BDT 1,760!
        $skuA = $this->piece(120000, 10);
        $skuB = $this->piece(60000, 10);
        $skuC = $this->piece(40000, 10);
        $itemsA = [['sku' => $skuA, 'quantity' => 1]];
        $itemsAB = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 1]];
        $itemsABC = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 1], ['sku' => $skuC, 'quantity' => 1]];

        $c1 = $this->publishSimple(['name' => 'C1 20% A', 'type' => 'percent', 'value' => 2000, 'skus' => [$skuA]], $itemsA);
        $c2 = $this->publishSimple(['name' => 'C2 10% A', 'type' => 'percent', 'value' => 1000, 'skus' => [$skuA]], $itemsA);

        $ovC2 = [
            'mode' => 'alternative',
            'campaigns' => [$c2['campaign']],
            'reason_code' => 'customer_request',
            'reason_detail' => 'R1 private negotiation note',
        ];
        $q1 = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovC2);
        self::assertSame(104000, $q1->price->data['automatic']['scenarios'][0]['total']);
        self::assertSame(116000, $q1->terms['total_max']);
        $ref = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($q1, ['items' => $itemsA, 'override' => $ovC2 + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $rev1 = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->where('revision', 1)->sole();
        $rev1Doc = json_decode($rev1->pricing, true, flags: JSON_THROW_ON_ERROR);
        $rev1Seal = hash('sha256', (string) $rev1->pricing);
        $rev1Attestation = $rev1Doc['override']['attestation'];

        $flow = new Lifecycle;
        // Preview adding unrelated B WITHOUT live automatic comparison -> live_automatic_alternative absent.
        $addCmd = $this->command($ref, 'edit', ['items' => $itemsAB]);
        $prevNoLive = $flow->preview($this->manual, $addCmd);
        self::assertArrayNotHasKey('live_automatic_alternative', $prevNoLive['proposal']);

        // Preview adding unrelated B WITH explicit compare_live_automatic: true!
        $prevWithLive = $flow->preview($this->manual, $addCmd + ['compare_live_automatic' => true]);
        self::assertSame($prevNoLive['proposal']['fingerprint'], $prevWithLive['proposal']['fingerprint']);
        self::assertSame(PreservedOverridePrice::VERSION, $prevWithLive['proposal']['terms']['pricing_version']);
        self::assertSame('preserved_override_winners', $prevWithLive['proposal']['pricing_basis']['mode']);
        self::assertTrue($prevWithLive['proposal']['pricing_basis']['explicit_reprice_available']);
        self::assertSame([$skuB], $prevWithLive['proposal']['pricing_basis']['unpriced_added_skus']);
        // Preserved agreed payable = BDT 1,760 (176,000).
        self::assertSame(176000, $prevWithLive['proposal']['terms']['total_max']);

        $ovSum = $prevWithLive['proposal']['override'];
        self::assertTrue($ovSum['is_preserved']);
        self::assertSame('preserved_override_winners', $ovSum['provenance_kind']);
        self::assertTrue($ovSum['commercial_terms_changed']);
        self::assertTrue($ovSum['requires_renewed_agreement']);
        self::assertFalse($ovSum['requires_higher_payable_acknowledgment']);
        self::assertFalse($ovSum['requires_delivery_benefit_loss_acknowledgment']);
        // 1. Original immutable automatic comparison preserved: C1 (1,040) vs agreed C2 (1,160), applicable retains [C1, C2].
        self::assertSame(1, $ovSum['origin_comparison']['origin_revision']);
        self::assertSame(120000, $ovSum['origin_comparison']['origin_gross']);
        self::assertSame([$c1['campaign'], $c2['campaign']], $ovSum['origin_comparison']['origin_applicable_campaigns']);
        self::assertSame(104000, $ovSum['origin_comparison']['comparison'][0]['automatic']['total']);
        self::assertSame(116000, $ovSum['origin_comparison']['comparison'][0]['agreed']['total']);
        self::assertSame(12000, $ovSum['origin_comparison']['comparison'][0]['payable_delta']);
        // 2. Actual prior vs proposed: prior 1,160 vs proposed 1,760 (+600).
        self::assertSame(116000, $ovSum['prior_comparison']['comparison'][0]['prior_total']);
        self::assertSame(176000, $ovSum['prior_comparison']['comparison'][0]['proposed_total']);
        self::assertSame(60000, $ovSum['prior_comparison']['comparison'][0]['payable_delta']);
        // 3. Equivalent historical full-offer comparison = BDT 1,640 (NEVER 1,760)!
        self::assertSame('equivalent', $ovSum['historical_automatic']['status']);
        self::assertTrue($ovSum['historical_automatic']['any_higher_payable']);
        self::assertSame(164000, $ovSum['historical_automatic']['comparison'][0]['automatic']['total']);
        self::assertSame([$c1['campaign']], $ovSum['historical_automatic']['comparison'][0]['automatic']['campaigns']);
        self::assertSame(176000, $ovSum['historical_automatic']['comparison'][0]['proposed']['total']);
        self::assertSame(12000, $ovSum['historical_automatic']['comparison'][0]['payable_delta']);
        self::assertTrue($ovSum['historical_automatic']['comparison'][0]['higher_payable']);
        // 4. Separate explicitly requested live automatic alternative: BDT 1,640 vs BDT 1,760 (+120).
        self::assertSame('live_automatic', $prevWithLive['proposal']['live_automatic_alternative']['basis']);
        self::assertSame(164000, $prevWithLive['proposal']['live_automatic_alternative']['comparison'][0]['live_automatic_total']);
        self::assertSame(176000, $prevWithLive['proposal']['live_automatic_alternative']['comparison'][0]['proposed_total']);
        self::assertSame(12000, $prevWithLive['proposal']['live_automatic_alternative']['comparison'][0]['payable_delta']);

        // Passing preview-only compare_live_automatic to perform() fails closed (422).
        $this->denied(422, fn () => $flow->perform($this->manual, random_bytes(32), $addCmd + [
            'compare_live_automatic' => true,
            'agreed' => true,
            'fingerprint' => $prevWithLive['proposal']['fingerprint'],
        ]));

        // Commit Rev 2 (bdt-net-v5) cleanly.
        $flow->perform($this->manual, random_bytes(32), $addCmd + [
            'agreed' => true,
            'fingerprint' => $prevNoLive['proposal']['fingerprint'],
        ]);
        $rev2 = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->where('revision', 2)->sole();
        self::assertSame(PreservedOverridePrice::VERSION, $rev2->pricing_version);
        $rev2Doc = json_decode($rev2->pricing, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($rev1Seal, $rev2Doc['provenance']['origin_seal']);
        self::assertSame($rev1Seal, $rev2Doc['provenance']['prior_seal']);
        self::assertSame($rev1Attestation, $rev2Doc['provenance']['origin_attestation']);
        self::assertTrue($rev2Doc['provenance']['amendment_attestation']['commercial_terms_changed']);
        self::assertTrue($rev2Doc['provenance']['amendment_attestation']['renewed_agreement_recorded']);
        self::assertSame(OverrideRequest::PRESERVED_AMENDMENT_ATTESTED_KIND, $rev2Doc['provenance']['amendment_attestation']['kind']);
        self::assertSame(176000, Ledger::read($this->order($ref))->summary()['total']);
        // Original rev 1 immutable bytes completely untouched!
        self::assertSame($rev1Seal, hash('sha256', (string) DB::table('order_revisions')->where('id', $rev1->id)->value('pricing')));

        // Rotate owner authorization epoch 1 -> 2, then perform a CONTACT-ONLY edit (Rev 3)!
        DB::table('users')->where('id', 1)->update(['epoch' => 2]);
        $ownerEpoch2 = Channel::instagram(User::query()->findOrFail(1), 2);
        try {
            $contactCmd = $this->command($ref, 'edit', [
                'items' => $itemsAB,
                'contact' => ['note' => 'Updated phone note under epoch 2'] + $this->contact(),
            ]);
            $contactPrev = $flow->preview($ownerEpoch2, $contactCmd);
            self::assertFalse($contactPrev['proposal']['override']['commercial_terms_changed']);
            self::assertFalse($contactPrev['proposal']['override']['requires_renewed_agreement']);
            self::assertSame(0, $contactPrev['proposal']['override']['prior_comparison']['comparison'][0]['payable_delta']);
            $flow->perform($ownerEpoch2, random_bytes(32), $contactCmd + [
                'agreed' => true, 'fingerprint' => $contactPrev['proposal']['fingerprint'],
            ]);
            $rev3 = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->where('revision', 3)->sole();
            $rev3Doc = json_decode($rev3->pricing, true, flags: JSON_THROW_ON_ERROR);
            // Provenance chain: origin stays Rev 1 (epoch 1, original timestamp), prior is Rev 2, amendment is epoch 2!
            self::assertSame(1, $rev3Doc['provenance']['origin_revision']);
            self::assertSame(2, $rev3Doc['provenance']['prior_revision']);
            self::assertSame($rev1Attestation, $rev3Doc['provenance']['origin_attestation']);
            self::assertSame(1, $rev3Doc['provenance']['origin_attestation']['epoch']);
            self::assertSame(2, $rev3Doc['provenance']['amendment_attestation']['epoch']);
            self::assertFalse($rev3Doc['provenance']['amendment_attestation']['commercial_terms_changed']);
            self::assertFalse($rev3Doc['provenance']['amendment_attestation']['renewed_agreement_recorded']);
            self::assertSame(OverrideRequest::PRESERVED_AMENDMENT_RECORDED_KIND, $rev3Doc['provenance']['amendment_attestation']['kind']);
            self::assertSame(176000, Ledger::read($this->order($ref))->summary()['total']);

            // Add third unrelated SKU C (Rev 4) under epoch 2 -> still preserves C2 on A, B+C at gross (216,000) vs historical C1 (204,000)!
            $addCCmd = $this->command($ref, 'edit', ['items' => $itemsABC]);
            $addCPrev = $flow->preview($ownerEpoch2, $addCCmd);
            self::assertSame(216000, $addCPrev['proposal']['terms']['total_max']);
            self::assertSame(204000, $addCPrev['proposal']['override']['historical_automatic']['comparison'][0]['automatic']['total']);
            self::assertSame(176000, $addCPrev['proposal']['override']['prior_comparison']['comparison'][0]['prior_total']);
            self::assertSame(40000, $addCPrev['proposal']['override']['prior_comparison']['comparison'][0]['payable_delta']);
            $flow->perform($ownerEpoch2, random_bytes(32), $addCCmd + [
                'agreed' => true, 'fingerprint' => $addCPrev['proposal']['fingerprint'],
            ]);
            self::assertSame(216000, Ledger::read($this->order($ref))->summary()['total']);

            // Customer-safe status projection for bdt-net-v5 leaks ZERO private/provenance/comparison metadata!
            $cred = DB::table('guest_credentials')->where('order_id', $this->order($ref)->id)->sole();
            $token = (new GuestSecret($this->copy))->recover('order:'.$ref.':'.$cred->epoch, (string) $cred->sealed, (string) $cred->verifier);
            $guestAccess = new GuestAccess(new GuestSecret($this->copy));
            $status = GuestAccess::status($guestAccess->redeem($ref.'.'.$token));
            self::assertSame(216000, $status['max']);
            $statusJson = json_encode($status, JSON_THROW_ON_ERROR);
            foreach (['R1 private negotiation note', 'provenance', 'origin_comparison', 'prior_comparison', 'historical_automatic', 'origin_attestation', 'amendment_attestation', 'origin_seal', 'prior_seal', 'reason_code', 'exact_discount_bps', 'segments'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $statusJson, "bdt-net-v5 GuestAccess::status leaked: {$forbidden}");
            }

            // Explicit live repricing: unchanged basket requires explicit override mode=automatic (plain reprice:true refuses with 409),
            // while basket change with reprice:true transitions bdt-net-v5 cleanly back to live automatic C1!
            $sameBasketReprice = $this->command($ref, 'edit', ['items' => $itemsABC, 'reprice' => true]);
            $this->denied(409, fn () => $flow->preview($ownerEpoch2, $sameBasketReprice));
            $autoModeCmd = $this->command($ref, 'edit', ['items' => $itemsABC, 'override' => ['mode' => 'automatic']]);
            $autoModePrev = $flow->preview($ownerEpoch2, $autoModeCmd);
            self::assertSame('live_reprice', $autoModePrev['proposal']['pricing_basis']['mode']);
            self::assertSame(204000, $autoModePrev['proposal']['terms']['total_max']);
            $repriceCmd = $this->command($ref, 'edit', [
                'items' => [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 1], ['sku' => $skuC, 'quantity' => 2]],
                'reprice' => true,
            ]);
            $repricePrev = $flow->preview($ownerEpoch2, $repriceCmd);
            self::assertSame('live_reprice', $repricePrev['proposal']['pricing_basis']['mode']);
            self::assertSame(244000, $repricePrev['proposal']['terms']['total_max']);
        } finally {
            DB::table('users')->where('id', 1)->update(['epoch' => 1]);
        }

        // Downstream D4 & D2 check on dispatched bdt-net-v5 order!
        $flow->perform($this->manual, random_bytes(32), $this->command($ref, 'pack', ['checked' => true]));
        $flow->perform($this->manual, random_bytes(32), $this->command($ref, 'dispatch', ['tracking' => 'V5-REDX', 'handed_over' => true]));
        $today = now('Asia/Dhaka')->toDateString();
        $rev4Lines = DB::table('order_lines as l')->join('order_revisions as r', 'r.id', 'l.revision_id')
            ->where('r.order_id', $this->order($ref)->id)->where('r.revision', 4)->pluck('l.id', 'l.sku_id')->all();
        // Partial acceptance: accept A (108,000 under C2, NOT C1's 96,000!), reject B & C -> retained 108,000 + 8,000 = 116,000!
        $outPrev = $flow->preview($this->manual, $this->command($ref, 'outcome', [
            'day' => $today, 'fee' => 8000,
            'lines' => [
                ['line' => (int) $rev4Lines[$skuA], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => (int) $rev4Lines[$skuB], 'accepted' => 0, 'returning' => 1, 'missing' => 0],
                ['line' => (int) $rev4Lines[$skuC], 'accepted' => 0, 'returning' => 1, 'missing' => 0],
            ],
        ]));
        self::assertTrue($outPrev['advanced_promotional']);
        self::assertSame(108000, $outPrev['merchandise']);
        self::assertSame([$c2['campaign']], array_column($outPrev['promotion_adjustment']['sealed_winning_campaigns'], 'campaign'));
        $flow->perform($this->manual, random_bytes(32), $this->command($ref, 'outcome', [
            'day' => $today, 'fee' => 8000, 'verified' => true, 'agreed' => true, 'fingerprint' => $outPrev['fingerprint'],
            'lines' => [
                ['line' => (int) $rev4Lines[$skuA], 'accepted' => 1, 'returning' => 0, 'missing' => 0],
                ['line' => (int) $rev4Lines[$skuB], 'accepted' => 0, 'returning' => 1, 'missing' => 0],
                ['line' => (int) $rev4Lines[$skuC], 'accepted' => 0, 'returning' => 1, 'missing' => 0],
            ],
        ]));
        self::assertSame(116000, Ledger::read($this->order($ref))->summary()['total']);
        $usedMap = array_column(Offers::listing(), 'used', 'campaign');
        self::assertSame(1, $usedMap[$c2['campaign']]);
        self::assertSame(0, $usedMap[$c1['campaign']]);
    }

    public function test_r1_discarded_delivery_benefit_basis_differs_and_unknown_zone_resolution(): void
    {
        $skuA = $this->piece(120000, 10);
        $skuB = $this->piece(60000, 10);
        $itemsA = [['sku' => $skuA, 'quantity' => 1]];
        $itemsAB = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 1]];

        // Case 1: Previously discarded delivery benefit!
        // Auto C_deliv: BDT 80 off delivery (scoped to A -> auto total 1,200, delivery benefit 80).
        // Selected alternative C_alt: BDT 50 off A (total 1,230 -> higher payable +30 AND delivery benefit lost 80!).
        $cDeliv = $this->publishSimple(['name' => 'Free Deliv A', 'type' => 'delivery', 'value' => 8000, 'skus' => [$skuA]], $itemsA);
        $cAlt = $this->publishSimple(['name' => 'Fixed 50 A', 'type' => 'fixed', 'value' => 5000, 'skus' => [$skuA]], $itemsA);

        $ovAlt = ['mode' => 'alternative', 'campaigns' => [$cAlt['campaign']], 'reason_code' => 'customer_request'];
        $qDeliv = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovAlt);
        self::assertTrue($qDeliv->price->removesDeliveryBenefit());
        self::assertSame(8000, $qDeliv->price->data['override']['comparison'][0]['delivery_benefit_lost']);
        $refDeliv = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qDeliv, ['items' => $itemsA, 'override' => $ovAlt + ['customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true]]),
            Zone::Inside,
        )->reference;

        // Add unrelated B (600): preserved C_alt on A (1,150) + B (600) + fee (80) = 1,830.
        // Historical full-offer comparison with C_deliv: A (1,200) + B (600) + fee (0, delivery benefit 80) = 1,800!
        // Must truthfully show removes_delivery_benefit = true & delivery_benefit_lost = 8000!
        $flow = new Lifecycle;
        $addB = $this->command($refDeliv, 'edit', ['items' => $itemsAB]);
        $prevDeliv = $flow->preview($this->manual, $addB);
        self::assertSame(183000, $prevDeliv['proposal']['terms']['total_max']);
        self::assertSame('equivalent', $prevDeliv['proposal']['override']['historical_automatic']['status']);
        self::assertTrue($prevDeliv['proposal']['override']['historical_automatic']['any_removes_delivery_benefit']);
        self::assertSame(180000, $prevDeliv['proposal']['override']['historical_automatic']['comparison'][0]['automatic']['total']);
        self::assertSame(8000, $prevDeliv['proposal']['override']['historical_automatic']['comparison'][0]['delivery_benefit_lost']);
        self::assertTrue($prevDeliv['proposal']['override']['origin_comparison']['comparison'][0]['removes_delivery_benefit']);
        $flow->perform($this->manual, random_bytes(32), $addB + ['agreed' => true, 'fingerprint' => $prevDeliv['proposal']['fingerprint']]);
        self::assertSame(183000, Ledger::read($this->order($refDeliv))->summary()['total']);

        // End C_deliv so we can test Case 2: storewide C_wide (basis differs!).
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $cDeliv);

        // Case 2: Commercial basis differs — C_wide is 20% off ALL items (not restricted to A!).
        // On [A]: auto C_wide = 1,040, chosen C_alt (50 off A) = 1,230.
        // When B (600) is added, C_wide would also discount B (basis differs from original basket!).
        // Must report historical_automatic.status = 'basis_differs' (scenarios = null, comparison = null)
        // while keeping origin_comparison = 1,040 vs 1,230 intact!
        $cWide = $this->publishSimple(['name' => 'Storewide 20%', 'type' => 'percent', 'value' => 2000], $itemsA);
        $qWide = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovAlt);
        $refWide = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($qWide, ['items' => $itemsA, 'override' => $ovAlt + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $addBWide = $this->command($refWide, 'edit', ['items' => $itemsAB]);
        $prevWide = $flow->preview($this->manual, $addBWide);
        self::assertSame(183000, $prevWide['proposal']['terms']['total_max']);
        self::assertSame('basis_differs', $prevWide['proposal']['override']['historical_automatic']['status']);
        self::assertNull($prevWide['proposal']['override']['historical_automatic']['comparison']);
        self::assertSame(104000, $prevWide['proposal']['override']['origin_comparison']['comparison'][0]['automatic']['total']);
        self::assertSame(123000, $prevWide['proposal']['override']['origin_comparison']['comparison'][0]['agreed']['total']);
        $flow->perform($this->manual, random_bytes(32), $addBWide + ['agreed' => true, 'fingerprint' => $prevWide['proposal']['fingerprint']]);
        self::assertSame(183000, Ledger::read($this->order($refWide))->summary()['total']);

        // Case 3: Unknown-zone resolution (Zone::Unknown -> Zone::Inside) on bdt-net-v4 -> emits bdt-net-v5!
        $qUnk = $this->orders->quote($this->manual, $itemsA, Zone::Unknown, '', $ovAlt);
        $refUnk = $this->orders->submit(
            $this->manual,
            random_bytes(32),
            $this->body($qUnk, ['items' => $itemsA, 'override' => $ovAlt + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Unknown,
        )->reference;
        $resolveCmd = $this->command($refUnk, 'edit', ['items' => $itemsA, 'zone' => 'inside']);
        $resolvePrev = $flow->preview($this->manual, $resolveCmd);
        self::assertSame(PreservedOverridePrice::VERSION, $resolvePrev['proposal']['terms']['pricing_version']);
        self::assertSame('preserved_override', $resolvePrev['proposal']['override']['provenance_kind']);
        self::assertTrue($resolvePrev['proposal']['override']['commercial_terms_changed']);
        self::assertTrue($resolvePrev['proposal']['override']['requires_renewed_agreement']);
        self::assertFalse($resolvePrev['proposal']['override']['prior_comparison']['prior_delivery_agreed']);
        self::assertSame(123000, $resolvePrev['proposal']['override']['prior_comparison']['prior_total_min']);
        self::assertSame(127000, $resolvePrev['proposal']['override']['prior_comparison']['prior_total_max']);
        self::assertSame('equivalent', $resolvePrev['proposal']['override']['historical_automatic']['status']);
        self::assertSame(104000, $resolvePrev['proposal']['override']['historical_automatic']['comparison'][0]['automatic']['total']);
        $flow->perform($this->manual, random_bytes(32), $resolveCmd + ['agreed' => true, 'fingerprint' => $resolvePrev['proposal']['fingerprint']]);
        self::assertSame(123000, Ledger::read($this->order($refUnk))->summary()['total']);

        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $cWide);
        Offers::change($this->manual, random_bytes(32), ['action' => 'end'] + $cAlt);
    }

    public function test_r1_r2_sql_and_php_tampering_controls_and_http_single_campaign_enforcement(): void
    {
        $skuA = $this->piece(120000, 10);
        $skuB = $this->piece(60000, 10);
        $itemsA = [['sku' => $skuA, 'quantity' => 1]];
        $itemsAB = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 1]];

        $c1 = $this->publishSimple(['name' => 'C1 20% A', 'type' => 'percent', 'value' => 2000, 'skus' => [$skuA]], $itemsA);
        $c2 = $this->publishSimple(['name' => 'C2 10% A', 'type' => 'percent', 'value' => 1000, 'skus' => [$skuA]], $itemsA);
        $c3 = $this->publishSimple(['name' => 'C3 Free Deliv', 'type' => 'delivery', 'value' => 8000, 'skus' => [$skuA]], $itemsA);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$c2['campaign'], $c3['campaign']]]);

        // R2 HTTP surface verification: /desk/quote, /desk/pending, /desk/direct, /desk/preview & /desk/change all reject multi-campaign manual alternatives!
        $this->loginWith($this->device);
        $autoHttp = $this->desk('quote', ['items' => $itemsA, 'contact' => $this->contact()])->assertOk();
        foreach ($autoHttp->json('override_options.eligible_alternatives') as $opt) {
            self::assertCount(1, $opt['campaigns'], 'R2 violated: eligible_alternatives emitted multi-campaign option');
        }
        $multiOv = ['mode' => 'alternative', 'campaigns' => [$c2['campaign'], $c3['campaign']], 'reason_code' => 'customer_request'];
        $this->desk('quote', ['items' => $itemsA, 'contact' => $this->contact(), 'override' => $multiOv])->assertStatus(422);
        $this->desk('pending', [
            'items' => $itemsA, 'contact' => $this->contact(), 'agreed' => true, 'fingerprint' => str_repeat('a', 64),
            'override' => $multiOv + ['customer_agreed' => true],
        ])->assertStatus(422);
        $this->desk('direct', [
            'items' => $itemsA, 'contact' => $this->contact(), 'agreed' => true, 'fingerprint' => str_repeat('a', 64),
            'override' => $multiOv + ['customer_agreed' => true],
        ])->assertStatus(422);

        // Create a real Rev 1 (bdt-net-v4) + Rev 2 (bdt-net-v5 adding B) order as canonical SQL tamper baseline.
        $ovC2 = ['mode' => 'alternative', 'campaigns' => [$c2['campaign']], 'reason_code' => 'customer_request'];
        $q1 = $this->orders->quote($this->manual, $itemsA, Zone::Inside, '', $ovC2);
        $ref = $this->orders->createConfirmed(
            $this->manual,
            random_bytes(32),
            $this->body($q1, ['items' => $itemsA, 'override' => $ovC2 + ['customer_agreed' => true, 'higher_payable_agreed' => true]]),
            Zone::Inside,
        )->reference;
        $orderObj = $this->order($ref);

        // HTTP edit preview & change reject multi-campaign override (422)!
        $this->desk('preview', $this->command($ref, 'edit', ['items' => $itemsA, 'override' => $multiOv]))->assertStatus(422);
        $this->desk('change', $this->command($ref, 'edit', [
            'items' => $itemsA, 'agreed' => true, 'fingerprint' => str_repeat('a', 64),
            'override' => $multiOv + ['customer_agreed' => true],
        ]))->assertStatus(422);

        $flow = new Lifecycle;
        $addCmd = $this->command($ref, 'edit', ['items' => $itemsAB]);
        $addPrev = $flow->preview($this->manual, $addCmd);
        $flow->perform($this->manual, random_bytes(32), $addCmd + ['agreed' => true, 'fingerprint' => $addPrev['proposal']['fingerprint']]);

        $rev2 = DB::table('order_revisions')->where('order_id', $orderObj->id)->where('revision', 2)->sole();
        $rev2Doc = json_decode($rev2->pricing, true, flags: JSON_THROW_ON_ERROR);
        $rev2Lines = DB::table('order_lines')->where('revision_id', $rev2->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        // Helper for testing MariaDB SEAL_V5 rejections on a tampered Rev 3 (bdt-net-v5) insert on $orderObj!
        $assertV5SqlRejects = function (array $doc, string $expectedError, ?int $revOverride = null, ?string $sourceOverride = null) use ($orderObj, $rev2Lines): void {
            DB::beginTransaction();
            try {
                $opId = hash('sha256', random_bytes(32));
                DB::table('operations')->insert([
                    'id' => $opId, 'request_digest' => hash('sha256', 'v5-tamper'), 'action' => 'order.change', 'result' => null,
                ]);
                $recordedAt = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
                if (isset($doc['provenance']['amendment_attestation']) && is_array($doc['provenance']['amendment_attestation'])) {
                    $doc['provenance']['amendment_attestation']['recorded_at'] = $recordedAt;
                }
                $targetOid = $orderObj->id;
                $targetRev = $revOverride ?? 3;
                if ($sourceOverride !== null) {
                    $targetOid = DB::table('orders')->insertGetId([
                        'reference' => bin2hex(random_bytes(16)), 'source' => $sourceOverride, 'status' => 'building', 'revision' => null,
                        'duplicate_key' => hash('sha256', random_bytes(16)), 'possible_duplicate' => false,
                    ]);
                }
                $scen0 = $doc['scenarios'][0];
                $rid = DB::table('order_revisions')->insertGetId([
                    'order_id' => $targetOid, 'revision' => $targetRev, 'operation_id' => $opId, 'fingerprint' => hash('sha256', 'fp'),
                    'policy_version' => 1, 'terms' => 'Test terms', 'pricing_version' => PreservedOverridePrice::VERSION,
                    'contact' => Crypt::encryptString(json_encode($this->contact(), JSON_THROW_ON_ERROR)),
                    'phone_index' => hash('sha256', 'p'), 'zone' => 'inside', 'delivery_agreed' => 1,
                    'subtotal' => (int) $doc['gross'], 'fee_min' => $scen0['fee'], 'fee_max' => $scen0['fee'],
                    'total_min' => $scen0['total'], 'total_max' => $scen0['total'],
                    'pricing' => json_encode($doc, JSON_THROW_ON_ERROR),
                    'agreed_at' => $recordedAt,
                ]);
                foreach ($rev2Lines as $l) {
                    DB::table('order_lines')->insert([
                        'revision_id' => $rid, 'sku_id' => $l['sku_id'], 'edition_id' => $l['edition_id'],
                        'name' => $l['name'], 'kind' => $l['kind'], 'colour' => $l['colour'], 'size' => $l['size'],
                        'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'line_total' => $l['line_total'],
                    ]);
                }
                DB::table('order_seals')->insert(['order_id' => $targetOid, 'revision' => $targetRev, 'line_count' => count($rev2Lines)]);
                self::fail("MariaDB SEAL_V5 accepted tampered bdt-net-v5 document (expected: {$expectedError}).");
            } catch (QueryException $e) {
                self::assertStringContainsString($expectedError, $e->getMessage());
            } finally {
                DB::rollBack();
            }
        };

        // Build a valid-looking Rev 3 candidate doc anchored to Rev 2 before applying specific tampers.
        $baseRev3 = $rev2Doc;
        $baseRev3['provenance']['prior_revision'] = 2;
        $baseRev3['provenance']['prior_seal'] = hash('sha256', (string) $rev2->pricing);
        $baseRev3['provenance']['amendment_attestation']['commercial_terms_changed'] = false;
        $baseRev3['provenance']['amendment_attestation']['renewed_agreement_recorded'] = false;
        $baseRev3['provenance']['amendment_attestation']['kind'] = OverrideRequest::PRESERVED_AMENDMENT_RECORDED_KIND;
        $baseRev3['prior_comparison']['prior_gross'] = 180000;
        $baseRev3['prior_comparison']['prior_total_min'] = 176000;
        $baseRev3['prior_comparison']['prior_total_max'] = 176000;
        $baseRev3['prior_comparison']['comparison'][0] = PreservedOverridePrice::buildPriorComparisonRow($rev2Doc['scenarios'][0], $rev2Doc['scenarios'][0]);

        // SQL tamper 1: bdt-net-v5 on revision 1 rejected!
        $assertV5SqlRejects($baseRev3, 'amended Instagram orders only', revOverride: 1, sourceOverride: 'instagram');
        // SQL tamper 2: website source rejected!
        $assertV5SqlRejects($baseRev3, 'amended Instagram orders only', revOverride: 2, sourceOverride: 'website');
        // SQL tamper 3: tampered origin_seal rejected!
        $tOrigSeal = $baseRev3;
        $tOrigSeal['provenance']['origin_seal'] = str_repeat('0', 64);
        $assertV5SqlRejects($tOrigSeal, 'Invalid preserved origin provenance');
        // SQL tamper 4: tampered prior_seal rejected!
        $tPriorSeal = $baseRev3;
        $tPriorSeal['provenance']['prior_seal'] = str_repeat('0', 64);
        $assertV5SqlRejects($tPriorSeal, 'Invalid preserved prior provenance');
        // SQL tamper 5: tampered origin_attestation (concealing higher_payable_agreed) rejected!
        $tOrigAtt = $baseRev3;
        $tOrigAtt['provenance']['origin_attestation']['higher_payable_agreed'] = false;
        $assertV5SqlRejects($tOrigAtt, 'Tampered preserved origin attestation');
        // SQL tamper 6: tampered override campaigns rejected!
        $tCamp = $baseRev3;
        $tCamp['override']['campaigns'] = [$c1['campaign']];
        $assertV5SqlRejects($tCamp, 'Tampered preserved override terms');
        // SQL tamper 7: stale amendment owner epoch rejected!
        $tEpoch = $baseRev3;
        $tEpoch['provenance']['amendment_attestation']['epoch'] = 99;
        $assertV5SqlRejects($tEpoch, 'Unauthorized preserved override operation');
        // SQL tamper 8: forged basis_differs with non-null scenarios rejected!
        $tHistNull = $baseRev3;
        $tHistNull['historical_automatic']['status'] = 'basis_differs';
        $assertV5SqlRejects($tHistNull, 'Invalid preserved historical comparison');
        // SQL tamper 9: forged origin_comparison totals rejected!
        $tOrigComp = $baseRev3;
        $tOrigComp['origin_comparison']['automatic_scenarios'][0]['total'] = 116000;
        $tOrigComp['origin_comparison']['comparison'][0]['automatic_total'] = 116000;
        $tOrigComp['origin_comparison']['comparison'][0]['payable_delta'] = 0;
        $tOrigComp['origin_comparison']['comparison'][0]['higher_payable'] = false;
        $assertV5SqlRejects($tOrigComp, 'Invalid preserved origin comparison');

        // SQL R2 tamper: direct MariaDB INSERT of a NEW multi-campaign bdt-net-v4 [C2, C3] rejected by SEAL_V5!
        DB::beginTransaction();
        try {
            $active = Offers::activeSet();
            $scopedA = Agreement::scope([['sku_id' => $skuA, 'edition_id' => (int) $rev2Lines[0]['edition_id'], 'quantity' => 1, 'unit_price' => 120000, 'line_total' => 120000]]);
            $multiHist = OverrideRequest::fromStoredData([
                'mode' => 'alternative', 'campaigns' => [$c2['campaign'], $c3['campaign']], 'discretionary_discount' => null,
                'reason_code' => 'customer_request', 'reason_detail' => null,
                'attestation' => ['customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => false],
            ]);
            $recordedAt = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $multiPrice = AdvancedEvaluator::evaluateOverride(
                $scopedA, [8000], $active['rules'], $active['compatibility'], now('UTC')->toDateTimeString(), null,
                $active['availability'], $active['compatibility_version'], $multiHist, 'owner:1', 1, allowHistoricalMultiCampaign: true,
            )->withRecordedAt($recordedAt);
            $opId = hash('sha256', random_bytes(32));
            DB::table('operations')->insert(['id' => $opId, 'request_digest' => hash('sha256', 'r2-sql'), 'action' => 'order.pending', 'result' => null]);
            $oid = DB::table('orders')->insertGetId([
                'reference' => bin2hex(random_bytes(16)), 'source' => 'instagram', 'status' => 'building', 'revision' => null,
                'duplicate_key' => hash('sha256', random_bytes(16)), 'possible_duplicate' => false,
            ]);
            $rid = DB::table('order_revisions')->insertGetId([
                'order_id' => $oid, 'revision' => 1, 'operation_id' => $opId, 'fingerprint' => hash('sha256', 'r2-fp'),
                'policy_version' => 1, 'terms' => 'Test terms', 'pricing_version' => OverridePrice::VERSION,
                'contact' => Crypt::encryptString(json_encode($this->contact(), JSON_THROW_ON_ERROR)),
                'phone_index' => hash('sha256', 'p'), 'zone' => 'inside', 'delivery_agreed' => 1,
                'subtotal' => 120000, 'fee_min' => 0, 'fee_max' => 0, 'total_min' => 108000, 'total_max' => 108000,
                'pricing' => $multiPrice->encode(), 'agreed_at' => $recordedAt,
            ]);
            DB::table('order_lines')->insert([
                'revision_id' => $rid, 'sku_id' => $skuA, 'edition_id' => $rev2Lines[0]['edition_id'],
                'name' => $rev2Lines[0]['name'], 'kind' => $rev2Lines[0]['kind'], 'colour' => null, 'size' => null,
                'quantity' => 1, 'unit_price' => 120000, 'line_total' => 120000,
            ]);
            DB::table('order_seals')->insert(['order_id' => $oid, 'revision' => 1, 'line_count' => 1]);
            self::fail('MariaDB SEAL_V5 accepted new multi-campaign bdt-net-v4 insert');
        } catch (QueryException $e) {
            self::assertStringContainsString('Alternative override must select exactly one campaign', $e->getMessage());
        } finally {
            DB::rollBack();
        }

        // PHP Agreement::replay() rejects subtle coherent tampering of bdt-net-v5:
        // 1) Pretending restricted C2-only (1,760) is the equivalent historical automatic quote!
        $fakeAuto = $rev2Doc;
        $fakeAuto['historical_automatic']['scenarios'] = $rev2Doc['scenarios'];
        $fakeAuto['historical_automatic']['comparison'] = [OverridePrice::buildComparisonRow($rev2Doc['scenarios'][0], $rev2Doc['scenarios'][0])];
        $fakeRev1 = clone $rev2;
        $fakeRev1->pricing = json_encode($fakeAuto, JSON_THROW_ON_ERROR);
        $this->denied(409, fn () => Agreement::replay($fakeRev1, $rev2Lines, 'instagram'));

        // 2) Falsely claiming basis_differs when C1 was actually equivalent!
        $fakeDiff = $rev2Doc;
        $fakeDiff['historical_automatic'] = ['status' => 'basis_differs', 'scenarios' => null, 'comparison' => null];
        $fakeRev2 = clone $rev2;
        $fakeRev2->pricing = json_encode($fakeDiff, JSON_THROW_ON_ERROR);
        $this->denied(409, fn () => Agreement::replay($fakeRev2, $rev2Lines, 'instagram'));
    }
}
