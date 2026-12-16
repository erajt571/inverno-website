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
    'cipher' => 'AES-256-CBC',
];
