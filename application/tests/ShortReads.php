<?php

declare(strict_types=1);

namespace Tests;

// Test-only stream wrapper over local files whose reads return at most $most bytes, as a
// network or FUSE filesystem may. The F-04 test maps the media root through it; the B2
// archive tests read and write archives through it. Faults are injected on request only:
// $writable caps the bytes written before writes fail (a full disk), and fsync is never
// supported by a userspace stream, so a close through it fails its sync. $closes counts
// every handle released, so a test can prove a handle is released exactly once.
final class ShortReads
{
    public const SCHEME = 'inverno-short';

    public const MOST = 1000;

    public static int $most = self::MOST;

    public static ?int $writable = null;

    public static int $closes = 0;

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $handle;

    public static function reset(): void
    {
        self::$most = self::MOST;
        self::$writable = null;
        self::$closes = 0;
    }

    private static function local(string $url): string
    {
        return substr($url, strlen(self::SCHEME.'://'));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $handle = @fopen(self::local($path), $mode);
        if ($handle === false) {
            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, max(1, min($count, self::$most)));
    }

    public function stream_write(string $data): int|false
    {
        if (self::$writable !== null) {
            $data = substr($data, 0, self::$writable);
            self::$writable -= strlen($data);
            if ($data === '') {
                return false;
            }
        }

        return fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_lock(int $operation): bool
    {
        return flock($this->handle, $operation);
    }

    /** @return array<int|string,int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_close(): void
    {
        self::$closes++;
        fclose($this->handle);
    }

    /** @return array<int|string,int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        $local = self::local($path);

        return ($flags & STREAM_URL_STAT_LINK) !== 0 ? @lstat($local) : @stat($local);
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return @mkdir(self::local($path), $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0);
    }
}
