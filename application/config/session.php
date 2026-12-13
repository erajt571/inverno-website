<?php

return [
    'driver' => 'private-database',
    'lifetime' => 14 * 24 * 60,
    'encrypt' => true,
    'cookie' => '__Host-inverno-studio',
    'domain' => null,
    'secure' => true,
    'http_only' => true,
    'same_site' => 'lax',
    'path' => '/',
    'block' => true,
    'block_store' => 'database',
];
