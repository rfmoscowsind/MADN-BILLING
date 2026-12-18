<?php

return [
    // Cached, GET-only CPE monitoring is independent from provisioning writes.
    'enabled' => env('MADN_CPE_ENABLED', false),
    'freshness_seconds' => 900,
    // Exact NAS UUID => verified legacy profile OR exact binding UUID profiles; no guessed paths.
    'profiles' => json_decode((string) env('MADN_CPE_PROFILES_JSON', '{}'), true) ?: [],
];
