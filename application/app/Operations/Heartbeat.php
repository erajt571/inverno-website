<?php

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

// Latest outcome of each scheduled task, written by the task after its own work
// commits. The database clock is the only time source. A restore clears these rows.
final class Heartbeat
{
    public const NAMES = ['prune', 'backup', 'copy'];

    public static function ok(string $name): void
    {
        self::write($name, null);
    }

    public static function failed(string $name, string $code): void
    {
        self::write($name, $code);
    }

    private static function write(string $name, ?string $code): void
    {
        if (! in_array($name, self::NAMES, true) || ($code !== null && ! preg_match('/\A[a-z][a-z0-9-]{0,47}\z/', $code))) {
            throw new InvalidArgumentException('Unknown heartbeat.');
        }
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Record a heartbeat after the work commits.');
        }
        DB::statement('INSERT INTO ops_heartbeats (name, ok_at, failed_at, code, runs)
            VALUES (?, IF(? IS NULL, UTC_TIMESTAMP(6), NULL), IF(? IS NULL, NULL, UTC_TIMESTAMP(6)), ?, 1)
            ON DUPLICATE KEY UPDATE ok_at = COALESCE(VALUES(ok_at), ok_at),
                failed_at = COALESCE(VALUES(failed_at), failed_at), code = VALUES(code), runs = runs + 1',
            [$name, $code, $code, $code]);
    }
}
