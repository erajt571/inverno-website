<?php

namespace Tests;

use App\Identity\FirstOwner;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Support\WebAuthn;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Webauthn\PublicKeyCredential;

final class EnrolmentTest extends StudioTestCase
{
    private function grant(): string
    {
        $grant = (new FirstOwner)->issue();
        self::assertIsString($grant);
        self::assertSame(hash('sha256', $grant), DB::table('first_owner')->value('verifier'));

        return json_encode(['grant' => $grant], JSON_THROW_ON_ERROR);
    }

    private function assertEmptySetup(): void
    {
        foreach (['users', 'passkeys', 'security_events'] as $table) {
            self::assertSame(0, DB::table($table)->count());
        }
    }

    public function test_grant_requires_body_correct_origin_csrf_and_bounded_size(): void
    {
        $this->visit('/enrol')->assertOk();
        $body = $this->grant();
        $this->visit('/enrol/options?grant=ignored', '{}')->assertBadRequest();
        $this->visit('/enrol/options', $body, 'https://shop.inverno.test')->assertForbidden();
        $this->visit('/enrol/options', str_repeat(' ', 65537))->assertBadRequest();
        $this->csrf = 'incorrect';
        $this->visit('/enrol/options', $body)->assertStatus(419);
        $this->visit('/enrol')->assertOk();
        $this->visit('/enrol/options', $body)->assertOk();
        $this->visit('/session')->assertUnauthorized();
        $this->assertEmptySetup();
    }

    public function test_expired_invalid_and_reissued_grants_and_pending_binding(): void
    {
        $this->visit('/enrol')->assertOk();
        $old = $this->grant();
        $new = $this->grant();
        $this->visit('/enrol/options', $old)->assertForbidden();
        $this->visit('/enrol/options', '{"grant":"short"}')->assertBadRequest();
        $this->travel(600)->seconds();
        $this->visit('/enrol/options', $new)->assertForbidden();
        $grant = $this->grant();
        $options = $this->visit('/enrol/options', $grant)->assertOk()->json();
        self::assertNull(DB::table('first_owner')->value('verifier'));
        $this->grant();
        $this->visit('/enrol', (new Authenticator)->register($options))->assertForbidden();
        $this->assertEmptySetup();
    }

    public function test_grant_deadline_also_limits_a_late_ceremony(): void
    {
        $this->visit('/enrol')->assertOk();
        $grant = $this->grant();
        $this->travel(590)->seconds();
        $options = $this->visit('/enrol/options', $grant)->assertOk()->json();
        $this->travel(11)->seconds();
        $this->visit('/enrol', (new Authenticator)->register($options))->assertForbidden();
        $this->assertEmptySetup();
    }

