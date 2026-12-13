<?php

namespace App\Logging;

use Monolog\LogRecord;

final class SafeLog
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $error = $record->context['exception'] ?? null;

        return $record->with(
            message: $error instanceof \Throwable ? $error::class : 'application.event',
            context: [],
            extra: [],
        );
    }
}
