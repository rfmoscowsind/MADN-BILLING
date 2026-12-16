<?php

return [
    'enabled' => env('MADN_PROVISIONING_ENABLED', false),
    'organization_id' => env('MADN_PROVISIONING_ORGANIZATION_ID'),
    'targets' => json_decode((string) env('MADN_NAS_TARGETS_JSON', '{}'), true) ?: [],
];
