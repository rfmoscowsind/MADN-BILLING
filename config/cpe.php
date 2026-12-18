<?php

return [
    // Cached, GET-only CPE monitoring is independent from provisioning writes.
    'enabled' => env('MADN_CPE_ENABLED', false),
    'freshness_seconds' => 900,
    // Exact NAS UUID => operator-verified single-WAN profile; no guessed paths.
    'profiles' => json_decode((string) env('MADN_CPE_PROFILES_JSON', '{}'), true) ?: [],
];
