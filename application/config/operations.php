<?php

return [
    // Exact addresses or bounded CIDR ranges of reverse proxies in front of PHP, comma separated.
    // Empty trusts no forwarded header. Wildcards and /0 ranges fail closed at boot.
    'trusted_proxies' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))), fn ($v) => $v !== '')),
    // Show the owner a plain service line once a host runs cron and backups.
    'monitor' => env('OPS_MONITOR', false) === true,
    // Release identifier recorded in each backup manifest, for example the deployed commit.
    'release' => env('APP_RELEASE', ''),
    'backup' => [
        // Every six hours from cron (ops:cron) once a destination and keys exist.
        'enabled' => env('BACKUP_ENABLED', false) === true,
        'path' => env('BACKUP_PATH'),
        // The database user for ops:cron and ops:backup. It needs TRIGGER, which the website's user must not have.
        'username' => env('BACKUP_DB_USERNAME'),
        'password' => env('BACKUP_DB_PASSWORD'),
        // A private Cloudflare R2 bucket for the independent copy. Empty means no copy is sent.
        'copy' => [
            'endpoint' => env('BACKUP_COPY_ENDPOINT'),
            'bucket' => env('BACKUP_COPY_BUCKET'),
            'key' => env('BACKUP_COPY_KEY_ID'),
            'secret' => env('BACKUP_COPY_SECRET'),
        ],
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
