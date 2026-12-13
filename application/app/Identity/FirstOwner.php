<?php

namespace App\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

final class FirstOwner
{
    public function issue(): ?string
    {
        return DB::transaction(function (): ?string {
            DB::table('first_owner')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (User::query()->exists()) {
                return null;
            }

            $grant = Base64UrlSafe::encodeUnpadded(random_bytes(32));
            DB::table('first_owner')->where('id', 1)->update([
                'verifier' => hash('sha256', $grant), 'binding' => null, 'expires' => now()->timestamp + 600,
            ]);

            return $grant;
        });
    }

    public function claim(#[\SensitiveParameter] string $grant, string $session): PublicKeyCredentialCreationOptions
    {
        return DB::transaction(function () use ($grant, $session): PublicKeyCredentialCreationOptions {
            $row = DB::table('first_owner')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_unless($row->expires > now()->timestamp && is_string($row->verifier)
                && hash_equals($row->verifier, hash('sha256', $grant)), 403);

            $options = (new GenerateRegistrationOptions)($this->owner());
            // Exchange the grant once. Cancellation or a lost response requires reissue.
            DB::table('first_owner')->where('id', 1)->update([
                'verifier' => null, 'binding' => $this->binding($session, $options),
                'expires' => min($row->expires, now()->timestamp + 60),
            ]);

            return $options;
        });
    }

    public function bootstrap(string $session, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options): void
    {
        DB::transaction(function () use ($session, $credential, $options): void {
            $row = DB::table('first_owner')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_if(User::query()->exists(), 404);
            abort_unless($row->expires > now()->timestamp && is_string($row->binding)
                && hash_equals($row->binding, $this->binding($session, $options)), 403);

            $owner = $this->owner();
            $owner->saveOrFail();
            (new OwnerAccess)->register($owner, 'Primary', $credential, $options);
            DB::table('first_owner')->where('id', 1)->update(['binding' => null, 'expires' => 0]);
        });
    }

    private function owner(): User
    {
        $owner = new User;
        $owner->setAttribute('id', 1);

        return $owner;
    }

    private function binding(string $session, PublicKeyCredentialCreationOptions $options): string
    {
        return hash('sha256', $session.':'.$options->challenge);
    }
}
