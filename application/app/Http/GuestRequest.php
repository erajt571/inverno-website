<?php

declare(strict_types=1);

namespace App\Http;

use App\Operations\SecurityTally;
use App\Orders\Channel;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

// Runs inside EncryptCookies on the separate guest routes only. The random
// proof and operation key survive lost responses, without storing a request.
final class GuestRequest
{
    private const VISIT = '__Host-inverno-visit';

    public const STATUS = '__Host-inverno-order';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->getQueryString() !== null) {
            abort_unless($request->routeIs('guest.checkout') && preg_match('/\Asku=\d{1,15}&quantity=\d{1,4}\z/', (string) $request->server('QUERY_STRING')), 400);
        }
        abort_if(strlen($request->getContent()) > 32768, 413);
        $post = $request->isMethod('POST');
        $scope = $request->route()->getName();
        // Forwarded headers count only from an exact trusted proxy. Apply the IP limit before allocating
        // any per-visit counters or doing work on orders.
        self::limit('ip', (string) $request->ip(), 120);
        if ($request->routeIs('guest.bag') && ! $request->headers->has('X-Bag-Quote')) {
            return $next($request);
        }
        $visit = $request->cookie(self::VISIT);
        $new = ! is_string($visit) || ! preg_match('/\A(\d+):([a-f0-9]{128})\z/', $visit, $parts) || (int) $parts[1] <= now()->timestamp;
        abort_if($post && $new, 419);
        if ($new) {
            $visit = self::visit();
        }
        $proof = explode(':', $visit)[1];
        $csrf = hash_hmac('sha256', 'guest.csrf', $proof);
        if ($post) {
            $token = $request->header('X-CSRF-Token') ?? $request->request->get('_token');
            abort_unless(is_string($token) && hash_equals($csrf, $token), 419);
            $sensitive = $request->routeIs('guest.place', 'guest.redeem');
            self::limit($scope, (string) $request->ip(), $sensitive ? 20 : 60);
            self::limit($scope, $proof, $sensitive ? 6 : 30);
        }
        $request->attributes->set('expires', (int) explode(':', $visit)[0]);
        $request->attributes->set('csrf', $csrf);
        $request->attributes->set('channel', Channel::website(hex2bin(substr($proof, 0, 64))));
        $request->attributes->set('operation', hex2bin(substr($proof, 64)));
        $response = $next($request);
        if ($new) {
            $response->headers->setCookie(self::cookie(self::VISIT, $visit, 1440));
        }

        return $response;
    }

    public static function restart(): Cookie
    {
        return self::cookie(self::VISIT, self::visit(), 1440);
    }

    private static function visit(): string
    {
        return now()->addDay()->timestamp.':'.bin2hex(random_bytes(64));
    }

    public static function cookie(string $name, #[\SensitiveParameter] string $value, int $minutes): Cookie
    {
        return new Cookie($name, $value, now()->addMinutes($minutes), '/', null, true, true, false, 'lax');
    }

    private static function limit(string $scope, string $value, int $max): void
    {
        $hits = RateLimiter::hit('guest:'.$scope.':'.hash('sha256', $value), 60);
        // One count per refused window, so a flood adds no further rows.
        if ($hits === $max + 1) {
            SecurityTally::record('guest-throttled');
        }
        abort_if($hits > $max, 429);
    }
}
