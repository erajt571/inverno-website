<?php

declare(strict_types=1);

namespace Tests;

use App\Pricing\Offers;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class StudioAdvancedUiTest extends OrderTestCase
{
    /** @var list<int> */
    private array $campaigns = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'commerce.advanced_promotions' => false,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
            'app.index_shop' => true,
        ]);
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
     * @param  array<string,mixed>  $payload
     * @return TestResponse<Response>
     */
    private function postDesk(string $task, array $payload): TestResponse
    {
        return $this->call(
            'POST',
            self::ORIGIN.'/desk/'.$task,
            [],
            $this->cookie === '' ? [] : ['__Host-inverno-studio' => $this->cookie],
            [],
            [
                'HTTP_ORIGIN' => self::ORIGIN,
                'HTTP_X_CSRF_TOKEN' => $this->csrf,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param  array<string,mixed>  $data
     * @return TestResponse<Response>
     */
    private function deskData(string $task, array $data, ?string $zone = null): TestResponse
    {
        $payload = ['data' => $data, 'key' => bin2hex(random_bytes(32))];
        if ($zone !== null) {
            $payload['zone'] = $zone;
        }

        return $this->postDesk($task, $payload);
    }

    private function configureCommerce(bool $advanced): void
    {
        config([
            'commerce.advanced_promotions' => $advanced,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']],
            'app.index_shop' => true,
        ]);
    }

    public function test_default_disabled_studio_read_and_write_guards(): void
    {
        $sku = $this->piece(120000, 10);
        $this->loginWith($this->device);
        $this->configureCommerce(false);

        $offersPage = $this->deskData('read', ['screen' => 'offers', 'id' => 0])->assertOk();
        self::assertFalse($offersPage->json('advanced'));
        self::assertNull($offersPage->json('compatibility'));

        $editPage = $this->deskData('read', ['screen' => 'edit', 'id' => 0])->assertOk();
        self::assertFalse($editPage->json('overrides_enabled'));

        // Advanced templates & compatibility & overrides stay blocked when default disabled.
        $this->deskData('offer', [
            'action' => 'draft',
            'rule' => [
                'name' => 'Blocked Mix',
                'type' => 'mix_match',
                'reward_type' => 'fixed',
                'value' => 20000,
                'bundle_quantity' => 2,
                'max_repetitions' => 1,
                'skus' => [$sku],
            ],
        ])->assertStatus(422);

        $this->deskData('compatibility', ['pairs' => []])->assertStatus(403);

        $this->deskData('quote', [
            'items' => [['sku' => $sku, 'quantity' => 1]],
            'contact' => [
                'name' => 'Fixture Guest',
                'phone' => '01700000000',
                'district' => 'Sample',
                'area' => 'Example',
                'address' => 'Test Lane',
            ],
            'override' => ['mode' => 'discretionary', 'discount' => 10000, 'reason_code' => 'customer_request'],
        ], 'inside')->assertStatus(403);

        // Simple offer creation & preview explanation still work cleanly in default-disabled mode.
        $simpleDraft = $this->deskData('offer', [
            'action' => 'draft',
            'rule' => ['name' => 'Simple 10%', 'type' => 'percent', 'value' => 1000, 'skus' => [$sku]],
        ])->assertOk()->json();
        $this->campaigns[] = (int) $simpleDraft['campaign'];

        $sample = $this->deskData('sample', [
            'campaign' => $simpleDraft['campaign'],
            'version' => $simpleDraft['version'],
            'items' => [['sku' => $sku, 'quantity' => 1]],
            'zone' => 'inside',
        ])->assertOk();
        self::assertTrue($sample->json('explanation.qualified'));
        self::assertStringContainsString('৳120', (string) $sample->json('explanation.reason'));
    }

    public function test_studio_advanced_promotion_authoring_lifecycle_compatibility_and_stale_recovery(): void
    {
        $skuA = $this->piece(120000, 12);
        $skuB = $this->piece(60000, 12);
        $this->loginWith($this->device);
        $this->configureCommerce(true);

        $offersPage = $this->deskData('read', ['screen' => 'offers', 'id' => 0])->assertOk();
        self::assertTrue($offersPage->json('advanced'));
        self::assertIsArray($offersPage->json('compatibility'));

        $editPage = $this->deskData('read', ['screen' => 'edit', 'id' => 0])->assertOk();
        self::assertTrue($editPage->json('overrides_enabled'));

        // 1. Create BxGy draft via real Studio HTTP /desk/offer.
        $bxgyDraft = $this->deskData('offer', [
            'action' => 'draft',
            'capacity' => 1,
            'rule' => [
                'name' => 'Studio BOGO 50%',
                'type' => 'bxgy',
                'reward_type' => 'percent',
                'value' => 5000,
                'buy_quantity' => 1,
                'get_quantity' => 1,
                'max_repetitions' => 1,
                'qualifier' => ['skus' => [$skuA]],
                'reward' => ['skus' => [$skuA]],
            ],
        ])->assertOk()->json();
        $this->campaigns[] = (int) $bxgyDraft['campaign'];

        // Preview ineligible basket (qty 1) -> honest server explanation.
        $ineligible = $this->deskData('sample', [
            'campaign' => $bxgyDraft['campaign'],
            'version' => $bxgyDraft['version'],
            'items' => [['sku' => $skuA, 'quantity' => 1]],
            'zone' => 'inside',
        ])->assertOk();
        self::assertFalse($ineligible->json('explanation.qualified'));
        self::assertStringContainsString('Needs at least', (string) $ineligible->json('explanation.reason'));

        // Preview eligible basket (qty 2) -> exact server math + studio line summary.
        $eligible = $this->deskData('sample', [
            'campaign' => $bxgyDraft['campaign'],
            'version' => $bxgyDraft['version'],
            'items' => [['sku' => $skuA, 'quantity' => 2]],
            'zone' => 'inside',
        ])->assertOk();
        self::assertTrue($eligible->json('explanation.qualified'));
        self::assertSame(60000, $eligible->json('sample.0.discount'));
        self::assertSame('Studio BOGO 50%', $eligible->json('sample.0.selected.0.name'));
        self::assertSame(180000, $eligible->json('sample.0.lines.0.net'));

        // Publish via Studio HTTP with reviewed fingerprint.
        $bxgyLive = $this->deskData('offer', [
            'action' => 'publish',
            'campaign' => $bxgyDraft['campaign'],
            'version' => $bxgyDraft['version'],
            'items' => [['sku' => $skuA, 'quantity' => 2]],
            'zone' => 'inside',
            'fingerprint' => $eligible->json('fingerprint'),
            'reviewed' => true,
        ])->assertOk()->json();

        // 2. Create & publish Delivery offer + Mix & Match scheduled offer via Studio HTTP.
        $delivDraft = $this->deskData('offer', [
            'action' => 'draft',
            'rule' => ['name' => 'Studio Free Delivery', 'type' => 'delivery', 'value' => 8000, 'skus' => [$skuA]],
        ])->assertOk()->json();
        $this->campaigns[] = (int) $delivDraft['campaign'];
        $delivPrev = $this->deskData('sample', [
            'campaign' => $delivDraft['campaign'],
            'version' => $delivDraft['version'],
            'items' => [['sku' => $skuA, 'quantity' => 1]],
            'zone' => 'inside',
        ])->assertOk();
        $delivLive = $this->deskData('offer', [
            'action' => 'publish',
            'campaign' => $delivDraft['campaign'],
            'version' => $delivDraft['version'],
            'items' => [['sku' => $skuA, 'quantity' => 1]],
            'zone' => 'inside',
            'fingerprint' => $delivPrev->json('fingerprint'),
            'reviewed' => true,
        ])->assertOk()->json();

        $futureStart = now('Asia/Dhaka')->addDays(2)->format('Y-m-d\TH:i');
        $mixDraft = $this->deskData('offer', [
            'action' => 'draft',
            'rule' => [
                'name' => 'Scheduled Mix 2 Save 150',
                'type' => 'mix_match',
                'reward_type' => 'fixed',
                'value' => 15000,
                'bundle_quantity' => 2,
                'max_repetitions' => 2,
                'skus' => [$skuB],
                'start' => $futureStart,
            ],
        ])->assertOk()->json();
        $this->campaigns[] = (int) $mixDraft['campaign'];
        $mixPrev = $this->deskData('sample', [
            'campaign' => $mixDraft['campaign'],
            'version' => $mixDraft['version'],
            'items' => [['sku' => $skuB, 'quantity' => 2]],
            'zone' => 'inside',
        ])->assertOk();
        self::assertTrue($mixPrev->json('explanation.qualified'));
        $mixLive = $this->deskData('offer', [
            'action' => 'publish',
            'campaign' => $mixDraft['campaign'],
            'version' => $mixDraft['version'],
            'items' => [['sku' => $skuB, 'quantity' => 2]],
            'zone' => 'inside',
            'fingerprint' => $mixPrev->json('fingerprint'),
            'reviewed' => true,
        ])->assertOk()->json();

        // 3. Configure approved compatibility pair via Studio HTTP /desk/compatibility.
        $compatRes = $this->deskData('compatibility', [
            'pairs' => [[$bxgyLive['campaign'], $delivLive['campaign']]],
        ])->assertOk();
        self::assertSame([[$bxgyLive['campaign'], $delivLive['campaign']]], $compatRes->json('pairs'));

        // Verify Studio offers listing shows scheduled + active states cleanly.
        $listing = $this->deskData('read', ['screen' => 'offers', 'id' => 0])->assertOk()->json('offers');
        $byCampaign = [];
        foreach ($listing as $row) {
            $byCampaign[(int) $row['campaign']] = $row;
        }
        self::assertSame('active', $byCampaign[$bxgyLive['campaign']]['effective_state']);
        self::assertSame('active', $byCampaign[$delivLive['campaign']]['effective_state']);
        self::assertSame('scheduled', $byCampaign[$mixLive['campaign']]['effective_state']);

        // 4. Create confirmed IG order hitting cap=1 on BxGy + compatible Delivery -> automatic stack!
        $contact = [
            'name' => 'Fixture Guest',
            'phone' => '01700000000',
            'district' => 'Sample',
            'area' => 'Example',
            'address' => 'Test Lane',
        ];
        $autoQuote = $this->deskData('quote', [
            'items' => [['sku' => $skuA, 'quantity' => 2]],
            'contact' => $contact,
        ], 'inside')->assertOk()->json();
        self::assertSame(180000, $autoQuote['terms']['total_max']);
        self::assertSame([$bxgyLive['campaign'], $delivLive['campaign']], $autoQuote['price'][0]['campaigns']);

        // Also capture a second quote BEFORE cap exhaustion to prove 409 stale-quote recovery returns fresh quote!
        $staleQuote = $this->deskData('quote', [
            'items' => [['sku' => $skuA, 'quantity' => 2]],
            'contact' => $contact,
        ], 'inside')->assertOk()->json();

        $created = $this->deskData('direct', [
            'items' => [['sku' => $skuA, 'quantity' => 2]],
            'contact' => $contact,
            'agreed' => true,
            'fingerprint' => $autoQuote['fingerprint'],
        ], 'inside')->assertOk()->json();
        self::assertIsInt($created['id']);

        // Now BxGy is exhausted -> listing shows effective_state = 'exhausted' AND stale submit returns 409 with fresh quote!
        $listingAfter = $this->deskData('read', ['screen' => 'offers', 'id' => 0])->assertOk()->json('offers');
        $bxgyRow = array_values(array_filter($listingAfter, fn ($r) => (int) $r['campaign'] === $bxgyLive['campaign']))[0];
        self::assertSame('exhausted', $bxgyRow['effective_state']);

        $staleRes = $this->deskData('direct', [
            'items' => [['sku' => $skuA, 'quantity' => 2]],
            'contact' => $contact,
            'agreed' => true,
            'fingerprint' => $staleQuote['fingerprint'],
        ], 'inside')->assertStatus(409);
        self::assertSame('Review changed terms', $staleRes->json('reason'));
        self::assertSame(240000, $staleRes->json('quote.terms.total_max'));

        // Pausing & ending an offer leaves already-agreed orders completely untouched.
        $paused = $this->deskData('offer', ['action' => 'pause', 'campaign' => $mixLive['campaign'], 'version' => $mixLive['version']])->assertOk()->json();
        self::assertSame('paused', $paused['state']);
        $resumed = $this->deskData('offer', ['action' => 'resume', 'campaign' => $paused['campaign'], 'version' => $paused['version']])->assertOk()->json();
        self::assertSame('published', $resumed['state']);
        $ended = $this->deskData('offer', ['action' => 'end', 'campaign' => $resumed['campaign'], 'version' => $resumed['version']])->assertOk()->json();
        self::assertSame('ended', $ended['state']);

        $orderRead = $this->deskData('read', ['screen' => 'order', 'id' => $created['id']])->assertOk()->json('order');
        self::assertSame(180000, $orderRead['terms']['total_max']);
        self::assertSame('bdt-net-v3', $orderRead['terms']['pricing_version']);
    }
}
