<?php

namespace App\Http;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class OwnerOnly
{
    public function handle(Request $request, Closure $next, string $level = 'normal'): Response
    {
        $user = $request->user();
        $session = $request->session();
        $now = now()->timestamp;
        if (! $user instanceof User || $user->getKey() !== 1
            || $session->get('epoch') !== $user->getAttribute('epoch')
            || $now - $session->get('issued', 0) >= 30 * 86400
            || $now - $session->get('active', 0) >= 14 * 86400) {
            $session->invalidate();
            abort(401);
        }
        if ($level === 'fresh') {
            abort_if($now - $session->get('verified', 0) >= 300, 403);
        }
        $session->put('active', $now);

        return $next($request);
    }
}
