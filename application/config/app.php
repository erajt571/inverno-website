<?php

return [
    'film_worker' => env('FILM_WORKER', false),
    'name' => 'Inverno',
    'debug' => false,
    'index_shop' => env('INDEX_SHOP', false),
    'shop' => env('SHOP_HOST', 'shop.inverno.test'),
    'studio' => env('STUDIO_HOST', 'studio.inverno.test'),
    'url' => 'https://'.env('SHOP_HOST', 'shop.inverno.test'),
    'timezone' => 'UTC',
    'locale' => 'en',
    'key' => env('APP_KEY'),
    // Decrypt-only keys after a rotation. Never remove one while data sealed with it remains.
    'previous_keys' => array_values(array_filter(explode(',', (string) env('APP_PREVIOUS_KEYS', '')))),
    'cipher' => 'AES-256-CBC',
];
