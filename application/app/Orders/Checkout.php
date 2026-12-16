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
            if (! is_string($district) || ! trim($district) || ! is_array($areas) || ! $areas) {
                return false;
            }
            foreach ($areas as $area => $zone) {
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
            $keys[] = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
        }
        $match = config('commerce.zones')[$keys[0]][$keys[1]] ?? null;

        return is_string($match) ? (Zone::tryFrom($match) ?? Zone::Unknown) : Zone::Unknown;
    }
}
