<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class Surface
{
    public function handle(Request $request, Closure $next): Response
    {
        $shop = config('app.shop');
        $studio = config('app.studio');
        $origin = $request->getSchemeAndHttpHost();
        abort_unless($shop !== $studio && in_array($origin, ['https://'.$shop, 'https://'.$studio], true), 404);

        if (! $request->isMethodSafe()) {
            abort_unless($request->headers->get('Origin') === $origin, 403);
        }

        return self::protect($next($request));
    }

    public static function protect(Response $response): Response
    {
        $response->headers->set('Content-Security-Policy', "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'self'");
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
