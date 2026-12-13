<?php

namespace Tests;

use App\Identity\OwnerAccess;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AccessTest extends OwnerTestCase
{
    public function test_only_verified_owner_can_sign_in_and_log_out(): void
    {
        $this->visit('/session')->assertUnauthorized();
        $this->visit('/sign-in')->assertOk()->assertSee('Inverno Studio');
        $signature = $this->device->sign($this->challenge());
        $old = $this->cookie;
        $this->visit('/assertion', $signature)->assertNoContent();
        $this->visit('/session')->assertOk();
        $this->visit('/assertion', $signature)->assertForbidden();
        $authenticated = $this->cookie;
        $this->visit('/logout', '{}')->assertNoContent();
        $this->visit('/session')->assertUnauthorized();
        $this->cookie = $authenticated;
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
        $response = $this->visit('/assertion/options', '{}')->assertStatus(429)
            ->assertHeader('X-RateLimit-Limit', '10')->assertHeader('X-RateLimit-Remaining', '0')
            ->assertHeader('X-RateLimit-Reset')->assertExactJson(['message' => 'Request declined.']);
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function test_copied_authenticated_cookie_dies_on_rotation(): void
    {
        $this->loginWith($this->device);
        $options = $this->visit('/backup/options', '{}')->assertOk()->json();
        $copy = $this->cookie;
        $this->visit('/backup', (new Authenticator)->register($options))->assertNoContent();
        $this->visit('/session')->assertOk();
        $this->cookie = $copy;
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_owner_only_rejects_stale_epoch_with_session_still_present(): void
    {
        $this->loginWith($this->device);
        DB::table('users')->increment('epoch');
        self::assertSame(1, DB::table('sessions')->where('user_id', 1)->count());
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_transaction_rejects_stale_epoch_without_middleware(): void
    {
        $this->loginWith($this->device);
        $options = $this->visit('/backup/options', '{}')->assertOk()->json();
        $this->visit('/backup', (new Authenticator)->register($options))->assertNoContent();
        DB::table('users')->increment('epoch');
        try {
            (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->min('id'));
            self::fail('Stale write committed');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(2, DB::table('passkeys')->count());
        self::assertSame(2, DB::table('users')->value('epoch'));
    }

    public function test_revocation_advances_epoch_independently(): void
    {
        (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->value('id'));
        self::assertSame(2, DB::table('users')->value('epoch'));
    }

    public function test_revocation_purges_sessions_before_another_request(): void
    {
        $this->loginWith($this->device);
        self::assertSame(1, DB::table('sessions')->where('user_id', 1)->count());
        (new OwnerAccess)->revokeOthers(1, DB::table('passkeys')->value('id'));
        self::assertSame(0, DB::table('sessions')->where('user_id', 1)->count());
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_duplicate_registration_and_wrong_ceremony_leave_one_key(): void
    {
        $this->loginWith($this->device);
        $options = $this->visit('/backup/options', '{}')->assertOk()->json();
        $this->visit('/backup', $this->device->register($options))->assertForbidden();
        $options['challenge'] = $this->challenge();
        $this->visit('/backup', (new Authenticator)->register($options))->assertForbidden();
        self::assertSame(1, DB::table('passkeys')->count());
        self::assertFalse(DB::table('security_events')->where('event', 'backup-added')->exists());
    }
}
