<?php

declare(strict_types=1);

namespace App\Integrity;

use App\Operations\Pause;
use Closure;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class Operation
{
    public static function identity(string $actor, string $action, #[\SensitiveParameter] string $key): string
    {
        return hash('sha256', $action."\0".$actor.$key);
    }

    /**
     * Authorize first. Pass stable actor or browser proof, a random 32-byte key
     * and canonical request bytes. Lock affected records in order in $write.
     * No network or irreversible side effects in this retryable callback.
     *
     * @param  Closure(string): string  $write
     */
    public function run(string $actor, string $action, string $key, string $request, Closure $write, ?Closure $authorize = null): string
    {
        if ($actor === '' || strlen($key) !== 32 || ! preg_match('/\A[a-z][a-z0-9.]{0,63}\z/', $action)) {
            throw new InvalidArgumentException('Invalid operation scope.');
        }

        $id = self::identity($actor, $action, $key);
        $digest = hash_hmac('sha256', $request, $key);

        return DB::transaction(function () use ($id, $digest, $action, $write, $authorize): string {
            // Writes, retries included, wait for an explicit resume after a restore.
            abort_if(Pause::active(), 503, 'Service paused');
            // A duplicate insert waits for the competing transaction, even on first use.
            DB::table('operations')->upsert([
                'id' => $id, 'action' => $action, 'request_digest' => $digest,
            ], ['id'], ['id']);
            $row = DB::table('operations')->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($authorize !== null) {
                $authorize();
            }
            if (! hash_equals($row->request_digest, $digest)) {
                throw new DomainException('Operation already used for another request.');
            }
            if ($row->result !== null) {
                return Crypt::decryptString($row->result);
            }
            $result = $write($id);
            DB::table('operations')->where('id', $id)->update(['result' => Crypt::encryptString($result)]);

            return $result;
        }, 3);
    }
}
