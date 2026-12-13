<?php

declare(strict_types=1);

namespace App\Catalogue;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Local private bytes. SQL owns the association between immutable objects and assets. */
final class MediaStore
{
    public static function root(): string
    {
        return storage_path('app/private/catalogue');
    }

    public static function path(string $digest): string
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
            throw new RuntimeException('Invalid media key.');
        }

        return self::root().'/'.substr($digest, 0, 2).'/'.$digest;
    }

    private static function directory(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Media directory unavailable.');
        }
    }

    /** Keep the file lock through the last DB retry. Maintenance takes the same lock first.
     * @template T
     *
     * @param Closure():T $run
     * @return T */
    public static function exclusive(Closure $run): mixed
    {
        if (DB::transactionLevel()) {
            throw new RuntimeException('Stage files before opening a transaction.');
        }
        self::directory(self::root());
        $handle = fopen(self::root().'/.writer', 'c');
        if (! $handle || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot lock media store.');
        }
        try {
            return $run();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function intact(string $digest, int $bytes): bool
    {
        $path = self::path($digest);
        clearstatcache(true, $path);

        return ! is_link($path) && is_file($path) && filesize($path) === $bytes && hash_file('sha256', $path) === $digest;
    }

    /** Called under exclusive() only, with no database transaction open. */
    public static function put(string $body): string
    {
        if (DB::transactionLevel() || $body === '') {
            throw new RuntimeException('Invalid media staging.');
        }
        $digest = hash('sha256', $body);
        $path = self::path($digest);
        if (self::intact($digest, strlen($body))) {
            return $digest;
        }
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Existing media failed integrity check.');
        }
        self::directory(dirname($path));
        $temp = $path.'.'.bin2hex(random_bytes(12)).'.part';
        $handle = fopen($temp, 'xb');
        if (! $handle) {
            throw new RuntimeException('Staging unavailable.');
        }
        try {
            try {
                if (fwrite($handle, $body) !== strlen($body) || ! fflush($handle) || ! fsync($handle)) {
                    throw new RuntimeException('Incomplete media write.');
                }
            } finally {
                fclose($handle);
            }
            if (hash_file('sha256', $temp) !== $digest || ! rename($temp, $path) || ! self::intact($digest, strlen($body))) {
                throw new RuntimeException('Media write failed verification.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }

        return $digest;
    }

    /** Local read-only integrity check under the publication lock. No staging or remote I/O.
     * @param list<string> $assets */
    public static function complete(array $assets): bool
    {
        $files = DB::table('media_files')->whereIn('media_id', $assets)->get(['media_id', 'file', 'digest', 'length'])->groupBy('media_id');
        $rows = DB::table('media')->whereIn('id', $assets)->get();
        if ($rows->count() !== count($assets)) {
            return false;
        }
        foreach ($rows as $row) {
            $entries = $files->get($row->id);
            if (! $entries) {
                return false;
            }
            $byName = $entries->keyBy('file');
            if ($byName->get('original')?->digest !== $row->source_hash) {
                return false;
            }
            $expected = json_decode($row->formats, true, flags: JSON_THROW_ON_ERROR);
            if (! $expected || $entries->count() !== count($expected) + 1) {
                return false;
            }
            foreach (['original', ...$expected] as $name) {
                $entry = $byName->get($name);
                if (! $entry || ! self::intact($entry->digest, $entry->length)) {
                    return false;
                }
            }
        }

        return true;
    }
}
