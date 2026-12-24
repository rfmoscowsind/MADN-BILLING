<?php

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'aaa' => [
            'driver' => 'pgsql',
            'host' => env('AAA_DB_HOST', '127.0.0.1'),
            'port' => env('AAA_DB_PORT', '5432'),
            'database' => env('AAA_DB_DATABASE', 'madn_aaa'),
            'username' => env('AAA_DB_USERNAME', 'madn_aaa'),
            'password' => env('AAA_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => env('AAA_DB_SSLMODE', 'require'),
        ],
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'madn_dev'),
            'username' => env('DB_USERNAME', 'madn_dev'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            // ponytail: Laravel writes UTC wall-clock strings; pin the PG session to UTC so a
            // server-side timezone (staging uses Asia/Jakarta) cannot shift timestamptz by 7h.
            'timezone' => 'UTC',
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
