<?php

namespace App\Identity;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

final class Ceremony
{
    public function __construct(private Request $request) {}

    /** @return array<string, mixed> */
    public function start(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): array
    {
        $this->request->session()->put('ceremony', [
            'type' => $options::class,
            'options' => WebAuthn::toJson($options),
            'expires' => now()->timestamp + 60,
        ]);

        return WebAuthn::toBrowserArray($options);
    }

    /**
     * @template T of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  class-string<T>  $class
     * @return array{PublicKeyCredential,T}
     */
    public function consume(string $class): array
    {
        $state = $this->request->session()->pull('ceremony');
        abort_unless($state && $state['type'] === $class && $state['expires'] > now()->timestamp, 403);
        // Claim once before verification, including if the session write fails.
        abort_unless(Cache::add('spent:'.hash('sha256', $state['options']), true, 120), 403);

        return [
            WebAuthn::fromJson($this->request->getContent(), PublicKeyCredential::class),
            WebAuthn::fromJson($state['options'], $class),
        ];
    }
}
