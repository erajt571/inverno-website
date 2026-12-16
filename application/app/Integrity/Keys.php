<?php

declare(strict_types=1);

namespace App\Integrity;

use App\Orders\Checkout;
use Illuminate\Support\Facades\Crypt;
use LogicException;

// Key domains, all held outside the database and repository:
// APP_KEY (+ APP_PREVIOUS_KEYS) encrypts; INTEGRITY_KEY keys stored seals and the
// legacy index; LOOKUP_KEYS are versioned derived-index keys; GUEST_COPY_KEY (+
// GUEST_COPY_PREVIOUS_KEYS) seals guest link copies. Short-lived preview proofs stay
// on APP_KEY, so a rotation only asks the owner or customer to review again.
final class Keys
{
    public static function parse(mixed $raw, string $name): string
    {
        $key = is_string($raw) && str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new LogicException("$name must be a base64: encoded 32-byte key.");
        }

        return $key;
    }

    /** Payment-correction seals, coupon digests and generation 0 lookup digests. */
    public static function integrity(): string
    {
        $raw = config('keys.integrity');
        if ($raw === null || $raw === '') {
            if (config('app.previous_keys') !== []) {
                throw new LogicException('Pin INTEGRITY_KEY to the original APP_KEY before rotating APP_KEY.');
            }

            return Crypt::getKey();
        }

        return self::parse($raw, 'INTEGRITY_KEY');
    }

    /** @return array<int,string> version => key */
    public static function lookup(): array
    {
        $keys = [];
        foreach (array_filter(explode(',', (string) config('keys.lookup')), fn ($v) => trim($v) !== '') as $entry) {
            if (! preg_match('/\A\s*([1-9][0-9]{0,4}):(base64:[A-Za-z0-9+\/=]+)\s*\z/', $entry, $m) || isset($keys[(int) $m[1]])) {
                throw new LogicException('LOOKUP_KEYS must list distinct version:base64 keys.');
            }
            $keys[(int) $m[1]] = self::parse($m[2], 'LOOKUP_KEYS');
        }

        return $keys;
    }

    /** @return list<string> */
    public static function guestPrevious(): array
    {
        return array_values(array_map(fn ($raw) => self::parse(trim($raw), 'GUEST_COPY_PREVIOUS_KEYS'),
            array_filter(explode(',', (string) config('keys.guest_previous')), fn ($v) => trim($v) !== '')));
    }

    // Boot check: every configured key parses, and no key is reused across domains.
    public static function check(): void
    {
        $encryption = array_map(fn ($raw) => self::parse($raw, 'APP_PREVIOUS_KEYS'), config('app.previous_keys'));
        if (is_string(config('app.key')) && config('app.key') !== '') {
            $encryption[] = self::parse(config('app.key'), 'APP_KEY');
        }
        $guest = self::guestPrevious();
        // A malformed GUEST_COPY_KEY already keeps checkout closed (Checkout::key).
        if ($encryption !== [] && Checkout::key() !== null) {
            $guest[] = Checkout::key();
        }
        $lookup = array_values(self::lookup());
        $integrity = config('keys.integrity') ? [self::integrity()] : [];
        if ($encryption !== []) {
            self::integrity();
        }
        $all = [...$lookup, ...$guest, ...$encryption];
        if (count(array_unique($all)) !== count($all) || array_intersect($integrity, [...$lookup, ...$guest]) !== []) {
            throw new LogicException('Each key must be distinct across encryption, guest and lookup domains.');
        }
    }
}
