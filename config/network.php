<?php

return [
    'discovery_enabled' => env('MADN_NETWORK_DISCOVERY_ENABLED', false),
    'enabled' => env('MADN_PROVISIONING_ENABLED', false),
    'organization_id' => env('MADN_PROVISIONING_ORGANIZATION_ID'),
    'acs' => json_decode((string) env('MADN_ACS_READ_JSON', '{}'), true) ?: [],
    'olt' => json_decode((string) env('MADN_OLT_READ_JSON', '{}'), true) ?: [],
    'targets' => json_decode((string) env('MADN_NAS_TARGETS_JSON', '{}'), true) ?: [],
];
