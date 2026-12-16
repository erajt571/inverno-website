<?php

declare(strict_types=1);

namespace App\Operations;

use App\Catalogue\MediaStore;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

// Restores only into a separate, empty database and media folder, never the live
// ones. Pass one authenticates every byte before anything is written; pass two loads,
// recreates triggers last, fences old sessions, owner and guest epochs, and leaves
// the copy paused until an operator verifies it and runs ops:resume.
final class Restore
{
    private const FILES = ['manifest.json', 'manifest.sig', 'database.bin', 'media.bin'];

    /**
     * @param  string  $keypair  offline box keypair (secret then public key)
     * @return array{manifest:array<string,mixed>, key:string}
     */
    public static function verify(string $dir, #[SensitiveParameter] string $keypair, string $verify): array
    {
        foreach (self::FILES as $file) {
            if (! is_file("$dir/$file") || is_link("$dir/$file")) {
                throw new BackupFailure('missing');
            }
        }
        $bytes = (string) file_get_contents("$dir/manifest.json");
        if (! sodium_crypto_sign_verify_detached((string) file_get_contents("$dir/manifest.sig"), $bytes, $verify)) {
            throw new BackupFailure('signature');
        }
        $manifest = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        foreach (['database.bin', 'media.bin'] as $part) {
            if (hash_file('sha256', "$dir/$part") !== $manifest['parts'][$part]['sha256']) {
                throw new BackupFailure('corrupt');
            }
        }
        $key = sodium_crypto_box_seal_open((string) base64_decode($manifest['sealed_key'], true), $keypair);
        if ($key === false) {
            throw new BackupFailure('key');
        }
        self::each($dir, $key, $manifest, null);

        return ['manifest' => $manifest, 'key' => $key];
    }

    /** @return array{id:string, floor:int, tables:int, rows:int, media:int, seconds:float} */
    public static function load(string $dir, string $connection, string $media, #[SensitiveParameter] string $keypair, string $verify, ?Closure $afterTable = null): array
    {
        $started = hrtime(true);
        $target = DB::connection($connection);
        $database = $target->getDatabaseName();
        $live = DB::connection()->getDatabaseName();
        $mediaReal = realpath($media);
        if ($database === '' || $database === $live || (int) $target->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$database]) !== 0
            || $mediaReal === realpath(MediaStore::root()) || ($mediaReal !== false && (! is_dir($mediaReal) || (glob($mediaReal.'/{,.}[!.]*', GLOB_BRACE) ?: []) !== []))) {
            throw new BackupFailure('target');
        }
        ['manifest' => $manifest, 'key' => $key] = self::verify($dir, $keypair, $verify);
        if (! is_dir($media) && ! @mkdir($media, 0700, true)) {
            throw new BackupFailure('target');
        }
        $target->statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            self::each($dir, $key, $manifest, $target, $afterTable);
        } finally {
            $target->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $objects = 0;
        foreach (Archive::read("$dir/media.bin", $key) as $message) {
            $path = $media.'/'.substr($message, 0, 2);
            if (! is_dir($path) && ! @mkdir($path, 0700)) {
                throw new BackupFailure('target');
            }
            $body = substr($message, 64);
            if (@file_put_contents($path.'/'.substr($message, 0, 64), $body, LOCK_EX) !== strlen($body)) {
                throw new BackupFailure('target');
            }
            $objects++;
        }
        sodium_memzero($key);
        $floor = self::fence($target, $manifest['id']);
        foreach ($manifest['tables'] as $name => $table) {
            if (! in_array($name, ['ops_heartbeats', ...Backup::TRANSIENT], true) && $target->table($name)->count() !== $table['rows']) {
                throw new BackupFailure('corrupt');
            }
        }

        return ['id' => $manifest['id'], 'floor' => $floor, 'tables' => count($manifest['tables']),
            'rows' => array_sum(array_column($manifest['tables'], 'rows')), 'media' => $objects, 'seconds' => (hrtime(true) - $started) / 1e9];
    }

