<?php

return [
    'channels' => [
        'email' => (bool) env('NOTIFICATION_EMAIL_ENABLED', false),
        'wa' => (bool) env('NOTIFICATION_WA_ENABLED', false),
        'fcm' => (bool) env('NOTIFICATION_FCM_ENABLED', false),
    ],
    'endpoints' => [
        'email' => env('NOTIFICATION_EMAIL_URL'),
        'wa' => env('NOTIFICATION_WA_URL'),
        'fcm' => env('NOTIFICATION_FCM_URL'),
    ],
    'tokens' => [
        'email' => env('NOTIFICATION_EMAIL_TOKEN'),
        'wa' => env('NOTIFICATION_WA_TOKEN'),
        'fcm' => env('NOTIFICATION_FCM_TOKEN'),
    ],
    'timeout' => (int) env('NOTIFICATION_HTTP_TIMEOUT', 5),
];
