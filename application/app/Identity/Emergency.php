<?php

declare(strict_types=1);

namespace App\Identity;

use App\Operations\Pause;
use Illuminate\Support\Facades\DB;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;

// Supervised operator actions only, from a server shell after the custodian has
// independently verified the owner. Lock order matches first enrolment:
// first_owner, then the owner row. No code, phone or password path signs anyone in.
final class Emergency
{
    /** Revoke every session and, when asked, every passkey except one verified credential.
     * @return array{sessions:int, passkeys:int} */
    public static function lock(?int $keep): array
    {
        return DB::transaction(function () use ($keep): array {
            DB::table('first_owner')->where('id', 1)->lockForUpdate()->sole();
            DB::table('users')->where('id', 1)->lockForUpdate()->first() ?? throw new RuntimeException('No owner is enrolled.');
            $passkeys = 0;
            if ($keep !== null) {
                if (! DB::table('passkeys')->where('id', $keep)->where('user_id', 1)->exists()) {
                    throw new RuntimeException('That passkey is not enrolled.');
                }
                $passkeys = DB::table('passkeys')->where('user_id', 1)->where('id', '!=', $keep)->delete();
            }
            DB::table('users')->where('id', 1)->increment('epoch');
            $sessions = DB::table('sessions')->delete();
            DB::table('first_owner')->where('id', 1)->update(['verifier' => null, 'binding' => null, 'expires' => 0]);
            OwnerAccess::record('emergency-lock', $keep);

            return compact('sessions', 'passkeys');
        }, 3);
    }

    /** Both devices lost: revoke every passkey and session, then issue one supervised
     * 10-minute enrolment grant for a new passkey on the verified owner's device. */
    public static function recover(): string
    {
        return DB::transaction(function (): string {
            // Never on a copy whose restore stopped part way: restore again instead.
            if (Pause::unfinished()) {
                throw new RuntimeException('This restore did not finish. Restore again into an empty database.');
            }
            DB::table('first_owner')->where('id', 1)->lockForUpdate()->sole();
            DB::table('users')->where('id', 1)->lockForUpdate()->first() ?? throw new RuntimeException('No owner is enrolled.');
            DB::table('passkeys')->where('user_id', 1)->delete();
            DB::table('users')->where('id', 1)->increment('epoch');
            DB::table('sessions')->delete();
            $grant = Base64UrlSafe::encodeUnpadded(random_bytes(32));
            DB::table('first_owner')->where('id', 1)->update(['verifier' => hash('sha256', $grant), 'binding' => null, 'expires' => now()->timestamp + 600]);
            OwnerAccess::record('recovery-issued');

            return $grant;
        }, 3);
    }
}
