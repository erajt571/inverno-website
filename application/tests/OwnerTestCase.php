<?php

namespace Tests;

use App\Identity\FirstOwner;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredential;

abstract class OwnerTestCase extends StudioTestCase
{
    protected const ZERO_COUNTER = false;

    protected Authenticator $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->device = new Authenticator(zeroCounter: static::ZERO_COUNTER);
        $first = new FirstOwner;
        $grant = $first->issue();
        self::assertIsString($grant);
        $options = $first->claim($grant, 'setup');
        $response = $this->device->register(WebAuthn::toBrowserArray($options));
        $first->bootstrap('setup', WebAuthn::fromJson($response, PublicKeyCredential::class), $options);
    }

    protected function challenge(): string
    {
        $response = $this->visit('/assertion/options', '{}')->assertOk();
        $response->assertJsonPath('rpId', 'studio.inverno.test')->assertJsonPath('userVerification', 'required');

        return $response->json('challenge');
    }

    protected function loginWith(Authenticator $key): void
    {
        $this->visit('/sign-in')->assertOk();
        $signature = $key->sign($this->challenge());
        $this->visit('/assertion', $signature)->assertNoContent();
        $this->visit('/session')->assertOk();
    }
}