    /**
     * Read every message and check it against the signed manifest. With a target, also load it:
     * tables first, rows next, triggers last, so no historical row is re-validated as new.
     *
     * @param  array<string,mixed>  $manifest
     */
    private static function each(string $dir, string $key, array $manifest, ?Connection $target, ?Closure $afterTable = null): void
    {
        $schema = null;
        $counts = [];
        $hashes = [];
        $current = null;
        foreach (Archive::read("$dir/database.bin", $key) as $message) {
            $data = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
            if ($schema === null) {
                $schema = $data['schema'] ?? throw new BackupFailure('corrupt');
                if (array_column($schema['tables'], 'name') !== array_keys($manifest['tables'])) {
                    throw new BackupFailure('corrupt');
                }
                foreach ($schema['tables'] as $table) {
                    self::ddl($target, $table['ddl']);
                }
                $columns = array_column($schema['tables'], 'columns', 'name');

                continue;
            }
            $name = $data['t'] ?? null;
            if (! is_string($name) || ! isset($columns[$name])) {
                throw new BackupFailure('corrupt');
            }
            if ($current !== null && $current !== $name && $target !== null) {
                self::loaded($target, $current, $afterTable);
            }
            $current = $name;
            $hashes[$name] ??= hash_init('sha256');
            $rows = [];
            foreach ($data['r'] as $line) {
                hash_update($hashes[$name], json_encode($line, JSON_THROW_ON_ERROR)."\n");
                $rows[] = array_combine($columns[$name], Archive::decode($line));
            }
            $counts[$name] = ($counts[$name] ?? 0) + count($rows);
            $target?->table($name)->insert($rows);
        }
        if ($schema === null) {
            throw new BackupFailure('corrupt');
        }
        if ($current !== null && $target !== null) {
            self::loaded($target, $current, $afterTable);
        }
        foreach ($manifest['tables'] as $name => $table) {
            $hash = isset($hashes[$name]) ? hash_final($hashes[$name]) : hash('sha256', '');
            if (($counts[$name] ?? 0) !== $table['rows'] || $hash !== $table['sha256']) {
                throw new BackupFailure('corrupt');
            }
        }
        foreach ($schema['triggers'] as $trigger) {
            self::ddl($target, $trigger['ddl']);
        }
        if ($target === null) {
            $count = 0;
            foreach (Archive::read("$dir/media.bin", $key) as $object) {
                $expected = $manifest['media'][$count++] ?? throw new BackupFailure('corrupt');
                if (substr($object, 0, 64) !== $expected['digest'] || strlen($object) - 64 !== $expected['bytes']
                    || hash('sha256', substr($object, 64)) !== $expected['digest']) {
                    throw new BackupFailure('corrupt');
                }
            }
            if ($count !== count($manifest['media'])) {
                throw new BackupFailure('corrupt');
            }
        }
    }

    // Only DDL read from a signature-verified, authenticated backup reaches the empty target.
    private static function ddl(?Connection $target, mixed $ddl): void
    {
        if ($target !== null && (! is_string($ddl) || $target->getPdo()->exec($ddl) === false)) {
            throw new BackupFailure('corrupt');
        }
    }

    // The copy is paused from its first restored row, before any other table exists.
    private static function loaded(Connection $target, string $table, ?Closure $afterTable): void
    {
        if ($table === 'ops_state') {
            $target->table('ops_state')->update(['paused' => true]);
        }
        if ($afterTable !== null) {
            $afterTable($table);
        }
    }

    // Nothing issued before the snapshot can be resumed against the copy.
    private static function fence(Connection $target, string $id): int
    {
        return $target->transaction(function () use ($target, $id): int {
            foreach (['sessions', 'cache', 'cache_locks', 'ops_heartbeats'] as $table) {
                $target->table($table)->delete();
            }
            $target->table('users')->increment('epoch');
            $target->table('first_owner')->update(['verifier' => null, 'binding' => null, 'expires' => 0]);
            $floor = (int) $target->table('ops_state')->where('id', 1)->value('guest_epoch_floor') + 1;
            $target->table('ops_state')->where('id', 1)->update(['guest_epoch_floor' => $floor, 'paused' => true, 'restored_from' => $id]);

            return $floor;
        }, 3);
    }
}
