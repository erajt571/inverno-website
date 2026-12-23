<?php

use App\Logging\SafeLog;
use Monolog\Handler\RotatingFileHandler;

return [
    'default' => 'safe',
    'channels' => [
        'safe' => [
            'driver' => 'monolog',
            // A file the operator can read on shared hosting, where stderr often goes nowhere. One a day, two weeks.
            'handler' => RotatingFileHandler::class,
            'with' => ['filename' => storage_path('logs/inverno.log'), 'maxFiles' => 14, 'filePermission' => 0600],
            'processors' => [SafeLog::class],
        ],
    ],
];
