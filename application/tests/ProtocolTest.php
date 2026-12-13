<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

final class ProtocolTest extends OwnerTestCase
{
    public function test_method_error_keeps_only_safe_protocol_information(): void
    {
        $this->visit('/assertion')->assertStatus(405)->assertHeader('Allow', 'POST')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Content-Security-Policy')->assertExactJson(['message' => 'Request declined.']);
    }

    public function test_malformed_credentials_are_bad_requests(): void
    {
        $this->visit('/sign-in')->assertOk();
        foreach (['{', '{}', '{"id":"!","rawId":"!","type":"public-key","response":{}}'] as $bad) {
            $this->challenge();
            $this->visit('/assertion', $bad)->assertBadRequest()->assertExactJson(['message' => 'Request declined.']);
        }
        $invalid = json_decode($this->device->sign($this->challenge()), true);
        $invalid['response']['userHandle'] = [];
        $this->visit('/assertion', json_encode($invalid, JSON_THROW_ON_ERROR))->assertBadRequest();
        $this->visit('/session')->assertUnauthorized();
    }

    public function test_real_database_write_failure_is_private_500_and_rolls_back(): void
    {
        $this->visit('/sign-in')->assertOk();
        $signed = $this->device->sign($this->challenge());
        DB::unprepared("CREATE TRIGGER fail_event BEFORE INSERT ON security_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic private diagnostic'");
        try {
            $this->visit('/assertion', $signed)->assertStatus(500)
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertExactJson(['message' => 'Service unavailable.']);
        } finally {
            DB::unprepared('DROP TRIGGER fail_event');
        }
        self::assertNull(DB::table('passkeys')->value('last_used_at'));
        $this->visit('/session')->assertUnauthorized();
    }
}
