<?php

// Every value comes from the secret store, never the repository. See docs/p5a-operations.md.
return [
    // Pin to the original APP_KEY before the first APP_KEY rotation: stored seals and
    // the legacy search index stay verifiable without ever rewriting history.
    'integrity' => env('INTEGRITY_KEY'),
    // "version:base64:..." entries, comma separated, independent of every other key.
    'lookup' => env('LOOKUP_KEYS', ''),
    // Decrypt-only guest link copies sealed before the current GUEST_COPY_KEY.
    'guest_previous' => env('GUEST_COPY_PREVIOUS_KEYS', ''),
];
