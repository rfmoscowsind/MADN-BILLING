<?php

return [
    'channels' => [
        'email' => (bool) env('NOTIFICATION_EMAIL_ENABLED', false),
        'wa' => (bool) env('NOTIFICATION_WA_ENABLED', false),
        'fcm' => (bool) env('NOTIFICATION_FCM_ENABLED', false),
    ],
];
