<?php

return [
    'crm_reminders' => ['enabled' => env('CRM_REMINDERS_ENABLED', false)],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'instagram' => [
        'realtime' => [
            'enabled' => env('INSTAGRAM_REALTIME_ENABLED', false) === true,
            'host' => env('REVERB_PUBLIC_HOST', 'localhost'),
            'port' => (int) env('REVERB_PUBLIC_PORT', 443),
            'tls' => env('REVERB_PUBLIC_TLS', true) === true,
        ],
        'webhook' => [
            'enabled' => env('INSTAGRAM_WEBHOOK_ENABLED', false) === true,
            'secret' => env('META_APP_SECRET'),
            'verify_token' => env('INSTAGRAM_WEBHOOK_VERIFY_TOKEN'),
            'queue' => env('INSTAGRAM_WEBHOOK_QUEUE', 'instagram-webhooks'),
        ],
        'sync' => [
            'enabled' => env('INSTAGRAM_SYNC_ENABLED', false) === true,
            'incremental' => env('INSTAGRAM_SYNC_INCREMENTAL', '*/30 * * * *'),
            'full' => env('INSTAGRAM_SYNC_FULL', '0 2 * * *'),
            'account' => env('INSTAGRAM_SYNC_ACCOUNT', '0 */6 * * *'),
            'insights' => env('INSTAGRAM_SYNC_INSIGHTS', '0 3 * * *'),
            'budget' => (int) env('INSTAGRAM_SYNC_INSIGHT_BUDGET', 100),
        ],
        'recovery' => [
            'enabled' => (bool) env('INSTAGRAM_INBOX_RECOVERY_ENABLED', false),
            'requests' => (int) env('INSTAGRAM_INBOX_RECOVERY_REQUESTS', 12),
            'batch' => (int) env('INSTAGRAM_INBOX_RECOVERY_BATCH', 25),
            'interval' => (int) env('INSTAGRAM_INBOX_RECOVERY_INTERVAL', 15),
        ],
        'comment_requests' => (int) env('INSTAGRAM_COMMENT_REQUESTS', 12),
        'inbox_timeout' => (int) env('INSTAGRAM_INBOX_TIMEOUT', 60),
        'inbox_ipv4' => (bool) env('INSTAGRAM_INBOX_IPV4', true),
        'proxy_streams' => (int) env('INSTAGRAM_PROXY_MAX_STREAMS', 24),
        'proxy_user_streams' => (int) env('INSTAGRAM_PROXY_MAX_STREAMS_PER_USER', 12),
        'version' => env('INSTAGRAM_API_VERSION', 'v24.0'),
        'connect_timeout' => (int) env('INSTAGRAM_CONNECT_TIMEOUT', 3),
        'timeout' => (int) env('INSTAGRAM_TIMEOUT', 10),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
