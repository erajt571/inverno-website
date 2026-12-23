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

    public static function open(bool $lock = false): bool
    {
        if (config('commerce.enabled') !== true || ! self::eligibleRuntime()
            || self::key() === null || config('commerce.restore_epoch') < 1 || Pause::active()) {
            return false;
        }
        $query = DB::table('order_policy');
        $policy = ($lock ? $query->sharedLock() : $query)->find(1, ['terms', 'zones']);
        $zones = self::configuredZones($policy->zones ?? null);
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

        return trim($policy->terms ?? '') !== '';
    }

    private static function eligibleRuntime(): bool
    {
        if (app()->environment('testing')) {
            return DB::connection()->getDatabaseName() === 'inverno_testing'
                && config('database.connections.mariadb.host') === 'sql';
        }
        if (! app()->environment('production')) {
            return false;
        }
        $release = config('operations.release');
        if (! is_string($release) || ! preg_match('/\A[a-f0-9]{40}\z/', $release)
            || $release === str_repeat('0', 40) || config('commerce.approved_release') !== $release) {
            return false;
        }
        $database = DB::connection()->getDatabaseName();

        return $database !== '' && $database !== 'inverno_testing';
    }

    /** @return ?array<mixed> */
    public static function configuredZones(?string $saved): ?array
    {
        $zones = $saved === null ? config('commerce.zones') : json_decode($saved, true, 4);

        return is_array($zones) ? $zones : null;
    }

    /** @return array<mixed> */
    public static function zones(bool $lock = false): array
    {
        $query = DB::table('order_policy')->where('id', 1);

        return self::configuredZones(($lock ? $query->sharedLock() : $query)->value('zones')) ?? [];
    }

    /**
     * @param  array<mixed>  $address
     * @param  ?array<mixed>  $zones
     */
    public static function zone(array $address, ?array $zones = null): Zone
    {
        $keys = [];
        foreach (['district', 'area'] as $field) {
            $value = $address[$field] ?? '';
            abort_unless(is_string($value) && mb_strlen($value) <= 120, 422);
            $keys[] = self::normal($value);
        }
        $match = self::find($zones ?? self::zones(), $keys[0]);
        $match = is_array($match) ? self::find($match, $keys[1]) : $match;

        return is_string($match) ? (Zone::tryFrom($match) ?? Zone::Unknown) : Zone::Unknown;
    }

    // A district with one zone needs no area.
    /** @param ?array<mixed> $zones */
    public static function whole(string $district, ?array $zones = null): bool
    {
        return is_string(self::find($zones ?? self::zones(), self::normal($district)));
    }

    /**
     * Districts as the operator wrote them, each with its listed areas (none when the whole district has one zone).
     *
     * @return array<string,list<string>>
     */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::zones() as $district => $areas) {
            $choices[(string) $district] = is_array($areas) ? array_map('strval', array_keys($areas)) : [];
        }

        return $choices;
    }

    public static function normal(string $name): string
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
