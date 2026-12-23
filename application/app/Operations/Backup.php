<?php

declare(strict_types=1);

namespace App\Operations;

use App\Catalogue\MediaStore;
use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

// Encrypted, signed copy of one consistent MySQL snapshot (schema, triggers, rows)
// plus every referenced private media object. The server holds only the public
// encryption key; the matching secret key stays offline with the custodian.
// A backup becomes visible only through one atomic rename after read-back checks.
final class Backup
{
    // Transient rows are never copied. Their tables are recreated empty.
    public const TRANSIENT = ['sessions', 'cache', 'cache_locks'];

    // Format 2 streams each media object as a header message then fixed-size chunks.
    public const FORMAT = 2;

    public const CHUNK = 1048576;

    // Longer than any expected run, short enough that a killed run is replaced the same day.
    public const LEASE = 7200;

    private const BATCH = 200;

    /** @return array{id:string, bytes:int, tables:int, rows:int, media:int} */
    public static function run(?Closure $beforePublish = null): array
    {
        $config = self::config();
        try {
            $lock = self::lease();
        } catch (BackupFailure $e) {
            Heartbeat::failed('backup', $e->reason);
            throw $e;
        }
        $id = null;
        $partial = null;
        try {
            $now = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $last = DB::table('ops_backups')->max('started_at');
            if ($last !== null && $now < $last) {
                throw new BackupFailure('clock');
            }
            $id = substr(preg_replace('/\D/', '', $now) ?? '', 0, 14).'-'.bin2hex(random_bytes(4));
            // This run holds the lease, so whatever an earlier run left open was interrupted.
            DB::table('ops_backups')->where('state', 'running')->update(['state' => 'failed', 'code' => 'interrupted', 'finished_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            foreach (is_dir($config['path']) ? self::entries($config['path']) : [] as $name) {
                if (str_starts_with($name, '.partial-')) {
                    self::remove($config['path'].'/'.$name);
                }
            }
            DB::table('ops_backups')->insert(['id' => $id, 'state' => 'running', 'started_at' => $now]);
            if (! is_dir($config['path']) || ! is_writable($config['path'])
                || (disk_free_space($config['path']) ?: 0) < $config['min_free_mb'] * 1048576) {
                throw new BackupFailure('disk');
            }
            $partial = $config['path'].'/.partial-'.$id;
            if (! @mkdir($partial, 0700)) {
                throw new BackupFailure('disk');
            }
            $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
            [$snapshot, $tables, $media, $migrations, $database] = self::database($partial.'/database.bin', $key);
            $objects = self::media($partial.'/media.bin', $key, $media);
            $manifest = json_encode([
                'format' => self::FORMAT, 'id' => $id, 'snapshot_at' => $snapshot, 'release' => (string) config('operations.release'),
                'migrations' => $migrations, 'tables' => $tables, 'media' => $media,
                'parts' => ['database.bin' => $database, 'media.bin' => $objects],
                'sealed_key' => base64_encode(sodium_crypto_box_seal($key, $config['public'])),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            sodium_memzero($key);
            self::file($partial.'/manifest.json', $manifest);
            self::file($partial.'/manifest.sig', sodium_crypto_sign_detached($manifest, $config['signing']));
            foreach (['database.bin' => $database, 'media.bin' => $objects] as $part => $expected) {
                if (hash_file('sha256', "$partial/$part") !== $expected['sha256']) {
                    throw new BackupFailure('disk');
                }
            }
            if ($beforePublish !== null) {
                $beforePublish();
            }
            self::held($lock);
            if (! @rename($partial, $config['path'].'/'.$id)) {
                throw new BackupFailure('disk');
            }
            $partial = null;
            $bytes = $database['bytes'] + $objects['bytes'] + strlen($manifest);
            // A replacement run marks this one interrupted first; it is then never recorded as verified.
            if (DB::table('ops_backups')->where('id', $id)->where('state', 'running')->update(['state' => 'verified',
                'snapshot_at' => $snapshot, 'bytes' => $bytes, 'finished_at' => DB::raw('UTC_TIMESTAMP(6)')]) !== 1) {
                self::remove($config['path'].'/'.$id);
                throw new BackupFailure('lease');
            }
            Heartbeat::ok('backup');

            return ['id' => $id, 'bytes' => $bytes, 'tables' => count($tables),
                'rows' => array_sum(array_column($tables, 'rows')), 'media' => count($media)];
        } catch (Throwable $e) {
            $code = $e instanceof BackupFailure ? $e->reason : 'error';
            if ($partial !== null) {
                self::remove($partial);
            }
            if ($id !== null) {
                DB::table('ops_backups')->where('id', $id)->update(['state' => 'failed', 'code' => $code, 'finished_at' => DB::raw('UTC_TIMESTAMP(6)')]);
            }
            Heartbeat::failed('backup', $code);
            throw $e instanceof BackupFailure ? $e : new BackupFailure('error');
        } finally {
            $lock->release();
        }
    }

    // A run that may have been replaced must not publish, confirm a copy or delete: it holds a lease
    // with an expiry, and asks again just before each of those.
    public static function lease(string $name = 'ops:backup'): Lock
    {
        $lock = Cache::lock($name, self::LEASE);
        if (! $lock instanceof Lock || ! $lock->get()) {
            throw new BackupFailure('overlap');
        }

        return $lock;
    }

    public static function held(Lock $lock): void
    {
        if (! $lock->isOwnedByCurrentProcess()) {
            throw new BackupFailure('lease');
        }
    }

    /** @return array{path:string, public:string, signing:string, min_free_mb:int} */
    public static function config(): array
    {
        $path = config('operations.backup.path');
        $min = config('operations.backup.min_free_mb');
        try {
            return ['path' => is_string($path) && $path !== '' ? rtrim($path, '/') : throw new BackupFailure('config'),
                'public' => Archive::key(config('operations.backup.public_key'), SODIUM_CRYPTO_BOX_PUBLICKEYBYTES, 'BACKUP_PUBLIC_KEY'),
                'signing' => Archive::key(config('operations.backup.signing_key'), SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, 'BACKUP_SIGNING_KEY'),
                'min_free_mb' => is_int($min) && $min >= 0 ? $min : throw new BackupFailure('config')];
        } catch (\RuntimeException) {
            throw new BackupFailure('config');
        }
    }

    /**
     * One REPEATABLE READ snapshot: schema, triggers and rows are read at one point in time.
     *
     * @return array{string, array<string,array{rows:int,sha256:string}>, list<array{digest:string,bytes:int}>, list<string>, array{sha256:string,bytes:int}}
     */
    private static function database(string $path, string $key): array
    {
        $other = DB::scalar('SELECT (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE())
            + (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE())
            + (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE())');
        if ((int) $other !== 0) {
            throw new BackupFailure('schema');
        }
        if (! self::triggerGranted()) {
            throw new BackupFailure('grants');
        }
        $archive = Archive::create($path, $key);
        try {
            // Inside the try: a snapshot that fails to start still releases the archive first.
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        } catch (Throwable $e) {
            $archive->discard();
            throw $e;
        }
        try {
            $snapshot = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $names = array_column(DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME = 'ops_state' DESC, TABLE_NAME"), 'name');
            $schema = ['tables' => [], 'triggers' => []];
            foreach ($names as $name) {
                $columns = array_column(DB::select("SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND GENERATION_EXPRESSION = '' ORDER BY ORDINAL_POSITION", [$name]), 'name');
                $schema['tables'][] = ['name' => $name, 'columns' => $columns,
                    'ddl' => (array) DB::selectOne("SHOW CREATE TABLE `$name`")];
            }
            foreach (array_column(DB::select('SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME'), 'name') as $trigger) {
                $ddl = (array) DB::selectOne("SHOW CREATE TRIGGER `$trigger`");
                $schema['triggers'][] = ['name' => $trigger,
                    'ddl' => preg_replace('/\ACREATE\s+DEFINER=`[^`]*`@`[^`]*`\s+/i', 'CREATE ', $ddl['SQL Original Statement'])];
            }
            foreach ($schema['tables'] as &$table) {
                $table['ddl'] = $table['ddl']['Create Table'];
            }
            unset($table);
            $archive->push(json_encode(['schema' => $schema], JSON_THROW_ON_ERROR));
            $tables = [];
            foreach ($schema['tables'] as $table) {
                $tables[$table['name']] = self::rows($archive, $table['name'], $table['columns']);
            }
            $media = self::inventory(DB::connection());
            $migrations = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
            $archive->close();
        } catch (Throwable $e) {
            // Released once before the partial folder is removed; the original failure is kept.
            $archive->discard();
            throw $e;
        } finally {
            DB::unprepared('ROLLBACK');
        }

        return [$snapshot, $tables, $media, $migrations, ['sha256' => $archive->sha256(), 'bytes' => $archive->bytes()]];
    }

    // information_schema.TRIGGERS silently omits triggers the user lacks TRIGGER on, so a
    // restricted user would publish a copy without its immutability guards. The backup refuses
    // instead, and the host probe (ops:probe) reports the same check.
    public static function triggerGranted(): bool
    {
        $grantee = preg_replace('/\A(.*)@([^@]*)\z/', "'$1'@'$2'", (string) DB::scalar('SELECT CURRENT_USER()'));

        return (int) DB::scalar("SELECT (SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = ? AND PRIVILEGE_TYPE = 'TRIGGER')
            + (SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = ? AND DATABASE() LIKE TABLE_SCHEMA AND PRIVILEGE_TYPE = 'TRIGGER')",
            [$grantee, $grantee]) !== 0;
    }

    /**
     * Every private object the database retains: photo files, each film original in any
     * state, and the derivatives of ready films. One digest always has one length.
     *
     * @return list<array{digest:string,bytes:int}>
     */
    public static function inventory(Connection $db): array
    {
        $objects = [];
        $add = function (mixed $digest, mixed $bytes) use (&$objects): void {
            if (! is_string($digest) || ! preg_match('/\A[a-f0-9]{64}\z/', $digest) || ! is_numeric($bytes) || (int) $bytes < 1
                || (isset($objects[$digest]) && $objects[$digest] !== (int) $bytes)) {
                throw new BackupFailure('media');
            }
            $objects[$digest] = (int) $bytes;
        };
        // Every row: a malformed one stops the backup rather than being skipped.
        foreach ($db->table('media_files')->get(['digest', 'length']) as $file) {
            $add($file->digest, $file->length);
        }
        foreach ($db->table('studio_films')->get(['id', 'bytes', 'files']) as $film) {
            $add($film->id, $film->bytes);
            $files = $film->files === null ? [] : json_decode((string) $film->files, true);
            if (! is_array($files)) {
                throw new BackupFailure('media');
            }
            foreach ($files as $file) {
                $add($file['digest'] ?? null, $file['length'] ?? null);
            }
        }
        ksort($objects, SORT_STRING);
        $list = [];
        foreach ($objects as $digest => $bytes) {
            $list[] = ['digest' => (string) $digest, 'bytes' => $bytes];
        }

        return $list;
    }

    /** @param list<string> $columns
     * @return array{rows:int, sha256:string} */
    private static function rows(Archive $archive, string $table, array $columns): array
    {
        $hash = hash_init('sha256');
        $count = 0;
        if (in_array($table, self::TRANSIENT, true)) {
            return ['rows' => 0, 'sha256' => hash_final($hash)];
        }
        $order = array_column(DB::select("SELECT COLUMN_NAME AS name FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION", [$table]), 'name') ?: $columns;
        $query = DB::table($table)->select($columns);
        foreach ($order as $column) {
            $query->orderBy($column);
        }
        for ($page = 0; ($rows = (clone $query)->offset($page * self::BATCH)->limit(self::BATCH)->get())->isNotEmpty(); $page++) {
            $encoded = [];
            foreach ($rows as $row) {
                $line = Archive::encode((array) $row);
                hash_update($hash, json_encode($line, JSON_THROW_ON_ERROR)."\n");
                $encoded[] = $line;
            }
            $count += count($encoded);
            $archive->push(json_encode(['t' => $table, 'r' => $encoded], JSON_THROW_ON_ERROR));
        }

        return ['rows' => $count, 'sha256' => hash_final($hash)];
    }

    /** Content-addressed objects are immutable; the store lock keeps maintenance out meanwhile.
     * Each object is a header (digest, 8-byte length) then CHUNK-sized messages, hashed as
     * read, so memory stays bounded at any supported size and damage stops the backup.
     *
     * @param list<array{digest:string,bytes:int}> $media
     * @return array{sha256:string, bytes:int} */
    private static function media(string $path, string $key, array $media): array
    {
        $archive = Archive::create($path, $key);
        try {
            self::objects($archive, $media);
            $archive->close();
        } catch (Throwable $e) {
            $archive->discard();
            throw $e;
        }

        return ['sha256' => $archive->sha256(), 'bytes' => $archive->bytes()];
    }

    /** @param list<array{digest:string,bytes:int}> $media */
    private static function objects(Archive $archive, array $media): void
    {
        MediaStore::exclusive(function () use ($archive, $media): void {
            foreach ($media as $object) {
                $file = MediaStore::path($object['digest']);
                clearstatcache(true, $file);
                $handle = ! is_link($file) && is_file($file) && filesize($file) === $object['bytes'] ? @fopen($file, 'rb') : false;
                if ($handle === false) {
                    throw new BackupFailure('media');
                }
                try {
                    $archive->push($object['digest'].pack('J', $object['bytes']));
                    $hash = hash_init('sha256');
                    for ($left = $object['bytes']; $left > 0; $left -= strlen($chunk)) {
                        $chunk = self::chunk($handle, min(self::CHUNK, $left));
                        hash_update($hash, $chunk);
                        $archive->push($chunk);
                    }
                    if (fread($handle, 1) !== '' || hash_final($hash) !== $object['digest']) {
                        throw new BackupFailure('media');
                    }
                } finally {
                    fclose($handle);
                }
            }
        });
    }

    /** Exactly $length bytes. A read may return fewer bytes than asked (a network or FUSE
     * filesystem, a signal), so accumulate; the restore expects every chunk at full size.
     *
     * @param resource $handle */
    public static function chunk($handle, int $length): string
    {
        $chunk = '';
        while (($missing = $length - strlen($chunk)) > 0) {
            $part = fread($handle, $missing);
            if (! is_string($part) || $part === '') {
                throw new BackupFailure('media');
            }
            // The usual single full read is kept as is, with no second copy.
            $chunk = $chunk === '' ? $part : $chunk.$part;
        }

        return $chunk;
    }

    private static function file(string $path, string $bytes): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new BackupFailure('disk');
        }
        $written = @fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle);
        // Closed exactly once, written or not; the partial folder is removed on failure.
        if (! fclose($handle) || ! $written) {
            throw new BackupFailure('disk');
        }
    }

    // Removes a folder this code created and everything in it, including names such as
    // "..x" that a glob pattern would miss. A link, at the root or anywhere below, is removed
    // itself and never followed into what it points at.
    public static function remove(string $dir): void
    {
        $dir = rtrim($dir, '/');
        if ($dir === '' || ! file_exists($dir) && ! is_link($dir)) {
            return;
        }
        if (is_link($dir) || ! is_dir($dir)) {
            @unlink($dir);

            return;
        }
        // Never throws: it runs while another failure is being reported.
        foreach (array_diff(@scandir($dir) ?: [], ['.', '..']) as $name) {
            self::remove($dir.'/'.$name);
        }
        @rmdir($dir);
    }

    /** Every entry of a folder except "." and "..": hidden names and "..x" included.
     * @return list<string> */
    public static function entries(string $dir): array
    {
        $names = @scandir($dir);
        if ($names === false) {
            throw new BackupFailure('target');
        }

        return array_values(array_diff($names, ['.', '..']));
    }

    /**
     * Provisional retention, subject to legal review: keep the newest verified backup of
     * each of the last 14 days, 8 weeks and 3 months, and never the newest one.
     *
     * @return list<string> verified backup ids outside the retention window
     */
    public static function expired(): array
    {
        $verified = DB::table('ops_backups')->where('state', 'verified')->orderByDesc('started_at')->get(['id', 'started_at']);
        $keep = [];
        foreach (['Y-m-d' => 14, 'o-W' => 8, 'Y-m' => 3] as $format => $limit) {
            $periods = [];
            foreach ($verified as $backup) {
                $period = (new \DateTimeImmutable($backup->started_at))->format($format);
                if (! isset($periods[$period]) && count($periods) < $limit) {
                    $periods[$period] = $keep[] = $backup->id;
                }
            }
        }

        return $verified->pluck('id')->diff($keep)->values()->all();
    }
}
