<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use App\Finance\RedxBook;
use App\Identity\Emergency;
use App\Identity\GuestSecret;
use App\Integrity\Operation;
use App\Operations\Backup;
use App\Operations\BackupFailure;
use App\Operations\Restore;
use App\Operations\Status;
use App\Orders\Checkout;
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
    private const FENCED = ['sessions', 'cache', 'cache_locks', 'ops_heartbeats', 'users', 'first_owner', 'ops_state', 'ops_backups', 'passkeys'];

    private string $root;

    private string $media;

    private string $storage;

    private bool $onCopy = false;

    private string $keypair;

    private string $verify;

    /** @var array<string,mixed> */
    private array $settings;

    // Each request rebuilds the application: keep the backup settings and, while the test
    // acts on the restored copy, its database and a separate storage root for media.
    public function refreshApplication(): void
    {
        parent::refreshApplication();
        if (isset($this->settings)) {
            config($this->settings);
        }
        if ($this->onCopy) {
            config(['database.connections.mariadb.database' => 'inverno_restore']);
            $this->app->useStoragePath($this->storage);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/inverno-backups-'.bin2hex(random_bytes(6));
        $this->media = sys_get_temp_dir().'/inverno-restored-media-'.bin2hex(random_bytes(6));
        $this->storage = sys_get_temp_dir().'/inverno-restored-storage-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        mkdir($this->storage.'/app/private', 0700, true);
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
        Backup::remove($this->storage);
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

    /** Studio film upload through the real route (four per minute). */
    private function film(string $raw): string
    {
        $this->refreshApplication();

        return $this->call('POST', self::ORIGIN.'/films', [], ['__Host-inverno-studio' => $this->cookie], [], [
            'HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_X_OPERATION' => bin2hex(random_bytes(32)),
            'CONTENT_TYPE' => 'video/mp4', 'HTTP_X_RIGHTS' => 'confirmed', 'HTTP_ACCEPT' => 'application/json'], $raw)->assertOk()->json('id');
    }

    private static function container(int $bytes = 64): string
    {
        // Written in place, so a 32 MiB body never exists twice in memory.
        $body = random_bytes($bytes);
        foreach (str_split(pack('N', 32).'ftypisom'.str_repeat("\0", 20)) as $i => $byte) {
            $body[$i] = $byte;
        }

        return $body;
    }

    private function decide(string $film, bool $approved): void
    {
        $previous = (int) (Film::decision($film)->id ?? 0);
        $epoch = (int) DB::table('users')->value('epoch');
        (new Operation)->run('owner:1', 'catalogue.rights', random_bytes(32), "$film:$previous",
            function (string $op) use ($film, $previous, $approved, $epoch): string {
                Film::decide($film, $previous, $approved, $op, $epoch);

                return 'ok';
            });
    }

    /**
     * Films in every retained state: queued, failed, ready with derivatives and withdrawn
     * rights, and one original of exactly the largest accepted size.
     *
     * @return array{queued:string, failed:string, ready:string, largest:string}
     */
    private function films(): array
    {
        $films = ['queued' => $this->film(self::container()), 'failed' => $this->film(self::container())];
        DB::table('studio_films')->where('id', $films['failed'])->update(['status' => 'failed', 'attempt' => 3]);
        $films['ready'] = $ready = $this->film(self::container());
        MediaStore::exclusive(function () use ($ready): void {
            foreach (Film::WIDTHS as $width) {
                $files[$width] = ['digest' => MediaStore::put(random_bytes(256 + $width)), 'length' => 256 + $width];
            }
            DB::table('studio_films')->where('id', $ready)->update(['status' => 'ready', 'files' => json_encode($files, JSON_THROW_ON_ERROR)]);
        });
        $this->decide($ready, true);
        $this->decide($ready, false);
        $largest = self::container(Film::MAX);
        $films['largest'] = $this->film($largest);
        unset($largest);
        self::assertSame(Film::MAX, (int) DB::table('studio_films')->where('id', $films['largest'])->value('bytes'));

        return $films;
    }

    /** Every retained object, read independently of the backup code.
     * @return array<string,int> */
    private static function retained(string $connection): array
    {
        $db = DB::connection($connection);
        $set = [];
        foreach ($db->select('SELECT DISTINCT digest, length FROM media_files WHERE digest IS NOT NULL AND length > 0') as $file) {
            $set[$file->digest] = (int) $file->length;
        }
        foreach ($db->select('SELECT id, bytes, files FROM studio_films') as $film) {
            $set[$film->id] = (int) $film->bytes;
            foreach (json_decode((string) ($film->files ?? '[]'), true, flags: JSON_THROW_ON_ERROR) as $file) {
                $set[$file['digest']] = (int) $file['length'];
            }
        }
        ksort($set);

        return $set;
    }

    // Re-sign a part changed in place, so only the stream itself can reveal the damage.
    private function resign(string $dir, string $part): void
    {
        clearstatcache(true, "$dir/$part");
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        $manifest['parts'][$part] = ['sha256' => hash_file('sha256', "$dir/$part"), 'bytes' => filesize("$dir/$part")];
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents("$dir/manifest.json", $json);
        file_put_contents("$dir/manifest.sig", sodium_crypto_sign_detached($json, base64_decode(config('operations.backup.signing_key'))));
    }

    public function test_backup_and_timed_isolated_restore_preserve_history_and_fence_every_epoch(): void
    {
        $this->loginWith($this->device);
        $films = $this->films();
        // A guest link issued while the live host ran a higher configured epoch than its floor.
        $access = new GuestAccess(new GuestSecret($this->copy));
        config(['commerce.restore_epoch' => 3]);
        $guestKey = random_bytes(32);
        $guest = $this->orders->submit($this->web, $guestKey, $this->request(), Zone::Inside);
        $code = $guest->reference.'.'.$guest->privateToken();
        $cookie = $access->redeem($code);
        config(['commerce.restore_epoch' => 1]);
        $before = random_bytes(32);
        $request = $this->request();
        $first = $this->orders->submit($this->web, $before, $request, Zone::Inside)->reference;
        $sums = self::checksums('mariadb', 'inverno_testing');
        foreach (['order_seals', 'lookup_digests', 'studio_films', 'film_rights', 'guest_credentials'] as $table) {
            self::assertArrayHasKey($table, $sums);
        }
        $retained = self::retained('mariadb');
        $decision = Film::decision($films['ready']);
        self::assertSame(0, $decision->approved, 'The ready film ends withdrawn.');
        $started = hrtime(true);
        $dir = $this->backup();
        $backupSeconds = (hrtime(true) - $started) / 1e9;
        self::assertSame('verified', DB::table('ops_backups')->orderByDesc('started_at')->value('state'));
        self::assertNotNull(DB::table('ops_heartbeats')->where('name', 'backup')->value('ok_at'));
        foreach (['database.bin', 'media.bin', 'manifest.json'] as $file) {
            // Chunked with an overlap: media.bin holds a 32 MiB film and must not be loaded whole.
            $handle = fopen("$dir/$file", 'rb');
            self::assertIsResource($handle);
            for ($tail = ''; ($chunk = (string) fread($handle, 1048576)) !== ''; $tail = substr($bytes, -64)) {
                $bytes = $tail.$chunk;
                foreach (['Fixture Guest', '1700000000', $first, 'Private fixture'] as $private) {
                    self::assertStringNotContainsString($private, $bytes, "$file holds plaintext");
                }
            }
            fclose($handle);
        }
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(Backup::FORMAT, $manifest['format']);
        self::assertGreaterThan(0, $manifest['tables']['orders']['rows']);
        self::assertSame(0, $manifest['tables']['sessions']['rows']);
        // The backup holds exactly the independently computed retained set, every film state included.
        self::assertSame($retained, array_column($manifest['media'], 'bytes', 'digest'));
        foreach ($films as $film) {
            self::assertArrayHasKey($film, $retained);
        }
        foreach (Film::verified($films['ready']) as $file) {
            self::assertArrayHasKey($file['digest'], $retained);
        }

        // After the snapshot: an order exists only in the live database, and the owner's only
        // passkey is revoked (device lost). Neither may return through the restored copy.
        $after = random_bytes(32);
        $lost = $this->orders->submit($this->web, $after, $request, Zone::Inside)->reference;
        Emergency::recover();
        self::assertSame(0, DB::table('passkeys')->count());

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
        file_put_contents("$edited/manifest.json", str_replace('"format":2', '"format":3', (string) file_get_contents("$edited/manifest.json")));
        $this->refused('signature', fn () => Restore::verify($edited, $this->keypair, $this->verify));
        // Even a correctly signed manifest cannot make a truncated stream read as complete.
        $cut = $this->variant($dir, 'cut');
        $stream = (string) file_get_contents("$cut/database.bin");
        file_put_contents("$cut/database.bin", substr($stream, 0, strlen($stream) - 40));
        $this->resign($cut, 'database.bin');
        $this->refused('truncated', fn () => Restore::verify($cut, $this->keypair, $this->verify));
        // The same for the media stream, changed in place: one flipped byte, and a cut part way.
        $middle = intdiv((int) filesize("$dir/media.bin"), 2);
        foreach (['corrupt' => function ($handle) use ($middle): void {
            fseek($handle, $middle);
            $byte = (string) fread($handle, 1);
            fseek($handle, $middle);
            fwrite($handle, chr(ord($byte) ^ 1));
        }, 'truncated' => fn ($handle) => ftruncate($handle, $middle)] as $reason => $damage) {
            $variant = $this->variant($dir, "media-$reason");
            $handle = fopen("$variant/media.bin", 'r+b');
            self::assertIsResource($handle);
            $damage($handle);
            fclose($handle);
            $this->resign($variant, 'media.bin');
            $this->refused($reason, fn () => Restore::verify($variant, $this->keypair, $this->verify));
            Backup::remove($variant);
        }

        // Never the live database, never a non-empty target; an interrupted load stays paused.
        $this->refused('target', fn () => Restore::load($dir, 'mariadb', $this->media, $this->keypair, $this->verify, 4));
        $this->refused('target', fn () => Restore::load($dir, 'restore', storage_path('app/private/catalogue'), $this->keypair, $this->verify, 4));
        DB::connection('restore')->statement('CREATE TABLE stray (id INT PRIMARY KEY)');
        $this->refused('target', fn () => Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, 4));
        $this->emptyTarget();
        try {
            Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, 4, function (string $table): void {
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
        $this->refused('target', fn () => Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, 4));
        $this->emptyTarget();

        // The guest epoch is supplied from the custodian record, never derived, never reused:
        // strictly above every epoch in the snapshot (3 here) and the one this host runs.
        self::assertSame(1, Artisan::call('ops:restore', ['backup' => $dir, '--media' => $this->media]));
        self::assertStringContainsString(BackupFailure::MESSAGES['epoch'], Artisan::output());
        $this->refused('epoch', fn () => Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, 3));
        self::assertSame(4, Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, 4)['floor']);
        $this->emptyTarget();
        Backup::remove($this->media);
        // The same snapshot again on a host now running epoch 4: 4 is used, so it is refused.
        config(['commerce.restore_epoch' => 4]);
        $this->refused('epoch', fn () => Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, 4));
        self::assertSame(0, (int) DB::connection('restore')->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', ['inverno_restore']));
        self::assertDirectoryDoesNotExist($this->media);

        // Timed clean restore with the next custodied epoch.
        $status = Artisan::call('ops:restore', ['backup' => $dir, '--media' => $this->media, '--guest-epoch' => '5']);
        $output = Artisan::output();
        config(['commerce.restore_epoch' => 1]);
        self::assertSame(0, $status, $output);
        self::assertMatchesRegularExpression('/Restored \S+ in ([0-9.]+)s/', $output, $output);
        self::assertStringContainsString('The copy is paused', $output);
        self::assertStringContainsString('GUEST_RESTORE_EPOCH=5', $output);
        preg_match('/in ([0-9.]+)s/', $output, $m);
        $restoreSeconds = (float) $m[1];
        self::assertLessThan(900, $restoreSeconds);
        self::assertSame($sums, self::checksums('restore', 'inverno_restore'), 'Every historical table matches the snapshot.');
        self::assertSame(self::triggers('mariadb', 'inverno_testing'), self::triggers('restore', 'inverno_restore'));
        self::assertSame($retained, self::retained('restore'), 'The restored rows reference the same objects.');
        $restored = [];
        foreach (glob($this->media.'/*/*') ?: [] as $path) {
            $restored[basename($path)] = filesize($path);
            self::assertSame(basename($path), hash_file('sha256', $path));
        }
        ksort($restored);
        self::assertSame($retained, $restored, 'Every retained object, and nothing else, is restored byte for byte.');
        self::assertSame(Film::MAX, $restored[$films['largest']]);
        $copy = DB::connection('restore')->table('ops_state')->sole();
        self::assertSame([5, 1, $manifest['id']], [(int) $copy->guest_epoch_floor, (int) $copy->paused, $copy->restored_from]);
        self::assertSame(DB::table('users')->value('epoch'), DB::connection('restore')->table('users')->value('epoch'),
            'Snapshot epoch + 1, like the live epoch after its own recovery.');
        self::assertSame(0, DB::connection('restore')->table('sessions')->count());
        self::assertSame(0, DB::connection('restore')->table('passkeys')->count());
        self::assertNull(DB::connection('restore')->table('first_owner')->value('verifier'));
        file_put_contents(storage_path('logs/p5a-drill.json'), json_encode(['backup_seconds' => round($backupSeconds, 2),
            'restore_seconds' => $restoreSeconds, 'tables' => count($manifest['tables']), 'rows' => array_sum(array_column($manifest['tables'], 'rows')),
            'media_objects' => count($manifest['media']), 'largest_object_bytes' => max($restored), 'bytes' => DB::table('ops_backups')->where('id', $manifest['id'])->value('bytes'),
            'peak_memory_mib' => round(memory_get_peak_usage() / 1048576, 1), 'memory_limit' => ini_get('memory_limit'), 'scheduled_interval_hours' => 6], JSON_PRETTY_PRINT));

        // The application against the restored copy, with its own empty media root.
        $this->onCopy = true;
        $this->refreshApplication();
        try {
            self::assertSame('inverno_restore', DB::connection()->getDatabaseName());
            $this->denied(503, fn () => $this->orders->submit($this->web, random_bytes(32), $request, Zone::Inside));
            self::assertSame('critical', array_column(Status::report()['checks'], null, 'name')['restore']['state']);
            RedxBook::read();
            $search = array_map(fn ($r) => $r->reference, (new StudioRead)->page(['screen' => 'orders', 'search' => 'fixture guest'])['rows']->all());
            self::assertContains($first, $search);
            self::assertNotContains($lost, $search);

            // Guest links, status cookies and receipts from before the snapshot: a stale or
            // reused epoch fails closed, and the recorded epoch or any later one rejects them.
            foreach ([1, 3, 4] as $stale) {
                config(['commerce.restore_epoch' => $stale]);
                $this->denied(503, fn () => GuestAccess::restoreEpoch());
                $this->denied(503, fn () => $access->redeem($code));
                $this->denied(503, fn () => GuestAccess::status($cookie));
            }
            foreach ([5, 6] as $epoch) {
                config(['commerce.restore_epoch' => $epoch]);
                $this->denied(403, fn () => $access->redeem($code));
                $this->denied(403, fn () => GuestAccess::status($cookie));
                $this->denied(403, fn () => $access->receipt($this->web, $guestKey));
            }

            // The passkey revoked after the snapshot cannot sign in to the copy.
            $this->cookie = '';
            $this->visit('/sign-in')->assertOk();
            $this->visit('/assertion', $this->device->sign($this->challenge()))->assertForbidden();

            // ops:resume checks each precondition itself and names what is outstanding.
            config(['commerce.restore_epoch' => 4]);
            $this->artisan('ops:resume')->expectsOutput('Set GUEST_RESTORE_EPOCH to 5, the epoch this restore recorded.')->assertFailed();
            $this->refreshApplication();
            config(['commerce.restore_epoch' => 5]);
            $reenrol = 'Re-enrol the verified owner first: owner:access recover, then finish enrolment on their device.';
            $this->artisan('ops:resume')->expectsOutput($reenrol)->assertFailed();
            $grant = Emergency::recover();
            $this->artisan('ops:resume')->expectsOutput($reenrol)->assertFailed();
            $this->cookie = '';
            $this->visit('/enrol')->assertOk();
            $options = $this->visit('/enrol/options', json_encode(['grant' => $grant], JSON_THROW_ON_ERROR))->assertOk()->json();
            $owner = new Authenticator;
            $this->visit('/enrol', $owner->register($options))->assertNoContent();
            $this->cookie = '';
            $this->visit('/sign-in')->assertOk();
            $this->visit('/assertion', $this->device->sign($this->challenge()))->assertForbidden();
            $this->cookie = '';
            $this->loginWith($owner);
            config(['commerce.restore_epoch' => 5]);
            $this->artisan('ops:resume')->expectsOutput(count($retained).' media objects are missing or damaged. Move the restored media folder into storage/app/private/catalogue.')->assertFailed();
            $this->refreshApplication();
            config(['commerce.restore_epoch' => 5]);
            self::assertTrue(rename($this->media, MediaStore::root()));
            self::assertSame(Film::MAX, (int) filesize(MediaStore::path($films['largest'])));
            $this->artisan('ops:resume')->expectsConfirmation("Restore of {$manifest['id']} reconciled with the owner and verified?", 'yes')->assertSuccessful();
            self::assertSame(0, (int) DB::table('ops_state')->value('paused'));

            // Films and their rights decisions match the snapshot; nothing is inferred or published.
            self::assertCount(3, Film::verified($films['ready']));
            self::assertSame([(int) $decision->id, 0], [(int) Film::decision($films['ready'])->id, (int) Film::decision($films['ready'])->approved]);
            self::assertSame([], Film::playable($films['ready'], false));

            // Reconciliation: an uncertain replay of a restored order never creates a second one;
            // the lost post-snapshot order is entered once and its replay is idempotent.
            config(['commerce.restore_epoch' => 5]);
            $orders = DB::table('orders')->count();
            $this->denied(403, fn () => $this->orders->submit($this->web, $before, $request, Zone::Inside));
            self::assertSame($orders, DB::table('orders')->count());
            $again = $this->orders->submit($this->web, $after, $request, Zone::Inside)->reference;
            self::assertNotSame($lost, $again);
            self::assertSame($again, $this->orders->submit($this->web, $after, $request, Zone::Inside)->reference);
            self::assertSame($orders + 1, DB::table('orders')->count());
            self::assertSame(5, DB::table('guest_credentials')->where('order_id', DB::table('orders')->where('reference', $again)->value('id'))->value('restore_epoch'));
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
        }
        self::assertSame('inverno_testing', DB::connection()->getDatabaseName());
        self::assertSame(0, (int) DB::table('ops_state')->value('paused'));
        self::assertSame(1, (int) DB::table('ops_state')->value('guest_epoch_floor'));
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

    public function test_missing_or_damaged_media_and_a_user_without_trigger_grants_stop_the_backup(): void
    {
        $this->loginWith($this->device);
        $film = $this->film(self::container());
        $this->refreshApplication();
        $photo = $this->call('POST', self::ORIGIN.'/photos', [], ['__Host-inverno-studio' => $this->cookie], [], [
            'HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_X_OPERATION' => bin2hex(random_bytes(32)),
            'CONTENT_TYPE' => 'image/jpeg', 'HTTP_X_RIGHTS' => 'confirmed', 'HTTP_ACCEPT' => 'application/json'], (function (): string {
                ob_start();
                imagejpeg(imagecreatetruecolor(640, 720));

                return (string) ob_get_clean();
            })())->assertOk()->json('asset');
        $original = DB::table('media_files')->where(['media_id' => $photo, 'file' => 'original'])->sole();
        $failed = function (string $reason): void {
            $this->refused($reason, fn () => Backup::run());
            self::assertSame([], glob($this->root.'/*') ?: []);
            self::assertSame([], glob($this->root.'/.partial-*') ?: []);
            self::assertSame($reason, DB::table('ops_heartbeats')->where('name', 'backup')->value('code'));
            self::assertSame([$reason, 'failed'], array_values((array) DB::table('ops_backups')->orderByDesc('started_at')->first(['code', 'state'])));
        };

        // A missing film original, then a photo damaged in place at the same size.
        $path = MediaStore::path($film);
        rename($path, "$path.away");
        try {
            $failed('media');
        } finally {
            rename("$path.away", $path);
        }
        $path = MediaStore::path($original->digest);
        $bytes = (string) file_get_contents($path);
        file_put_contents($path, substr_replace($bytes, chr(ord($bytes[200]) ^ 1), 200, 1));
        try {
            self::assertSame((int) $original->length, filesize($path));
            $failed('media');
        } finally {
            file_put_contents($path, $bytes);
        }

        // MariaDB shows a user without TRIGGER the trigger names but not their bodies, and
        // refuses SHOW CREATE TRIGGER. The backup names the missing grant before reading anything.
        $names = self::triggers('mariadb', 'inverno_testing');
        self::assertNotSame([], $names);
        $user = config('database.connections.mariadb.username');
        config(['database.connections.mariadb.username' => 'fixture_notrigger']);
        DB::purge('mariadb');
        try {
            self::assertSame($names, self::triggers('mariadb', 'inverno_testing'));
            self::assertSame(0, (int) DB::scalar("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND ACTION_STATEMENT <> ''"));
            $failed('grants');
        } finally {
            config(['database.connections.mariadb.username' => $user]);
            DB::purge('mariadb');
        }
        Backup::run();
        self::assertCount(1, glob($this->root.'/*', GLOB_ONLYDIR) ?: []);
    }

    public function test_a_paused_service_keeps_checkout_and_the_film_worker_closed(): void
    {
        $this->loginWith($this->device);
        config(['commerce.key' => 'base64:'.base64_encode($this->copy), 'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside']], 'app.film_worker' => true]);
        $film = $this->film(self::container());
        config(['commerce.key' => 'base64:'.base64_encode($this->copy), 'commerce.enabled' => true,
            'commerce.zones' => ['sample' => ['example' => 'inside']], 'app.film_worker' => true]);
        self::assertTrue(Checkout::open(), 'Control: the synthetic checkout fixture is open.');
        $films = fn () => DB::table('studio_films')->orderBy('id')->get()->toJson();
        DB::table('ops_state')->update(['paused' => true]);
        try {
            self::assertFalse(Checkout::open());
            $before = $films();
            self::assertSame(1, Artisan::call('catalogue:film'));
            self::assertStringContainsString('Paused after a restore', Artisan::output());
            self::assertSame($before, $films(), 'The paused worker claims nothing.');
            self::assertSame(0, (int) DB::table('studio_films')->where('id', $film)->value('attempt'));
        } finally {
            DB::table('ops_state')->update(['paused' => false]);
        }
        self::assertTrue(Checkout::open());
        self::assertSame(0, Artisan::call('catalogue:film'));
        self::assertNotSame($before, $films(), 'Control: unpaused, the worker claims a film.');
    }
}
