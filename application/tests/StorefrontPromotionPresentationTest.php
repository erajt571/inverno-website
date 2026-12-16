<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Catalogue;
use App\Catalogue\Photograph;
use App\Catalogue\Piece;
use App\Finance\Ledger;
use App\Identity\GuestSecret;
use App\Integrity\Operation;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\Zone;
use App\Pricing\Offers;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class StorefrontPromotionPresentationTest extends OrderTestCase
{
    /** @var list<int> */
    private array $campaigns = [];

    /** @var array<string,string> */
    private array $shopJar = [];

    private string $shopToken = '';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('products')->where('id', $this->product)->update(['published' => null, 'archived' => true]);
        $this->configureShop(false);
    }

    protected function tearDown(): void
    {
        try {
            $this->configureShop(true);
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

    private function configureShop(bool $advanced): void
    {
        config([
            'commerce.advanced_promotions' => $advanced,
            'commerce.key' => 'base64:'.base64_encode($this->copy),
            'commerce.enabled' => true,
            'commerce.zones' => ['dhaka' => ['gulshan' => 'inside'], 'chattogram' => ['agrabad' => 'outside']],
            'app.index_shop' => true,
        ]);
    }

    /** @return array{id:int,slug:string,url:string,sku:int} */
    private function photoPiece(string $name, int $priceTaka, int $stock): array
    {
        $img = imagecreatetruecolor(640, 720);
        $fill = imagecolorallocate($img, 180, 170, 160);
        if ($fill !== false) {
            imagefilledrectangle($img, 0, 0, 639, 719, $fill);
        }
        ob_start();
        imagejpeg($img, null, 85);
        $bytes = (string) ob_get_clean();
        $photo = Photograph::prepare($bytes, 'image/jpeg');
        $asset = $photo->staged(static fn (): string => DB::transaction(static fn (): string => $photo->persist('edition-ii:999 · synthetic promo test')));
        $service = new Catalogue;
        $payload = [
            'name' => $name,
            'price' => (string) $priceTaka,
            'gallery' => [['asset' => $asset, 'colour' => 'Ivory', 'alt' => $name.' photo']],
            'variants' => [['size' => 'M', 'colour' => 'Ivory']],
            'chart' => [['part' => null, 'size' => 'M', 'label' => 'Chest', 'value' => '36']],
            'category' => 'Knitwear',
            'kind' => 'single',
            'collection' => 'Line of sight',
            'description' => 'Synthetic storefront presentation fixture.',
            'basis' => 'garment',
            'verified' => true,
        ];
        $id = (int) (new Operation)->run(
            'fixture',
            'promo.seed',
            random_bytes(32),
            json_encode($payload, JSON_THROW_ON_ERROR),
            static fn (string $op): string => (string) $service->save(Piece::validate($payload), $op),
        );
        $this->fixtures[] = $id;
        $sku = (int) DB::table('skus')->where('product_id', $id)->sole()->id;
        StockFixture::initialize($id, $sku, $stock);
        (new Operation)->run(
            'fixture',
            'promo.publish',
            random_bytes(32),
            (string) $id,
            static fn (string $op): string => (string) $service->change(['id' => $id, 'action' => 'publish', 'revision' => 1], $op)['id'],
        );
        $slug = (string) DB::table('products')->where('id', $id)->value('slug');

        return ['id' => $id, 'slug' => $slug, 'url' => '/products/'.$slug, 'sku' => $sku];
    }

    /** @return TestResponse<Response> */
    private function shopGet(string $path): TestResponse
    {
        $res = $this->call('GET', 'https://shop.inverno.test'.$path, [], $this->shopJar);
        foreach ($res->headers->getCookies() as $cookie) {
            $this->shopJar[$cookie->getName()] = (string) $cookie->getValue();
        }
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', (string) $res->getContent(), $m) === 1) {
            $this->shopToken = $m[1];
        }

        return $res;
    }

    /** @return TestResponse<Response> */
    private function shopPost(string $path, string $body): TestResponse
    {
        $res = $this->call('POST', 'https://shop.inverno.test'.$path, [], $this->shopJar, [], [
            'HTTP_ORIGIN' => 'https://shop.inverno.test',
            'HTTP_X_CSRF_TOKEN' => $this->shopToken,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body);
        foreach ($res->headers->getCookies() as $cookie) {
            $this->shopJar[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $res;
    }

    /** @param array<string,mixed> $rule
     * @param list<array{sku:int,quantity:int}> $items
     * @return array<string,mixed> */
    private function publishAdvanced(array $rule, array $items, ?int $capacity = null): array
    {
        $draft = Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'draft',
            'capacity' => $capacity,
            'rule' => $rule,
        ]);
        $this->campaigns[] = (int) $draft['campaign'];
        $prev = Offers::preview($this->manual, ['items' => $items, 'zone' => 'inside'] + $draft);

        return Offers::changeAdvanced($this->manual, random_bytes(32), [
            'action' => 'publish',
            'reviewed' => true,
            'fingerprint' => $prev['fingerprint'],
            'items' => $items,
            'zone' => 'inside',
        ] + $draft);
    }

    public function test_guidance_with_disjoint_roles_and_a_spend_floor_is_conditional(): void
    {
        $a = $this->photoPiece('Qualifier', 1200, 12);
        $b = $this->photoPiece('Reward', 600, 12);
        $this->configureShop(true);
        $this->publishAdvanced(['name' => 'Separate choices', 'type' => 'bxgy', 'reward_type' => 'percent', 'value' => 5000, 'buy_quantity' => 2, 'get_quantity' => 1, 'max_repetitions' => 1,
            'qualifier' => ['skus' => [$a['sku']]], 'reward' => ['skus' => [$b['sku']]], 'spend' => 200000],
            [['sku' => $a['sku'], 'quantity' => 2], ['sku' => $b['sku'], 'quantity' => 1]]);
        $this->shopGet('/checkout')->assertOk();
        foreach ([[$a['sku'], 3, 1], [$b['sku'], 3, 2]] as [$sku,$quantity,$need]) {
            $response = $this->shopPost('/checkout/quote', json_encode(['items' => [compact('sku', 'quantity')], 'district' => 'Dhaka', 'area' => 'Gulshan'], JSON_THROW_ON_ERROR));
            $response->assertOk()->assertSee('You may need at least '.$need.' more')->assertSee('Minimum qualifying spend')->assertDontSee('to qualify for');
        }
    }

    public function test_edition_ii_storefront_offers_privacy_disabled_boundary_and_post_delivery_original_terms(): void
    {
        $inStock = $this->photoPiece('Sora Knit Top', 1200, 12);
        $soldOut = $this->photoPiece('Archive Crochet Vest', 1500, 0);

        // 1. Default-disabled with no offers -> Edition II shop & product pages show ZERO offer clutter!
        $this->configureShop(false);
        $this->shopGet('/shop')->assertOk()->assertDontSee('offerNote');
        $this->shopGet($inStock['url'])->assertOk()->assertDontSee('offerDisclosure');

        // 2. Publish advanced public BOGO 50%, public Free Delivery (compatible), AND a private coupon offer!
        $this->configureShop(true);
        $bogo = $this->publishAdvanced([
            'name' => 'Edition BOGO 50%',
            'type' => 'bxgy',
            'reward_type' => 'percent',
            'value' => 5000,
            'buy_quantity' => 1,
            'get_quantity' => 1,
            'max_repetitions' => 1,
            'qualifier' => ['skus' => [$inStock['sku']]],
            'reward' => ['skus' => [$inStock['sku']]],
        ], [['sku' => $inStock['sku'], 'quantity' => 2]], 10);
        $deliv = $this->publishAdvanced([
            'name' => 'Complimentary Dhaka Delivery',
            'type' => 'delivery',
            'value' => 8000,
            'skus' => [$inStock['sku']],
        ], [['sku' => $inStock['sku'], 'quantity' => 1]], 10);
        $this->publishAdvanced([
            'name' => 'Secret VIP 25%',
            'type' => 'percent',
            'value' => 2500,
            'coupon' => 'PRIV-VIP-25',
            'skus' => [$inStock['sku']],
        ], [['sku' => $inStock['sku'], 'quantity' => 1]], 10);
        Offers::setCompatibility($this->manual, random_bytes(32), [[$bogo['campaign'], $deliv['campaign']]]);

        // 3. With feature disabled (false), advanced BOGO does NOT appear on storefront pages!
        $this->configureShop(false);
        $this->shopGet($inStock['url'])->assertOk()
            ->assertDontSee('Buy 1, get 1 at 50% off')
            ->assertDontSee('Secret VIP 25%')
            ->assertDontSee('PRIV-VIP-25');

        // 4. With feature enabled (synthetic testing), discreet editorial offer notes appear on in-stock piece ONLY,
        //    private coupon NEVER leaks, and sold-out piece stays completely free of offer notes!
        $this->configureShop(true);
        $this->shopGet('/shop')->assertOk()
            ->assertSee('offerNote')
            ->assertSee('Buy 1, get 1 at 50% off')
            ->assertDontSee('Secret VIP 25%')
            ->assertDontSee('PRIV-VIP-25');

        $this->shopGet($inStock['url'])->assertOk()
            ->assertSee('offerDisclosure')
            ->assertSee('৳1200')
            ->assertSee('Buy 1, get 1 at 50% off')
            ->assertSee('Applies automatically in your bag')
            ->assertDontSee('Secret VIP 25%')
            ->assertDontSee('PRIV-VIP-25');

        $this->shopGet($soldOut['url'])->assertOk()
            ->assertDontSee('offerDisclosure');

        // 5. Bag & Checkout quote: partial qty 1 returns calm qualifying guidance; qty 2 returns compatible stack!
        $this->shopGet('/checkout')->assertOk();
        $q1 = $this->shopPost('/checkout/quote', json_encode([
            'items' => [['sku' => $inStock['sku'], 'quantity' => 1]],
            'district' => 'Dhaka',
            'area' => 'Gulshan',
        ], JSON_THROW_ON_ERROR))->assertOk();
        $q1Body = (string) $q1->getContent();
        self::assertStringContainsString('You may need at least 1 more piece for Buy 1, get 1 at 50% off. Check the qualifying and reward selections.', $q1Body);
        foreach (['capacity', 'available', 'PRIV-VIP-25', 'Secret VIP 25%', 'segments', 'exact_discount_bps'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $q1Body);
        }

        // Website customer can NEVER trigger owner-only D3 override via /checkout/quote or /checkout!
        $q2 = $this->shopPost('/checkout/quote', json_encode([
            'items' => [['sku' => $inStock['sku'], 'quantity' => 2]],
            'district' => 'Dhaka',
            'area' => 'Gulshan',
            'override' => ['mode' => 'discretionary', 'discount' => 50000, 'reason_code' => 'customer_request'],
        ], JSON_THROW_ON_ERROR))->assertOk();
        self::assertSame(180000, $q2->json('terms.total_max'));
        self::assertCount(2, $q2->json('price.0.offers'));
        self::assertSame('Edition BOGO 50%', $q2->json('price.0.offers.0.label'));
        self::assertSame('Complimentary Dhaka Delivery', $q2->json('price.0.offers.1.label'));

        // Coupon offer uses generic customer-safe 'Coupon offer' label (never leaks internal private campaign name).
        $qCoupon = $this->shopPost('/checkout/quote', json_encode([
            'items' => [['sku' => $inStock['sku'], 'quantity' => 1]],
            'district' => 'Dhaka',
            'area' => 'Gulshan',
            'coupon' => 'PRIV-VIP-25',
        ], JSON_THROW_ON_ERROR))->assertOk();
        self::assertTrue($qCoupon->json('price.0.coupon'));
        self::assertSame('Coupon offer', $qCoupon->json('price.0.offers.0.label'));
        self::assertStringNotContainsString('Secret VIP 25%', (string) $qCoupon->getContent());

        // Attempting to submit override payload on public /checkout MUST be rejected (403)!
        $this->shopPost('/checkout', json_encode([
            'items' => [['sku' => $inStock['sku'], 'quantity' => 2]],
            'contact' => ['name' => 'Guest', 'phone' => '01711111111', 'district' => 'Dhaka', 'area' => 'Gulshan', 'address' => 'Road 1'],
            'agreed' => true,
            'fingerprint' => $q2->json('fingerprint'),
            'override' => ['mode' => 'discretionary', 'discount' => 50000, 'reason_code' => 'customer_request'],
        ], JSON_THROW_ON_ERROR))->assertStatus(403);

        // 6. Place real guest order on the compatible stack, then confirm, dispatch, and record partial delivery!
        $this->shopPost('/checkout', json_encode([
            'items' => [['sku' => $inStock['sku'], 'quantity' => 2]],
            'contact' => ['name' => 'Guest Shopper', 'phone' => '01711111111', 'district' => 'Dhaka', 'area' => 'Gulshan', 'address' => 'Road 1'],
            'agreed' => true,
            'fingerprint' => $q2->json('fingerprint'),
        ], JSON_THROW_ON_ERROR))->assertNoContent();

        $receiptHtml = (string) $this->shopGet('/receipt')->assertOk()->getContent();
        self::assertStringContainsString('Edition BOGO 50%', $receiptHtml);
        self::assertStringContainsString('Complimentary Dhaka Delivery', $receiptHtml);
        self::assertSame(1, preg_match('~/order#([a-f0-9]{32}\.[a-zA-Z0-9_-]{43})~', $receiptHtml, $match));
        $linkCode = $match[1];

        // Redeem private status link -> verify pre-delivery status shows agreed offers.
        $this->shopGet('/order')->assertOk();
        $this->shopPost('/order', json_encode(['code' => $linkCode], JSON_THROW_ON_ERROR))->assertNoContent();
        $this->shopGet('/order/status')->assertOk()
            ->assertSee('Edition BOGO 50%')
            ->assertSee('Complimentary Dhaka Delivery');

        // Confirm, pack, dispatch & partially deliver (1 of 2 accepted) -> verify original terms remain understandable!
        $order = DB::table('orders')->orderByDesc('id')->first();
        $flow = new Lifecycle;
        $fin = static fn (object $o): int => (int) Ledger::read($o)->studio()['version'];
        $flow->perform($this->manual, random_bytes(32), ['action' => 'confirm', 'reference' => $order->reference, 'version' => $order->version, 'revision' => $order->revision, 'finance' => $fin($order)]);
        $order = DB::table('orders')->find($order->id);
        $flow->perform($this->manual, random_bytes(32), ['action' => 'pack', 'reference' => $order->reference, 'version' => $order->version, 'revision' => $order->revision, 'finance' => $fin($order), 'checked' => true]);
        $order = DB::table('orders')->find($order->id);
        $flow->perform($this->manual, random_bytes(32), ['action' => 'dispatch', 'reference' => $order->reference, 'version' => $order->version, 'revision' => $order->revision, 'finance' => $fin($order), 'tracking' => 'SYN-REDX-99', 'handed_over' => true]);
        $order = DB::table('orders')->find($order->id);
        $studio = Ledger::read($order)->studio();
        $lineId = (int) $studio['delivery']['shipped'][0];
        $today = now('Asia/Dhaka')->toDateString();
        $prevOut = $flow->preview($this->manual, [
            'action' => 'outcome', 'reference' => $order->reference, 'version' => $order->version, 'revision' => $order->revision,
            'finance' => $studio['version'], 'day' => $today, 'fee' => 0,
            'lines' => [['line' => $lineId, 'accepted' => 1, 'returning' => 1, 'missing' => 0]],
        ]);
        $flow->perform($this->manual, random_bytes(32), [
            'action' => 'outcome', 'reference' => $order->reference, 'version' => $order->version, 'revision' => $order->revision,
            'finance' => $studio['version'], 'verified' => true, 'day' => $today, 'fee' => 0,
            'lines' => [['line' => $lineId, 'accepted' => 1, 'returning' => 1, 'missing' => 0]],
            'agreed' => true, 'fingerprint' => $prevOut['fingerprint'],
        ]);

        // 7. Disable advanced_promotions -> historical sealed order status STILL renders accurately with Original agreed terms!
        $this->configureShop(false);
        $statusRes = $this->shopGet('/order/status')->assertOk()
            ->assertSee('Partially delivered')
            ->assertSee('Original agreed terms')
            ->assertSee('Edition BOGO 50%')
            ->assertSee('Complimentary Dhaka Delivery')
            ->assertSee('৳1,200')
            ->assertSee('৳1,800');
        $statusHtml = (string) $statusRes->getContent();
        foreach (['promotion_adjustment', 'reason_code', 'attestation', 'provenance', 'segments', 'exact_discount_bps', 'compatibility'] as $secret) {
            self::assertStringNotContainsString($secret, $statusHtml);
        }

        // Also verify a discretionary Instagram override order renders neutral 'Agreed savings' on private status without leaking private data!
        $this->configureShop(true);
        $ovIn = ['mode' => 'discretionary', 'discount' => 15000, 'reason_code' => 'other', 'reason_detail' => 'Private DM goodwill note'];
        $ovQ = $this->orders->quote($this->manual, [['sku' => $inStock['sku'], 'quantity' => 1]], Zone::Inside, '', $ovIn);
        $ovReceipt = $this->orders->createConfirmed($this->manual, random_bytes(32), $this->body($ovQ, [
            'items' => [['sku' => $inStock['sku'], 'quantity' => 1]],
            'override' => $ovIn + ['customer_agreed' => true, 'higher_payable_agreed' => true, 'delivery_benefit_loss_agreed' => true],
        ]), Zone::Inside);
        $ovSession = (new GuestAccess(new GuestSecret($this->copy)))->redeem($ovReceipt->reference.'.'.$ovReceipt->privateToken());
        $ovStatus = GuestAccess::status($ovSession);
        self::assertSame('Agreed savings', $ovStatus['price'][0]['offers'][0]['label']);
        self::assertStringNotContainsString('Private DM goodwill note', json_encode($ovStatus, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('discretionary', json_encode($ovStatus, JSON_THROW_ON_ERROR));
    }
}
