<?php

namespace App\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

final class OwnerAccess
{
    public static function record(string $event, ?int $credential = null): void
    {
        DB::table('security_events')->insert(['event' => $event, 'passkey_id' => $credential]);
    }

    // Called only by the supervised console bootstrap, never from a request.
    public function bootstrap(User $owner, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options): void
    {
        DB::transaction(function () use ($owner, $credential, $options): void {
            $owner->saveOrFail();
            $key = (new StorePasskey)($owner, 'Primary', $credential, $options);
            self::record('enrolled', (int) $key->getKey());
        });
    }

    public function revokeOthers(int $epoch, int $keep): void
    {
        DB::transaction(function () use ($epoch, $keep): void {
            $owner = $this->lockOwner($epoch);
            abort_unless(Passkey::query()->whereKey($keep)->where('user_id', 1)->exists(), 403);
            Passkey::query()->where('user_id', 1)->where('id', '!=', $keep)->delete();
            DB::table('users')->where('id', 1)->increment('epoch');
            DB::table('sessions')->where('user_id', 1)->delete();
            self::record('other-keys-and-sessions-revoked', $keep);
        });
    }

    public function lockOwner(int $epoch): User
    {
        $query = User::query();
        $query->lockForUpdate();
        $owner = $query->findOrFail(1);
        abort_unless($owner->getAttribute('epoch') === $epoch, 403);

        return $owner;
    }
}
