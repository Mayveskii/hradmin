<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Bitrix24 Rate Limit
    |--------------------------------------------------------------------------
    |
    | Maximum number of API requests per second to Bitrix24.
    | Default: 50 req/sec (per Bitrix24 documentation)
    |
    */
    'rate_limit' => (int) env('BITRIX_RATE_LIMIT', 50),

    /*
    |--------------------------------------------------------------------------
    | Incremental Sync Feature Flag
    |--------------------------------------------------------------------------
    |
    | Enable incremental synchronization before report generation.
    | When enabled, reports will fetch fresh data from Bitrix24 API.
    |
    */
    'enable_incremental_sync' => (bool) env('ENABLE_INCREMENTAL_SYNC', false),

    /*
    |--------------------------------------------------------------------------
    | Webhook IP Whitelist
    |--------------------------------------------------------------------------
    |
    | Allowed IP addresses/ranges for incoming Bitrix24 webhooks.
    | Format: comma-separated CIDR notation (e.g., "185.182.111.0/24")
    |
    */
    'webhook_ip_whitelist' => array_filter(
        array_map('trim', explode(',', env('BITRIX_WEBHOOK_IPS', '185.182.111.0/24')))
    ),

    /*
    |--------------------------------------------------------------------------
    | Webhook Signature Verification
    |--------------------------------------------------------------------------
    |
    | Enable signature verification for incoming webhooks.
    | Requires BITRIX_WEBHOOK_SECRET in .env
    |
    */
    'webhook_verify_signature' => (bool) env('BITRIX_WEBHOOK_VERIFY_SIGNATURE', false),
    'webhook_secret' => env('BITRIX_WEBHOOK_SECRET', ''),

    /*
    |--------------------------------------------------------------------------
    | Cache TTL Settings
    |--------------------------------------------------------------------------
    |
    | Time-to-live (in seconds) for various cached data.
    |
    */
    'cache_ttl' => [
        'user_names' => (int) env('BITRIX_CACHE_USER_NAMES', 86400), // 24 hours
        'sync_results' => (int) env('BITRIX_CACHE_SYNC_RESULTS', 60), // 1 minute
    ],

    /*
    |--------------------------------------------------------------------------
    | Retry Configuration
    |--------------------------------------------------------------------------
    |
    | Settings for exponential backoff retry logic.
    |
    */
    'retry' => [
        'max_attempts' => (int) env('BITRIX_RETRY_MAX_ATTEMPTS', 3),
        'base_delay_ms' => (int) env('BITRIX_RETRY_BASE_DELAY', 1000), // 1 second
    ],
];

