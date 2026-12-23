<?php

return [
    'default' => env('CACHE_STORE', 'database'),
    'limiter' => 'database',
    'prefix' => 'inverno:',
    'stores' => [
        'database' => [
            'driver' => 'database',
            'connection' => 'mysql',
            'table' => 'cache',
            'lock_connection' => 'mysql',
            'lock_table' => 'cache_locks',
        ],
    ],
];
