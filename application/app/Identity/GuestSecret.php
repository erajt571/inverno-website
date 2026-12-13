<?php

declare(strict_types=1);

namespace App\Identity;

use DomainException;
use Illuminate\Encryption\Encrypter;
use ParagonIE\ConstantTime\Base64UrlSafe;
use SensitiveParameter;

// The calling service owns authorization, rotation, expiry and session revocation.
// Supply a separate key kept outside the database and distinct from APP_KEY.
final readonly class GuestSecret
{
    private Encrypter $copies;

    public function __construct(#[SensitiveParameter] string $copyKey)
    {
        $this->copies = new Encrypter($copyKey, 'aes-256-gcm');
    }

    /** @return array{verifier:string, sealed:string} */
    public function issue(string $scope): array
    {
        $token = Base64UrlSafe::encodeUnpadded(random_bytes(32));

        return [
            'verifier' => $this->digest($scope, $token),
            'sealed' => $this->copies->encryptString($token),
        ];
    }

    public function matches(string $scope, #[SensitiveParameter] string $token, string $verifier): bool
    {
        return strlen($token) === 43 && hash_equals($verifier, $this->digest($scope, $token));
    }

    public function recover(string $scope, string $sealed, string $verifier): string
    {
        $token = $this->copies->decryptString($sealed);
        if (! $this->matches($scope, $token, $verifier)) {
            throw new DomainException('Credential scope mismatch.');
        }

        return $token;
    }

    private function digest(string $scope, #[SensitiveParameter] string $token): string
    {
        if ($scope === '') {
            throw new DomainException('Missing credential scope.');
        }

        return hash_hmac('sha256', $scope, $token);
    }
}
