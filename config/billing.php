<?php
return [
    'simulation' => env('BILLING_SIMULATION', false),
    'legacy_gis' => env('BILLING_LEGACY_GIS', false),
    'wan_monitor' => env('BILLING_WAN_MONITOR', false),
    'isolation_test_subscription_id' => (int) env('QA_ISOLATION_TEST_SUBSCRIPTION_ID', 0),
];
