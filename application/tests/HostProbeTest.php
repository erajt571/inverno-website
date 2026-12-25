<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

// P6 HO-02 / RS-04: the host probe reads without writing, prints nothing private, and its one
// optional write (--durability) stays inside BACKUP_PATH and leaves nothing behind.
#[Group('p6')]
final class HostProbeTest extends AppTestCase
{
    /** @return array<string,int> */
    private static function rows(): array
    {
        $counts = [];
        foreach (array_column(DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"), 'name') as $table) {
            $counts[$table] = (int) DB::table($table)->count();
        }

        return $counts;
    }

    /** @return array{int, array<string,array{state:string,detail:string}>, string} */
    private static function probe(bool $durability = false): array
    {
        $status = Artisan::call('ops:probe', ['--json' => true] + ($durability ? ['--durability' => true] : []));
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $checks = [];
        foreach ($report['checks'] as $check) {
            self::assertContains($check['state'], ['ok', 'gap', 'check']);
            $checks[$check['name']] = ['state' => $check['state'], 'detail' => $check['detail']];
        }

        return [$status, $checks, $output];
    }

    public function test_the_probe_reads_the_host_without_writing_or_disclosing_anything_private(): void
    {
        $before = self::rows();
        $backups = sys_get_temp_dir().'/inverno-probe-'.bin2hex(random_bytes(6));
        mkdir($backups, 0700);
        config(['operations.backup.path' => $backups]);
        try {
            [$status, $checks, $output] = self::probe(true);
            foreach (['php', 'extensions', 'functions', 'writable', 'db-timeout', 'db-lookup', 'db-connect', 'db-version', 'db-trigger-log', 'db-trigger', 'db-collation', 'db-engine',
                'db-connections', 'disk-app', 'disk-storage', 'disk-backup', 'backup-device', 'durability',
                'web-php', 'cron', 'tls', 'limits'] as $name) {
                self::assertArrayHasKey($name, $checks, $name);
            }
            // The pinned container: MariaDB 11.4 with TRIGGER for the fixture user, the 3 s timeout and
            // "sql" resolved by Docker's resolver. A shared backup disk is the only gap it can have.
            self::assertSame('ok', $checks['db-version']['state'], $checks['db-version']['detail']);
            self::assertSame('ok', $checks['db-trigger']['state']);
            self::assertSame('ok', $checks['db-timeout']['state']);
            self::assertSame('ok', $checks['db-connect']['state']);
            self::assertStringStartsWith('Resolved', $checks['db-lookup']['detail']);
            self::assertSame('ok', $checks['db-trigger-log']['state']);
            // The device reading matches the folders' own devices, whichever way this machine mounts them.
            $separate = stat($backups)['dev'] !== stat(base_path())['dev'] && stat($backups)['dev'] !== stat(storage_path('app/private'))['dev'];
            self::assertSame($separate ? 'ok' : 'gap', $checks['backup-device']['state']);
            self::assertSame($separate ? 0 : 1, $status);
            self::assertSame('ok', $checks['durability']['state'], $checks['durability']['detail']);
            self::assertStringEndsWith('Left nothing behind: yes.', $checks['durability']['detail']);
            self::assertSame([], array_values(array_diff((array) scandir($backups), ['.', '..'])), 'The durability probe left a file.');
            foreach ([config('app.key'), config('database.connections.mariadb.password'), config('database.connections.mariadb.username'),
                config('database.connections.mariadb.database'), 'sql', base_path(), storage_path(), $backups, sys_get_temp_dir()] as $private) {
                self::assertStringNotContainsString((string) $private, $output);
            }
        } finally {
            @rmdir($backups);
        }
        self::assertSame($before, self::rows(), 'The probe changed a table.');
        self::assertNoTransaction('The probe left its transaction open.');

        // Without BACKUP_PATH the probe reports the gap and writes nothing.
        config(['operations.backup.path' => null]);
        [, $checks] = self::probe(true);
        self::assertSame('gap', $checks['backup-path']['state']);
        self::assertSame('gap', $checks['durability']['state']);
        self::assertSame($before, self::rows());
    }

    public function test_a_shared_disk_needs_the_bucket_and_the_backup_user_needs_trigger(): void
    {
        config(['operations.backup.path' => storage_path('app'), 'operations.backup.copy.endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com']);
        [, $checks] = self::probe();
        self::assertSame('ok', $checks['backup-device']['state']);
        self::assertSame('ok', $checks['db-trigger']['state']);
        $user = config('database.connections.mariadb.username');
        try {
            config(['operations.backup.username' => 'fixture_notrigger', 'operations.backup.password' => 'local-dummy']);
            self::assertSame('gap', self::probe()[1]['db-trigger']['state']);
        } finally {
            config(['database.connections.mariadb.username' => $user]);
            DB::purge('mariadb');
        }
    }
}
