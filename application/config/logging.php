<?php

use App\Logging\SafeLog;
use Monolog\Handler\StreamHandler;

return [
    'default' => 'safe',
    'channels' => [
        'safe' => [
            'driver' => 'monolog',
            'handler' => StreamHandler::class,
            'with' => ['stream' => 'php://stderr'],
            'processors' => [SafeLog::class],
        ],
    ],
];
