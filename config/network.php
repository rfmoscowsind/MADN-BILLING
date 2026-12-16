<?php

return [
    'enabled' => env('MADN_PROVISIONING_ENABLED', false),
    'organization_id' => env('MADN_PROVISIONING_ORGANIZATION_ID'),
    'acs' => json_decode((string) env('MADN_ACS_READ_JSON', '{}'), true) ?: [],
    'targets' => json_decode((string) env('MADN_NAS_TARGETS_JSON', '{}'), true) ?: [],
];
