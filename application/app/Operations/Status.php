<?php

declare(strict_types=1);

namespace App\Operations;

use App\Http\Proxies;
use Illuminate\Support\Facades\DB;

// Operator view of scheduled work, clock, backups and refused access. Holds no
// customer data, address, key or token. Unknown or missing evidence is never normal.
final class Status
{
    private const RANK = ['normal' => 0, 'attention' => 1, 'critical' => 2];

    /** @return array{state:string, checks:list<array{name:string, state:string, detail:string}>} */
    public static function report(): array
    {
        $checks = [];
        $skew = abs((int) DB::scalar('SELECT TIMESTAMPDIFF(SECOND, ?, UTC_TIMESTAMP())', [now()->utc()->format('Y-m-d H:i:s')]));
        $checks[] = self::check('clock', $skew <= 5 ? 'normal' : 'critical', "Application and database clocks differ by {$skew}s");
        $beats = DB::table('ops_heartbeats')->get()->keyBy('name');
        $checks[] = self::beat($beats->get('prune'), 'cleanup', 2, 24);
        $checks[] = config('operations.backup.enabled') === true
            ? self::beat($beats->get('backup'), 'backup', 8, 24)
            : self::check('backup', 'attention', 'Automatic backups are not enabled');
        if (config('app.film_worker')) {
            $checks[] = self::beat($beats->get('film'), 'film worker', 1, 24);
        }
        $notices = DB::table('outbox')->whereNull('processed_at')->count();
        $checks[] = self::check('notices', 'normal', "$notices notices recorded in Studio queues; no external delivery is enabled");
        $refused = SecurityTally::lastDay();
        $failed = $refused['sign-in-failed'] + $refused['sign-in-throttled'] + $refused['enrol-throttled'];
        $checks[] = self::check('sign-in', $failed >= 10 ? 'attention' : 'normal',
            "$failed refused or throttled Studio sign-in events in 24 hours; {$refused['guest-throttled']} throttled shop windows");
        $proxies = count(Proxies::allowlist());
        $checks[] = self::check('proxies', 'normal', $proxies ? "$proxies trusted proxy entries" : 'No forwarded headers trusted');
        $checks[] = Pause::active()
            ? self::check('restore', 'critical', DB::table('ops_state')->where('id', 1)->value('restored_from') === null
                ? 'Restore did not finish; restore again into an empty database' : 'Writes paused after a restore until ops:resume')
            : self::check('restore', 'normal', 'Writes enabled');
        // The decryption key belongs offline with the custodian, never on the live server.
        if (is_string(config('operations.backup.secret_key')) && config('operations.backup.secret_key') !== '' && config('operations.backup.enabled') === true) {
            $checks[] = self::check('backup key', 'critical', 'The backup decryption key is configured on this server');
        }
        $state = array_reduce($checks, fn ($worst, $c) => self::RANK[$c['state']] > self::RANK[$worst] ? $c['state'] : $worst, 'normal');

        return ['state' => $state, 'checks' => $checks];
    }

    /** One plain line for the owner, only when monitoring is enabled or access looks unusual.
     * @return array{state:string, title:string, action:string}|null */
    public static function owner(): ?array
    {
        $report = self::report();
        $signIn = array_values(array_filter($report['checks'], fn ($c) => $c['name'] === 'sign-in'))[0];
        if (config('operations.monitor') === true && $report['state'] !== 'normal') {
            return ['state' => $report['state'], 'title' => 'Service needs attention',
                'action' => 'A background check needs a look. Run the service status check, or ask whoever looks after the service.'];
        }
        if ($signIn['state'] !== 'normal') {
            return ['state' => 'attention', 'title' => 'Several sign-in attempts were refused',
                'action' => 'If this was not you, ask your technical helper to check Studio access.'];
        }

        return null;
    }

    /** @return array{name:string, state:string, detail:string} */
    private static function beat(?object $row, string $name, int $warnHours, int $criticalHours): array
    {
        if ($row === null || $row->ok_at === null) {
            return self::check($name, 'attention', 'No successful run recorded');
        }
        $age = (int) DB::scalar('SELECT TIMESTAMPDIFF(MINUTE, ?, UTC_TIMESTAMP(6))', [$row->ok_at]);
        $failing = $row->failed_at !== null && $row->failed_at > $row->ok_at;
        $state = $age >= $criticalHours * 60 ? 'critical' : ($age >= $warnHours * 60 || $failing ? 'attention' : 'normal');

        return self::check($name, $state, "Last success {$age} minutes ago".($failing ? ', latest run failed ('.$row->code.')' : ''));
    }

    /** @return array{name:string, state:string, detail:string} */
    private static function check(string $name, string $state, string $detail): array
    {
        return compact('name', 'state', 'detail');
    }
}
