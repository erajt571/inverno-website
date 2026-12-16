<?php

namespace App\Http;

use App\Catalogue\Film;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class StudioRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            if ($request->routeIs('studio.film.upload')) {
                abort_unless((int) $request->header('Content-Length') <= Film::MAX, 413);
            } elseif ($request->routeIs('studio.upload')) {
                abort_unless((int) $request->header('Content-Length') <= 8388608, 413);
            } else {
                abort_unless($request->isJson() && strlen($request->getContent()) <= 65536, 400);
            }
            abort_unless(hash_equals($request->session()->token(), (string) $request->header('X-CSRF-TOKEN')), 419);
        }

        return $next($request);
    }
}
