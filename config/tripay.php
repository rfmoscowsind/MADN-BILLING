<?php

return [
    'enabled' => env('TRIPAY_ENABLED', false),
    'reversal_resolution_enabled' => env('TRIPAY_REVERSAL_RESOLUTION_ENABLED', false),
    'sandbox' => env('TRIPAY_SANDBOX', true),
    'organization_id' => env('TRIPAY_ORGANIZATION_ID'),
    'merchant_code' => env('TRIPAY_MERCHANT_CODE'),
    'api_key' => env('TRIPAY_API_KEY'),
    'private_key' => env('TRIPAY_PRIVATE_KEY'),
    'channels' => array_filter(explode(',', (string) env('TRIPAY_VA_CHANNELS', ''))),
    'callback_url' => env('TRIPAY_CALLBACK_URL'),
];
