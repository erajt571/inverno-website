<?php

declare(strict_types=1);

namespace Tests;

use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;

// Test-only ES256 authenticator. No fixed secrets, trust anchors or app bypass.
final class Authenticator
{
    private OpenSSLAsymmetricKey $key;

    private string $id;

    private string $handle;

    private int $counter = 0;

    public function __construct(private bool $zeroCounter = false)
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    /** @param array<string,mixed> $options */
    public function register(array $options, string $origin = 'https://studio.inverno.test', int $flags = 0x45, ?string $rp = null): string
    {
        $this->handle = $options['user']['id'];
        $ec = openssl_pkey_get_details($this->key)['ec'];
        // CBOR COSE EC2 key, none attestation, UP + UV + AT.
        $cose = hex2bin('a5010203262001215820').str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
            .hex2bin('225820').str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $data = hash('sha256', $rp ?? $options['rp']['id'], true).chr($flags).str_repeat("\0", 20)
            .pack('n', strlen($this->id)).$this->id.$cose;
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58".chr(strlen($data)).$data;

        return $this->json([
            'clientDataJSON' => $this->client('create', $options['challenge'], $origin),
            'attestationObject' => self::encode($attestation),
        ]);
    }

    public function sign(string $challenge, string $origin = 'https://studio.inverno.test', int $flags = 5, string $rp = 'studio.inverno.test'): string
    {
        $client = $this->client('get', $challenge, $origin);
        $data = hash('sha256', $rp, true).chr($flags).pack('N', $this->zeroCounter ? 0 : ++$this->counter);
        openssl_sign($data.hash('sha256', Base64UrlSafe::decodeNoPadding($client), true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->json([
            'clientDataJSON' => $client,
            'authenticatorData' => self::encode($data),
            'signature' => self::encode($signature),
            'userHandle' => $this->handle,
        ]);
    }

    private function client(string $type, string $challenge, string $origin = 'https://studio.inverno.test'): string
    {
        return self::encode(json_encode(['type' => 'webauthn.'.$type, 'challenge' => $challenge,
            'origin' => $origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR));
    }

    /** @param array<string,string> $response */
    private function json(array $response): string
    {
        $id = self::encode($this->id);

        return json_encode(['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response], JSON_THROW_ON_ERROR);
    }

    private static function encode(string $value): string
    {
        return Base64UrlSafe::encodeUnpadded($value);
    }
}
