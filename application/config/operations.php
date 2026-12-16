<?php

return [
    // Exact addresses or bounded CIDR ranges of reverse proxies in front of PHP, comma separated.
    // Empty trusts no forwarded header. Wildcards and /0 ranges fail closed at boot.
    'trusted_proxies' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))), fn ($v) => $v !== '')),
    // Show the owner a plain service line once a host runs the scheduler and backups.
    'monitor' => env('OPS_MONITOR', false) === true,
    // Release identifier recorded in each backup manifest, for example the deployed commit.
    'release' => env('APP_RELEASE', ''),
    'backup' => [
        // Every six hours from the scheduler once a destination and keys exist.
        'enabled' => env('BACKUP_ENABLED', false) === true,
        'path' => env('BACKUP_PATH'),
        'min_free_mb' => (int) env('BACKUP_MIN_FREE_MB', 512),
        // Provisional 14 daily / 8 weekly / 3 monthly deletion stays off until legal review.
        'retention' => env('BACKUP_RETENTION', false) === true,
        // Server: encryption public key and manifest signing key only.
        'public_key' => env('BACKUP_PUBLIC_KEY'),
        'signing_key' => env('BACKUP_SIGNING_KEY'),
        'verify_key' => env('BACKUP_VERIFY_KEY'),
        // Restore host only. Never configure this on the live server.
        'secret_key' => env('BACKUP_SECRET_KEY'),
    ],
];
