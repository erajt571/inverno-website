<?php

declare(strict_types=1);

namespace Tests;

// Test-only stream wrapper over local files whose reads return at most MOST bytes, as a
// network or FUSE filesystem may. The F-04 test maps the media root through it.
final class ShortReads
{
    public const SCHEME = 'inverno-short';

    public const MOST = 1000;

    /** @var resource|null */
    public $context;

    /** @var resource */
    private $handle;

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
        return fread($this->handle, max(1, min($count, self::MOST)));
    }

    public function stream_write(string $data): int|false
    {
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
