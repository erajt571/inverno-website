<?php

declare(strict_types=1);

namespace Tests;

use App\Operations\Backup;
use App\Operations\BackupCopy;
use App\Operations\BackupFailure;
use App\Operations\BackupUser;
use App\Operations\Cron;
use App\Operations\Heartbeat;
use App\Operations\Status;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

// Shared hosting: cron is the only background mechanism, one short process at a time.
#[Group('p5-operations')]
final class CronTest extends AppTestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('ops_heartbeats')->delete();
    }

    protected function tearDown(): void
    {
        DB::table('ops_heartbeats')->delete();
        if ($this->dir !== '') {
            Backup::remove($this->dir);
            DB::table('ops_backups')->delete();
        }
        parent::tearDown();
    }

    private function row(string $name): object
    {
        return DB::table('ops_heartbeats')->where('name', $name)->sole();
    }

    /** Seconds from now, by the database clock. */
    private function away(string $name, string $column): int
    {
        return (int) DB::scalar("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), $column) FROM ops_heartbeats WHERE name = ?", [$name]);
    }

    private function backups(): void
    {
        $this->dir = sys_get_temp_dir().'/inverno-cron-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        config(['operations.backup.enabled' => true, 'operations.backup.path' => $this->dir, 'operations.backup.min_free_mb' => 0,
            'operations.backup.public_key' => base64_encode(sodium_crypto_box_publickey(sodium_crypto_box_keypair())),
            'operations.backup.signing_key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))]);
    }

    public function test_due_work_runs_once_then_waits_and_a_missed_run_is_caught_up(): void
    {
        self::assertSame(0, Artisan::call('ops:cron'), Artisan::output());
        self::assertSame('', Artisan::output(), 'Silent, so cron mail means a failure.');
        self::assertNotNull($this->row('prune')->ok_at);
        self::assertSame([0, null, 1], [$this->row('prune')->attempts, $this->row('prune')->leased_until, $this->row('prune')->runs]);
        self::assertEqualsWithDelta(900, $this->away('prune', 'next_at'), 5);
        Artisan::call('ops:cron');
        self::assertSame(1, $this->row('prune')->runs, 'Not due again yet.');
        // The host missed many cron runs: one run catches up, whatever the minute.
        DB::table('ops_heartbeats')->update(['next_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 3 DAY')]);
        Artisan::call('ops:cron');
        self::assertSame(2, $this->row('prune')->runs);
        self::assertEqualsWithDelta(900, $this->away('prune', 'next_at'), 5);
    }

    public function test_overlapping_cron_processes_do_a_job_once(): void
    {
        $work = 'require "vendor/autoload.php"; (require "bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo App\Operations\Cron::job("backup", function () { usleep(1500000); echo "worked "; });';
        $runs = array_map(fn () => new Process([PHP_BINARY, '-r', $work], base_path()), range(1, 4));
        foreach ($runs as $run) {
            $run->start();
        }
        $said = [];
        foreach ($runs as $run) {
            self::assertSame(0, $run->wait(), $run->getErrorOutput());
            $said[] = $run->getOutput();
        }
        sort($said);
        self::assertSame(['waiting', 'waiting', 'waiting', 'worked done'], $said);
    }

    public function test_a_killed_run_is_recovered_after_its_lease_and_the_late_one_changes_nothing(): void
    {
        $run = new Process([PHP_BINARY, '-r', 'require "vendor/autoload.php"; (require "bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            App\Operations\Cron::job("backup", function () { echo "started"; sleep(60); });'], base_path());
        $run->start();
        $run->waitUntil(fn (string $type, string $output) => str_contains($output, 'started'));
        $run->signal(9);
        $run->wait();
        self::assertSame(1, $this->row('backup')->attempts);
        self::assertSame('waiting', Cron::job('backup', fn () => self::fail('Its lease still stands.')));
        self::assertGreaterThan(3600, $this->away('backup', 'leased_until'));
        DB::table('ops_heartbeats')->update(['leased_until' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);

        // A slow run whose lease ran out meets its replacement: only the replacement sets the schedule.
        $done = 0;
        self::assertSame('lost', Cron::job('backup', function () use (&$done): void {
            $done++;
            DB::table('ops_heartbeats')->update(['leased_until' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 1 SECOND')]);
            self::assertSame('done', Cron::job('backup', function () use (&$done): void {
                $done++;
            }));
        }));
        self::assertSame(2, $done);
        self::assertSame([0, null], [$this->row('backup')->attempts, $this->row('backup')->leased_until]);
        self::assertSame('waiting', Cron::job('backup', fn () => self::fail('Scheduled by the replacement.')));
    }

    public function test_failures_back_off_and_success_resets_them(): void
    {
        foreach ([300, 600, 1200, 2400, 4800, 9600, 19200, 21600, 21600] as $n => $wait) {
            self::assertSame('failed', Cron::job('backup', fn () => throw new \RuntimeException('private')));
            self::assertSame($n + 1, $this->row('backup')->attempts);
            self::assertEqualsWithDelta($wait, $this->away('backup', 'next_at'), 5);
            self::assertSame('waiting', Cron::job('backup', fn () => self::fail('Too early.')));
            DB::table('ops_heartbeats')->update(['next_at' => null]);
        }
        self::assertSame('done', Cron::job('backup', fn () => null));
        self::assertSame(0, $this->row('backup')->attempts);
        self::assertEqualsWithDelta(21600, $this->away('backup', 'next_at'), 5);
    }

    public function test_one_failing_job_does_not_stop_the_others_and_is_reported_without_detail(): void
    {
        $this->backups();
        config(['operations.backup.path' => $this->dir.'/missing']);
        self::assertSame(1, Artisan::call('ops:cron'));
        self::assertStringContainsString('backup failed', Artisan::output());
        self::assertStringNotContainsString($this->dir, Artisan::output());
        self::assertNotNull($this->row('prune')->ok_at);
        self::assertSame('disk', $this->row('backup')->code);
        self::assertEqualsWithDelta(300, $this->away('backup', 'next_at'), 5);
    }

    public function test_maintenance_mode_starts_no_work(): void
    {
        Artisan::call('down');
        try {
            self::assertSame(0, Artisan::call('ops:cron'));
        } finally {
            Artisan::call('up');
        }
        self::assertSame(0, DB::table('ops_heartbeats')->count());
    }

    // The host gives neither pcntl nor child processes. The whole job still runs, in one process.
    public function test_the_cron_command_needs_no_child_process_and_recovers_an_interrupted_backup(): void
    {
        $this->backups();
        DB::table('ops_backups')->insert(['id' => '20260101000000-deadbeef', 'state' => 'running', 'started_at' => '2026-01-01 00:00:00']);
        mkdir($this->dir.'/.partial-20260101000000-deadbeef');
        file_put_contents($this->dir.'/.partial-20260101000000-deadbeef/database.bin', 'half');
        $disabled = 'proc_open,proc_close,proc_get_status,popen,exec,shell_exec,system,passthru,pcntl_fork,pcntl_signal,pcntl_async_signals,pcntl_alarm,pcntl_exec,posix_kill';
        $cron = new Process([PHP_BINARY, '-d', "disable_functions=$disabled", 'artisan', 'ops:cron'], base_path(), [
            'BACKUP_ENABLED' => 'true', 'BACKUP_PATH' => $this->dir, 'BACKUP_MIN_FREE_MB' => '0',
            'BACKUP_PUBLIC_KEY' => config('operations.backup.public_key'), 'BACKUP_SIGNING_KEY' => config('operations.backup.signing_key')]);
        $cron->setTimeout(300);
        self::assertSame(0, $cron->run(), $cron->getErrorOutput().$cron->getOutput());
        self::assertSame(['failed', 'interrupted'], array_values((array) DB::table('ops_backups')->where('id', '20260101000000-deadbeef')->sole(['state', 'code'])));
        $id = DB::table('ops_backups')->where('state', 'verified')->sole()->id;
        self::assertSame([$id], Backup::entries($this->dir), 'The half-written folder is gone.');
        self::assertNotNull($this->row('backup')->ok_at);
    }

    // The published AWS example (S3 API reference, "Signature Calculations: Transferring Payload in a
    // Single Chunk", PUT Object) with its documented example keys.
    public function test_the_request_signature_matches_the_published_example(): void
    {
        $signed = BackupCopy::authorization(['key' => 'AKIAIOSFODNN7EXAMPLE', 'secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'], 'us-east-1', 'PUT', '/test$file.text', [
            'date' => 'Fri, 24 May 2013 00:00:00 GMT', 'host' => 'examplebucket.s3.amazonaws.com',
            'x-amz-content-sha256' => '44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072',
            'x-amz-date' => '20130524T000000Z', 'x-amz-storage-class' => 'REDUCED_REDUNDANCY']);
        self::assertStringEndsWith('Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $signed);
    }

    public function test_a_copy_reaches_the_bucket_whole_resumes_and_keeps_two_local_backups(): void
    {
        $this->backups();
        $store = $this->dir.'-bucket';
        mkdir($store);
        $port = random_int(20000, 40000);
        $server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", base_path('tests/bucket.php')], base_path(), ['BUCKET_DIR' => $store]);
        $server->start();
        try {
            for ($i = 0; $i < 200 && ! @fsockopen('127.0.0.1', $port); $i++) {
                usleep(25000);
            }
            $config = ['endpoint' => "http://127.0.0.1:$port", 'bucket' => 'inverno-backups', 'key' => 'synthetic', 'secret' => 'synthetic-secret'];
            $file = $this->dir.'/part';
            file_put_contents($file, $body = random_bytes(3_000_000));
            BackupCopy::send($config, 'one/part', $file, hash('sha256', $body));
            self::assertSame($body, file_get_contents("$store/inverno-backups/one/part"));
            // A second attempt finds the object whole and does not send it again: the bucket is locked now.
            touch("$store/locked");
            BackupCopy::send($config, 'one/part', $file, hash('sha256', $body));
            // Another object of that name is never taken for the backup.
            file_put_contents($file, 'different');
            $refused = function (array $config, string $object) use ($file): void {
                try {
                    BackupCopy::send($config, $object, $file, hash('sha256', 'different'));
                    self::fail('A bad copy was accepted.');
                } catch (BackupFailure $e) {
                    self::assertSame('copy', $e->reason);
                    self::assertStringNotContainsString('synthetic', $e->getMessage());
                }
            };
            $refused($config, 'one/part');
            unlink("$store/locked");
            // A wrong secret, damage on arrival and an unreachable bucket all fail.
            $refused(['secret' => 'wrong'] + $config, 'two/part');
            touch("$store/damage");
            $refused($config, 'two/part');
            unlink("$store/damage");
            $refused(['endpoint' => 'http://127.0.0.1:1'] + $config, 'two/part');
        } finally {
            $server->stop(1, 9);
            Backup::remove($store);
        }
    }

    public function test_the_newest_backup_is_copied_manifest_last_and_none_is_removed(): void
    {
        $this->backups();
        $this->bucket($held);
        $ids = [];
        foreach (range(1, 3) as $ignored) {
            $ids[] = $id = Backup::run()['id'];
            self::assertSame($id, BackupCopy::run());
            self::assertNull(BackupCopy::run(), 'Copied once.');
        }
        self::assertSame(array_merge(...array_map(fn (string $id) => ["$id/database.bin", "$id/media.bin", "$id/manifest.sig", "$id/manifest.json"], $ids)), array_keys($held));
        self::assertEqualsCanonicalizing($ids, Backup::entries($this->dir), 'A confirmed copy removes nothing from the server.');
        self::assertSame($held[$ids[2].'/manifest.json'], file_get_contents($this->dir.'/'.$ids[2].'/manifest.json'));

        // A part damaged on this disk is never sent as good.
        $id = Backup::run()['id'];
        file_put_contents($this->dir."/$id/media.bin", 'x', FILE_APPEND);
        try {
            BackupCopy::run();
            self::fail('A damaged part was sent.');
        } catch (BackupFailure $e) {
            self::assertSame('corrupt', $e->reason);
        }
        self::assertSame([], preg_grep("#^$id/#", array_keys($held)));
        self::assertCount(4, Backup::entries($this->dir));
    }

    public function test_a_copy_is_confirmed_only_for_a_signed_whole_backup_of_that_name(): void
    {
        $this->backups();
        $this->bucket($held);
        $first = Backup::run()['id'];
        $id = Backup::run()['id'];
        $file = fn (string $part, string $of) => "$this->dir/$of/$part";
        $good = ['manifest.json' => file_get_contents($file('manifest.json', $id)), 'manifest.sig' => file_get_contents($file('manifest.sig', $id))];
        $refused = function (string $reason) use (&$held, $id): void {
            try {
                BackupCopy::run();
                self::fail("Sent a backup that should be refused as $reason.");
            } catch (BackupFailure $e) {
                self::assertSame($reason, $e->reason);
            }
            self::assertSame([], $held, 'Nothing is sent before the whole backup checks out.');
            self::assertNull(DB::table('ops_backups')->where('id', $id)->value('copied_at'));
        };
        // Altered after signing: the manifest names another release.
        file_put_contents($file('manifest.json', $id), str_replace('"format":2', '"format":2 ', $good['manifest.json']));
        $refused('signature');
        // Truncated signature.
        file_put_contents($file('manifest.json', $id), $good['manifest.json']);
        file_put_contents($file('manifest.sig', $id), substr($good['manifest.sig'], 1));
        $refused('signature');
        // A genuine, signed manifest of a different backup.
        foreach (['manifest.json', 'manifest.sig'] as $part) {
            copy($file($part, $first), $file($part, $id));
        }
        $refused('corrupt');
        foreach ($good as $part => $bytes) {
            file_put_contents($file($part, $id), $bytes);
        }
        self::assertSame($id, BackupCopy::run());
    }

    public function test_a_run_that_lost_its_lease_neither_publishes_nor_confirms_nor_deletes(): void
    {
        $this->backups();
        $expire = fn (string $name) => DB::table('cache_locks')->where('key', "inverno:$name")->update(['expiration' => time() - 1]);

        // Publication: the lease ran out, or a replacement already marked this run interrupted.
        foreach ([fn () => $expire('ops:backup'), fn () => DB::table('ops_backups')->where('state', 'running')->update(['state' => 'failed'])] as $lose) {
            try {
                Backup::run($lose);
                self::fail('Published without the lease.');
            } catch (BackupFailure $e) {
                self::assertSame('lease', $e->reason);
            }
            self::assertSame([], Backup::entries($this->dir));
            self::assertSame(0, DB::table('ops_backups')->where('state', 'verified')->count());
        }

        // Copy: the lease runs out while the large parts upload. The retry finishes it.
        $id = Backup::run()['id'];
        $this->bucket($held, function (string $name) use ($expire): void {
            if (str_ends_with($name, 'media.bin')) {
                $expire('ops:backup-copy');
            }
        });
        try {
            BackupCopy::run();
            self::fail('Confirmed without the lease.');
        } catch (BackupFailure $e) {
            self::assertSame('lease', $e->reason);
        }
        self::assertArrayNotHasKey("$id/manifest.json", $held);
        self::assertNull(DB::table('ops_backups')->where('id', $id)->value('copied_at'));
        // media.bin arrived, so the retry does not send it again.
        self::assertSame($id, BackupCopy::run());

        // Deletion by hand waits for a running backup.
        config(['operations.backup.retention' => true]);
        $holder = Backup::lease();
        try {
            self::assertSame(1, Artisan::call('ops:backup', ['--prune' => true, '--apply' => true]));
            self::assertStringContainsString('Another backup holds the lease.', Artisan::output());
        } finally {
            $holder->release();
        }
        self::assertSame([$id], Backup::entries($this->dir));
    }

    public function test_status_reports_the_age_of_the_data_not_of_the_last_run(): void
    {
        $this->backups();
        config(['operations.backup.copy' => ['endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'bucket' => 'inverno-backups', 'key' => 'synthetic', 'secret' => 'synthetic']]);
        $this->bucket($held);
        $checks = fn () => array_column(Status::report()['checks'], null, 'name');
        $id = Backup::run()['id'];
        self::assertSame('normal', $checks()['backup']['state']);
        self::assertSame('attention', $checks()['backup copy']['state'], 'No copy yet.');
        BackupCopy::run();
        self::assertSame('normal', $checks()['backup copy']['state']);
        // The jobs keep ending well, with nothing new to copy, while the data grows old.
        DB::table('ops_backups')->where('id', $id)->update(['snapshot_at' => DB::raw('UTC_TIMESTAMP(6) - INTERVAL 25 HOUR')]);
        Heartbeat::ok('backup');
        Heartbeat::ok('copy');
        self::assertSame('critical', $checks()['backup']['state']);
        self::assertSame('critical', $checks()['backup copy']['state']);
        // A recorded backup that is no longer on the server does not count.
        Backup::remove("$this->dir/$id");
        self::assertSame('No backup is on this server', $checks()['backup']['detail']);
    }

    /** A bucket in memory that answers as R2 does.
     * @param  array<string,string>|null  $held
     *
     * @param-out array<string,string> $held
     */
    private function bucket(?array &$held, ?Closure $arriving = null): void
    {
        config(['operations.backup.copy' => ['endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'bucket' => 'inverno-backups', 'key' => 'synthetic', 'secret' => 'synthetic']]);
        $held = [];
        Http::fake(function (Request $request) use (&$held, $arriving) {
            $name = Str::after($request->url(), '/inverno-backups/');
            if ($request->method() === 'PUT') {
                $held[$name] = $request->body();
                $arriving?->__invoke($name);
            }

            return isset($held[$name]) ? Http::response('', 200, ['ETag' => '"'.md5($held[$name]).'"', 'Content-Length' => (string) strlen($held[$name])]) : Http::response('', 404);
        });
    }

    public function test_only_a_private_r2_address_over_https_is_accepted_and_a_missing_copy_is_reported(): void
    {
        $this->backups();
        $good = ['endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'bucket' => 'inverno-backups', 'key' => 'synthetic', 'secret' => 'synthetic'];
        config(['operations.backup.copy' => $good]);
        self::assertSame($good, BackupCopy::config());
        self::assertNull(BackupCopy::run(), 'No backup yet, so nothing is sent.');
        foreach ([['endpoint' => 'http://'.str_repeat('a', 32).'.r2.cloudflarestorage.com'], ['endpoint' => 'https://example.com'], ['endpoint' => $good['endpoint'].'.example.com'],
            ['bucket' => 'Bad_Bucket'], ['key' => null], ['secret' => '']] as $bad) {
            config(['operations.backup.copy' => $bad + $good]);
            try {
                BackupCopy::config();
                self::fail('Accepted '.json_encode($bad));
            } catch (BackupFailure $e) {
                self::assertSame('copy-config', $e->reason);
            }
        }
        $check = fn () => array_values(array_filter(Status::report()['checks'], fn (array $c) => $c['name'] === 'backup copy'));
        self::assertSame('attention', $check()[0]['state']);
        config(['operations.backup.copy.endpoint' => null]);
        self::assertSame([], $check());
    }

    public function test_the_backup_user_is_used_by_the_backup_commands_only(): void
    {
        self::assertSame('fixture', config('database.connections.mariadb.username'));
        config(['operations.backup.username' => 'fixture_notrigger', 'operations.backup.password' => 'local-dummy']);
        BackupUser::adopt();
        self::assertStringStartsWith('fixture_notrigger@', (string) DB::scalar('SELECT CURRENT_USER()'));
        config(['database.connections.mariadb.username' => 'fixture']);
        DB::purge('mariadb');
        self::assertStringStartsWith('fixture@', (string) DB::scalar('SELECT CURRENT_USER()'));
    }
}
