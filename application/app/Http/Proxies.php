<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use LogicException;

// Trust only an exact, validated allowlist and only for the client address and
// scheme. Forwarded host, port and prefix are never trusted. An empty list trusts
// nothing, including on hosts where the framework would otherwise trust every caller.
final class Proxies extends TrustProxies
{
    /** @return list<string> */
    public static function allowlist(): array
    {
        $list = config('operations.trusted_proxies');
        if (! is_array($list) || ! array_is_list($list)) {
            throw new LogicException('Trusted proxies must be an explicit list.');
        }
        foreach ($list as $entry) {
            if (! is_string($entry) || ! self::valid($entry)) {
                throw new LogicException('Trusted proxies must be exact addresses or bounded ranges.');
            }
        }

        return $list;
    }

    public static function valid(string $entry): bool
    {
        $parts = explode('/', $entry);
        if (count($parts) > 2) {
            return false;
        }
        $v4 = filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (! $v4 && filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        if (! isset($parts[1])) {
            return true;
        }
        if (! preg_match('/\A[0-9]{1,3}\z/', $parts[1])) {
            return false;
        }
        $bits = (int) $parts[1];

        return $v4 ? $bits >= 8 && $bits <= 32 : $bits >= 32 && $bits <= 128;
    }

    /**
     * @return void
     */
    protected function setTrustedProxyIpAddresses(Request $request)
    {
        $proxies = self::allowlist();
        $request::setTrustedProxies($proxies, $proxies === [] ? 0 : Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
    }
}
