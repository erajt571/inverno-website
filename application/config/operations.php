<?php

return [
    // Exact addresses or bounded CIDR ranges of reverse proxies in front of PHP, comma separated.
    // Empty trusts no forwarded header. Wildcards and /0 ranges fail closed at boot.
    'trusted_proxies' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))), fn ($v) => $v !== '')),
    // Show the owner a plain service line once a host runs the scheduler and backups.
    'monitor' => env('OPS_MONITOR', false) === true,
    'backup' => [
        'enabled' => env('BACKUP_ENABLED', false) === true,
    ],
];
