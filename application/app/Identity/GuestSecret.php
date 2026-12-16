<?php

declare(strict_types=1);

namespace App\Identity;

use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use ParagonIE\ConstantTime\Base64UrlSafe;
use SensitiveParameter;

// The calling service owns authorization, rotation, expiry and session revocation.
// Supply a separate key kept outside the database and distinct from APP_KEY.
// Previous keys only decrypt, so copies sealed before a rotation stay readable
// until guest:reseal moves them to the current key.
final readonly class GuestSecret
{
    private Encrypter $copies;

    private Encrypter $current;

    /** @param list<string> $previous */
    public function __construct(#[SensitiveParameter] string $copyKey, #[SensitiveParameter] array $previous = [])
    {
        $this->current = new Encrypter($copyKey, 'aes-256-gcm');
        $this->copies = (new Encrypter($copyKey, 'aes-256-gcm'))->previousKeys($previous);
    }

    /** @return array{verifier:string, sealed:string} */
    public function issue(string $scope): array
    {
        $token = Base64UrlSafe::encodeUnpadded(random_bytes(32));

        return [
            'verifier' => $this->digest($scope, $token),
            'sealed' => $this->current->encryptString($token),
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

    // Null when the copy is already sealed with the current key. The verifier never changes.
    public function reseal(string $scope, string $sealed, string $verifier): ?string
    {
        try {
            $this->current->decryptString($sealed);

            return null;
        } catch (DecryptException) {
        }

        return $this->current->encryptString($this->recover($scope, $sealed, $verifier));
    }

    private function digest(string $scope, #[SensitiveParameter] string $token): string
    {
        if ($scope === '') {
            throw new DomainException('Missing credential scope.');
        }

        return hash_hmac('sha256', $scope, $token);
    }
}
