<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StudioRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            abort_unless($request->isJson() && strlen($request->getContent()) <= 65536, 400);
            abort_unless(hash_equals($request->session()->token(), (string) $request->header('X-CSRF-TOKEN')), 419);
        }

        return $next($request);
    }
}
