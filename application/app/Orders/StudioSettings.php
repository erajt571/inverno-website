<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Operation;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

// Owner reminder thresholds only. Versions are append-only and prospective:
// they never touch agreements, fees, reservations or any financial history.
final class StudioSettings
{
    public const DEFAULTS = ['version' => 0, 'pending_hours' => 24, 'confirmed_hours' => 48, 'low_stock' => 2];

    private const LIMITS = ['pending_hours' => [1, 168], 'confirmed_hours' => [1, 336], 'low_stock' => [0, 20]];

    /** @return array{version:int,pending_hours:int,confirmed_hours:int,low_stock:int} */
    public static function current(bool $lock = false): array
    {
        $q = DB::table('studio_settings')->orderByDesc('version');
        $row = ($lock ? $q->lockForUpdate() : $q)->first(array_keys(self::DEFAULTS));
        if ($row === null) {
            return self::DEFAULTS;
        }

        return ['version' => (int) $row->version, 'pending_hours' => (int) $row->pending_hours,
            'confirmed_hours' => (int) $row->confirmed_hours, 'low_stock' => (int) $row->low_stock];
    }

    /** @param array<string,mixed> $input
     * @return array{version:int,pending_hours:int,confirmed_hours:int,low_stock:int} */
    public static function change(Channel $owner, #[SensitiveParameter] string $key, array $input): array
    {
        abort_unless(DB::transactionLevel() === 0 && strlen($key) === 32, 422);
        $epoch = $owner->ownerEpoch();
        $bytes = json_encode($input, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        (new Operation)->run($owner->actor(), 'studio.settings', $key, $bytes,
            fn (string $op) => (string) self::write($op, $epoch, $input), $owner->authorize(...));

        return self::current();
    }

    /** @param array<string,mixed> $p */
    private static function write(string $op, int $epoch, array $p): int
    {
        $fields = array_keys(self::DEFAULTS);
        abort_unless(count($p) === count($fields) && array_diff($fields, array_keys($p)) === [], 422, 'Check settings');
        foreach (self::LIMITS as $field => [$min, $max]) {
            abort_unless(is_int($p[$field]) && $p[$field] >= $min && $p[$field] <= $max, 422, 'Check settings');
        }
        $current = self::current(true);
        abort_unless($p['version'] === $current['version'], 409, 'Settings changed. Review the latest values.');
        $version = $current['version'] + 1;
        DB::table('studio_settings')->insert(['version' => $version, 'pending_hours' => $p['pending_hours'],
            'confirmed_hours' => $p['confirmed_hours'], 'low_stock' => $p['low_stock'],
            'operation_id' => $op, 'epoch' => $epoch, 'created_at' => now()]);

        return $version;
    }
}
