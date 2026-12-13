<?php

return [
    'relying_party_id' => env('STUDIO_HOST', 'studio.inverno.test'),
    'allowed_origins' => ['https://'.env('STUDIO_HOST', 'studio.inverno.test')],
    'user_handle_secret' => env('PASSKEY_HANDLE_KEY', env('APP_KEY')),
    'timeout' => 60000,
];
