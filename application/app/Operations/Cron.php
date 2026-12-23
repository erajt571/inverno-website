<?php

declare(strict_types=1);

namespace App\Operations;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

// Background work for a host that offers only cron: no daemon, no child process, no pcntl. Each cron
// run does the jobs that are due, in this one process, and ends. The database clock decides what is
// due, so any cron interval works and a missed run is caught up. One statement claims a job with a
// lease, so overlapping cron runs never do it twice. A failure is tried again after 5, 10, 20 minutes
// and so on. A run that is killed leaves its lease to expire, and the next run then does the job again.
final class Cron
{
    /** Seconds between runs, and the longest a run may take before another may replace it. */
    private const JOBS = ['prune' => [900, 600], 'backup' => [21600, Backup::LEASE + 300], 'copy' => [900, BackupCopy::LEASE]];

    /** @return 'waiting'|'done'|'failed'|'lost' */
    public static function job(string $name, Closure $work): string
    {
        [$every, $lease] = self::JOBS[$name];
        DB::statement('INSERT IGNORE INTO ops_heartbeats (name, runs) VALUES (?, 0)', [$name]);
        $claimed = DB::update('UPDATE ops_heartbeats SET attempts = attempts + 1, leased_until = UTC_TIMESTAMP(6) + INTERVAL ? SECOND
            WHERE name = ? AND COALESCE(next_at, UTC_TIMESTAMP(6)) <= UTC_TIMESTAMP(6)
                AND COALESCE(leased_until, UTC_TIMESTAMP(6)) <= UTC_TIMESTAMP(6)', [$lease, $name]);
        if ($claimed !== 1) {
            return 'waiting';
        }
        $token = DB::table('ops_heartbeats')->where('name', $name)->value('leased_until');
        try {
            $work();
            $done = true;
        } catch (Throwable) {
            // The job has recorded its own short code (Heartbeat) and log line.
            $done = false;
        }
        // A later run may own the job by now. Then its lease and schedule stand.
        $kept = $done
            ? DB::update('UPDATE ops_heartbeats SET attempts = 0, next_at = leased_until - INTERVAL ? SECOND + INTERVAL ? SECOND, leased_until = NULL
                WHERE name = ? AND leased_until = ?', [$lease, $every, $name, $token])
            : DB::update('UPDATE ops_heartbeats SET next_at = UTC_TIMESTAMP(6) + INTERVAL LEAST(?, 300 * POW(2, LEAST(attempts, 10) - 1)) SECOND, leased_until = NULL
                WHERE name = ? AND leased_until = ?', [$every, $name, $token]);

        return $kept !== 1 ? 'lost' : ($done ? 'done' : 'failed');
    }
}
