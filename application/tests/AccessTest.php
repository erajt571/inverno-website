<?php

namespace Tests;

use App\Identity\OwnerAccess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Webauthn\PublicKeyCredential;

final class AccessTest extends AppTestCase
{
    private const ORIGIN = 'https://studio.inverno.test';

    private Authenticator $device;

    private string $cookie = '';

    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['sessions', 'cache', 'passkeys', 'users'] as $table) {
            DB::table($table)->delete();
        }
        $this->device = new Authenticator;
        $owner = new User;
        $owner->setAttribute('id', 1);
        $options = (new GenerateRegistrationOptions)($owner);
        $credential = $this->device->register(WebAuthn::toBrowserArray($options));
        (new OwnerAccess)->bootstrap($owner, WebAuthn::fromJson($credential, PublicKeyCredential::class), $options);
    }

    /** @return TestResponse<Response> */
    private function visit(string $path, ?string $body = null, string $origin = self::ORIGIN): TestResponse
    {
        // Rebuild the application and send only browser-visible state between requests.
        $this->refreshApplication();
        $response = $this->call($body === null ? 'GET' : 'POST', self::ORIGIN.$path, [],
            ['__Host-inverno-studio' => $this->cookie], [], [
                'HTTP_ORIGIN' => $origin, 'HTTP_X_CSRF_TOKEN' => $this->csrf,
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], $body);
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === '__Host-inverno-studio') {
                self::assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
                self::assertNull($cookie->getDomain());
                self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
                $this->cookie = (string) $cookie->getValue();
            }
        }
        if (preg_match('/name="csrf-token" content="([^"]+)"/', (string) $response->getContent(), $matches)) {
            $this->csrf = $matches[1];
        }

        return $response;
    }

    private function challenge(): string
    {
        $response = $this->visit('/assertion/options', '{}')->assertOk();
        $response->assertJsonPath('rpId', 'studio.inverno.test')->assertJsonPath('userVerification', 'required');

        return $response->json('challenge');
    }

    public function test_only_verified_owner_can_sign_in_and_log_out(): void
    {
        $this->visit('/session')->assertUnauthorized();
        $this->visit('/sign-in')->assertOk()->assertSee('Inverno Studio');
        $signature = $this->device->sign($this->challenge());
        $old = $this->cookie;
        $this->visit('/assertion', $signature)->assertNoContent();
        $this->visit('/session')->assertOk();
        $this->visit('/assertion', $signature)->assertForbidden();
        $this->visit('/logout', '{}')->assertNoContent();
        $this->visit('/session')->assertUnauthorized();
        $this->cookie = $old;
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_wrong_origin_rp_missing_uv_and_expired_challenge_fail(): void
    {
        $this->visit('/sign-in')->assertOk();
        $this->visit('/assertion', $this->device->sign($this->challenge(), 'https://stage.inverno.test'))->assertForbidden();
        $this->visit('/assertion', $this->device->sign($this->challenge(), flags: 1))->assertForbidden();
        $this->visit('/assertion', $this->device->sign($this->challenge(), rp: 'stage.inverno.test'))->assertForbidden();
        $signature = $this->device->sign($this->challenge());
        $this->travel(61)->seconds();
        $this->visit('/assertion', $signature)->assertForbidden();
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_no_password_registration_or_code_bypass_and_csrf_checked(): void
    {
        foreach (['/register', '/login', '/forgot-password', '/reset-password', '/recovery'] as $path) {
            $this->visit($path, '{}')->assertNotFound();
        }
        $this->visit('/sign-in')->assertOk();
        $this->visit('/assertion/options', '{}', 'https://shop.inverno.test')->assertForbidden();
        $this->visit('/backup/options', '{}')->assertUnauthorized();
        $this->csrf = 'incorrect';
        $this->visit('/assertion/options', '{}')->assertStatus(419);
    }

    private function loginWith(Authenticator $key): void
    {
        $this->visit('/sign-in')->assertOk();
        $signature = $key->sign($this->challenge());
        $this->visit('/assertion', $signature)->assertNoContent();
        $this->visit('/session')->assertOk();
    }

    public function test_backup_recovery_revokes_lost_key_and_sessions(): void
    {
        $this->loginWith($this->device);
        $backup = new Authenticator;
        $options = $this->visit('/backup/options', '{}')->assertOk()->json();
        $this->visit('/backup', $backup->register($options))->assertNoContent();
        $lost = $this->cookie;
        $this->cookie = '';
        $this->loginWith($backup);
        $this->visit('/revoke-others', '{}')->assertNoContent();
        $this->cookie = $lost;
        $this->visit('/session')->assertUnauthorized();
        $this->visit('/sign-in')->assertOk();
        $this->visit('/assertion', $this->device->sign($this->challenge()))->assertForbidden();
        $this->loginWith($backup);
        self::assertSame(1, DB::table('passkeys')->count());
        self::assertTrue(DB::table('security_events')->where('event', 'other-keys-and-sessions-revoked')->exists());
    }

    public function test_reauthentication_idle_expiry_and_session_minimization(): void
    {
        $this->loginWith($this->device);
        $stored = DB::table('sessions')->where('user_id', 1)->firstOrFail();
        self::assertNull($stored->ip_address);
        self::assertNull($stored->user_agent);
        self::assertStringNotContainsString($this->csrf, (string) base64_decode($stored->payload));
        $this->travel(301)->seconds();
        $this->visit('/backup/options', '{}')->assertForbidden();
        $this->visit('/revoke-others', '{}')->assertForbidden();
        $this->visit('/session')->assertOk();
        $this->travel(14)->days();
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_absolute_expiry_with_regular_activity(): void
    {
        $this->loginWith($this->device);
        for ($i = 0; $i < 2; $i++) {
            $this->travel(10)->days();
            $this->visit('/session')->assertOk();
        }
        $this->travel(10)->days();
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_assertion_endpoints_are_throttled(): void
    {
        $this->visit('/sign-in')->assertOk();
        for ($i = 0; $i < 10; $i++) {
            $this->visit('/assertion/options', '{}')->assertOk();
        }
        $this->visit('/assertion/options', '{}')->assertStatus(429);
    }
}
