<?php

declare(strict_types=1);

namespace Tests;

use App\Identity\GuestSecret;
use App\Models\User;
use App\Orders\Checkout;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\OrderPolicy;
use App\Orders\Zone;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

final class StorefrontCommerceTest extends OrderTestCase
{
    /** @var array<string,string> */
    private array $jar = [];

    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['commerce.key' => 'base64:'.base64_encode($this->copy), 'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside', 'other' => 'outside']], 'app.index_shop' => true]);
    }

    /** @return TestResponse<Response> */
    private function shop(string $path, ?string $bytes = null, string $origin = 'https://shop.inverno.test'): TestResponse
    {
        $response = $this->call($bytes === null ? 'GET' : 'POST', 'https://shop.inverno.test'.$path, [], $this->jar, [], [
            'HTTP_ORIGIN' => $origin, 'HTTP_X_CSRF_TOKEN' => $this->token,
            'HTTP_X_FORWARDED_FOR' => '192.0.2.'.random_int(1, 250),
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $bytes);
        $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        foreach ($response->headers->getCookies() as $cookie) {
            self::assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
            self::assertNull($cookie->getDomain());
            self::assertSame('lax', $cookie->getSameSite());
            $this->jar[$cookie->getName()] = (string) $cookie->getValue();
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $m)) {
            $this->token = $m[1];
        }

        return $response;
    }

    public function test_activation_csrf_proof_and_forwarded_header_limits(): void
    {
        $this->shop('/checkout', '{}')->assertStatus(419);
        foreach (['enabled' => false, 'zones' => null, 'key' => null, 'restore_epoch' => 0] as $name => $off) {
            $original = config('commerce.'.$name);
            config(['commerce.'.$name => $off]);
            $this->shop('/checkout')->assertSee('Checkout is');
            $this->shop('/checkout/check', '{}')->assertStatus(503)->assertJsonPath('paused', true);
            $this->shop('/checkout/quote', '{}')->assertStatus(503);
            $this->shop('/checkout', $this->body($this->orders->quote($this->web, $this->items)))->assertStatus(503);
            config(['commerce.'.$name => $original]);
        }
        $token = $this->token;
        $this->token = 'wrong';
        $this->shop('/order', '{}')->assertStatus(419);
        $this->token = $token;
        $this->shop('/checkout', '{}', 'https://studio.inverno.test')->assertForbidden();
        $this->shop('/order', '{}', 'null')->assertForbidden();
        $this->shop('/order?code=not-a-token')->assertBadRequest();
        for ($i = 0; $i < 20; $i++) {
            if ($i % 5 === 0) {
                $this->jar = [];
                $this->shop('/order')->assertOk();
            }
            $this->shop('/order', '{"code":"invalid"}')->assertForbidden();
        }
        $this->shop('/order', '{"code":"invalid"}')->assertStatus(429);
    }

    public function test_district_and_area_choices_come_from_zones(): void
    {
        // P6 CR-06: listed areas for a mapped district, one zone for a whole district, matched case-insensitively.
        config(['commerce.zones' => ['Sample' => ['Example' => 'inside', 'Other' => 'outside'], 'Far District' => 'outside']]);
        self::assertSame(['Sample' => ['Example', 'Other'], 'Far District' => []], Checkout::choices());
        $this->shop('/checkout')->assertOk()->assertSee('<select name="contact[district]"', false)
            ->assertSee('<option value="Far District"', false)->assertSee('<optgroup label="Sample"><option value="Example"', false)
            ->assertDontSee('<input name="contact[district]"', false)->assertDontSee('<input name="contact[area]"', false);
        $quote = fn (string $district, string $area) => $this->shop('/checkout/quote',
            json_encode(['items' => $this->items, 'district' => $district, 'area' => $area], JSON_THROW_ON_ERROR))->assertOk();
        $quote('sample', ' EXAMPLE ')->assertJsonPath('terms.fee_max', 8000)->assertJsonPath('terms.delivery_agreed', true);
        $quote('Sample', 'Other')->assertJsonPath('terms.fee_min', 12000)->assertJsonPath('terms.delivery_agreed', true);
        $quote('Sample', '')->assertJsonPath('terms.delivery_agreed', false);
        $quote('Sample', 'Unlisted')->assertJsonPath('terms.delivery_agreed', false);
        $far = $quote('far  district', 'ignored')->assertJsonPath('terms.fee_max', 12000)->assertJsonPath('terms.delivery_agreed', true);
        $quote('Far District', '')->assertJsonPath('fingerprint', $far->json('fingerprint'));
        $contact = fn (string $district, string $area) => $this->body($this->orders->quote($this->web, $this->items, Zone::Outside), [
            'fingerprint' => $far->json('fingerprint'),
            'contact' => ['name' => 'Fixture Guest', 'phone' => '01700000000', 'district' => $district, 'area' => $area, 'address' => 'Test lane'],
        ]);
        $this->shop('/checkout', $contact('Sample', ''))->assertStatus(422);
        $this->shop('/checkout', $contact('Far District', ''))->assertNoContent();
        config(['commerce.zones' => ['Sample' => 'nearby']]);
        self::assertFalse(Checkout::open());
    }

    public function test_production_requires_an_enabled_switch_and_approval_for_the_deployed_release(): void
    {
        $connection = DB::connection();
        $testDatabase = $connection->getDatabaseName();
        $release = str_repeat('a', 40);
        $nextRelease = str_repeat('b', 40);
        config(['operations.release' => $release, 'commerce.approved_release' => $release]);
        $this->app->instance('env', 'production');
        try {
            // The production branch must refuse the suite's fixture identity.
            $this->shop('/checkout')->assertSee('Checkout is');
            // Simulate the database name for the gate while retaining the isolated fixture PDO.
            $connection->setDatabaseName('inverno_qualification');
            $this->app->instance('env', 'local');
            $this->shop('/checkout/check', '{}')->assertStatus(503);
            $this->app->instance('env', 'production');

            config(['commerce.enabled' => false]);
            $this->shop('/checkout/check', '{}')->assertStatus(503);
            config(['commerce.enabled' => true, 'commerce.approved_release' => '']);
            $this->shop('/checkout/check', '{}')->assertStatus(503);
            config(['commerce.approved_release' => $nextRelease]);
            $this->shop('/checkout/check', '{}')->assertStatus(503);
            config(['commerce.approved_release' => $release]);

            DB::table('ops_state')->where('id', 1)->update(['paused' => true]);
            try {
                $this->shop('/checkout/check', '{}')->assertStatus(503);
            } finally {
                DB::table('ops_state')->where('id', 1)->update(['paused' => false]);
            }

            $payload = json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR);
            $quote = $this->shop('/checkout/quote', $payload)->assertOk()->assertJsonPath('terms.delivery_agreed', true);
            $body = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $quote->json('fingerprint')]);
            $orders = DB::table('orders')->count();
            $this->shop('/checkout', $body)->assertNoContent();
            self::assertSame($orders + 1, DB::table('orders')->count());

            config(['operations.release' => $nextRelease]);
            $this->shop('/checkout/quote', $payload)->assertStatus(503);
            // The committed retry is still recoverable after closing checkout.
            $this->shop('/checkout', $body)->assertNoContent();
            $this->shop('/receipt')->assertOk()->assertSee('Original submission');
            self::assertSame($orders + 1, DB::table('orders')->count());
        } finally {
            $connection->setDatabaseName($testDatabase);
            $this->app->instance('env', 'testing');
        }
    }

    public function test_private_coupon_quote_and_committed_replay(): void
    {
        OfferFixture::publish($this->manual, $this->sku, ['type' => 'percent', 'value' => 1500, 'coupon' => 'SAMPLE15']);
        $this->shop('/checkout')->assertOk();
        $payload = ['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'];
        $quote = fn ($coupon) => $this->shop('/checkout/quote', json_encode($payload + compact('coupon'), JSON_THROW_ON_ERROR))->assertOk()
            ->assertDontSee('SAMPLE15')->assertDontSee('sample15')->assertDontSee('capacity')->assertDontSee('available');
        $quote('')->assertJsonPath('terms.total_min', 127000);
        $quote('wrong')->assertJsonPath('terms.total_min', 127000);
        $q = $quote(' sample15 ')->assertJsonPath('terms.total_min', 109100);
        $body = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $q->json('fingerprint'), 'coupon' => 'SAMPLE15']);
        $this->shop('/checkout', str_replace('SAMPLE15', 'OTHER', $body))->assertConflict()->assertJsonPath('quote.terms.total_min', 127000);
        $this->shop('/checkout', $body)->assertNoContent();
        $this->shop('/checkout', $body)->assertNoContent();
        $this->shop('/receipt')->assertOk()->assertDontSee('SAMPLE15');
        self::assertStringNotContainsString('SAMPLE15', DB::table('order_revisions')->orderByDesc('id')->value('pricing'));
    }

    public function test_studio_policy_initialization_and_zone_changes_apply_to_fresh_agreements(): void
    {
        DB::table('order_policy')->delete();
        self::assertSame(0, OrderPolicy::current()['version']);
        self::assertSame('example', OrderPolicy::current()['zones'][0]['area']);
        $zones = [
            ['district' => 'Sample', 'area' => 'Example', 'zone' => 'outside'],
            ['district' => ' SAMPLE ', 'area' => 'Market', 'zone' => 'inside'],
            ['district' => 'Far District', 'area' => '', 'zone' => 'outside'],
        ];
        $key = random_bytes(32);
        $change = ['version' => 0, 'terms' => 'Fixture order terms', 'zones' => $zones];
        $this->denied(403, fn () => OrderPolicy::change($this->web, $key, $change));
        $this->denied(422, fn () => OrderPolicy::change($this->manual, $key, ['zones' => [
            $zones[0], ['district' => 'sample', 'area' => ' EXAMPLE ', 'zone' => 'inside'],
        ]] + $change));
        $this->denied(422, fn () => OrderPolicy::change($this->manual, $key, ['zones' => [
            $zones[0], ['district' => 'Sample', 'area' => '', 'zone' => 'inside'],
        ]] + $change));
        self::assertSame(1, OrderPolicy::change($this->manual, $key, $change));
        OrderPolicy::change($this->manual, $key, $change);
        $this->denied(409, fn () => OrderPolicy::change($this->manual, random_bytes(32), $change));
        self::assertSame(['Sample' => ['Example', 'Market'], 'Far District' => []], Checkout::choices());
        $this->shop('/checkout')->assertOk()->assertSee('Far District');

        $payload = json_encode(['items' => $this->items, 'district' => 'SAMPLE', 'area' => 'Example'], JSON_THROW_ON_ERROR);
        $quote = $this->shop('/checkout/quote', $payload)->assertOk()
            ->assertJsonPath('terms.terms', 'Fixture order terms')->assertJsonPath('terms.fee_max', 12000);
        $body = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $quote->json('fingerprint')]);

        $zones[0]['zone'] = 'inside';
        self::assertSame(2, OrderPolicy::change($this->manual, random_bytes(32), [
            'version' => 1, 'terms' => 'Updated fixture terms', 'zones' => $zones,
        ]));
        $fresh = $this->shop('/checkout', $body)->assertConflict()->assertJsonPath('quote.terms.fee_max', 8000)
            ->assertJsonPath('quote.terms.terms', 'Updated fixture terms');
        $agreed = str_replace($quote->json('fingerprint'), $fresh->json('quote.fingerprint'), $body);
        $this->shop('/checkout', $agreed)->assertNoContent();

        self::assertSame(3, OrderPolicy::change($this->manual, random_bytes(32), [
            'version' => 2, 'terms' => 'Latest fixture terms', 'zones' => [],
        ]));
        self::assertSame([], Checkout::choices());
        self::assertFalse(Checkout::open());
        $this->shop('/checkout', $agreed)->assertNoContent();
        self::assertSame('Updated fixture terms', DB::table('order_revisions')->orderByDesc('id')->value('terms'));
        self::assertSame(3, DB::table('order_policy_changes')->count());
    }

    public function test_http_stale_quote_loss_recovery_switch_and_private_status(): void
    {
        $this->shop('/checkout')->assertOk()->assertSee('Delivery');
        $payload = json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR);
        $this->shop('/checkout/quote', json_encode(['items' => $this->items], JSON_THROW_ON_ERROR))->assertJsonPath('terms.fee_max', 12000);
        $q = $this->shop('/checkout/quote', $payload)->assertOk()->assertJsonPath('terms.fee_max', 8000);
        $body = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $q->json('fingerprint')]);
        $count = DB::table('orders')->count();
        $this->publish($this->product, 130000);
        $update = $this->shop('/checkout', $body)->assertConflict()->assertJsonPath('quote.terms.total_min', 138000);
        self::assertSame($count, DB::table('orders')->count());
        $body = str_replace($q->json('fingerprint'), $update->json('quote.fingerprint'), $body);
        $this->shop('/checkout/check', '{}')->assertNoContent();
        $this->shop('/checkout', $body)->assertNoContent();
        $this->shop('/checkout/check', '{}')->assertConflict()->assertJsonPath('committed', true);
        $initial = $this->jar;
        $csrf = $this->token;
        config(['commerce.enabled' => false]);
        DB::table('order_policy')->delete();
        $this->shop('/checkout', $body)->assertNoContent();
        $this->shop('/checkout', $body.' ')->assertConflict();
        $result = $this->shop('/checkout')->assertOk()->assertSee('Original submission');
        self::assertSame(1, preg_match('~/order#([a-f0-9]{32}\.[A-Za-z0-9_-]{43})~', (string) $result->getContent(), $m));
        $code = $m[1];
        $this->jar = [];
        $this->shop('/receipt')->assertNotFound()->assertDontSee($code);
        $this->shop('/checkout', $body)->assertStatus(503);
        $this->shop('/order/status')->assertForbidden();
        $this->shop('/order', json_encode(compact('code'), JSON_THROW_ON_ERROR))->assertNoContent();
        $this->shop('/order/status')->assertOk()->assertSee('Pending')->assertSee('1,380')->assertDontSee($code)
            ->assertDontSee('Fixture Guest')->assertDontSee('Test Lane')->assertDontSee('1700000000')->assertDontSee('Private fixture');
        $this->jar = $initial;
        $this->token = $csrf;
        $this->shop('/order/status')->assertForbidden();
        $this->shop('/receipt')->assertOk()->assertSee($code);
        $this->shop('/checkout/next', '{}')->assertNoContent();
        $this->shop('/receipt')->assertNotFound();
        self::assertSame($count + 1, DB::table('orders')->count());
    }

    public function test_stale_tab_and_day_old_proof_never_submit_a_second_order(): void
    {
        $this->shop('/checkout');
        $quote = $this->shop('/checkout/quote', json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR))->assertOk();
        $id = 'eafcfbd2-f375-4b91-b7ad-207203751680';
        $bytes = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $quote->json('fingerprint'), 'bagRevision' => $id]);
        $count = DB::table('orders')->count();
        $this->shop('/checkout', $bytes)->assertNoContent();
        $this->shop('/checkout', $bytes)->assertNoContent();
        $this->shop('/checkout', str_replace($id, 'ebfcfbd2-f375-4b91-b7ad-207203751680', $bytes))->assertConflict();
        $this->travel(1439)->minutes();
        $this->shop('/receipt')->assertOk()->assertSee($id);
        $this->travel(2)->minutes();
        $this->shop('/checkout', $bytes)->assertStatus(419);
        $this->shop('/receipt')->assertNotFound()->assertDontSee($id);
        $this->travelBack();
        self::assertSame($count + 1, DB::table('orders')->count());
    }

    public function test_verified_recovery_rotation_revoke_and_expiry(): void
    {
        $access = new GuestAccess(new GuestSecret($this->copy));
        $key = random_bytes(32);
        $body = $this->body($this->orders->quote($this->web, $this->items));
        $receipt = $this->orders->submit($this->web, $key, $body);
        $ref = $receipt->reference;
        $code = $ref.'.'.$receipt->privateToken();
        $session = $access->redeem($code);
        self::assertSame($ref, GuestAccess::status($session)['reference']);
        $request = Request::create('/');
        $request->setUserResolver(fn () => User::query()->findOrFail(1));
        $request->setLaravelSession(app('session.store'));
        $request->session()->put(['epoch' => 1, 'verified' => now()->timestamp - 300]);
        $op = random_bytes(32);
        $replace = fn () => $access->manage($request, $op, $ref, 1, 'replace', true);
        $this->denied(403, $replace);
        $request->session()->put('verified', now()->timestamp);
        $this->denied(403, fn () => $access->manage($request, $op, $ref, 1, 'replace', false));
        $new = $replace();
        self::assertIsString($new);
        self::assertSame($new, $replace());
        $this->denied(403, fn () => GuestAccess::status($session));
        $this->denied(403, fn () => $access->redeem($code));
        $this->denied(403, fn () => $this->orders->submit($this->web, $key, $body));
        foreach (['replace', 'revoke'] as $action) {
            $this->denied(409, fn () => $access->manage($request, random_bytes(32), $ref, 1, $action, true));
        }
        $session = $access->redeem($new);
        $this->travel(16)->minutes();
        $this->denied(403, fn () => GuestAccess::status($session));
        $this->travelBack();
        $access->manage($request, random_bytes(32), $ref, 2, 'revoke', false);
        $this->denied(403, $replace);
        $this->denied(403, fn () => $access->redeem($new));
        $this->denied(403, fn () => GuestAccess::status($session));
    }

    public function test_status_tracks_current_handover_and_restore_epoch(): void
    {
        $access = new GuestAccess(new GuestSecret($this->copy));
        $receipt = $this->orders->createConfirmed($this->manual, random_bytes(32),
            $this->body($this->orders->quote($this->manual, $this->items, Zone::Inside)), Zone::Inside);
        $ref = $receipt->reference;
        $code = $ref.'.'.$receipt->privateToken();
        $session = $access->redeem($code);
        self::assertNull(GuestAccess::status($session)['tracking']);
        $version = 2;
        foreach (['pack' => ['checked' => true], 'dispatch' => ['tracking' => 'SAMPLE1', 'handed_over' => true], 'correct_tracking' => ['tracking' => 'SAMPLE2']] as $action => $extra) {
            (new Lifecycle)->perform($this->manual, random_bytes(32), ['reference' => $ref, 'action' => $action, 'version' => $version++, 'revision' => 1] + $extra);
            self::assertSame($extra['tracking'] ?? null, GuestAccess::status($session)['tracking']);
        }
        config(['commerce.restore_epoch' => 2]);
        $this->denied(403, fn () => GuestAccess::status($session));
        $this->denied(403, fn () => $access->redeem($code));
        config(['commerce.restore_epoch' => 1]);
        DB::table('guest_credentials')->where('order_id', DB::table('orders')->where('reference', $ref)->value('id'))->update(['expires_at' => now()]);
        $this->denied(403, fn () => $access->redeem($code));
    }

    public function test_peer_revokes_owner_or_guest_between_commit_and_receipt_read(): void
    {
        $peer = DB::build(config('database.connections.mariadb'));
        foreach ([$this->web, $this->manual] as $channel) {
            $body = $this->body($this->orders->quote($channel, $this->items));
            $key = random_bytes(32);
            $receipt = $this->orders->submit($channel, $key, $body);
            $id = DB::table('orders')->where('reference', $receipt->reference)->value('id');
            $caught = new class
            {
                public bool $done = false;
            };
            DB::listen(function (QueryExecuted $event) use ($channel, $peer, $id, $caught) {
                if (! $caught->done && str_starts_with(str_replace(chr(96), '', $event->sql), 'select result from operations')) {
                    $caught->done = true;
                    if ($channel->source === 'website') {
                        $peer->table('guest_credentials')->where('order_id', $id)->increment('epoch');
                    } else {
                        $peer->table('users')->where('id', 1)->increment('epoch');
                    }
                }
            });
            $this->denied(403, fn () => $this->orders->submit($channel, $key, $body));
            self::assertTrue($caught->done);
        }
    }

    public function test_per_proof_limit_is_independent_of_ip(): void
    {
        $this->shop('/order');
        for ($i = 0; $i < 6; $i++) {
            $this->shop('/order', '{"code":"invalid"}')->assertForbidden();
        }
        $this->shop('/order', '{"code":"invalid"}')->assertStatus(429);
        $this->jar = [];
        $this->shop('/order');
        $this->shop('/order', '{"code":"invalid"}')->assertForbidden();
    }

    public function test_private_delivery_shows_only_revised_customer_amounts_and_verification_state(): void
    {
        $this->shop('/checkout');
        $this->items[0]['quantity'] = 2;
        $q = $this->shop('/checkout/quote', json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR));
        $body = $this->body($this->orders->quote($this->web, $this->items, Zone::Inside), ['fingerprint' => $q->json('fingerprint')]);
        $this->shop('/checkout', $body)->assertNoContent();
        $page = $this->shop('/receipt')->assertOk()->getContent();
        self::assertSame(1, preg_match('~/order#([a-f0-9]{32}\\.[A-Za-z0-9_-]{43})~', (string) $page, $match));
        $this->shop('/order', json_encode(['code' => $match[1]], JSON_THROW_ON_ERROR))->assertNoContent();
        $ref = substr($match[1], 0, 32);
        $id = DB::table('orders')->where('reference', $ref)->sole()->id;
        $line = DB::table('order_lines')->where('revision_id', DB::table('order_revisions')->where('order_id', $id)->sole()->id)->sole();
        $flow = new Lifecycle;
        $header = ['reference' => $ref, 'revision' => 1];
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'confirm', 'version' => 1]);
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'pack', 'version' => 2, 'checked' => true]);
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'dispatch', 'version' => 3,
            'handed_over' => true, 'tracking' => 'TEST']);
        $header += ['version' => 4, 'verified' => true];
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'outcome', 'finance' => 0, 'fee' => 8000,
            'agreed' => true, 'day' => now('Asia/Dhaka')->toDateString(),
            'lines' => [['line' => $line->id, 'accepted' => 1, 'returning' => 1, 'missing' => 0]]]);
        $this->shop('/order/status')->assertOk()->assertSee('Partially delivered')->assertSee('1 returning')
            ->assertSee('1,270')->assertSee('being verified')->assertDontSee('Remaining on delivery')->assertDontSee('2,460');
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'collection', 'finance' => 1, 'amount' => 127001]);
        $this->shop('/order/status')->assertSee('Refund due to you')->assertSee('৳0.01')->assertDontSee('being verified')
            ->assertDontSee('Fixture Guest')->assertDontSee('1700000000')->assertDontSee('Test Lane')
            ->assertDontSee('operation_id')->assertDontSee('parcel_reports')->assertDontSee($match[1]);
        $date = now('Asia/Dhaka')->format('Y-m-d\TH:i');
        $request = $header + ['action' => 'case', 'step' => 'request', 'finance' => 2, 'payload' => ['reason' => 'defect', 'source' => 'accepted',
            'received_at' => $date, 'requested_at' => $date, 'items' => [['line' => $line->id, 'quantity' => 1]]]];
        $case = $flow->perform($this->manual, random_bytes(32), $request)['entry'];
        $flow->perform($this->manual, random_bytes(32), ['case_no' => $case, 'finance' => 3, 'step' => 'approve', 'payload' => ['agreed' => true, 'fee' => 0]] + $request);
        $flow->perform($this->manual, random_bytes(32), ['case_no' => $case, 'finance' => 4, 'step' => 'inspect', 'payload' => ['received' => true,
            'approved' => true, 'items' => [['line' => $line->id, 'sellable' => 0, 'damaged' => 1, 'lost' => 0]]]] + $request);
        $this->shop('/order/status')->assertOk()->assertSee('Returned items')->assertSee('1 received back')
            ->assertSee('refund due by')->assertSee('৳1,190.01')->assertSee('৳80')
            ->assertDontSee('defect')->assertDontSee('case_no')->assertDontSee('operation_id')
            ->assertDontSee('Fixture Guest')->assertDontSee('Test Lane')->assertDontSee($match[1]);
        $this->shop('/receipt')->assertSee('2,460')->assertDontSee('1,270');
    }

    public function test_private_balance_omits_payment_identifiers_and_keeps_exact_poisha(): void
    {
        $this->shop('/checkout');
        $q = $this->shop('/checkout/quote', json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR));
        $body = $this->body($this->orders->quote($this->web, $this->items, Zone::Inside), ['fingerprint' => $q->json('fingerprint')]);
        $this->shop('/checkout', $body)->assertNoContent();
        $page = $this->shop('/receipt')->assertOk()->getContent();
        self::assertSame(1, preg_match('~/order#([a-f0-9]{32}\\.[A-Za-z0-9_-]{43})~', (string) $page, $match));
        $this->shop('/order', json_encode(['code' => $match[1]], JSON_THROW_ON_ERROR))->assertNoContent();
        $ref = substr($match[1], 0, 32);
        $flow = new Lifecycle;
        $header = ['reference' => $ref, 'revision' => 1, 'version' => 1];
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'receipt', 'amount' => 10001,
            'verified' => true, 'method' => 'bkash', 'proof' => 'PRIVATE-TEST', 'finance' => 0]);
        $this->shop('/order/status')->assertOk()->assertSee('100.01')->assertSee('1,169.99')
            ->assertDontSee('PRIVATE-TEST')->assertDontSee('bkash')->assertDontSee('Fixture Guest')
            ->assertDontSee('Test Lane')->assertDontSee('1700000000')->assertDontSee($match[1]);
        $flow->perform($this->manual, random_bytes(32), $header + ['action' => 'cancel', 'finance' => 1]);
        $this->shop('/order/status')->assertSee('Refund due to you')->assertSee('100.01');
        $flow->perform($this->manual, random_bytes(32), ['version' => 2, 'action' => 'refund', 'finance' => 1,
            'verified' => true, 'method' => 'cash', 'amount' => 10000, 'exact_agreed' => true] + $header);
        $this->shop('/order/status')->assertSee('Refunded')->assertSee('৳0.01')->assertDontSee('cash');
        $this->shop('/receipt')->assertSee('1,270')->assertDontSee('100.01');
    }

    public function test_current_status_and_historical_receipt_after_edit_and_cancel(): void
    {
        $this->shop('/checkout');
        $q = $this->shop('/checkout/quote', json_encode(['items' => $this->items, 'district' => 'Sample', 'area' => 'Example'], JSON_THROW_ON_ERROR));
        $body = $this->body($this->orders->quote($this->web, $this->items), ['fingerprint' => $q->json('fingerprint')]);
        $this->shop('/checkout', $body)->assertNoContent();
        $html = $this->shop('/receipt')->assertOk()->getContent();
        self::assertSame(1, preg_match('~/order#([a-f0-9]{32}\\.[A-Za-z0-9_-]{43})~', (string) $html, $match));
        $this->shop('/order', json_encode(['code' => $match[1]], JSON_THROW_ON_ERROR))->assertNoContent();
        $ref = substr($match[1], 0, 32);
        $flow = new Lifecycle;
        $edit = ['reference' => $ref, 'revision' => 1, 'version' => 1, 'action' => 'edit', 'zone' => 'outside',
            'items' => [['sku' => $this->sku, 'quantity' => 2]]];
        $proposal = $flow->preview($this->manual, $edit)['proposal'];
        $flow->perform($this->manual, random_bytes(32), $edit + ['agreed' => true, 'fingerprint' => $proposal['fingerprint']]);
        $this->shop('/order/status')->assertOk()->assertSee('2,380')->assertSee('2,500')->assertDontSee('1,270');
        $flow->perform($this->manual, random_bytes(32), ['reference' => $ref, 'revision' => 2, 'version' => 2, 'action' => 'cancel']);
        $this->shop('/order/status')->assertOk()->assertSee('Cancelled')->assertSee('No payment due')->assertSee('2,500');
        $this->shop('/receipt')->assertOk()->assertSee('Original submission')->assertSee('1,270')->assertDontSee('awaiting confirmation');
        config(['commerce.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $credential = DB::table('guest_credentials')->where('order_id', DB::table('orders')->where('reference', $ref)->value('id'))->sole();
        try {
            (new GuestSecret(Checkout::key()))->recover("order:$ref:1", $credential->sealed, $credential->verifier);
            self::fail('Wrong copy key accepted');
        } catch (DecryptException) {
            self::assertSame(1, $credential->epoch);
        }
        $this->shop('/receipt')->assertForbidden()->assertSee('latest link')->assertDontSee($match[1]);
        $this->shop('/checkout', $body)->assertForbidden()->assertJsonPath('withdrawn', true);
        config(['commerce.key' => null]);
        $this->shop('/receipt')->assertForbidden()->assertSee('latest link');
        $this->shop('/checkout', $body)->assertForbidden()->assertJsonPath('withdrawn', true);
    }

    public function test_near_expiry_refuses_a_new_write_but_keeps_the_same_proof(): void
    {
        $this->shop('/checkout');
        $initial = $this->jar;
        $count = DB::table('orders')->count();
        $this->travel(1439)->minutes();
        $this->shop('/checkout')->assertStatus(419)->assertSee('expiring');
        $this->shop('/checkout/check', '{}')->assertStatus(419)->assertJsonPath('expiring', true);
        $this->shop('/checkout', $this->body($this->orders->quote($this->web, $this->items)))
            ->assertStatus(419)->assertJsonPath('expiring', true);
        self::assertSame($initial, $this->jar);
        self::assertSame($count, DB::table('orders')->count());
        $this->travelBack();
    }

    public function test_stock_is_private_and_quantity_is_validated_on_quote_and_submit(): void
    {
        $sku = $this->piece(100000, 37);
        $variant = fn () => $this->shop('/bag')->assertOk()->collect('pieces')->pluck('variants')->collapse()->firstWhere('sku', $sku);
        $available = $variant();
        self::assertSame('Available', $available['status']);
        self::assertArrayNotHasKey('limit', $available);
        $this->shop('/checkout')->assertOk();
        $quote = fn ($quantity) => $this->shop('/checkout/quote', json_encode([
            'items' => [['sku' => $sku, 'quantity' => $quantity]], 'district' => 'Sample', 'area' => 'Example',
        ], JSON_THROW_ON_ERROR));
        $quote(38)->assertConflict()->assertDontSee('37');
        $q = $quote(12)->assertOk()->assertJsonPath('lines.0.quantity', 12)->assertJsonMissingPath('lines.0.available');
        $submit = fn ($quantity) => $this->shop('/checkout', json_encode([
            'items' => [['sku' => $sku, 'quantity' => $quantity]], 'fingerprint' => $q->json('fingerprint'), 'agreed' => true,
            'contact' => ['name' => 'Fixture', 'phone' => '01700000000', 'district' => 'Sample', 'area' => 'Example', 'address' => 'Test lane'],
        ], JSON_THROW_ON_ERROR));
        $submit(38)->assertConflict()->assertJsonPath('unavailable', true)->assertDontSee('37');
        $submit(12)->assertNoContent();
        DB::table('verified_stock')->where('sku_id', $sku)->update(['independent' => false]);
        self::assertSame('Unconfirmed', $variant()['status']);
    }
}
