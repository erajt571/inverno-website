<?php

namespace App\Http;

use App\Identity\FirstOwner;
use App\Operations\SecurityTally;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

// Run before StartSession so a refused visit never allocates a persistent session.
final class StudioEntry
{
    public function handle(Request $request, Closure $next): Response
    {
        $enrol = $request->routeIs('enrol.*');
        if ($enrol) {
            abort_unless(FirstOwner::open(), 404);
            abort_if($request->getQueryString() !== null, 400);
        }

        if ($enrol || $request->routeIs('sign-in')) {
            $limit = $enrol ? 12 : 20;
            $key = ($enrol ? 'enrol:' : 'sign-in:').hash('sha256', (string) $request->ip());
            $hits = RateLimiter::hit($key, 60);
            if ($hits === $limit + 1) {
                SecurityTally::record($enrol ? 'enrol-throttled' : 'sign-in-throttled');
            }
            if ($hits > $limit) {
                throw new TooManyRequestsHttpException(RateLimiter::availableIn($key), headers: [
                    'X-RateLimit-Limit' => $limit, 'X-RateLimit-Remaining' => 0,
                ]);
            }
        }

        if (! $request->isMethodSafe() && ($enrol || $request->routeIs('assertion.*'))) {
            abort_unless($request->hasCookie(config('session.cookie')), 419);
        }

        return $next($request);
    }
}
