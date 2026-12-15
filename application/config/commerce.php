<?php

return [
    'enabled' => env('CHECKOUT_ENABLED', false),
    'key' => env('GUEST_COPY_KEY'),
    'restore_epoch' => (int) env('GUEST_RESTORE_EPOCH', 1),
    // Exact district / area pairs supplied by the operator, never inferred.
    'zones' => json_decode((string) env('CHECKOUT_ZONES', ''), true, 4),
    // P4E2A safeguard: keep advanced promotion activation strictly off outside isolated tests until P4E2B review.
    'advanced_promotions' => false,
];
