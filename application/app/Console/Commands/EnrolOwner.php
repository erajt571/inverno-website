<?php

namespace App\Console\Commands;

use App\Identity\OwnerAccess;
use App\Models\User;
use Illuminate\Console\Command;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredential;

final class EnrolOwner extends Command
{
    protected $signature = 'studio:enrol';

    protected $description = 'Supervised first passkey enrolment for a verified owner';

    public function handle(OwnerAccess $access): int
    {
        if (User::query()->exists() || ! $this->confirm('Owner identity independently verified and first enrolment authorized?')) {
            return self::FAILURE;
        }
        $user = new User;
        $user->setAttribute('id', 1);
        $options = (new GenerateRegistrationOptions)($user);
        $expires = now()->timestamp + 60;
        $this->line(json_encode(WebAuthn::toBrowserArray($options), JSON_THROW_ON_ERROR));
        $response = $this->secret('Passkey registration response from the verified Studio origin', false);

        if (! is_string($response) || strlen($response) > 65536 || now()->timestamp >= $expires) {
            return self::FAILURE;
        }

        try {
            $access->bootstrap($user, WebAuthn::fromJson($response, PublicKeyCredential::class), $options);
        } catch (\Throwable $error) {
            report($error);
            $this->error('Enrolment failed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
