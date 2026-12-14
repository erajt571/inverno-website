<?php

declare(strict_types=1);

namespace Tests;

use App\Identity\GuestSecret;
use App\Models\User;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\Zone;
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
        $this->shop('/checkout', $body)->assertNoContent();
        $initial = $this->jar;
        $csrf = $this->token;
        config(['commerce.enabled' => false]);
        DB::table('order_policy')->delete();
        $this->shop('/checkout', $body)->assertNoContent();
        $this->shop('/checkout', $body.' ')->assertConflict();
        $result = $this->shop('/checkout')->assertOk()->assertSee('Pending');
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
        $this->shop('/checkout/next', '{}')->assertRedirect('/checkout');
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
}
