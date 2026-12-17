<?php

declare(strict_types=1);

namespace App\Operations;

use App\Catalogue\MediaStore;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

// Restores only into a separate, empty database and media folder, never the live
// ones. Pass one authenticates every byte before anything is written; pass two loads
// rows already fenced (paused, no completion marker, no sessions or passkeys, owner and
// guest epochs raised), recreates triggers last and only then records completion. The
// copy stays paused until an operator reconciles it and ops:resume checks it.
final class Restore
{
    private const FILES = ['manifest.json', 'manifest.sig', 'database.bin', 'media.bin'];

    // Verified but never loaded: nothing issued before the snapshot can sign in or resume.
    private const DROPPED = ['sessions', 'cache', 'cache_locks', 'ops_heartbeats', 'passkeys'];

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
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== Backup::FORMAT || ! is_string($manifest['id'] ?? null)
            || ! is_array($manifest['tables'] ?? null) || ! is_array($manifest['media'] ?? null) || ! is_string($manifest['sealed_key'] ?? null)) {
            throw new BackupFailure('corrupt');
        }
        foreach (['database.bin', 'media.bin'] as $part) {
            $expected = $manifest['parts'][$part]['sha256'] ?? null;
            if (! is_string($expected) || ! hash_equals($expected, (string) hash_file('sha256', "$dir/$part"))) {
                throw new BackupFailure('corrupt');
            }
        }
        $key = sodium_crypto_box_seal_open((string) base64_decode($manifest['sealed_key'], true), $keypair);
        if ($key === false) {
            throw new BackupFailure('key');
        }
        $epoch = self::each($dir, $key, $manifest);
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
        if ($database === '' || $database === $live || (int) $target->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$database]) !== 0) {
            throw new BackupFailure('target');
        }
        $folder = self::folder($media);
        ['manifest' => $manifest, 'key' => $key, 'epoch' => $issued] = self::verify($dir, $keypair, $verify);
        // Never reuse an epoch: strictly above every epoch in the snapshot and the one this host runs.
        $configured = config('commerce.restore_epoch');
        if ($guestEpoch <= max($issued, is_int($configured) ? $configured : 0)) {
            throw new BackupFailure('epoch');
        }
        // Created only now, then checked again: still the canonical, link-free folder chosen above.
        if ((! is_dir($folder) && ! @mkdir($folder, 0700, true)) || is_link($folder) || realpath($folder) !== $folder) {
            throw new BackupFailure('target');
        }
        $target->statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            self::each($dir, $key, $manifest, $target, $guestEpoch, $afterTable);
        } finally {
            $target->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
        $objects = self::media($dir, $key, $manifest, $folder);
        sodium_memzero($key);
        foreach ($manifest['tables'] as $name => $table) {
            if ($target->table($name)->count() !== (in_array($name, self::DROPPED, true) ? 0 : $table['rows'])) {
                throw new BackupFailure('corrupt');
            }
        }
        // The restored rows must reference exactly the restored objects: no film or photo left behind.
        if (Backup::inventory($target) !== $manifest['media']) {
            throw new BackupFailure('corrupt');
        }
        self::complete($target, $manifest['id'], $guestEpoch);

        return ['id' => $manifest['id'], 'floor' => $guestEpoch, 'tables' => count($manifest['tables']),
            'rows' => array_sum(array_column($manifest['tables'], 'rows')), 'media' => $objects, 'seconds' => (hrtime(true) - $started) / 1e9];
    }

    /**
     * Read every message and check it against the signed manifest. With a target, also load it:
     * tables first, rows next (already fenced), triggers last, so no historical row is re-validated as new.
     *
     * @param  array<string,mixed>  $manifest
     * @return int the highest guest epoch the snapshot holds (floor or credential)
     */
    private static function each(string $dir, string $key, array $manifest, ?Connection $target = null, int $guestEpoch = 0, ?Closure $afterTable = null): int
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
            if ($current !== null && $current !== $name && $afterTable !== null) {
                $afterTable($current);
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
            if ($target !== null && ! in_array($name, self::DROPPED, true)) {
                $target->table($name)->insert(array_map(fn (array $row) => self::fenced($name, $row, $guestEpoch), $rows));
            }
        }
        if ($schema === null) {
            throw new BackupFailure('corrupt');
        }
        if ($current !== null && $afterTable !== null) {
            $afterTable($current);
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
            $published = false;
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
                    $synced = fflush($handle) && fsync($handle);
                    // Closed exactly once, whatever follows.
                    $closed = fclose($handle);
                    $handle = null;
                    if (! $synced || ! $closed || file_exists($path) || is_link($path) || ! @rename("$path.part", $path)) {
                        throw new BackupFailure('target');
                    }
                }
                $published = true;
            } finally {
                if ($handle !== null) {
                    fclose($handle);
                }
                // A refused object leaves no partial file behind.
                if ($folder !== null && ! $published && is_file("$path.part") && ! is_link("$path.part")) {
                    @unlink("$path.part");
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

    /**
     * The media target as a canonical absolute path. It must be separate from the live media
     * root (neither inside the other, through any alias or link), must not itself be a link,
     * and must be absent or an empty folder. An absent path resolves through its deepest
     * existing ancestor, so a path that does not exist yet is still compared exactly.
     * The folder is named directly: an empty name or a ".." step is refused, and a trailing
     * "/" or "/." cannot hide that the named folder is itself a link.
     */
    private static function folder(string $media): string
    {
        $parts = array_values(array_filter(explode('/', $media), fn (string $part) => $part !== '' && $part !== '.'));
        if (trim($media) === '' || $parts === [] || in_array('..', $parts, true)) {
            throw new BackupFailure('target');
        }
        $named = (str_starts_with($media, '/') ? '' : (string) getcwd()).'/'.implode('/', $parts);
        $target = self::canonical($named);
        $live = self::canonical(MediaStore::root());
        if ($target === null || $live === null || is_link($named) || $target === $live
            || str_starts_with($target.'/', $live.'/') || str_starts_with($live.'/', $target.'/')) {
            throw new BackupFailure('target');
        }
        if (file_exists($target) && (! is_dir($target) || Backup::entries($target) !== [])) {
            throw new BackupFailure('target');
        }

        return $target;
    }

    private static function canonical(string $path): ?string
    {
        $at = rtrim(str_starts_with($path, '/') ? $path : getcwd().'/'.$path, '/');
        $rest = [];
        while (! file_exists($at) && ! is_link($at)) {
            $part = basename($at);
            if ($at === '' || $part === '.' || $part === '..' || dirname($at) === $at) {
                return null;
            }
            array_unshift($rest, $part);
            $at = dirname($at);
        }
        // Resolves every link on the way; a dangling link resolves to nothing.
        $real = realpath($at);
        if ($real === false || ($rest !== [] && ! is_dir($real))) {
            return null;
        }

        return rtrim($real, '/').($rest === [] ? '' : '/'.implode('/', $rest));
    }

    /**
     * Rows enter the copy already fenced, so no interruption can expose snapshot state:
     * paused, no completion marker (a backup of a restored copy carries its old one), the
     * custodied guest floor, the owner epoch raised and no open enrolment grant.
     *
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private static function fenced(string $table, array $row, int $guestEpoch): array
    {
        return match ($table) {
            'ops_state' => ['paused' => 1, 'restored_from' => null, 'guest_epoch_floor' => $guestEpoch] + $row,
            'users' => ['epoch' => (int) $row['epoch'] + 1] + $row,
            'first_owner' => ['verifier' => null, 'binding' => null, 'expires' => 0] + $row,
            default => $row,
        };
    }

    // The last write, once every row, trigger and object is verified: mark the restore complete.
    // The owner then re-enrols through supervised recovery (owner:access recover) before ops:resume.
    private static function complete(Connection $target, string $id, int $guestEpoch): void
    {
        $target->transaction(function () use ($target, $id, $guestEpoch): void {
            $state = $target->table('ops_state')->where('id', 1)->lockForUpdate()->first();
            if ($state === null || (int) $state->paused !== 1 || $state->restored_from !== null || (int) $state->guest_epoch_floor !== $guestEpoch
                || $target->table('passkeys')->exists() || $target->table('sessions')->exists()) {
                throw new BackupFailure('corrupt');
            }
            $target->table('ops_state')->where('id', 1)->update(['restored_from' => $id]);
        }, 3);
    }
}
