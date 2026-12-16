<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Identity\OwnerAccess;
use App\Integrity\Operation;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OwnerWrite
{
    /** @return array{string,int} */
    private function credentials(Request $request): array
    {
        $key = $request->header('X-Operation');
        abort_unless(is_string($key) && preg_match('/\A[a-f0-9]{64}\z/', $key), 422);
        $epoch = $request->session()->get('epoch');
        abort_unless($request->user()?->getAuthIdentifier() === 1 && is_int($epoch), 403);

        return [(string) hex2bin($key), $epoch];
    }

    // Early rejection only. The transaction rechecks identity, epoch and replay.
    public function preflightFilm(Request $request, string $digest): void
    {
        [$key, $epoch] = $this->credentials($request);
        abort_unless(DB::table('users')->where('id', 1)->where('epoch', $epoch)->exists(), 403);
        $id = Operation::identity('owner:1', 'catalogue.film', $key);
        $prior = DB::table('operations')->where('id', $id)->value('request_digest');
        abort_unless($prior === null || hash_equals($prior, hash_hmac('sha256', $digest, $key)), 409);
    }

    /** @param Closure(string):array<mixed> $change */
    public function run(Request $request, string $action, string $bytes, Closure $change): JsonResponse
    {
        [$key, $epoch] = $this->credentials($request);
        try {
            $result = (new Operation)->run('owner:1', 'catalogue.'.$action, $key, $bytes,
                fn (string $id) => json_encode($change($id), JSON_THROW_ON_ERROR),
                fn () => (new OwnerAccess)->lockOwner($epoch));
        } catch (DomainException) {
            abort(409);
        }

        return response()->json(json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
