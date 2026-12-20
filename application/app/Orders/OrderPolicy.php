<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Operation;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class OrderPolicy
{
    /** @return array{version:int,terms:string,zones:list<array{district:string,area:string,zone:string}>} */
    public static function current(): array
    {
        $policy = DB::table('order_policy')->find(1, ['version', 'terms', 'zones']);
        $rows = [];
        foreach (Checkout::configuredZones($policy->zones ?? null) ?? [] as $district => $areas) {
            foreach (is_array($areas) ? $areas : ['' => $areas] as $area => $zone) {
                if ($zone === Zone::Inside->value || $zone === Zone::Outside->value) {
                    $rows[] = ['district' => (string) $district, 'area' => (string) $area, 'zone' => $zone];
                }
            }
        }

        return ['version' => $policy->version ?? 0, 'terms' => $policy->terms ?? '', 'zones' => $rows];
    }

    /** @param array<string,mixed> $input */
    public static function change(Channel $owner, #[SensitiveParameter] string $key, array $input): int
    {
        $epoch = $owner->ownerEpoch();
        $version = $input['version'] ?? null;
        $terms = $input['terms'] ?? null;
        abort_unless(DB::transactionLevel() === 0 && strlen($key) === 32 && count($input) === 3
            && is_int($version) && $version >= 0 && is_string($terms) && mb_strlen($terms) <= 6000
            && preg_match('/\S/u', $terms) && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $terms), 422,
            'Enter order terms using up to 6,000 characters.');
        $terms = trim($terms);
        $zones = json_encode(self::zoneMap($input['zones'] ?? null), JSON_THROW_ON_ERROR);
        $bytes = json_encode([$version, $terms, $zones], JSON_THROW_ON_ERROR);

        return (int) (new Operation)->run($owner->actor(), 'studio.order.policy', $key, $bytes,
            function (string $op) use ($epoch, $version, $terms, $zones): string {
                $query = DB::table('order_policy')->where('id', 1);
                $current = (clone $query)->lockForUpdate()->first();
                abort_unless($version === ($current->version ?? 0), 409, 'Order settings changed. Refresh to review them.');
                $values = ['version' => $version + 1, 'terms' => $terms, 'zones' => $zones];
                if ($current === null) {
                    // A concurrent first save either retries the row lock or loses this insert.
                    abort_unless(DB::table('order_policy')->insertOrIgnore(['id' => 1] + $values) === 1, 409,
                        'Order settings changed. Refresh to review them.');
                } else {
                    $query->update($values);
                }
                DB::table('order_policy_changes')->insert($values + [
                    'operation_id' => $op, 'epoch' => $epoch, 'created_at' => now(),
                ]);

                return (string) $values['version'];
            }, $owner->authorize(...));
    }

    /** @return array<string, string|array<string,string>> */
    private static function zoneMap(mixed $rows): array
    {
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) <= 1000, 422,
            'Use up to 1,000 delivery rows.');
        $map = [];
        $districtLabels = [];
        $seenAreas = [];
        foreach ($rows as $row) {
            abort_unless(is_array($row) && count($row) === 3, 422, 'Check the delivery rows.');
            $district = self::label($row['district'] ?? null, 80, required: true);
            $area = self::label($row['area'] ?? null, 120, required: false);
            $zone = $row['zone'] ?? null;
            abort_unless($zone === Zone::Inside->value || $zone === Zone::Outside->value, 422, 'Choose a rate for each delivery row.');
            $districtKey = Checkout::normal($district);
            $district = $districtLabels[$districtKey] ??= $district;
            $areaKey = Checkout::normal($area);
            abort_if(isset($seenAreas[$districtKey][$areaKey]), 422, 'Each district and area can appear only once.');
            abort_if(isset($map[$district]) && ($area === '' || is_string($map[$district])), 422,
                'Use either a whole district or individual areas for that district.');
            $seenAreas[$districtKey][$areaKey] = true;
            if ($area === '') {
                $map[$district] = $zone;
            } else {
                $map[$district][$area] = $zone;
            }
        }

        return $map;
    }

    private static function label(mixed $value, int $limit, bool $required): string
    {
        abort_unless(is_string($value) && mb_strlen($value) <= $limit && ! preg_match('/\p{Cc}/u', $value),
            422, 'Check district and area names.');
        $label = trim((string) preg_replace('/\s+/u', ' ', $value));
        abort_if(($required && $label === '') || preg_match('/\A-?[0-9]+\z/', $label), 422,
            'Use a name for each district and area.');

        return $label;
    }
}
