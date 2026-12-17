<?php

// HO-06: a database reached over the network must fail fast when it is unreachable. Without a
// connect timeout the driver waits about 30 s per attempt. The name lookup is not covered by it:
// use an address or a local name for DB_HOST (docs/p6-deployment.md).
$timeout = (int) env('DB_CONNECT_TIMEOUT', 3);

return [
    'default' => 'mariadb',
    'connections' => [
        'mariadb' => [
            'driver' => 'mariadb',
            'host' => env('DB_HOST'),
            'database' => env('DB_DATABASE'),
            'username' => env('DB_USERNAME'),
            'password' => env('DB_PASSWORD'),
            'port' => env('DB_PORT', 3306),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
            'timezone' => '+00:00',
            'options' => [PDO::ATTR_TIMEOUT => $timeout],
        ],
        // Isolated restore target only: a separate, empty database, never the live one.
        'restore' => [
            'driver' => 'mariadb',
            'host' => env('RESTORE_DB_HOST', env('DB_HOST')),
            'database' => env('RESTORE_DB_DATABASE', ''),
            'username' => env('RESTORE_DB_USERNAME', env('DB_USERNAME')),
            'password' => env('RESTORE_DB_PASSWORD', env('DB_PASSWORD')),
            'port' => env('RESTORE_DB_PORT', env('DB_PORT', 3306)),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
            'timezone' => '+00:00',
            'options' => [PDO::ATTR_TIMEOUT => $timeout],
        ],
    ],
];
