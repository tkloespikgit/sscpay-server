<?php

return [
    'payment_discrepancies_enabled' => (bool) env('PLATFORM_MONITOR_PAYMENT_DISCREPANCIES_ENABLED', false),
    'scheduler_ping' => env('HEALTHCHECKS_SCHEDULER_PING_URL'),
    'backup_ping' => env('HEALTHCHECKS_BACKUP_PING_URL'),
    'queue_pings' => [
        'notifications' => env('HEALTHCHECKS_NOTIFICATIONS_PING_URL'),
        'payment-links' => env('HEALTHCHECKS_PAYMENT_LINKS_PING_URL'),
        'default' => env('HEALTHCHECKS_DEFAULT_QUEUE_PING_URL'),
        'low' => env('HEALTHCHECKS_LOW_QUEUE_PING_URL'),
    ],
    'worker_timeouts' => [
        'notifications' => 120,
        'payment-links' => 120,
        'default' => 120,
        'low' => 1800,
    ],
    'healthchecks_token' => env('PLATFORM_MONITOR_HEALTHCHECKS_TOKEN', env('PLATFORM_MONITOR_EXTERNAL_TOKEN')),
    'telegram_token' => env('PLATFORM_MONITOR_TELEGRAM_BOT_TOKEN'),
    'telegram_chat' => env('PLATFORM_MONITOR_TELEGRAM_CHAT_ID'),
];
