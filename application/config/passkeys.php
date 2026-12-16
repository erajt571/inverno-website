<?php

return [
    'relying_party_id' => env('STUDIO_HOST', 'studio.inverno.test'),
    'allowed_origins' => ['https://'.env('STUDIO_HOST', 'studio.inverno.test')],
    // Must stay stable for the life of every passkey, so never follow APP_KEY rotation.
    'user_handle_secret' => env('PASSKEY_HANDLE_KEY', env('INTEGRITY_KEY', env('APP_KEY'))),
    'timeout' => 60000,
];
