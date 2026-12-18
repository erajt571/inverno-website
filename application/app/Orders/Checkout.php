<?php

declare(strict_types=1);

namespace App\Orders;

use App\Operations\Pause;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class Checkout
{
    public static function key(): ?string
    {
        $raw = config('commerce.key');
        $key = is_string($raw) && str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : false;

        return $key !== false && strlen($key) === 32 && ! hash_equals(Crypt::getKey(), $key) ? $key : null;
    }

    // Isolated tests only, even with an accidentally enabled environment switch.
    public static function open(): bool
    {
        if (config('commerce.enabled') !== true || ! app()->environment('testing')
            || DB::connection()->getDatabaseName() !== 'inverno_testing' || config('database.connections.mariadb.host') !== 'sql'
            || self::key() === null || config('commerce.restore_epoch') < 1 || Pause::active()) {
            return false;
        }
        $zones = config('commerce.zones');
        if (! is_array($zones) || ! $zones) {
            return false;
        }
        foreach ($zones as $district => $areas) {
            // A district maps to one zone, or to its verified areas (P6 CR-06).
            if (! is_string($district) || ! trim($district) || ! (in_array($areas, ['inside', 'outside'], true) || is_array($areas) && $areas)) {
                return false;
            }
            foreach (is_array($areas) ? $areas : [] as $area => $zone) {
                if (! is_string($area) || ! trim($area) || ! in_array($zone, ['inside', 'outside'], true)) {
                    return false;
                }
            }
        }

        return trim((string) DB::table('order_policy')->where('id', 1)->value('terms')) !== '';
    }

    /** @param array<mixed> $address */
    public static function zone(array $address): Zone
    {
        $keys = [];
        foreach (['district', 'area'] as $field) {
            $value = $address[$field] ?? '';
            abort_unless(is_string($value) && mb_strlen($value) <= 120, 422);
            $keys[] = self::normal($value);
        }
        $match = self::find(config('commerce.zones'), $keys[0]);
        $match = is_array($match) ? self::find($match, $keys[1]) : $match;

        return is_string($match) ? (Zone::tryFrom($match) ?? Zone::Unknown) : Zone::Unknown;
    }

    // A district with one zone needs no area.
    public static function whole(string $district): bool
    {
        return is_string(self::find(config('commerce.zones'), self::normal($district)));
    }

    /**
     * Districts as the operator wrote them, each with its listed areas (none when the whole district has one zone).
     *
     * @return array<string,list<string>>
     */
    public static function choices(): array
    {
        $zones = config('commerce.zones');
        $choices = [];
        foreach (is_array($zones) ? $zones : [] as $district => $areas) {
            $choices[(string) $district] = is_array($areas) ? array_map('strval', array_keys($areas)) : [];
        }

        return $choices;
    }

    private static function normal(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    private static function find(mixed $map, string $key): mixed
    {
        foreach (is_array($map) ? $map : [] as $name => $value) {
            if (self::normal((string) $name) === $key) {
                return $value;
            }
        }

        return null;
    }
}
