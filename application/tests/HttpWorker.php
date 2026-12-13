<?php

namespace Tests;

use RuntimeException;

// A line in each direction is a barrier. No timing assumptions about PHP or SQL.
final class HttpWorker
{
    /** @var resource */
    private $process;

    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    public function __construct(string $path, string $cookie, string $csrf, ?string $body, string $barrier = '', bool $blocking = true)
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/http-worker.php'], [
            ['pipe', 'r'], ['pipe', 'w'], STDERR,
        ], $pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot open PHP worker');
        }
        $this->process = $process;
        [$this->input, $this->output] = $pipes;
        stream_set_timeout($this->output, 20);
        fwrite($this->input, json_encode(compact('path', 'cookie', 'csrf', 'body', 'barrier', 'blocking'), JSON_THROW_ON_ERROR)."\n");
    }

    public function await(string $point): void
    {
        if (fgets($this->output) !== $point."\n") {
            throw new RuntimeException('Worker missed barrier '.$point);
        }
    }

    public function release(): void
    {
        fwrite($this->input, "continue\n");
    }

    /** @return array{status:int,cookie:string,body:string} */
    public function result(): array
    {
        $line = fgets($this->output);
        if ($line === false || proc_close($this->process) !== 0) {
            throw new RuntimeException('HTTP worker failed');
        }

        return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    public function __destruct()
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }
}
