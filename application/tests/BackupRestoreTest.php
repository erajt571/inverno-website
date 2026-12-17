<?php

declare(strict_types=1);

namespace Tests;

use App\Catalogue\Film;
use App\Catalogue\MediaStore;
use App\Finance\RedxBook;
use App\Identity\Emergency;
use App\Identity\FirstOwner;
use App\Identity\GuestSecret;
use App\Integrity\Operation;
use App\Operations\Archive;
use App\Operations\Backup;
use App\Operations\BackupFailure;
use App\Operations\Pause;
use App\Operations\Restore;
use App\Operations\Status;
use App\Orders\Checkout;
use App\Orders\GuestAccess;
use App\Orders\StudioRead;
use App\Orders\Zone;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

// P5A checkpoint A3: encrypted, authenticated backup of the populated test history and
// a timed restore into a separate empty database. Runs last, after every other group;
// the P5A corrective restore-safety tests (F-01 to F-06) run in a process of their own.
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
        return $this->upload($raw)->assertOk()->json('id');
    }

    /** @return TestResponse<Response> */
    private function upload(string $raw): TestResponse
    {
        if ($this->csrf === '') {
            // A test of its own (p5-restore-safety) signs in first, as the setup test does.
            $this->loginWith($this->device);
        }
        $this->refreshApplication();

        return $this->call('POST', self::ORIGIN.'/films', [], ['__Host-inverno-studio' => $this->cookie], [], [
            'HTTP_ORIGIN' => self::ORIGIN, 'HTTP_X_CSRF_TOKEN' => $this->csrf, 'HTTP_X_OPERATION' => bin2hex(random_bytes(32)),
            'CONTENT_TYPE' => 'video/mp4', 'HTTP_X_RIGHTS' => 'confirmed', 'HTTP_ACCEPT' => 'application/json'], $raw);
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
        // Complete inventory: exactly the set the media audit protects from quarantine (every
        // media_files object and Film::retained()), and no object file on disk that any row
        // references (media_files, media.source_hash, studio_films id or files) is outside it.
        $protected = DB::table('media_files')->distinct()->pluck('digest')->merge(Film::retained())->unique()->values()->all();
        $inventory = array_keys($retained);
        sort($protected, SORT_STRING);
        sort($inventory, SORT_STRING);
        self::assertSame($protected, $inventory);
        foreach (array_diff(array_map('basename', glob(MediaStore::root().'/[a-f0-9][a-f0-9]/*') ?: []), $inventory) as $loose) {
            self::assertSame(0, DB::table('media_files')->where('digest', $loose)->count() + DB::table('media')->where('source_hash', $loose)->count()
                + DB::table('studio_films')->where('id', $loose)->orWhere('files', 'like', "%$loose%")->count(), "$loose is referenced but not backed up");
        }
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

    // The next custodied guest epoch: above every epoch the live history and this host hold.
    private static function nextEpoch(): int
    {
        return 1 + max((int) DB::table('guest_credentials')->max('restore_epoch'),
            (int) DB::table('ops_state')->where('id', 1)->value('guest_epoch_floor'), (int) config('commerce.restore_epoch'));
    }

    // F-01: a backup taken from a copy that was itself restored and resumed carries that copy's
    // completion marker. Restoring it never shows the marker at any point of the load, and a
    // copy whose load stopped part way cannot sign in, enrol, recover or resume.
    #[Group('p5-restore-safety')]
    public function test_an_interrupted_second_generation_restore_never_shows_a_completion_marker_signs_in_or_resumes(): void
    {
        self::assertSame(1, DB::table('passkeys')->count(), 'The owner passkey enrolled by setUp is in the snapshot.');
        DB::table('ops_state')->where('id', 1)->update(['restored_from' => 'first-generation']);
        try {
            $dir = $this->backup();
        } finally {
            DB::table('ops_state')->where('id', 1)->update(['restored_from' => null]);
        }
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ops_state', array_key_first($manifest['tables']), 'Operational state is loaded first.');
        $last = array_key_last(array_filter($manifest['tables'], fn (array $t) => $t['rows'] > 0));
        $epoch = self::nextEpoch();
        $copy = DB::connection('restore');
        $seen = [];
        $observe = function (string $table) use (&$seen, $copy): void {
            $state = $copy->table('ops_state')->first();
            $seen[$table] = [$state === null ? null : [(int) $state->paused, $state->restored_from], $copy->table('passkeys')->count()];
        };
        try {
            Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, $epoch, function (string $table) use ($observe, $last): void {
                $observe($table);
                if ($table === $last) {
                    throw new \RuntimeException('interrupted');
                }
            });
            self::fail('The interruption was ignored.');
        } catch (\RuntimeException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }
        self::assertArrayHasKey('ops_state', $seen);
        self::assertArrayHasKey($last, $seen);
        foreach ($seen as $table => $state) {
            self::assertSame([[1, null], 0], $state, "After $table: paused, no completion marker, no passkey.");
        }
        $state = $copy->table('ops_state')->sole();
        self::assertSame([1, null, $epoch], [(int) $state->paused, $state->restored_from, (int) $state->guest_epoch_floor]);
        self::assertSame(0, $copy->table('sessions')->count());
        self::assertSame((int) DB::table('users')->value('epoch') + 1, (int) $copy->table('users')->value('epoch'));
        self::assertNull($copy->table('first_owner')->value('verifier'));

        $this->onCopy = true;
        $this->refreshApplication();
        try {
            config(['commerce.restore_epoch' => $epoch]);
            $unfinished = 'This restore did not finish. Restore again into an empty database.';
            self::assertTrue(Pause::unfinished());
            self::assertSame(['critical', 'Restore did not finish; restore again into an empty database'],
                array_values(array_intersect_key(array_column(Status::report()['checks'], null, 'name')['restore'], ['state' => 1, 'detail' => 1])));
            $this->artisan('ops:resume')->expectsOutput($unfinished)->assertFailed();
            $this->artisan('owner:access', ['action' => 'recover'])
                ->expectsConfirmation('Owner identity independently verified by the custodian, and full recovery authorized? Every passkey and session will be revoked.', 'yes')
                ->expectsOutput($unfinished)->assertFailed();
            $this->refreshApplication();
            self::assertNull(DB::table('first_owner')->value('verifier'), 'No enrolment grant was issued.');
            $this->denied(503, fn () => (new FirstOwner)->claim(str_repeat('A', 43), 'copy'));
            $this->cookie = '';
            $this->visit('/sign-in')->assertOk();
            $this->visit('/assertion', $this->device->sign($this->challenge()))->assertStatus(503);
            self::assertSame(0, DB::table('passkeys')->count());
            $this->denied(503, fn () => $this->orders->submit($this->web, random_bytes(32), $this->request(), Zone::Inside));
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
        }

        // The same backup restored to the end records its own id, never the inherited one.
        $this->emptyTarget();
        Backup::remove($this->media);
        /** @var array<string,array{mixed,int}> $seen */
        $seen = [];
        $result = Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, $epoch, $observe);
        foreach ($seen as $table => $state) {
            self::assertSame([[1, null], 0], $state, "After $table: paused, no completion marker, no passkey.");
        }
        $state = $copy->table('ops_state')->sole();
        self::assertSame([1, $manifest['id'], $epoch], [(int) $state->paused, $state->restored_from, (int) $state->guest_epoch_floor]);
        self::assertSame($manifest['id'], $result['id']);
        self::assertSame(0, $copy->table('passkeys')->count());
        self::assertSame(1, (int) DB::table('ops_state')->count(), 'The live state row is untouched.');

        // Supervised recovery on the completed, still paused copy: the custodian's grant enrols
        // the verified owner, who signs in, reads Studio and adds the advised backup passkey (an
        // identity change, not a business write), and still cannot write until ops:resume.
        $this->onCopy = true;
        $this->refreshApplication();
        try {
            self::assertFalse(Pause::unfinished());
            $grant = Emergency::recover();
            $this->cookie = '';
            $this->visit('/enrol')->assertOk();
            $options = $this->visit('/enrol/options', json_encode(['grant' => $grant], JSON_THROW_ON_ERROR))->assertOk()->json();
            $owner = new Authenticator;
            $this->visit('/enrol', $owner->register($options))->assertNoContent();
            $this->cookie = '';
            $this->loginWith($owner);
            $spare = new Authenticator;
            $options = $this->visit('/backup/options', '{}')->assertOk()->json();
            $this->visit('/backup', $spare->register($options))->assertNoContent();
            self::assertSame(2, DB::table('passkeys')->where('user_id', 1)->count());
            $this->cookie = '';
            $this->loginWith($spare);
            config(['commerce.restore_epoch' => $epoch]);
            $this->denied(503, fn () => $this->orders->submit($this->web, random_bytes(32), $this->request(), Zone::Inside));
            self::assertTrue(rename($this->media, MediaStore::root()));
            $this->artisan('ops:resume')->expectsConfirmation("Restore of {$manifest['id']} reconciled with the owner and verified?", 'yes')->assertSuccessful();
            self::assertSame(0, (int) DB::table('ops_state')->value('paused'));
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
        }
    }

    // F-02: the media target is compared as a canonical path, so a folder that does not exist
    // yet is still kept apart from the live root through any alias or link, and a genuinely
    // separate clean folder is accepted even when the live root does not exist either.
    #[Group('p5-restore-safety')]
    public function test_the_media_target_is_canonical_separate_and_clean(): void
    {
        $dir = $this->backup();
        $manifest = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
        $epoch = self::nextEpoch();
        $load = fn (string $media, ?\Closure $after = null) => Restore::load($dir, 'restore', $media, $this->keypair, $this->verify, $epoch, $after);
        $live = MediaStore::root();
        self::assertDirectoryExists($live);
        $links = sys_get_temp_dir().'/inverno-links-'.bin2hex(random_bytes(6));
        mkdir("$links/empty", 0700, true);
        symlink($live, "$links/live");
        symlink("$links/empty", "$links/to-empty");
        symlink("$links/absent", "$links/dangling");
        file_put_contents("$links/file", 'x');
        $listing = fn (): array => array_map('basename', glob($live.'/{,.}[!.]*', GLOB_BRACE) ?: []);
        $before = $listing();
        $tables = fn (): int => (int) DB::connection('restore')->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', ['inverno_restore']);
        try {
            foreach (["$live/new", "$live/new/deeper", "$live/../catalogue/new", "$links/live", "$links/live/new", "$links/empty/../live/new",
                "$links/to-empty", "$links/to-empty/", "$links/dangling", "$links/dangling/new", "$links/absent/../new",
                "$links/file", "$links/file/new", dirname($live), dirname($live).'/sibling/../catalogue'] as $unsafe) {
                $this->refused('target', fn () => $load($unsafe));
            }
            self::assertSame($before, $listing(), 'Nothing was created in the live media root.');
            self::assertSame(0, $tables(), 'Refused before the target database was touched.');

            // A genuinely separate folder that does not exist yet, even while the live root does not exist either.
            $storage = storage_path();
            $this->app->useStoragePath($this->storage);
            try {
                self::assertDirectoryDoesNotExist(MediaStore::root());
                self::assertSame(count($manifest['media']), $load($this->media)['media']);
            } finally {
                $this->app->useStoragePath($storage);
            }
            self::assertCount(count($manifest['media']), glob($this->media.'/*/*') ?: []);
            $this->emptyTarget();
            // An existing empty folder, named by its own path.
            self::assertSame(count($manifest['media']), $load("$links/empty")['media']);
            $this->emptyTarget();
        } finally {
            foreach (['live', 'to-empty', 'dangling'] as $link) {
                @unlink("$links/$link");
            }
            Backup::remove($links);
        }
        self::assertDirectoryExists($live);
        self::assertSame($before, $listing());
    }

    // F-05: the final name of the first object is taken while the rows load. That object is
    // refused as a target failure, its file is closed exactly once, and no partial file remains.
    #[Group('p5-restore-safety')]
    public function test_an_object_the_restore_refuses_is_closed_once_and_leaves_no_partial_file(): void
    {
        // B2 note 3: at least one object of its own, so the group needs no earlier history.
        $this->film(self::container());
        $dir = $this->backup();
        $first = json_decode((string) file_get_contents("$dir/manifest.json"), true, flags: JSON_THROW_ON_ERROR)['media'][0]['digest'];
        $taken = $this->media.'/'.substr($first, 0, 2).'/'.$first;
        try {
            Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, self::nextEpoch(), function () use ($taken): void {
                if (! is_dir($taken)) {
                    mkdir($taken, 0700, true);
                }
            });
            self::fail('A taken object name was ignored.');
        } catch (BackupFailure $e) {
            self::assertSame('target', $e->reason);
        }
        self::assertDirectoryExists($taken);
        self::assertSame([], glob($this->media.'/*/*.part') ?: [], 'No partial file remains.');
        self::assertNull(DB::connection('restore')->table('ops_state')->value('restored_from'), 'The refused restore never completed.');
    }

    // F-06: no operational state row reads as no floor, never as floor 0. Guest epochs, sign-in
    // and resume all fail closed, as for any restore that stopped part way.
    #[Group('p5-restore-safety')]
    public function test_a_missing_operational_state_row_fails_closed(): void
    {
        config(['commerce.restore_epoch' => 1]);
        self::assertSame(1, GuestAccess::restoreEpoch(), 'Control: the row is present.');
        $row = (array) DB::table('ops_state')->sole();
        DB::table('ops_state')->delete();
        try {
            $this->denied(503, fn () => GuestAccess::restoreEpoch());
            self::assertTrue(Pause::active() && Pause::unfinished());
            $this->artisan('ops:resume')->expectsOutput('This restore did not finish. Restore again into an empty database.')->assertFailed();
            $this->cookie = '';
            $this->visit('/sign-in')->assertOk();
            $this->visit('/assertion', $this->device->sign($this->challenge()))->assertStatus(503);
        } finally {
            DB::table('ops_state')->insert($row);
        }
        $this->cookie = '';
        $this->loginWith($this->device);
    }

    // F-04: a filesystem may return fewer bytes than asked. The backup accumulates exact chunks,
    // so what it publishes restores; a stream that ends early stops the backup instead.
    #[Group('p5-restore-safety')]
    public function test_short_media_reads_are_accumulated_into_exact_chunks(): void
    {
        // B2 note 3: the test makes its own multi-chunk original rather than relying on the
        // 32 MiB film an earlier p5-recovery run leaves behind, so the group runs on its own.
        $largest = $this->film(self::container(2 * Backup::CHUNK + 4321));
        self::assertSame(2 * Backup::CHUNK + 4321, (int) DB::table('studio_films')->where('id', $largest)->value('bytes'));
        $storage = storage_path();
        ShortReads::reset();
        stream_wrapper_register(ShortReads::SCHEME, ShortReads::class);
        $this->app->useStoragePath(ShortReads::SCHEME.'://'.$storage);
        try {
            $handle = fopen(MediaStore::path($largest), 'rb');
            self::assertIsResource($handle);
            self::assertSame(ShortReads::MOST, strlen((string) fread($handle, Backup::CHUNK)), 'Control: one read returns less than asked.');
            fclose($handle);
            $dir = $this->backup();
        } finally {
            $this->app->useStoragePath($storage);
            stream_wrapper_unregister(ShortReads::SCHEME);
        }
        $manifest = Restore::verify($dir, $this->keypair, $this->verify)['manifest'];
        self::assertContains($largest, array_column($manifest['media'], 'digest'));

        $short = fopen('php://memory', 'w+b');
        self::assertIsResource($short);
        fwrite($short, 'abc');
        rewind($short);
        $this->refused('media', fn () => Backup::chunk($short, 4));
        rewind($short);
        self::assertSame('abc', Backup::chunk($short, 3));
        fclose($short);
    }

    // B2 minor 1: an enrolment grant is never issued on a copy whose restore stopped part way,
    // neither with no state row nor after first_owner loaded but before users. Legitimate first
    // enrolment is unchanged, and supervised recovery stays covered by the F-01 test above.
    #[Group('p5-restore-safety')]
    public function test_a_first_owner_grant_is_never_issued_on_an_unfinished_restore(): void
    {
        $unfinished = 'This restore did not finish. Restore again into an empty database.';
        $refusedIssue = function () use ($unfinished): void {
            try {
                (new FirstOwner)->issue();
                self::fail('A grant was issued on an unfinished restore.');
            } catch (\RuntimeException $e) {
                self::assertSame($unfinished, $e->getMessage());
            }
        };
        $dir = $this->backup();
        $copy = DB::connection('restore');
        try {
            Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, self::nextEpoch(), function (string $table): void {
                if ($table === 'first_owner') {
                    throw new \RuntimeException('interrupted');
                }
            });
            self::fail('The interruption was ignored.');
        } catch (\RuntimeException $e) {
            self::assertSame('interrupted', $e->getMessage());
        }
        self::assertSame(1, $copy->table('first_owner')->count(), 'first_owner was loaded.');
        self::assertSame(0, $copy->table('users')->count(), 'users was not loaded yet.');
        $this->onCopy = true;
        $this->refreshApplication();
        try {
            self::assertTrue(Pause::unfinished());
            $refusedIssue();
            $this->artisan('studio:enrol')->expectsConfirmation('Owner identity independently verified and first enrolment authorized?', 'yes')
                ->expectsOutput($unfinished)->assertFailed();
            $this->refreshApplication();
            self::assertSame([null, null, 0], array_values((array) DB::table('first_owner')->sole(['verifier', 'binding', 'expires'])), 'No grant was stored.');
            self::assertSame([0, 0], [DB::table('users')->count(), DB::table('passkeys')->count()]);
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
        }

        // The live database with no state row at all, and no owner: still refused.
        $state = (array) DB::table('ops_state')->sole();
        DB::table('passkeys')->delete();
        DB::table('users')->delete();
        DB::table('ops_state')->delete();
        try {
            $refusedIssue();
            $this->artisan('studio:enrol')->expectsConfirmation('Owner identity independently verified and first enrolment authorized?', 'yes')
                ->expectsOutput($unfinished)->assertFailed();
            self::assertNull(DB::table('first_owner')->value('verifier'));
        } finally {
            DB::table('ops_state')->insert($state);
        }
        // Control: the same empty owner table with the state row back is a genuine first enrolment.
        $this->artisan('studio:enrol')->expectsConfirmation('Owner identity independently verified and first enrolment authorized?', 'yes')->assertSuccessful();
        self::assertIsString(DB::table('first_owner')->value('verifier'));
        DB::table('first_owner')->update(['verifier' => null, 'binding' => null, 'expires' => 0]);
    }

    // B2 minor 2: the archive reader accumulates exact reads of the stream header, every length
    // prefix and every sealed frame, so genuine short reads restore; early end of file, invalid
    // lengths, tampering, trailing bytes and a wrong key all still fail closed.
    #[Group('p5-restore-safety')]
    public function test_archive_reads_accumulate_short_reads_and_fail_closed_on_damage(): void
    {
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $messages = ['', 'a', random_bytes(3000), random_bytes(70000), random_bytes(Backup::CHUNK)];
        $path = $this->root.'/archive.bin';
        $archive = Archive::create($path, $key);
        foreach ($messages as $message) {
            $archive->push($message);
        }
        $archive->close();
        $bytes = (string) file_get_contents($path);
        $read = fn (string $file, string $with = '') => iterator_to_array(Archive::read($file, $with === '' ? $key : $with), false);
        self::assertSame($messages, $read($path), 'Control: a plain read.');

        ShortReads::reset();
        ShortReads::$most = 7;
        stream_wrapper_register(ShortReads::SCHEME, ShortReads::class);
        try {
            $short = ShortReads::SCHEME.'://'.$path;
            $probe = fopen($short, 'rb');
            self::assertIsResource($probe);
            self::assertSame(7, strlen((string) fread($probe, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES)), 'Control: the header read alone returns less than asked.');
            fclose($probe);
            try {
                $got = $read($short);
            } catch (BackupFailure $e) {
                self::fail('A short read was taken as damage: '.$e->reason);
            }
            self::assertSame($messages, $got, 'Short reads of header, prefixes and frames restore exactly.');

            $variant = function (string $name, string $content): string {
                file_put_contents($this->root.'/'.$name, $content);

                return ShortReads::SCHEME.'://'.$this->root.'/'.$name;
            };
            $header = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
            $first = $header + 4 + unpack('N', substr($bytes, $header, 4))[1];
            $final = strlen($bytes) - 4 - SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
            foreach (['empty' => 0, 'header' => 10, 'header end' => $header, 'prefix' => $header + 2, 'frame' => $header + 9,
                'second prefix' => $first + 3, 'before final' => $final, 'last byte' => strlen($bytes) - 1] as $at => $cut) {
                $this->refused('truncated', fn () => $read($variant('cut.bin', substr($bytes, 0, $cut))));
                self::assertNotSame('', $at);
            }
            foreach ([0, 32 * 1024 * 1024 + 1, 0xFFFFFFFF] as $size) {
                $this->refused('truncated', fn () => $read($variant('length.bin', substr_replace($bytes, pack('N', $size), $header, 4))));
            }
            $flipped = $bytes;
            $flipped[$header + 10] = chr(ord($flipped[$header + 10]) ^ 1);
            $this->refused('corrupt', fn () => $read($variant('flipped.bin', $flipped)));
            $this->refused('corrupt', fn () => $read($variant('trailing.bin', $bytes.'x')));
            $this->refused('corrupt', fn () => $read($short, sodium_crypto_secretstream_xchacha20poly1305_keygen()));
            $this->refused('missing', fn () => $read($this->root.'/absent.bin'));
        } finally {
            stream_wrapper_unregister(ShortReads::SCHEME);
            ShortReads::reset();
        }
    }

    // B2 minor 3: an archive handle is released exactly once on a failed write and on a failed
    // close, before the partial folder goes, and the backup keeps the original failure.
    #[Group('p5-restore-safety')]
    public function test_archive_handles_are_released_once_and_the_original_failure_is_kept(): void
    {
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $open = fn (string $under): array => array_values(array_filter(array_map(
            fn ($stream) => (string) (stream_get_meta_data($stream)['uri'] ?? ''), get_resources('stream')), fn (string $uri) => str_contains($uri, $under)));
        ShortReads::reset();
        stream_wrapper_register(ShortReads::SCHEME, ShortReads::class);
        try {
            // A disk that fills part way through a frame.
            ShortReads::$writable = 100;
            $archive = Archive::create(ShortReads::SCHEME.'://'.$this->storage.'/full.bin', $key);
            $this->refused('disk', fn () => $archive->push(random_bytes(500)));
            self::assertSame(0, ShortReads::$closes, 'Control: the failed write left the handle open.');
            $archive->discard();
            $archive->discard();
            self::assertSame(1, ShortReads::$closes, 'Released exactly once.');
            // A close whose sync fails: still released once, and reported as a disk failure.
            ShortReads::reset();
            $archive = Archive::create(ShortReads::SCHEME.'://'.$this->storage.'/sync.bin', $key);
            $archive->push('message');
            $this->refused('disk', fn () => $archive->close());
            $archive->discard();
            self::assertSame(1, ShortReads::$closes, 'Released exactly once by the failed close.');
            self::assertSame([], $open($this->storage));
        } finally {
            stream_wrapper_unregister(ShortReads::SCHEME);
            ShortReads::reset();
        }

        // In a backup: each failure part way through an archive records its own code and leaves
        // no open handle, no partial folder and no published backup.
        $failed = function (string $reason) use ($open): void {
            try {
                Backup::run();
                self::fail("Expected $reason");
            } catch (BackupFailure $e) {
                self::assertSame($reason, $e->reason);
                // Checked while the failure is still held: its trace keeps the archive object
                // alive (zend.exception_ignore_args is off here), so only an explicit release
                // before cleanup leaves no open handle at this point.
                self::assertSame('0', ini_get('zend.exception_ignore_args'), 'Control: traces keep their arguments.');
                self::assertSame([], $open($this->root), 'An archive handle is still open.');
            }
            self::assertSame([], Backup::entries($this->root), 'No partial folder or published backup remains.');
            self::assertSame(['failed', $reason], array_values((array) DB::table('ops_backups')->orderByDesc('started_at')->first(['state', 'code'])));
            self::assertSame($reason, DB::table('ops_heartbeats')->where('name', 'backup')->value('code'));
        };
        // media.bin: an object damaged on disk is found only after its chunks are written.
        $film = $this->film(self::container(Backup::CHUNK + 99));
        $file = MediaStore::path($film);
        $original = (string) file_get_contents($file);
        file_put_contents($file, substr_replace($original, ~$original[Backup::CHUNK + 5], Backup::CHUNK + 5, 1));
        try {
            $failed('media');
        } finally {
            file_put_contents($file, $original);
        }
        // database.bin: a malformed film entry is found after every row is written. Ready films
        // are immutable, so the entry goes into a disposable restored copy and is backed up there.
        $dir = $this->backup();
        Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, self::nextEpoch());
        Backup::remove($dir);
        $this->onCopy = true;
        $this->refreshApplication();
        try {
            // Operations refuse a paused copy; this disposable copy is opened for the fixture only.
            DB::table('ops_state')->update(['paused' => 0]);
            $this->malformedFilm('["not an object"]');
            $failed('media');
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
            $this->emptyTarget();
        }
        // Control: on the live history, with every object intact, the backup succeeds.
        Backup::remove($this->backup());
    }

    // B2 minor 4: a restore target is enumerated completely ("..x" and hidden names count as
    // entries), an empty name or ".." step is refused, and a trailing "/" or "/." cannot hide
    // a link. Cleanup removes links themselves, never what they point at, and an empty path
    // removes nothing. The live media root, unrelated files and linked folders stay untouched.
    #[Group('p5-restore-safety')]
    public function test_restore_targets_and_cleanup_enumerate_every_entry_and_never_follow_links(): void
    {
        $dir = $this->backup();
        $epoch = self::nextEpoch();
        $load = fn (string $media) => Restore::load($dir, 'restore', $media, $this->keypair, $this->verify, $epoch);
        $live = MediaStore::root();
        if (! is_dir($live)) {
            mkdir($live, 0700, true);
        }
        $links = sys_get_temp_dir().'/inverno-b2-links-'.bin2hex(random_bytes(6));
        $outside = sys_get_temp_dir().'/inverno-b2-outside-'.bin2hex(random_bytes(6));
        mkdir("$links/empty", 0700, true);
        mkdir("$outside/kept", 0700, true);
        file_put_contents("$outside/kept/file", 'unrelated');
        symlink("$links/empty", "$links/to-empty");
        symlink($outside, "$links/to-outside");
        foreach (['..x', '.hidden', '...'] as $name) {
            mkdir("$links/with-$name", 0700);
            touch("$links/with-$name/$name");
        }
        $tree = function (string $root): array {
            $seen = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $path => $info) {
                $seen[] = substr((string) $path, strlen($root)).($info->isLink() ? ' link' : '');
            }
            sort($seen);

            return $seen;
        };
        $liveBefore = $tree($live);
        $outsideBefore = $tree($outside);
        $tables = fn (): int => (int) DB::connection('restore')->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', ['inverno_restore']);
        try {
            self::assertSame(['..x'], Backup::entries("$links/with-..x"), 'Control: scandir sees the name a glob pattern misses.');
            self::assertSame([], glob("$links/with-..x/{,.}[!.]*", GLOB_BRACE) ?: [], 'Control: the previous glob pattern misses "..x".');
            foreach (['', ' ', '/', '.', './', "$links/with-..x", "$links/with-.hidden", "$links/with-...", "$links/to-empty/.", "$links/to-empty/./",
                "$links/to-empty//", "$links/to-empty/./.", "$links/empty/..", "$links/empty/../empty", "$live/.", "$live//", "$live/./new/.."] as $unsafe) {
                $this->refused('target', fn () => $load($unsafe));
            }
            self::assertSame(0, $tables(), 'Refused before the target database was touched.');
            // The same folder named directly, with a trailing separator, is accepted.
            self::assertSame(count(json_decode((string) file_get_contents("$dir/manifest.json"), true)['media']), $load("$links/empty/")['media']);
            $this->emptyTarget();

            // Cleanup: hidden and "..x" names go, links go without being followed, an empty path does nothing.
            $partial = "$links/partial";
            mkdir("$partial/nested", 0700, true);
            foreach (['..x', '.hidden', 'nested/..y', 'file'] as $name) {
                file_put_contents("$partial/$name", 'x');
            }
            symlink($outside, "$partial/to-outside");
            symlink("$outside/kept", "$partial/nested/to-kept");
            symlink("$outside/kept/file", "$partial/to-file");
            Backup::remove("$partial/");
            self::assertFileDoesNotExist($partial);
            Backup::remove("$links/to-outside");
            self::assertFalse(is_link("$links/to-outside"), 'A link root is removed itself.');
            $cwd = (string) getcwd();
            $listing = scandir($cwd);
            Backup::remove('');
            self::assertSame($listing, scandir($cwd), 'An empty path removes nothing.');
        } finally {
            Backup::remove($links);
        }
        self::assertFileDoesNotExist($links);
        self::assertSame($outsideBefore, $tree($outside), 'Linked folders and unrelated files are untouched.');
        self::assertSame($liveBefore, $tree($live), 'The live media root is untouched.');
        Backup::remove($outside);
        Backup::remove($dir);
    }

    // A ready film row with the given files JSON and a real original, inserted directly: the
    // studio never writes such an entry, so only damage or a defect could leave one behind.
    private function malformedFilm(string $files, ?string $id = null): string
    {
        $id ??= MediaStore::exclusive(fn () => MediaStore::put(random_bytes(64)));
        (new Operation)->run('owner:1', 'catalogue.film', random_bytes(32), $id, function (string $op) use ($id, $files): string {
            DB::table('studio_films')->insert(['id' => $id, 'operation_id' => $op, 'epoch' => (int) DB::table('users')->value('epoch'),
                'bytes' => 64, 'status' => 'ready', 'updated_at' => now(), 'files' => $files]);

            return $id;
        });

        return $id;
    }

    // P5B B2 media boundary: one byte over the film limit is refused before anything is stored.
    // In its own process, under the pinned 128M limit. P6 m-05: in the p6-restore-safety process, after
    // the single process reached 121 MB alone with this 32 MiB body last.
    #[Group('p6-restore-safety')]
    public function test_a_film_one_byte_over_the_limit_is_refused_and_stores_nothing(): void
    {
        $films = DB::table('studio_films')->count();
        $operations = DB::table('operations')->count();
        $root = MediaStore::root();
        $files = fn (): array => is_dir($root) ? array_values(array_diff(scandir($root) ?: [], ['.', '..'])) : [];
        $before = $files();
        $over = self::container(Film::MAX + 1);
        $digest = hash('sha256', $over);
        $status = $this->upload($over)->getStatusCode();
        // Release the body and the request that copied it before the control allocates its own.
        unset($over);
        $this->refreshApplication();
        gc_collect_cycles();
        self::assertSame(413, $status, 'Expected response status code [413] for one byte over the limit.');
        self::assertSame($films, DB::table('studio_films')->count());
        self::assertSame($operations, DB::table('operations')->count());
        self::assertSame($before, $files());
        self::assertFileDoesNotExist(MediaStore::path($digest));
        // The control, exactly the limit accepted, is the largest film of the timed restore test above.
        // Repeating it here would hold two 32 MiB bodies at once against the pinned 128M limit.
    }

    // B2 note 1: malformed scalar entries in retained film metadata are a media failure for the
    // backup inventory and an explicit damaged-media result from the media audit, never an
    // incidental TypeError or an unexplained exception. Ready films are immutable, so each case
    // runs on a disposable restored copy whose film delete guard alone is dropped between cases.
    // P6 m-05: moved to the p6-restore-safety process, so neither restore-safety process nears the
    // pinned 128M limit (the single process peaked at 124.5 MB alone and exceeded it after the full suite).
    #[Group('p6-restore-safety')]
    public function test_malformed_film_metadata_is_an_explicit_media_failure(): void
    {
        $dir = $this->backup();
        Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, self::nextEpoch());
        $this->onCopy = true;
        $this->refreshApplication();
        try {
            self::assertTrue(rename($this->media, MediaStore::root()));
            $this->artisan('catalogue:media-audit')->assertSuccessful();
            DB::unprepared('DROP TRIGGER studio_films_DELETE');
            // Operations refuse a paused copy; this disposable copy is opened for the fixture only.
            DB::table('ops_state')->update(['paused' => 0]);
            $digest = hash('sha256', 'absent');
            $original = MediaStore::exclusive(fn () => MediaStore::put(random_bytes(64)));
            foreach (['5', '"x"', 'true', 'null', '[5]', '["x"]', '[null]', '{"480":"x"}', '{"480":7}', '{"480":[]}', '{"480":true}',
                '{"480":{"digest":5,"length":1}}', '{"480":{"digest":"'.$digest.'","length":"x"}}', '{"480":{"digest":"'.$digest.'","length":0}}',
                '{"480":{"digest":"'.$digest.'","length":[1]}}', '{"480":{"digest":["x"],"length":1}}', '{"480":{"length":1}}'] as $files) {
                $this->malformedFilm($files, $original);
                try {
                    $this->refused('media', fn () => Backup::inventory(DB::connection()));
                    $this->artisan('catalogue:media-audit')
                        ->expectsOutput('Missing or damaged catalogue objects. Stop publication and restore the verified backup.')->assertFailed();
                } finally {
                    DB::table('studio_films')->where('id', $original)->delete();
                }
            }
            $this->artisan('catalogue:media-audit')->assertSuccessful();
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
            $this->emptyTarget();
        }
    }

    // P6 m-02: JSON that the decoder refuses (an unpaired surrogate) is damaged media too, never an
    // unhandled JsonException. MariaDB's json_valid CHECK already refuses it, so on a disposable
    // restored copy only the CHECK is dropped, to reach the audit's own handling of film and format
    // entries. P6 m-05: in the p6-restore-safety process, under the same pinned 128M limit.
    #[Group('p6-restore-safety')]
    public function test_json_the_decoder_refuses_is_an_explicit_media_failure(): void
    {
        $dir = $this->backup();
        Restore::load($dir, 'restore', $this->media, $this->keypair, $this->verify, self::nextEpoch());
        $this->onCopy = true;
        $this->refreshApplication();
        try {
            self::assertTrue(rename($this->media, MediaStore::root()));
            $this->artisan('catalogue:media-audit')->assertSuccessful();
            DB::unprepared('DROP TRIGGER studio_films_DELETE');
            // Operations refuse a paused copy; this disposable copy is opened for the fixture only.
            DB::table('ops_state')->update(['paused' => 0]);
            $original = MediaStore::exclusive(fn () => MediaStore::put(random_bytes(64)));
            $damaged = fn () => $this->artisan('catalogue:media-audit')
                ->expectsOutput('Missing or damaged catalogue objects. Stop publication and restore the verified backup.')->assertFailed();
            DB::statement('ALTER TABLE studio_films MODIFY files LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL');
            $this->malformedFilm('{"480":"\ud800"}', $original);
            try {
                $this->refused('media', fn () => Backup::inventory(DB::connection()));
                $damaged();
            } finally {
                DB::table('studio_films')->where('id', $original)->delete();
            }
            // An image asset whose original is intact but whose format list the decoder refuses.
            DB::statement('ALTER TABLE media MODIFY formats LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
            $photo = MediaStore::exclusive(fn () => MediaStore::put(random_bytes(64)));
            DB::table('media')->insert(['id' => $photo, 'source_hash' => $photo, 'provenance' => 'fixture', 'rights' => 'confirmed',
                'bytes' => 64, 'formats' => '["\ud800"]']);
            DB::table('media_files')->insert(['media_id' => $photo, 'file' => 'original', 'digest' => $photo, 'length' => 64]);
            try {
                $damaged();
            } finally {
                DB::table('media_files')->where('media_id', $photo)->delete();
                DB::table('media')->where('id', $photo)->delete();
            }
            $this->artisan('catalogue:media-audit')->assertSuccessful();
        } finally {
            $this->onCopy = false;
            $this->refreshApplication();
            $this->emptyTarget();
        }
    }

    // P6 m-02: a stream header that cannot be written. create() is the only holder of the handle at
    // that point, so it releases the handle itself, exactly once, and keeps the original failure.
    #[Group('p6-restore-safety')]
    public function test_an_archive_whose_header_cannot_be_written_is_released_once(): void
    {
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        ShortReads::reset();
        stream_wrapper_register(ShortReads::SCHEME, ShortReads::class);
        try {
            ShortReads::$writable = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES - 1;
            $this->refused('disk', fn () => Archive::create(ShortReads::SCHEME.'://'.$this->storage.'/header.bin', $key));
            self::assertSame(1, ShortReads::$closes, 'Released exactly once.');
            // Control: with room for the header the same archive opens, and nothing is released yet.
            ShortReads::reset();
            $archive = Archive::create(ShortReads::SCHEME.'://'.$this->storage.'/room.bin', $key);
            self::assertSame(0, ShortReads::$closes);
            $archive->discard();
            self::assertSame(1, ShortReads::$closes);
        } finally {
            stream_wrapper_unregister(ShortReads::SCHEME);
            ShortReads::reset();
        }
    }

    // P6 m-02: the consistent snapshot fails to start after database.bin is open. The archive is
    // released before the partial folder goes, the backup records its own failure, and the next
    // backup succeeds.
    #[Group('p6-restore-safety')]
    public function test_a_snapshot_that_fails_to_start_releases_the_archive_and_records_the_failure(): void
    {
        $refuse = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$refuse): void {
            if ($refuse && str_starts_with($query, 'START TRANSACTION WITH CONSISTENT SNAPSHOT')) {
                $refuse = false;
                throw new \RuntimeException('Synthetic refusal of the snapshot.');
            }
        });
        $open = fn (): array => array_values(array_filter(array_map(
            fn ($stream) => (string) (stream_get_meta_data($stream)['uri'] ?? ''), get_resources('stream')), fn (string $uri) => str_contains($uri, $this->root)));
        try {
            Backup::run();
            self::fail('Expected error');
        } catch (BackupFailure $e) {
            self::assertSame('error', $e->reason);
            self::assertSame([], $open(), 'An archive handle is still open.');
        }
        self::assertFalse($refuse, 'Control: the snapshot was refused.');
        self::assertSame([], Backup::entries($this->root), 'No partial folder or published backup remains.');
        self::assertSame(['failed', 'error'], array_values((array) DB::table('ops_backups')->orderByDesc('started_at')->first(['state', 'code'])));
        self::assertSame('error', DB::table('ops_heartbeats')->where('name', 'backup')->value('code'));
        self::assertSame(0, (int) DB::scalar('SELECT @@in_transaction'), 'No snapshot transaction is left open.');
        $this->backup();
    }
}
