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
// recreates triggers last, fences old sessions, passkeys, owner and guest epochs, and
// leaves the copy paused until an operator reconciles it and ops:resume checks it.
final class Restore
{
    private const FILES = ['manifest.json', 'manifest.sig', 'database.bin', 'media.bin'];

    /**
     * @param  string  $keypair  offline box keypair (secret then public key)
     * @return array{manifest:array<string,mixed>, key:string, epoch:int}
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
        if (($manifest['format'] ?? null) !== Backup::FORMAT) {
            throw new BackupFailure('corrupt');
        }
        foreach (['database.bin', 'media.bin'] as $part) {
            if (hash_file('sha256', "$dir/$part") !== $manifest['parts'][$part]['sha256']) {
                throw new BackupFailure('corrupt');
            }
        }
        $key = sodium_crypto_box_seal_open((string) base64_decode($manifest['sealed_key'], true), $keypair);
        if ($key === false) {
            throw new BackupFailure('key');
        }
        $epoch = self::each($dir, $key, $manifest, null);
        self::media($dir, $key, $manifest, null);

        return ['manifest' => $manifest, 'key' => $key, 'epoch' => $epoch];
    }

    /**
     * @param  int  $guestEpoch  the next GUEST_RESTORE_EPOCH from the custodian's independent record
     * @return array{id:string, floor:int, tables:int, rows:int, media:int, seconds:float}
     */
    public static function load(string $dir, string $connection, string $media, #[SensitiveParameter] string $keypair, string $verify, int $guestEpoch, ?Closure $afterTable = null): array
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
        ['manifest' => $manifest, 'key' => $key, 'epoch' => $issued] = self::verify($dir, $keypair, $verify);
        // Never reuse an epoch: strictly above every epoch in the snapshot and the one this host runs.
        $configured = config('commerce.restore_epoch');
        if ($guestEpoch <= max($issued, is_int($configured) ? $configured : 0)) {
            throw new BackupFailure('epoch');
        }
        if (! is_dir($media) && ! @mkdir($media, 0700, true)) {
            throw new BackupFailure('target');
        }
        $target->statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            self::each($dir, $key, $manifest, $target, $afterTable);
        } finally {
            $target->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $objects = self::media($dir, $key, $manifest, $media);
        sodium_memzero($key);
        foreach ($manifest['tables'] as $name => $table) {
            if ($target->table($name)->count() !== $table['rows']) {
                throw new BackupFailure('corrupt');
            }
        }
        // The restored rows must reference exactly the restored objects: no film or photo left behind.
        if (Backup::inventory($target) !== $manifest['media']) {
            throw new BackupFailure('corrupt');
        }
        self::fence($target, $manifest['id'], $guestEpoch);

        return ['id' => $manifest['id'], 'floor' => $guestEpoch, 'tables' => count($manifest['tables']),
            'rows' => array_sum(array_column($manifest['tables'], 'rows')), 'media' => $objects, 'seconds' => (hrtime(true) - $started) / 1e9];
    }

    /**
     * Read every message and check it against the signed manifest. With a target, also load it:
     * tables first, rows next, triggers last, so no historical row is re-validated as new.
     *
     * @param  array<string,mixed>  $manifest
     * @return int the highest guest epoch the snapshot holds (floor or credential)
     */
    private static function each(string $dir, string $key, array $manifest, ?Connection $target, ?Closure $afterTable = null): int
    {
        $schema = null;
        $counts = [];
        $hashes = [];
        $current = null;
        $epoch = 0;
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
                $rows[] = $row = array_combine($columns[$name], Archive::decode($line));
                $epoch = max($epoch, (int) ($name === 'ops_state' ? $row['guest_epoch_floor'] : ($name === 'guest_credentials' ? $row['restore_epoch'] : 0)));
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

        return $epoch;
    }

    /**
     * Check every media object against the manifest: header, exact chunking, length and digest.
     * With a folder, stream each object to a temporary file and publish it only once verified.
     *
     * @param  array<string,mixed>  $manifest
     */
    private static function media(string $dir, string $key, array $manifest, ?string $folder): int
    {
        $messages = Archive::read("$dir/media.bin", $key);
        $next = function () use ($messages): string {
            if (! $messages->valid()) {
                throw new BackupFailure('corrupt');
            }
            $message = $messages->current();
            $messages->next();

            return $message;
        };
        $count = 0;
        foreach ($manifest['media'] as $expected) {
            if ($next() !== $expected['digest'].pack('J', $expected['bytes'])) {
                throw new BackupFailure('corrupt');
            }
            $handle = null;
            $path = '';
            if ($folder !== null) {
                $path = $folder.'/'.substr($expected['digest'], 0, 2);
                if (! is_dir($path) && ! @mkdir($path, 0700)) {
                    throw new BackupFailure('target');
                }
                $path .= '/'.$expected['digest'];
                $handle = @fopen("$path.part", 'xb') ?: throw new BackupFailure('target');
            }
            try {
                $hash = hash_init('sha256');
                for ($left = $expected['bytes']; $left > 0; $left -= strlen($chunk)) {
                    $chunk = $next();
                    if (strlen($chunk) !== min(Backup::CHUNK, $left)) {
                        throw new BackupFailure('corrupt');
                    }
                    hash_update($hash, $chunk);
                    if ($handle !== null && @fwrite($handle, $chunk) !== strlen($chunk)) {
                        throw new BackupFailure('target');
                    }
                }
                if (hash_final($hash) !== $expected['digest']) {
                    throw new BackupFailure('corrupt');
                }
                if ($handle !== null) {
                    if (! fflush($handle) || ! fsync($handle) || ! fclose($handle) || ! @rename("$path.part", $path)) {
                        throw new BackupFailure('target');
                    }
                    $handle = null;
                }
            } finally {
                if ($handle !== null) {
                    fclose($handle);
                }
            }
            $count++;
        }
        if ($messages->valid()) {
            throw new BackupFailure('corrupt');
        }

        return $count;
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

    // Nothing issued before the snapshot can be resumed against the copy. Passkeys go too:
    // one revoked after the snapshot would otherwise sign in again. The owner re-enrols
    // through supervised recovery (owner:access recover) before ops:resume.
    private static function fence(Connection $target, string $id, int $guestEpoch): void
    {
        $target->transaction(function () use ($target, $id, $guestEpoch): void {
            foreach (['sessions', 'cache', 'cache_locks', 'ops_heartbeats', 'passkeys'] as $table) {
                $target->table($table)->delete();
            }
            $target->table('users')->increment('epoch');
            $target->table('first_owner')->update(['verifier' => null, 'binding' => null, 'expires' => 0]);
            $target->table('ops_state')->where('id', 1)->update(['guest_epoch_floor' => $guestEpoch, 'paused' => true, 'restored_from' => $id]);
        }, 3);
    }
}
