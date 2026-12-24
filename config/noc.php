<?php

return [
    'enabled' => env('MADN_NOC_ENABLED', false),
    'binary' => env('MADN_NOC_BINARY', ''),
    'dsn' => env('MADN_NOC_DSN', ''),
    'identity_key' => env('MADN_TELEMETRY_ID_KEY', ''),
];
