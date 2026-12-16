<?php

declare(strict_types=1);

namespace Tests;

use App\Finance\RedxBook;
use App\Operations\Backup;
use App\Operations\BackupFailure;
use App\Operations\Restore;
use App\Operations\Status;
use App\Orders\GuestAccess;
use App\Orders\StudioRead;
use App\Orders\Zone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

// P5A checkpoint A3: encrypted, authenticated backup of the populated test history and
// a timed restore into a separate empty database. Runs last, after every other group.
#[Group('p5-recovery')]
final class BackupRestoreTest extends OrderTestCase
{
    private const FENCED = ['sessions', 'cache', 'cache_locks', 'ops_heartbeats', 'users', 'first_owner', 'ops_state', 'ops_backups'];

    private string $root;

    private string $media;

    private string $keypair;

    private string $verify;

    /** @var array<string,mixed> */
    private array $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/inverno-backups-'.bin2hex(random_bytes(6));
        $this->media = sys_get_temp_dir().'/inverno-restored-media-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->keypair = sodium_crypto_box_keypair();
        $signing = sodium_crypto_sign_keypair();
        $this->verify = sodium_crypto_sign_publickey($signing);
        config($this->settings = [
            'operations.backup' => ['enabled' => true, 'path' => $this->root, 'min_free_mb' => 1, 'retention' => false,
                'public_key' => base64_encode(sodium_crypto_box_publickey($this->keypair)),
                'secret_key' => base64_encode(sodium_crypto_box_secretkey($this->keypair)),
                'signing_key' => base64_encode(sodium_crypto_sign_secretkey($signing)),
                'verify_key' => base64_encode($this->verify)],
            'database.connections.restore' => ['database' => 'inverno_restore'] + config('database.connections.mariadb'),
        ]);
        $this->emptyTarget();
    }

    protected function tearDown(): void
    {
        Backup::remove($this->root);
        Backup::remove($this->media);
        DB::table('ops_backups')->where('started_at', '>', DB::raw('UTC_TIMESTAMP(6)'))->delete();
        parent::tearDown();
    }

    private function emptyTarget(): void
    {
        $target = DB::connection('restore');
        $target->statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach (array_column($target->select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', ['inverno_restore']), 'name') as $table) {
            $target->statement("DROP TABLE `$table`");
        }
        $target->statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function backup(): string
    {
        self::assertSame(0, Artisan::call('ops:backup'), Artisan::output());
        $dirs = array_map('basename', glob($this->root.'/*', GLOB_ONLYDIR) ?: []);
        self::assertCount(1, $dirs);
        self::assertSame([], glob($this->root.'/.partial-*') ?: []);

        return $this->root.'/'.$dirs[0];
    }

    private function variant(string $dir, string $name): string
    {
        $copy = $this->root.'/'.$name;
        mkdir($copy, 0700);
        foreach (glob($dir.'/*') ?: [] as $file) {
            copy($file, $copy.'/'.basename($file));
        }

        return $copy;
    }

    private function refused(string $reason, \Closure $run): void
    {
        try {
            $run();
            self::fail("Expected $reason");
        } catch (BackupFailure $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    /** @return array<string,string> */
    private static function checksums(string $connection, string $schema): array
    {
        $sums = [];
        foreach (array_column(DB::connection($connection)->select("SELECT TABLE_NAME AS name FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", [$schema]), 'name') as $table) {
            if (! in_array($table, self::FENCED, true)) {
                $sums[$table] = (string) DB::connection($connection)->selectOne("CHECKSUM TABLE `$table`")->Checksum;
            }
        }

        return $sums;
    }

    /** @return list<string> */
    private static function triggers(string $connection, string $schema): array
    {
        return array_column(DB::connection($connection)->select('SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME', [$schema]), 'name');
    }

    private function request(): string
    {
        return $this->body($this->orders->quote($this->web, $this->items, Zone::Inside));
    }

    public function test_backup_and_timed_isolated_restore_preserve_history_and_fence_every_epoch(): void
    {
        $this->loginWith($this->device);
        // Each request rebuilds the application; restore the runtime backup settings.
        config($this->settings);
        $before = random_bytes(32);
        $request = $this->request();
        $first = $this->orders->submit($this->web, $before, $request, Zone::Inside)->reference;
        $sums = self::checksums('mariadb', 'inverno_testing');
        self::assertArrayHasKey('order_seals', $sums);
        self::assertArrayHasKey('lookup_digests', $sums);
        $started = hrtime(true);
        $dir = $this->backup();
        $backupSeconds = (hrtime(true) - $started) / 1e9;
        self::assertSame('verified', DB::table('ops_backups')->orderByDesc('started_at')->value('state'));
        self::assertNotNull(DB::table('ops_heartbeats')->where('name', 'backup')->value('ok_at'));
        foreach (['database.bin', 'media.bin', 'manifest.json'] as $file) {
            $bytes = (string) file_get_contents("$dir/$file");
            foreach (['Fixture Guest', '1700000000', $first, 'Private fixture'] as $private) {
                self::assertStringNotContainsString($private, $bytes, "$file holds plaintext");
            }
        }
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(0, $manifest['tables']['orders']['rows']);
        self::assertSame(0, $manifest['tables']['sessions']['rows']);

        // A post-snapshot order exists only in the live database.
        $after = random_bytes(32);
        $lost = $this->orders->submit($this->web, $after, $request, Zone::Inside)->reference;

        self::assertSame(0, Artisan::call('ops:restore', ['backup' => $dir, '--verify-only' => true]), Artisan::output());
        $wrong = sodium_crypto_box_keypair();
        $this->refused('key', fn () => Restore::verify($dir, $wrong, $this->verify));
        $this->refused('signature', fn () => Restore::verify($dir, $this->keypair, sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())));
        $flipped = $this->variant($dir, 'flipped');
        $bytes = (string) file_get_contents("$flipped/database.bin");
        $bytes[100] = chr(ord($bytes[100]) ^ 1);
        file_put_contents("$flipped/database.bin", $bytes);
        $this->refused('corrupt', fn () => Restore::verify($flipped, $this->keypair, $this->verify));
        $missing = $this->variant($dir, 'missing');
        unlink("$missing/media.bin");
        $this->refused('missing', fn () => Restore::verify($missing, $this->keypair, $this->verify));
        $edited = $this->variant($dir, 'edited');
        file_put_contents("$edited/manifest.json", str_replace('"format":1', '"format":2', (string) file_get_contents("$edited/manifest.json")));
        $this->refused('signature', fn () => Restore::verify($edited, $this->keypair, $this->verify));
        // Even a correctly signed manifest cannot make a truncated stream read as complete.
        $cut = $this->variant($dir, 'cut');
        $stream = (string) file_get_contents("$cut/database.bin");
        file_put_contents("$cut/database.bin", substr($stream, 0, strlen($stream) - 40));
        $resigned = $manifest;
        $resigned['parts']['database.bin'] = ['sha256' => hash_file('sha256', "$cut/database.bin"), 'bytes' => strlen($stream) - 40];
        $json = json_encode($resigned, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents("$cut/manifest.json", $json);
        file_put_contents("$cut/manifest.sig", sodium_crypto_sign_detached($json, base64_decode(config('operations.backup.signing_key'))));
        $this->refused('truncated', fn () => Restore::verify($cut, $this->keypair, $this->verify));

        // Never the live database, never a non-empty target; an interrupted load stays paused.
        $this->refused('target', fn () => Restore::load($dir, 'mariadb', $this->media, $this->keypair, $this->verify));
        $this->refused('target', fn () => Restore::load($dir, 'restore', storage_path('app/private/catalogue'), $this->keypair, $this->verify));
        DB::connection('restore')->statement('CREATE TABLE stray (id INT PRIMARY KEY)');
        $this->refused('target', fn () => Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify));
        $this->emptyTarget();
        try {
            Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, function (string $table): void {
                if ($table === 'orders') {
                    throw new \RuntimeException('interrupted');
                }
            });
            self::fail('The interruption was ignored.');
        } catch (\RuntimeException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }
        $partial = DB::connection('restore')->table('ops_state')->sole();
        self::assertSame([1, null], [(int) $partial->paused, $partial->restored_from]);
        Backup::remove($this->media);
        $this->refused('target', fn () => Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify));
        $this->emptyTarget();

        // Timed clean restore.
        $status = Artisan::call('ops:restore', ['backup' => $dir, '--media' => $this->media]);
        $output = Artisan::output();
        self::assertSame(0, $status, $output);
        self::assertMatchesRegularExpression('/Restored \S+ in ([0-9.]+)s/', $output, $output);
        self::assertStringContainsString('The copy is paused', $output);
        preg_match('/in ([0-9.]+)s/', $output, $m);
        $restoreSeconds = (float) $m[1];
        self::assertLessThan(900, $restoreSeconds);
        self::assertSame($sums, self::checksums('restore', 'inverno_restore'), 'Every historical table matches the snapshot.');
        self::assertSame(self::triggers('mariadb', 'inverno_testing'), self::triggers('restore', 'inverno_restore'));
        self::assertCount(count($manifest['media']), glob($this->media.'/*/*') ?: []);
        foreach ($manifest['media'] as $object) {
            self::assertSame($object['digest'], hash_file('sha256', $this->media.'/'.substr($object['digest'], 0, 2).'/'.$object['digest']));
        }
        $live = DB::table('ops_state')->sole();
        $copy = DB::connection('restore')->table('ops_state')->sole();
        self::assertSame([$live->guest_epoch_floor + 1, 1, $manifest['id']], [(int) $copy->guest_epoch_floor, (int) $copy->paused, $copy->restored_from]);
        self::assertSame(DB::table('users')->value('epoch') + 1, DB::connection('restore')->table('users')->value('epoch'));
        self::assertSame(0, DB::connection('restore')->table('sessions')->count());
        self::assertNull(DB::connection('restore')->table('first_owner')->value('verifier'));
        file_put_contents(storage_path('logs/p5a-drill.json'), json_encode(['backup_seconds' => round($backupSeconds, 2),
            'restore_seconds' => $restoreSeconds, 'tables' => count($manifest['tables']), 'rows' => array_sum(array_column($manifest['tables'], 'rows')),
            'media_objects' => count($manifest['media']), 'bytes' => DB::table('ops_backups')->where('id', $manifest['id'])->value('bytes'),
            'scheduled_interval_hours' => 6, 'worst_case_rpo_hours' => 6], JSON_PRETTY_PRINT));

        // The application against the restored copy.
        config(['database.connections.mariadb.database' => 'inverno_restore']);
        DB::purge('mariadb');
        try {
            self::assertSame('inverno_restore', DB::connection()->getDatabaseName());
            $this->denied(503, fn () => $this->orders->submit($this->web, random_bytes(32), $request, Zone::Inside));
            config(['commerce.restore_epoch' => 1]);
            $this->denied(503, fn () => GuestAccess::restoreEpoch());
            self::assertSame('critical', array_column(Status::report()['checks'], null, 'name')['restore']['state']);
            RedxBook::read();
            $search = array_map(fn ($r) => $r->reference, (new StudioRead)->page(['screen' => 'orders', 'search' => 'fixture guest'])['rows']->all());
            self::assertContains($first, $search);
            self::assertNotContains($lost, $search);
            $this->artisan('ops:resume')->expectsConfirmation("Restore of {$manifest['id']} verified and GUEST_RESTORE_EPOCH set to at least {$copy->guest_epoch_floor}?", 'yes')->assertSuccessful();
            self::assertSame(0, (int) DB::table('ops_state')->value('paused'));

            // Reconciliation: an uncertain replay of a restored order never creates a second one;
            // the lost post-snapshot order is entered once and its replay is idempotent.
            config(['commerce.restore_epoch' => (int) $copy->guest_epoch_floor]);
            $orders = DB::table('orders')->count();
            $this->denied(403, fn () => $this->orders->submit($this->web, $before, $request, Zone::Inside));
            self::assertSame($orders, DB::table('orders')->count());
            $again = $this->orders->submit($this->web, $after, $request, Zone::Inside)->reference;
            self::assertNotSame($lost, $again);
            self::assertSame($again, $this->orders->submit($this->web, $after, $request, Zone::Inside)->reference);
            self::assertSame($orders + 1, DB::table('orders')->count());
        } finally {
            config(['database.connections.mariadb.database' => 'inverno_testing']);
            DB::purge('mariadb');
        }
        self::assertSame('inverno_testing', DB::connection()->getDatabaseName());
        self::assertSame(0, (int) DB::table('ops_state')->value('paused'));
    }

    public function test_overlap_lease_loss_clock_disk_missed_schedule_and_retention_fail_safe(): void
    {
        $holder = Cache::lock('ops:backup', 60);
        self::assertTrue($holder->get());
        try {
            self::assertSame(1, Artisan::call('ops:backup'));
            self::assertStringContainsString('Another backup holds the lease.', Artisan::output());
        } finally {
            $holder->release();
        }
        $this->refused('lease', fn () => Backup::run(fn () => Cache::lock('ops:backup')->forceRelease()));
        self::assertSame([], glob($this->root.'/*') ?: []);
        self::assertSame([], glob($this->root.'/.partial-*') ?: []);
        self::assertSame('lease', DB::table('ops_heartbeats')->where('name', 'backup')->value('code'));

        config(['operations.backup.min_free_mb' => PHP_INT_MAX >> 20]);
        $this->refused('disk', fn () => Backup::run());
        config(['operations.backup.min_free_mb' => 1, 'operations.backup.path' => $this->root.'/absent']);
        $this->refused('disk', fn () => Backup::run());
        config(['operations.backup.path' => $this->root, 'operations.backup.public_key' => 'short']);
        $this->refused('config', fn () => Backup::run());
        self::assertSame(2, Artisan::call('ops:restore', ['backup' => $this->root]));
        config(['operations.backup.public_key' => base64_encode(sodium_crypto_box_publickey($this->keypair))]);

        // A database clock earlier than the last backup stops the run.
        DB::table('ops_backups')->insert(['id' => 'future-'.bin2hex(random_bytes(4)), 'state' => 'failed', 'started_at' => DB::raw('UTC_TIMESTAMP(6) + INTERVAL 1 DAY')]);
        $this->refused('clock', fn () => Backup::run());
        DB::table('ops_backups')->where('started_at', '>', DB::raw('UTC_TIMESTAMP(6)'))->delete();
        self::assertSame([], glob($this->root.'/*') ?: []);

        // Missed schedule: attention after 8 hours, critical after 24.
        Backup::run();
        $state = fn () => array_column(Status::report()['checks'], null, 'name')['backup']['state'];
        self::assertSame('normal', $state());
        DB::table('ops_heartbeats')->where('name', 'backup')->update(['ok_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 9 HOUR')]);
        self::assertSame('attention', $state());
        DB::table('ops_heartbeats')->where('name', 'backup')->update(['ok_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 25 HOUR')]);
        self::assertSame('critical', $state());

        // Provisional retention lists candidates but deletes nothing without legal approval.
        $ids = [];
        foreach (range(1, 20) as $day) {
            DB::table('ops_backups')->insert(['id' => $ids[] = "old-$day-".bin2hex(random_bytes(3)), 'state' => 'verified',
                'started_at' => DB::raw("UTC_TIMESTAMP(6) - INTERVAL $day DAY")]);
        }
        try {
            $expired = Backup::expired();
            self::assertNotEmpty($expired);
            self::assertNotContains(DB::table('ops_backups')->where('state', 'verified')->orderByDesc('started_at')->value('id'), $expired);
            self::assertSame(0, Artisan::call('ops:backup', ['--prune' => true, '--apply' => true]));
            self::assertStringContainsString('Nothing was removed', Artisan::output());
            self::assertCount(1, glob($this->root.'/*', GLOB_ONLYDIR) ?: []);
            self::assertSame(0, DB::table('ops_backups')->where('state', 'pruned')->whereIn('id', $ids)->count());
        } finally {
            DB::table('ops_backups')->whereIn('id', $ids)->delete();
        }
    }
}
