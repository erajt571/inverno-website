<?php

declare(strict_types=1);

namespace App\Orders;

use App\Finance\Funds;
use App\Integrity\Operation;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class DeliveryRates
{
    /** @return array{version:int,inside:int,outside:int}|null */
    public static function current(): ?array
    {
        $policy = DB::table('order_policy')->where('id', 1)->first(['version', 'inside', 'outside']);

        return $policy ? ['version' => $policy->version, 'inside' => $policy->inside, 'outside' => $policy->outside] : null;
    }

    /** @param array<string,mixed> $input */
    public static function change(Channel $owner, #[SensitiveParameter] string $key, array $input): int
    {
        $epoch = $owner->ownerEpoch();
        abort_unless(DB::transactionLevel() === 0 && strlen($key) === 32 && count($input) === 3
            && is_int($input['version'] ?? null), 422);
        foreach (['inside', 'outside'] as $zone) {
            $fee = $input[$zone] ?? null;
            abort_unless(is_int($fee) && $fee >= 0 && $fee <= Funds::MAX && $fee % 100 === 0, 422, 'Use whole taka for delivery.');
        }
        $bytes = json_encode($input, JSON_THROW_ON_ERROR);
        $result = (new Operation)->run($owner->actor(), 'studio.delivery', $key, $bytes,
            function (string $op) use ($epoch, $input): string {
                // Exclusive counterpart to Quote and Lifecycle's shared policy lock.
                $row = DB::table('order_policy')->where('id', 1)->lockForUpdate()->first();
                abort_unless($row && $row->version === $input['version'], 409, 'Delivery rates changed. Refresh to review them.');
                abort_if($row->inside === $input['inside'] && $row->outside === $input['outside'], 422, 'These rates are already saved.');
                $next = ['version' => $row->version + 1, 'inside' => $input['inside'], 'outside' => $input['outside']];
                DB::table('order_policy')->where('id', 1)->update($next);
                DB::table('delivery_changes')->insert($next + ['operation_id' => $op, 'epoch' => $epoch,
                    'before_inside' => $row->inside, 'before_outside' => $row->outside, 'created_at' => now()]);

                return (string) $next['version'];
            }, $owner->authorize(...));

        return (int) $result;
    }
}