    /** @return iterable<string,array{string}> */
    public static function invalidRegistrations(): iterable
    {
        foreach (['rp', 'origin', 'uv', 'expired', 'challenge', 'assertion'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('invalidRegistrations')]
    public function test_bad_registration_and_retry_leave_nothing(string $case): void
    {
        $this->visit('/enrol')->assertOk();
        $options = $this->visit('/enrol/options', $this->grant())->assertOk()
            ->assertJsonPath('rp.id', 'studio.inverno.test')
            ->assertJsonPath('authenticatorSelection.userVerification', 'required')->json();
        $device = new Authenticator;
        $valid = $device->register($options);
        if ($case === 'expired') {
            $this->travel(60)->seconds();
        }
        $bad = match ($case) {
            'rp' => $device->register($options, rp: 'shop.inverno.test'),
            'origin' => $device->register($options, origin: 'https://shop.inverno.test'),
            'uv' => $device->register($options, flags: 0x41),
            'challenge' => $device->register(['challenge' => 'd3Jvbmc'] + $options),
            'assertion' => $device->sign($options['challenge']),
            default => $valid,
        };
        $this->visit('/enrol', $bad)->assertForbidden();
        $this->visit('/enrol', $valid)->assertForbidden();
        $this->assertEmptySetup();
    }

    public function test_binding_duplicate_bootstrap_and_console_refusal(): void
    {
        $command = new Process([PHP_BINARY, 'artisan', 'studio:enrol', '--no-ansi'], base_path());
        $command->setInput("no\n");
        self::assertSame(1, $command->run());
        self::assertStringContainsString('independently verified', $command->getOutput());
        self::assertNull(DB::table('first_owner')->value('verifier'));
        $first = new FirstOwner;
        $grant = $first->issue();
        self::assertIsString($grant);
        $options = $first->claim($grant, 'original');
        $body = (new Authenticator)->register(WebAuthn::toBrowserArray($options));
        $credential = WebAuthn::fromJson($body, PublicKeyCredential::class);
        try {
            $first->bootstrap('other', $credential, $options);
            self::fail('Wrong session accepted');
        } catch (HttpException $error) {
            self::assertSame(403, $error->getStatusCode());
        }
        $this->assertEmptySetup();
        $first->bootstrap('original', $credential, $options);
        try {
            $first->bootstrap('original', $credential, $options);
            self::fail('Duplicate bootstrap accepted');
        } catch (HttpException $error) {
            self::assertSame(404, $error->getStatusCode());
        }
        $command->setInput("yes\n");
        self::assertSame(1, $command->run());
        self::assertSame('', trim($command->getOutput()));
        self::assertNull($first->issue());
        $this->visit('/enrol')->assertNotFound();
        $this->visit('/enrol/options', '{}')->assertNotFound();
        $this->visit('/enrol', $body)->assertNotFound();
        self::assertSame(1, DB::table('users')->count());
        self::assertSame(1, DB::table('passkeys')->count());
        self::assertSame(1, DB::table('security_events')->count());
    }

    public function test_failure_after_credential_insert_rolls_back_owner_and_key(): void
    {
        $this->visit('/enrol')->assertOk();
        $grant = $this->grant();
        $options = $this->visit('/enrol/options', $grant)->assertOk()->json();
        $body = (new Authenticator)->register($options);
        DB::unprepared("CREATE TRIGGER fail_enrol BEFORE INSERT ON security_events FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic private diagnostic'");
        try {
            $this->visit('/enrol', $body)->assertStatus(500)->assertExactJson(['message' => 'Service unavailable.']);
        } finally {
            DB::unprepared('DROP TRIGGER fail_enrol');
        }
        $this->visit('/enrol', $body)->assertForbidden();
        $this->visit('/enrol/options', $grant)->assertForbidden();
        $this->assertEmptySetup();
    }

    public function test_concurrent_grant_consumption_has_one_winner(): void
    {
        $body = $this->grant();
        $workers = [];
        for ($i = 0; $i < 2; $i++) {
            $this->cookie = '';
            $this->visit('/enrol')->assertOk();
            $worker = new HttpWorker('/enrol/options', $this->cookie, $this->csrf, $body, 'loaded');
            $worker->await('loaded');
            $workers[] = [$worker, $this->csrf];
        }
        foreach ($workers as [$worker]) {
            $worker->release();
        }
        $responses = [];
        foreach ($workers as [$worker, $csrf]) {
            $result = $worker->result();
            $responses[$result['status']] = [$result, $csrf];
        }
        self::assertArrayHasKey(403, $responses);
        self::assertArrayHasKey(200, $responses);
        $this->assertEmptySetup();
        [$winner] = $responses[200];
        $this->cookie = '';
        $this->visit('/enrol')->assertOk();
        $this->visit('/enrol/options', $body)->assertForbidden();
        $credential = (new Authenticator)->register(json_decode($winner['body'], true));
        $this->visit('/enrol', $credential)->assertForbidden();
        $this->cookie = $winner['cookie'];
        $this->csrf = $responses[200][1];
        $this->visit('/enrol', $credential)->assertNoContent();
        $this->visit('/session')->assertUnauthorized();
        self::assertSame(1, DB::table('users')->count());
        self::assertSame(1, DB::table('passkeys')->count());
    }
}
