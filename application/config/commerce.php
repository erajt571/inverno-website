<?php

return [
    'enabled' => env('CHECKOUT_ENABLED', false),
    'approved_release' => env('CHECKOUT_APPROVED_RELEASE', ''),
    'key' => env('GUEST_COPY_KEY'),
    'restore_epoch' => (int) env('GUEST_RESTORE_EPOCH', 1),
    // Legacy map used until the owner saves delivery zones in Studio.
    'zones' => json_decode((string) env('CHECKOUT_ZONES', ''), true, 4),
    // P4E2A safeguard: keep advanced promotion activation strictly off outside isolated tests until P4E2B review.
    'advanced_promotions' => false,
];
