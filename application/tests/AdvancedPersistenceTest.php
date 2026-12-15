<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\Ledger;
use App\Inventory\Inventory;
use App\Orders\Lifecycle;
use App\Orders\Requote;
use App\Orders\StudioRead;
use App\Orders\Zone;
use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Agreement;
use App\Pricing\Offers;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

final class AdvancedPersistenceTest extends OrderTestCase
{
    /** @var list<int> */
    private array $campaigns = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['commerce.advanced_promotions' => true]);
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
            config(['commerce.advanced_promotions' => false]);
            parent::tearDown();
        }
    }

    /**
     * @param  array<string,mixed>  $rule
     * @param  list<array{sku:int,quantity:int}>  $sampleItems
     * @param  array<string,mixed>  $prior
     * @return array<string,mixed>
     */
    private function publishAdvanced(array $rule, array $sampleItems, ?int $limit = null, array $prior = []): array
    {
        $draft = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'draft', 'rule' => $rule, 'capacity' => $limit] + $prior);
        $this->campaigns[] = $draft['campaign'];
        $sample = ['zone' => 'inside', 'items' => $sampleItems] + $draft;
        $review = Offers::preview($this->manual, $sample);

        return Offers::changeAdvanced($this->manual, random_bytes(32), [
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

        return ['reference' => $ref, 'action' => $action, 'version' => $order->version, 'revision' => $order->revision] + $extra;
    }

    /** @param array<string,mixed> $second */
    private function race(callable $winner, array $second, string $expected = '409'): void
    {
        $peer = new Process([PHP_BINARY, __DIR__.'/lifecycle-worker.php']);
        $peer->setInput(json_encode($second, JSON_THROW_ON_ERROR));
        DB::listen(function (QueryExecuted $event) use ($peer) {
            if ($peer->isStarted() || ! preg_match('/^insert into .(order_events|stock_events|financial_events|redx_entries). /', $event->sql)) {
                return;
            }
            $peer->start();
            self::assertTrue($peer->waitUntil(fn ($type, $out) => str_contains($out, ':')));
            $id = (int) $peer->getOutput();
            $limit = microtime(true) + 5;
            do {
                usleep(10000);
                $waiting = DB::table('information_schema.PROCESSLIST')->where('ID', $id)
                    ->where('INFO', 'like', '%users%for update%')->exists();
            } while (! $waiting && microtime(true) < $limit);
            self::assertTrue($waiting);
        });
        $winner();
        self::assertSame(0, $peer->wait());
        self::assertSame($expected, explode(':', $peer->getOutput())[1]);
    }

    public function test_canonical_v3_persistence_replay_and_safe_serialization(): void
    {
        $sku = $this->piece(120000, 10);
        $items = [['sku' => $sku, 'quantity' => 5]];

        $bxgy = $this->publishAdvanced([
            'name' => 'BOGO 80% max 2',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 8000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items);
        $delivery = $this->publishAdvanced([
            'name' => 'Free Inside Delivery',
            'type' => 'delivery',
            'value' => 8000,
            'coupon' => 'PRIV-CODE-99',
            'skus' => [$sku],
        ], $items);
        $compat = Offers::setCompatibility($this->manual, random_bytes(32), [[$bxgy['campaign'], $delivery['campaign']]]);

        $quote = $this->orders->quote($this->web, $items, Zone::Inside, 'PRIV-CODE-99');
        self::assertInstanceOf(AdvancedPrice::class, $quote->price);
        self::assertSame('bdt-net-v3', $quote->terms['pricing_version']);
        // Independently calculated: 5 x 1200 = 6000 gross; 2 rewards at 80% off = 1920 off -> 4080 net; delivery 80 -> 0.
        self::assertSame(600000, $quote->terms['subtotal']);
        self::assertSame(0, $quote->terms['fee_max']);
        self::assertSame(408000, $quote->terms['total_max']);
        self::assertSame($compat['version'], $quote->price->data['compatibility']['version']);

        // Customer JSON serialization must strip internal segments, exact bps, compatibility, applicable, and coupon digest.
        $serialized = json_encode($quote, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('segments', $serialized);
        self::assertStringNotContainsString('exact_discount_bps', $serialized);
        self::assertStringNotContainsString('exact_benefit_bps', $serialized);
        self::assertStringNotContainsString('compatibility', $serialized);
        self::assertStringNotContainsString('applicable', $serialized);
        self::assertStringNotContainsString('PRIV-CODE-99', $serialized);
        self::assertStringNotContainsString($quote->price->data['coupon'], $serialized);
        $decodedQuote = json_decode($serialized, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$bxgy['campaign'], $delivery['campaign']], $decodedQuote['price'][0]['campaigns']);
        self::assertTrue($decodedQuote['price'][0]['coupon']);

        $body = $this->body($quote, ['items' => $items, 'coupon' => 'PRIV-CODE-99']);
        $receipt = $this->orders->submit($this->web, random_bytes(32), $body, Zone::Inside);
        (new Lifecycle)->perform($this->manual, random_bytes(32), $this->command($receipt->reference, 'confirm'));

        $order = $this->order($receipt->reference);
        $revision = DB::table('order_revisions')->where('order_id', $order->id)->where('revision', 1)->sole();
        self::assertSame('bdt-net-v3', $revision->pricing_version);
        $event = DB::table('financial_events')->where('order_id', $order->id)->where('entry', 1)->sole();
        $alloc = json_decode($event->allocation, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3, $alloc['version']);
        self::assertSame(hash('sha256', $revision->pricing), $alloc['seal']);

        // Mutate live catalogue price, end both offers, and clear compatibility; historical replay must stay identical.
        $product = DB::table('skus')->where('id', $sku)->value('product_id');
        $this->publish((int) $product, 999900);
        Offers::setCompatibility($this->manual, random_bytes(32), []);
        Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'end'] + $bxgy);
        Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'end'] + $delivery);

        self::assertSame(408000, Ledger::read($order)->summary()['total']);

        // Studio read path must expose safe whole-taka selected summaries without internal segments or exact bps.
        $studio = DB::transaction(function () use ($order) {
            $this->manual->authorize();

            return (new StudioRead)->page(['screen' => 'order', 'id' => $order->id]);
        });
        $studioJson = json_encode($studio['order']->price, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('exact_benefit_bps', $studioJson);
        self::assertStringNotContainsString('segments', $studioJson);
        self::assertStringNotContainsString($quote->price->data['coupon'], $studioJson);
        self::assertCount(2, $studio['order']->price[0]['selected']);
    }

    public function test_tampered_v3_pricing_seals_and_compatibility_rejected_at_sql_and_replay(): void
    {
        $sku = $this->piece(120000, 10);
        $items = [['sku' => $sku, 'quantity' => 3]];

        $c1 = $this->publishAdvanced([
            'name' => 'BxGy 50%',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items);
        $c2 = $this->publishAdvanced([
            'name' => 'Free Delivery',
            'type' => 'delivery',
            'value' => 8000,
            'skus' => [$sku],
        ], $items);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$c1['campaign'], $c2['campaign']]]);

        $quote = $this->orders->quote($this->manual, $items, Zone::Inside);
        $body = $this->body($quote, ['items' => $items]);
        $beforeOrders = DB::table('orders')->count();

        // 1. SQL trigger negative controls: every tamper must roll back completely before order or stock commit.
        $tampers = [
            // Tamper segment unit_net (violates unit_net + unit_discount = unit_price and line net sum)
            "order_revisions FOR EACH ROW SET NEW.pricing=JSON_SET(NEW.pricing,'$.scenarios[0].lines[0].segments[0].unit_net',0)",
            // Tamper segment contiguity (overlapping ordinals starting at 1)
            "order_revisions FOR EACH ROW SET NEW.pricing=JSON_SET(NEW.pricing,'$.scenarios[0].lines[0].segments[1].from',1)",
            // Tamper D1 rounding ceiling (discount increased without matching exact_discount_bps)
            "order_revisions FOR EACH ROW SET NEW.pricing=JSON_SET(NEW.pricing,'$.scenarios[0].exact_discount_bps',100)",
            // Tamper compatibility version to null while keeping non-empty pairs
            "order_revisions FOR EACH ROW SET NEW.pricing=JSON_SET(NEW.pricing,'$.compatibility.version',NULL)",
            // Tamper compatibility version to older snapshot that doesn't contain pair
            "order_revisions FOR EACH ROW SET NEW.pricing=JSON_SET(NEW.pricing,'$.compatibility.version',1)",
            // Tamper financial_events allocation seal / version
            "financial_events FOR EACH ROW PRECEDES net_terms SET NEW.allocation=JSON_SET(NEW.allocation,'$.version',2)",
            "financial_events FOR EACH ROW PRECEDES net_terms SET NEW.allocation=JSON_SET(NEW.allocation,'$.seal',REPEAT('0',64))",
        ];

        foreach ($tampers as $triggerBody) {
            DB::unprepared('CREATE TRIGGER tamper_v3 BEFORE INSERT ON '.$triggerBody);
            try {
                $this->orders->createConfirmed($this->manual, random_bytes(32), $body, Zone::Inside);
                self::fail('Tampered v3 record accepted: '.$triggerBody);
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            } finally {
                DB::statement('DROP TRIGGER tamper_v3');
            }
            self::assertSame($beforeOrders, DB::table('orders')->count());
            self::assertSame(0, Inventory::balances([$sku])[$sku]->reserved);
        }

        // 2. offer_compatibilities immutability triggers reject UPDATE and DELETE.
        foreach ([
            fn () => DB::table('offer_compatibilities')->update(['pairs' => '[]']),
            fn () => DB::table('offer_compatibilities')->delete(),
        ] as $mutateCompat) {
            try {
                $mutateCompat();
                self::fail('Immutable offer_compatibilities mutation accepted');
            } catch (QueryException $e) {
                self::assertSame('45000', $e->errorInfo[0]);
            }
        }

        // 3. Commercial-validity negative control on canonical replay:
        // Persist a valid order, then verify Agreement::replay() rejects a structurally valid document
        // that suppresses an authorized compatibility pair (proving structural validation alone is not trusted).
        $ref = $this->orders->createConfirmed($this->manual, random_bytes(32), $body, Zone::Inside)->reference;
        $order = $this->order($ref);
        $rev = DB::table('order_revisions')->where('order_id', $order->id)->sole();
        $orderLines = DB::table('order_lines')->where('revision_id', $rev->id)->orderBy('id')->get()->map(fn ($l) => (array) $l)->values()->all();

        $suppressedData = json_decode($rev->pricing, true, flags: JSON_THROW_ON_ERROR);
        $suppressedData['compatibility']['pairs'] = [];
        $fakeRev = clone $rev;
        $fakeRev->pricing = json_encode($suppressedData, JSON_THROW_ON_ERROR);
        $this->denied(409, fn () => Agreement::replay($fakeRev, $orderLines));
    }

    public function test_publication_and_compatibility_workload_and_version_guards(): void
    {
        $sku = $this->piece(100000, 10);
        $items = [['sku' => $sku, 'quantity' => 2]];

        // 1. Default inactive flag blocks advanced authoring and compatibility updates.
        config(['commerce.advanced_promotions' => false]);
        $this->denied(403, fn () => Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'draft',
            'rule' => [
                'name' => 'Blocked BxGy',
                'type' => 'bxgy',
                'reward_type' => 'percent',
                'value' => 5000,
                'buy_quantity' => 1,
                'get_quantity' => 1,
                'max_repetitions' => 1,
                'qualifier' => ['skus' => [$sku]],
                'reward' => ['skus' => [$sku]],
            ],
        ]));
        $this->denied(403, fn () => Offers::setCompatibility($this->manual, random_bytes(32), []));
        config(['commerce.advanced_promotions' => true]);

        // 2. Legacy simple Offers::change() rejects advanced types even when advanced flag is enabled.
        $this->denied(422, fn () => Offers::change($this->manual, random_bytes(32), [
            'action' => 'draft',
            'rule' => [
                'name' => 'Simple Path BxGy',
                'type' => 'bxgy',
                'reward_type' => 'percent',
                'value' => 5000,
                'buy_quantity' => 1,
                'get_quantity' => 1,
                'max_repetitions' => 1,
                'qualifier' => ['skus' => [$sku]],
                'reward' => ['skus' => [$sku]],
            ],
        ]));

        // 3. Draft rejects spend-BxGy exceeding 256 cumulative scans with actionable validation message.
        try {
            Offers::changeAdvanced($this->manual, random_bytes(32), [
                'action' => 'draft',
                'rule' => [
                    'name' => 'Excessive Spend BxGy',
                    'type' => 'bxgy',
                    'reward_type' => 'percent',
                    'value' => 1000,
                    'buy_quantity' => 1,
                    'get_quantity' => 1,
                    'max_repetitions' => 300,
                    'spend' => 10000,
                    'qualifier' => ['skus' => [$sku]],
                    'reward' => ['skus' => [$sku]],
                ],
            ]);
            self::fail('Excessive spend-BxGy draft accepted');
        } catch (HttpException $e) {
            self::assertSame(422, $e->getStatusCode());
            self::assertStringContainsString('256', $e->getMessage());
        }

        // 4. Two overlapping percentage campaigns can be compatible; revising one to fixed must fail closed on publish!
        $c1 = $this->publishAdvanced(['name' => 'Pct 1', 'type' => 'percent', 'value' => 1000, 'skus' => [$sku]], $items);
        $c2 = $this->publishAdvanced(['name' => 'Pct 2', 'type' => 'percent', 'value' => 1500, 'skus' => [$sku]], $items);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$c1['campaign'], $c2['campaign']]]);

        // Also verify delivery+delivery compatibility rejection.
        $d1 = $this->publishAdvanced(['name' => 'Deliv 1', 'type' => 'delivery', 'value' => 4000, 'skus' => [$sku]], $items);
        $d2 = $this->publishAdvanced(['name' => 'Deliv 2', 'type' => 'delivery', 'value' => 6000, 'skus' => [$sku]], $items);
        $this->denied(422, fn () => Offers::setCompatibility($this->manual, random_bytes(32), [[$d1['campaign'], $d2['campaign']]]));

        // Revise C1 to fixed while C2 is published & compatible -> preview and publish both reject (422)!
        $c1Draft = Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'draft',
            'campaign' => $c1['campaign'],
            'version' => $c1['version'],
            'rule' => ['name' => 'Fixed 1', 'type' => 'fixed', 'value' => 10000, 'skus' => [$sku]],
        ]);
        $this->denied(422, fn () => Offers::preview($this->manual, ['zone' => 'inside', 'items' => $items] + $c1Draft));

        // 5. Pause C2 -> now revising C1 to fixed succeeds because C2 is paused -> then RESUME C2 MUST FAIL CLOSED (422)!
        $c2Paused = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'pause'] + $c2);
        $c1Review = Offers::preview($this->manual, ['zone' => 'inside', 'items' => $items] + $c1Draft);
        Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'publish',
            'reviewed' => true,
            'fingerprint' => $c1Review['fingerprint'],
            'zone' => 'inside',
            'items' => $items,
        ] + $c1Draft);
        $this->denied(422, fn () => Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'resume'] + $c2Paused));

        // Clearing compatibility allows C2 to resume cleanly.
        Offers::setCompatibility($this->manual, random_bytes(32), []);
        $c2Resumed = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'resume'] + $c2Paused);
        self::assertSame('published', $c2Resumed['state']);

        // 6. Fail closed on live advanced quote if advanced_promotions is turned off while advanced rule is published.
        $this->publishAdvanced([
            'name' => 'Active MixMatch',
            'type' => 'mix_match',
            'reward_type' => 'percent',
            'value' => 1000,
            'bundle_quantity' => 2,
            'max_repetitions' => 1,
            'skus' => [$sku],
        ], $items);
        config(['commerce.advanced_promotions' => false]);
        $this->denied(409, fn () => $this->orders->quote($this->web, $items, Zone::Inside));
        config(['commerce.advanced_promotions' => true]);
    }

    public function test_d2_multi_campaign_redemption_shared_v2_v3_capacity_partial_failure_and_concurrency(): void
    {
        $skuA = $this->piece(100000, 10);
        $skuB = $this->piece(200000, 10);
        $itemsA = [['sku' => $skuA, 'quantity' => 1]];
        $itemsBoth = [['sku' => $skuA, 'quantity' => 1], ['sku' => $skuB, 'quantity' => 2]];

        // 1. Publish simple Campaign A (cap = 2) and consume 1 slot via legacy bdt-net-v2 order.
        $campA = OfferFixture::publish($this->manual, $skuA, ['name' => 'Shared Cap A', 'type' => 'percent', 'value' => 1000], 2);
        $this->campaigns[] = $campA['campaign'];
        $legacyQuote = $this->orders->quote($this->manual, $itemsA, Zone::Inside);
        self::assertSame('bdt-net-v2', $legacyQuote->terms['pricing_version']);
        $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($legacyQuote, ['items' => $itemsA]), Zone::Inside);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campA['campaign'])['used']);

        // 2. Publish advanced Campaign B (cap = 1) and Campaign C (cap = 5), compatible with A and each other.
        $campB = $this->publishAdvanced([
            'name' => 'BxGy Cap B',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$skuB]],
            'reward' => ['skus' => [$skuB]],
        ], [['sku' => $skuB, 'quantity' => 2]], 1);
        $campC = $this->publishAdvanced([
            'name' => 'Delivery Cap C',
            'type' => 'delivery',
            'value' => 8000,
            'skus' => [$skuB],
        ], [['sku' => $skuB, 'quantity' => 2]], 5);
        Offers::setCompatibility($this->manual, random_bytes(32), [
            [$campA['campaign'], $campB['campaign']],
            [$campA['campaign'], $campC['campaign']],
            [$campB['campaign'], $campC['campaign']],
        ]);

        // 3. Two pending v3 orders selecting [A, B, C]: pending consumes zero capacity and zero stock.
        $q = $this->orders->quote($this->web, $itemsBoth, Zone::Inside);
        self::assertSame('bdt-net-v3', $q->terms['pricing_version']);
        self::assertSame([$campA['campaign'], $campB['campaign'], $campC['campaign']], $q->price->selectedCampaigns(0));
        // Gross: 1000 + 4000 = 5000; A: 100 off, B: 1000 off, C: 80 delivery off -> total 3900 (390000).
        self::assertSame(390000, $q->terms['total_max']);

        $p1 = $this->orders->submit($this->web, random_bytes(32), $this->body($q, ['items' => $itemsBoth]), Zone::Inside)->reference;
        $p2 = $this->orders->submit($this->web, random_bytes(32), $this->body($q, ['items' => $itemsBoth]), Zone::Inside)->reference;
        $p3 = $this->orders->submit($this->web, random_bytes(32), $this->body($q, ['items' => $itemsBoth]), Zone::Inside)->reference;
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campA['campaign'])['used']);
        self::assertSame(0, collect(Offers::listing())->firstWhere('campaign', $campB['campaign'])['used']);
        self::assertSame(0, collect(Offers::listing())->firstWhere('campaign', $campC['campaign'])['used']);
        self::assertSame(0, Inventory::balances([$skuB])[$skuB]->reserved);

        // 4. Concurrency race: P1 and P2 race for the last slot of A (slot 2/2) and B (slot 1/1).
        $flow = new Lifecycle;
        $this->race(
            fn () => $flow->perform($this->manual, random_bytes(32), $this->command($p1, 'confirm')),
            $this->command($p2, 'confirm'),
        );
        self::assertSame('confirmed', $this->order($p1)->status);
        self::assertSame('pending', $this->order($p2)->status);
        self::assertSame(2, collect(Offers::listing())->firstWhere('campaign', $campA['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campB['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campC['campaign'])['used']);
        self::assertSame(2, Inventory::balances([$skuB])[$skuB]->reserved);

        // 5. Partial-capacity failure on P3 (C has 4 slots left, A & B have 0): atomic rollback, zero partial consumption!
        $eventsBefore = DB::table('financial_events')->count();
        $this->denied(409, fn () => $flow->perform($this->manual, random_bytes(32), $this->command($p3, 'confirm')));
        self::assertSame('pending', $this->order($p3)->status);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campC['campaign'])['used']);
        self::assertSame(2, Inventory::balances([$skuB])[$skuB]->reserved);
        self::assertSame($eventsBefore, DB::table('financial_events')->count());

        // 6. Pre-dispatch cancel releases all selected campaigns once (including idempotent retry).
        $cancelKey = random_bytes(32);
        $cancelCmd = $this->command($p1, 'cancel');
        $flow->perform($this->manual, $cancelKey, $cancelCmd);
        $flow->perform($this->manual, $cancelKey, $cancelCmd);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campA['campaign'])['used']);
        self::assertSame(0, collect(Offers::listing())->firstWhere('campaign', $campB['campaign'])['used']);
        self::assertSame(0, collect(Offers::listing())->firstWhere('campaign', $campC['campaign'])['used']);
        self::assertSame(0, Inventory::balances([$skuB])[$skuB]->reserved);

        // 7. Pause/resume & new version of B never resets capacity: confirm P2, then pause/resume B -> usage stays 1/1!
        $flow->perform($this->manual, random_bytes(32), $this->command($p2, 'confirm'));
        $pausedB = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'pause'] + $campB);
        $resumedB = Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'resume'] + $pausedB);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $resumedB['campaign'])['used']);
        $this->denied(409, fn () => $flow->perform($this->manual, random_bytes(32), $this->command($p3, 'confirm')));

        // 8. Pack and dispatch P2 -> post-dispatch retains capacity permanently.
        $flow->perform($this->manual, random_bytes(32), $this->command($p2, 'pack', ['checked' => true]));
        $flow->perform($this->manual, random_bytes(32), $this->command($p2, 'dispatch', ['handed_over' => true, 'tracking' => 'ADV-001']));
        self::assertSame(2, collect(Offers::listing())->firstWhere('campaign', $campA['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campB['campaign'])['used']);
        self::assertSame(1, collect(Offers::listing())->firstWhere('campaign', $campC['campaign'])['used']);
    }

    public function test_quotes_pending_expiry_pause_unknown_zone_committed_retry_and_safe_large_integers(): void
    {
        $sku = $this->piece(120000, 10);
        $items = [['sku' => $sku, 'quantity' => 2]];
        $expiry = now('Asia/Dhaka')->addHour()->format('Y-m-d\TH:i');

        $bxgy = $this->publishAdvanced([
            'name' => 'Expiring BOGO 50%',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'end' => $expiry,
            'qualifier' => ['skus' => [$sku]],
            'reward' => ['skus' => [$sku]],
        ], $items);
        $deliv = $this->publishAdvanced([
            'name' => 'Outside Delivery Off',
            'type' => 'delivery',
            'value' => 12000,
            'skus' => [$sku],
        ], $items);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$bxgy['campaign'], $deliv['campaign']]]);

        // 1. Zone::Unknown quote preserves two independently evaluated delivery scenarios.
        $quote = $this->orders->quote($this->web, $items, Zone::Unknown);
        self::assertCount(2, $quote->price->data['scenarios']);
        // Gross 2400; BOGO 50% off 1 unit = 600 off -> net 1800; inside fee 80->0 (total 1800), outside fee 120->0 (total 1800).
        self::assertSame(180000, $quote->terms['total_min']);
        self::assertSame(180000, $quote->terms['total_max']);
        self::assertFalse($quote->terms['delivery_agreed']);

        $key = random_bytes(32);
        $body = $this->body($quote, ['items' => $items]);
        $receipt = $this->orders->submit($this->web, $key, $body, Zone::Unknown);

        // 2. Travel past expiry and pause delivery offer: exact committed retry succeeds; fresh submit triggers Requote!
        $this->travel(2)->hours();
        Offers::changeAdvanced($this->manual, random_bytes(32), ['action' => 'pause'] + $deliv);

        self::assertSame($receipt->reference, $this->orders->submit($this->web, $key, $body, Zone::Unknown)->reference);
        try {
            $this->orders->submit($this->web, random_bytes(32), $body, Zone::Unknown);
            self::fail('Expired quote accepted on fresh submission');
        } catch (Requote $e) {
            self::assertSame(252000, $e->current->terms['total_max']);
        }

        // 3. Resolve Zone::Unknown to Zone::Outside after expiry/pause -> preserves exact agreed terms!
        $flow = new Lifecycle;
        $editCmd = $this->command($receipt->reference, 'edit', ['items' => $items, 'zone' => 'outside']);
        $proposal = $flow->preview($this->manual, $editCmd)['proposal'];
        self::assertSame(180000, $proposal['terms']['total_max']);
        $flow->perform($this->manual, random_bytes(32), $editCmd + ['agreed' => true, 'fingerprint' => $proposal['fingerprint']]);
        $flow->perform($this->manual, random_bytes(32), $this->command($receipt->reference, 'confirm'));
        self::assertSame(180000, Ledger::read($this->order($receipt->reference))->summary()['total']);
        $this->travelBack();

        // 4. Safe JavaScript integer boundary & server-side authoritative payload test:
        // Choose a legal unit price (10^12 taka = 100_000_000_000_000 poisha, <= MAX_AMOUNT = 9_007_199_254_740_991)
        // with 33.33% off (3333 bps) across 4 units -> exact_discount_bps = 4 * 10^12 * 3333 = 13_332_000_000_000_000 > JS MAX_SAFE_INTEGER!
        $bigSku = $this->piece(100_000_000_000_000, 10);
        $bigItems = [['sku' => $bigSku, 'quantity' => 4]];
        $this->publishAdvanced([
            'name' => 'Big Rational BxGy',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 3333,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 2,
            'qualifier' => ['skus' => [$bigSku]],
            'reward' => ['skus' => [$bigSku]],
        ], $bigItems);
        // 2 rewarded units x 10^12 taka x 3333 bps = 6_666_000_000_000_000; make it 3 rewarded units with buy 1 get 3 -> 9_999_000_000_000_000 > 9_007_199_254_740_991!
        $bigSku2 = $this->piece(100_000_000_000_000, 10);
        $bigItems2 = [['sku' => $bigSku2, 'quantity' => 4]];
        $this->publishAdvanced([
            'name' => 'Big Rational Exceeding JS Safe Int',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 3333,
            'buy_quantity' => 1,
            'get_quantity' => 3,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$bigSku2]],
            'reward' => ['skus' => [$bigSku2]],
        ], $bigItems2);

        $bigQuote = $this->orders->quote($this->manual, $bigItems2, Zone::Inside);
        $exactBps = $bigQuote->price->data['scenarios'][0]['exact_discount_bps'];
        self::assertSame(9_999_000_000_000_000, $exactBps);
        self::assertGreaterThan(9_007_199_254_740_991, $exactBps);

        // Client JSON must contain ZERO integers exceeding JavaScript Number.MAX_SAFE_INTEGER.
        $clientData = json_decode(json_encode($bigQuote, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        array_walk_recursive($clientData, static function (mixed $v): void {
            if (is_int($v)) {
                self::assertLessThanOrEqual(9_007_199_254_740_991, abs($v));
            }
        });

        // Server persists and canonically replays exact 64-bit exact_discount_bps without precision loss.
        $bigRef = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($bigQuote, ['items' => $bigItems2]), Zone::Inside)->reference;
        self::assertSame($bigQuote->terms['total_max'], Ledger::read($this->order($bigRef))->summary()['total']);
    }
}
