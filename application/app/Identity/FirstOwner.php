<?php

namespace App\Identity;

use App\Models\User;
use App\Operations\Pause;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

final class FirstOwner
{
    public function issue(): ?string
    {
        return DB::transaction(function (): ?string {
            // Never on a copy whose restore stopped part way (no state row yet, or rows loaded up to
            // first_owner but not users): an empty users table there is not a first enrolment.
            if (Pause::unfinished()) {
                throw new RuntimeException('This restore did not finish. Restore again into an empty database.');
            }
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
            abort_if(Pause::unfinished(), 503, 'Restore did not finish');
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
            abort_if(Pause::unfinished(), 503, 'Restore did not finish');
            $row = DB::table('first_owner')->where('id', 1)->lockForUpdate()->firstOrFail();
            // A first owner, or an existing owner after supervised recovery revoked every passkey.
            abort_unless(self::open(), 404);
            abort_unless($row->expires > now()->timestamp && is_string($row->binding)
                && hash_equals($row->binding, $this->binding($session, $options)), 403);

            $owner = $this->owner();
            if (! $owner->exists) {
                $owner->saveOrFail();
            }
            (new OwnerAccess)->register($owner, 'Primary', $credential, $options);
            DB::table('first_owner')->where('id', 1)->update(['binding' => null, 'expires' => 0]);
        });
    }

    public static function open(): bool
    {
        return ! DB::table('passkeys')->exists();
    }

    private function owner(): User
    {
        if (($existing = User::query()->find(1)) !== null) {
            return $existing;
        }
        $owner = new User;
        $owner->setAttribute('id', 1);

        return $owner;
    }

    private function binding(string $session, PublicKeyCredentialCreationOptions $options): string
    {
        return hash('sha256', $session.':'.$options->challenge);
    }
}
