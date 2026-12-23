<?php

namespace App\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

// Keep only an exception class or an exact allowlisted operational code.
// Free text, context and extra fields never reach the log stream. Laravel builds the channel only
// from processors that implement the interface; otherwise it falls back to its emergency logger.
final class SafeLog implements ProcessorInterface
{
    public const CODES = ['ops.prune.failed', 'ops.lookup.failed', 'ops.backup.failed', 'ops.copy.failed', 'ops.service.resumed', 'security.owner.locked'];

    public function __invoke(LogRecord $record): LogRecord
    {
        $error = $record->context['exception'] ?? null;
        $message = in_array($record->message, self::CODES, true) ? $record->message : 'application.event';

        return $record->with(
            message: $error instanceof \Throwable ? $error::class : $message,
            context: [],
            extra: [],
        );
    }
}
