<?php

declare(strict_types=1);

namespace App\Catalogue;

use App\Identity\OwnerAccess;
use App\Integrity\Operation;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OwnerWrite
{
    /** @param Closure(string):array<mixed> $change */
    public function run(Request $request, string $action, string $bytes, Closure $change): JsonResponse
    {
        $key = $request->header('X-Operation');
        abort_unless(is_string($key) && preg_match('/\A[a-f0-9]{64}\z/', $key), 422);
        $epoch = $request->session()->get('epoch');
        abort_unless($request->user()?->getAuthIdentifier() === 1 && is_int($epoch), 403);
        try {
            $result = (new Operation)->run('owner:1', 'catalogue.'.$action, (string) hex2bin($key), $bytes,
                fn (string $id) => json_encode($change($id), JSON_THROW_ON_ERROR),
                fn () => (new OwnerAccess)->lockOwner($epoch));
        } catch (DomainException) {
            abort(409);
        }

        return response()->json(json_decode($result, true, flags: JSON_THROW_ON_ERROR));
    }
}
