<?php

declare(strict_types=1);

namespace App\Operations;

use App\Catalogue\MediaStore;
use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

// Encrypted, signed copy of one consistent MariaDB snapshot (schema, triggers, rows)
// plus every referenced private media object. The server holds only the public
// encryption key; the matching secret key stays offline with the custodian.
// A backup becomes visible only through one atomic rename after read-back checks.
final class Backup
{
    // Transient rows are never copied. Their tables are recreated empty.
    public const TRANSIENT = ['sessions', 'cache', 'cache_locks'];

    private const BATCH = 200;

    /** @return array{id:string, bytes:int, tables:int, rows:int, media:int} */
    public static function run(?Closure $beforePublish = null): array
    {
        $config = self::config();
        $lock = Cache::lock('ops:backup', 6 * 3600);
        if (! $lock->get()) {
            Heartbeat::failed('backup', 'overlap');
            throw new BackupFailure('overlap');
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
                'format' => 1, 'id' => $id, 'snapshot_at' => $snapshot, 'release' => (string) config('operations.release'),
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
            if (! $lock instanceof Lock || ! $lock->isOwnedByCurrentProcess()) {
                throw new BackupFailure('lease');
            }
            if (! @rename($partial, $config['path'].'/'.$id)) {
                throw new BackupFailure('disk');
            }
            $partial = null;
            $bytes = $database['bytes'] + $objects['bytes'] + strlen($manifest);
            DB::table('ops_backups')->where('id', $id)->update(['state' => 'verified', 'snapshot_at' => $snapshot, 'bytes' => $bytes,
                'finished_at' => DB::raw('UTC_TIMESTAMP(6)')]);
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
        $archive = Archive::create($path, $key);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $snapshot = (string) DB::scalar('SELECT UTC_TIMESTAMP(6)');
            $names = array_column(DB::select("SELECT TABLE_NAME AS name FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME = 'ops_state' DESC, TABLE_NAME"), 'name');
            $schema = ['tables' => [], 'triggers' => []];
            foreach ($names as $name) {
                $columns = array_column(DB::select("SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_GENERATED = 'NEVER' ORDER BY ORDINAL_POSITION", [$name]), 'name');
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
            $media = DB::table('media_files')->whereNotNull('digest')->where('length', '>', 0)->distinct()
                ->orderBy('digest')->get(['digest', 'length'])->map(fn ($f) => ['digest' => $f->digest, 'bytes' => (int) $f->length])->all();
            $migrations = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        } finally {
            DB::unprepared('ROLLBACK');
        }
        $archive->close();

        return [$snapshot, $tables, array_values($media), $migrations, ['sha256' => $archive->sha256(), 'bytes' => $archive->bytes()]];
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
     * @param list<array{digest:string,bytes:int}> $media
     * @return array{sha256:string, bytes:int} */
    private static function media(string $path, string $key, array $media): array
    {
        $archive = Archive::create($path, $key);
        MediaStore::exclusive(function () use ($archive, $media): void {
            foreach ($media as $object) {
                if (! MediaStore::intact($object['digest'], $object['bytes'])) {
                    throw new BackupFailure('media');
                }
                $archive->push($object['digest'].file_get_contents(MediaStore::path($object['digest'])));
            }
        });
        $archive->close();

        return ['sha256' => $archive->sha256(), 'bytes' => $archive->bytes()];
    }

    private static function file(string $path, string $bytes): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false || @fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle) || ! fsync($handle) || ! fclose($handle)) {
            throw new BackupFailure('disk');
        }
    }

    public static function remove(string $dir): void
    {
        foreach (glob($dir.'/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            is_dir($file) ? self::remove($file) : @unlink($file);
        }
        @rmdir($dir);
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
