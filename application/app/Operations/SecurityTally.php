<?php

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

// Hourly counts of refused access only: no address, device, token or payload.
// At most one row per event and hour; ops:prune removes rows after 90 days.
final class SecurityTally
{
    public const EVENTS = ['sign-in-failed', 'sign-in-throttled', 'enrol-throttled', 'guest-throttled'];

    public const RETENTION_DAYS = 90;

    public static function record(string $event): void
    {
        if (! in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException('Unknown security event.');
        }
        DB::statement("INSERT INTO security_tallies (hour, event, count)
            VALUES (DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:00:00'), ?, 1)
            ON DUPLICATE KEY UPDATE count = count + 1", [$event]);
    }

    /** @return array<string,int> */
    public static function lastDay(): array
    {
        $counts = DB::table('security_tallies')->whereRaw('hour >= UTC_TIMESTAMP() - INTERVAL 24 HOUR')
            ->groupBy('event')->selectRaw('event, SUM(count) AS total')->pluck('total', 'event');

        return array_map(fn ($event) => (int) ($counts[$event] ?? 0), array_combine(self::EVENTS, self::EVENTS));
    }
}
