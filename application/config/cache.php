<?php

return [
    'default' => env('CACHE_STORE', 'database'),
    'limiter' => 'database',
    'prefix' => 'inverno:',
    'stores' => [
        'database' => [
            'driver' => 'database',
            'connection' => 'mariadb',
            'table' => 'cache',
            'lock_connection' => 'mariadb',
            'lock_table' => 'cache_locks',
        ],
    ],
];
