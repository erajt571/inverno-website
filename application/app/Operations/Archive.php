<?php

declare(strict_types=1);

namespace App\Operations;

use RuntimeException;
use SensitiveParameter;

// One encrypted backup part: libsodium secretstream (XChaCha20-Poly1305) messages,
// each length-prefixed. Every message is authenticated, order is bound by the
// stream and a missing final message is detected, so truncation never reads as complete.
final class Archive
{
    private const MAX = 32 * 1024 * 1024;

    /** @var resource|null */
    private $handle;

    private string $state;

    private \HashContext $hash;

    private int $written = 0;

    private string $digest = '';

    private function __construct() {}

    public static function create(string $path, #[SensitiveParameter] string $key): self
    {
        $archive = new self;
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new BackupFailure('disk');
        }
        $archive->handle = $handle;
        try {
            $archive->hash = hash_init('sha256');
            [$archive->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            $archive->write($header);
        } catch (\Throwable $e) {
            // The caller never receives this archive, so it cannot discard it: release it here.
            $archive->discard();
            throw $e;
        }

        return $archive;
    }

    public function push(string $message): void
    {
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $message);
        $this->write(pack('N', strlen($sealed)).$sealed);
    }

    public function close(): void
    {
        $synced = false;
        try {
            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->write(pack('N', strlen($sealed)).$sealed);
            // A failed sync is a disk failure, reported as one, never a PHP warning.
            $synced = @fflush($this->handle) && @fsync($this->handle);
        } finally {
            // Released exactly once, whether the final write, the sync or the close fails.
            $closed = $this->release();
        }
        if (! $closed || ! $synced) {
            throw new BackupFailure('disk');
        }
        $this->digest = hash_final($this->hash);
    }

    /** After a failure part way: release the handle once, keeping the caller's own failure.
     * Never throws, and does nothing once the archive is closed. */
    public function discard(): void
    {
        try {
            $this->release();
        } catch (\Throwable) {
            // The handle is already given up; the original failure is what the caller reports.
        }
    }

    private function release(): bool
    {
        $handle = $this->handle;
        if ($handle === null) {
            return true;
        }
        $this->handle = null;

        return fclose($handle);
    }

    /** Authenticated messages in order. Throws on tampering, truncation or trailing bytes.
     * @return \Generator<int,string> */
    public static function read(string $path, #[SensitiveParameter] string $key): \Generator
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new BackupFailure('missing');
        }
        try {
            $header = self::exact($handle, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            while (true) {
                $size = unpack('N', self::exact($handle, 4))[1];
                if ($size < 1 || $size > self::MAX) {
                    throw new BackupFailure('truncated');
                }
                $sealed = self::exact($handle, $size);
                $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed);
                if ($opened === false) {
                    throw new BackupFailure('corrupt');
                }
                [$message, $tag] = $opened;
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if (fread($handle, 1) !== '') {
                        throw new BackupFailure('corrupt');
                    }

                    return;
                }
                yield $message;
            }
        } finally {
            fclose($handle);
        }
    }

    /** Exactly $length bytes: a read may return fewer than asked (a network or FUSE filesystem,
     * a signal), so accumulate. An end of file first means the part was cut short.
     *
     * @param resource $handle */
    private static function exact($handle, int $length): string
    {
        $bytes = '';
        while (($missing = $length - strlen($bytes)) > 0) {
            $part = fread($handle, $missing);
            if (! is_string($part) || $part === '') {
                throw new BackupFailure('truncated');
            }
            $bytes .= $part;
        }

        return $bytes;
    }

    public function sha256(): string
    {
        return $this->digest;
    }

    public function bytes(): int
    {
        return $this->written;
    }

    private function write(string $bytes): void
    {
        if (@fwrite($this->handle, $bytes) !== strlen($bytes)) {
            throw new BackupFailure('disk');
        }
        hash_update($this->hash, $bytes);
        $this->written += strlen($bytes);
    }

    /** Row values survive JSON exactly: binary strings are tagged, never transcoded.
     * @param array<mixed> $row
     * @return list<mixed> */
    public static function encode(array $row): array
    {
        return array_values(array_map(fn ($v) => is_string($v) && ! mb_check_encoding($v, 'UTF-8') ? ['b' => base64_encode($v)] : $v, $row));
    }

    /** @param list<mixed> $row
     * @return list<mixed> */
    public static function decode(array $row): array
    {
        return array_map(function ($v) {
            if (is_array($v)) {
                $raw = is_string($v['b'] ?? null) ? base64_decode($v['b'], true) : false;

                return $raw === false ? throw new BackupFailure('corrupt') : $raw;
            }

            return $v;
        }, $row);
    }

    public static function key(mixed $raw, int $bytes, string $name): string
    {
        $key = is_string($raw) ? base64_decode($raw, true) : false;
        if ($key === false || strlen($key) !== $bytes) {
            throw new RuntimeException("$name is missing or malformed.");
        }

        return $key;
    }
}
