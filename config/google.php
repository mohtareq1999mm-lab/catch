<?php

declare(strict_types=1);

$parseList = static function (mixed $raw): array {
    if (is_array($raw)) {
        return array_values(array_filter(array_map('trim', array_map('strval', $raw)), static fn (string $v): bool => $v !== ''));
    }

    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
};

$optionalString = static function (mixed $raw, ?string $default = null): ?string {
    if (!is_string($raw)) {
        return $default;
    }

    $trimmed = trim($raw);

    return $trimmed !== '' ? $trimmed : $default;
};

return [

    /*
    |--------------------------------------------------------------------------
    | 1. General Integration & Environment Controls
    |--------------------------------------------------------------------------
    |
    | All Google integrations are disabled by default and fail closed.
    | The authoritative runtime environment is always Laravel's app()->environment().
    | When `expected_environment` is set (e.g. 'development' or 'production'),
    | GoogleEnvironmentGuard requires it to match the actual runtime tier;
    | any conflict fails closed across every Google integration.
    |
    | Database settings (settings.options) NEVER override any value in this file.
    |
    */

    'enabled' => filter_var(env('GOOGLE_INTEGRATIONS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'expected_environment' => $optionalString(env('GOOGLE_INTEGRATION_ENV')),

    /*
    |--------------------------------------------------------------------------
    | 2. Google Tag Manager (GTM)
    |--------------------------------------------------------------------------
    |
    | Single GTM container configuration.
    | - container_id must match ^GTM-[A-Z0-9]{4,12}$ when enabled.
    | - development_allowed_ids: explicit allowlist of GTM container IDs
    |   permitted in non-production environments (local, testing, development, staging).
    | - production_allowed_ids: explicit allowlist of GTM container IDs
    |   permitted in production.
    | - An ID present in both lists, missing from the active tier's allowlist,
    |   or belonging to the opposite tier fails closed.
    |
    */

    'gtm' => [
        'enabled' => filter_var(env('GOOGLE_GTM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'container_id' => $optionalString(env('GOOGLE_GTM_CONTAINER_ID')),
        'development_allowed_ids' => $parseList(env('GOOGLE_GTM_DEV_ALLOWED_IDS', '')),
        'production_allowed_ids' => $parseList(env('GOOGLE_GTM_PROD_ALLOWED_IDS', '')),
    ],

    /*
    |--------------------------------------------------------------------------
    | 3. Google Analytics 4 (GA4 — Loaded via GTM Only)
    |--------------------------------------------------------------------------
    |
    | GA4 is configured through GTM only (no standalone gtag.js installation).
    | - measurement_id must match ^G-[A-Z0-9]{6,16}$ when enabled.
    | - development_allowed_ids: explicit allowlist of GA4 measurement IDs
    |   permitted in non-production environments.
    | - production_allowed_ids: explicit allowlist of GA4 measurement IDs
    |   permitted in production.
    | - debug_mode is automatically forced off in production by GoogleEnvironmentGuard.
    |
    */

    'ga4' => [
        'enabled' => filter_var(env('GOOGLE_GA4_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'measurement_id' => $optionalString(env('GOOGLE_GA4_MEASUREMENT_ID')),
        'debug_mode' => filter_var(env('GOOGLE_GA4_DEBUG_MODE', false), FILTER_VALIDATE_BOOLEAN),
        'development_allowed_ids' => $parseList(env('GOOGLE_GA4_DEV_ALLOWED_IDS', '')),
        'production_allowed_ids' => $parseList(env('GOOGLE_GA4_PROD_ALLOWED_IDS', '')),
        'purchase_claim' => [
            'lease_ttl_seconds' => max(10, (int) env('GOOGLE_GA4_PURCHASE_LEASE_TTL_SECONDS', 60)),
            'acknowledged_ttl_days' => max(1, (int) env('GOOGLE_GA4_PURCHASE_ACK_TTL_DAYS', 90)),
            'lock_seconds' => max(3, (int) env('GOOGLE_GA4_PURCHASE_LOCK_SECONDS', 5)),
        ],
        'measurement_protocol' => [
            'enabled' => filter_var(env('GOOGLE_GA4_MEASUREMENT_PROTOCOL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'api_secret' => $optionalString(env('GOOGLE_GA4_API_SECRET')),
            'endpoint' => $optionalString(env('GOOGLE_GA4_MP_ENDPOINT'), 'https://www.google-analytics.com/mp/collect'),
            'debug_endpoint' => $optionalString(env('GOOGLE_GA4_MP_DEBUG_ENDPOINT'), 'https://www.google-analytics.com/debug/mp/collect'),
            'timeout_seconds' => max(1, (int) env('GOOGLE_GA4_MP_TIMEOUT_SECONDS', 5)),
            'retry_attempts' => max(1, (int) env('GOOGLE_GA4_MP_RETRY_ATTEMPTS', 3)),
            'dispatch_lock_seconds' => max(5, (int) env('GOOGLE_GA4_MP_DISPATCH_LOCK_SECONDS', 30)),
            'fallback_client_id_prefix' => $optionalString(env('GOOGLE_GA4_FALLBACK_CLIENT_ID_PREFIX'), 'meem_anon_'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 4. Google Merchant Center (Read-Only XML Product Feed)
    |--------------------------------------------------------------------------
    |
    | Read-only RSS 2.0 XML feed for physical products only.
    | Default language is 'en', with 'ar' supported via ?lang=ar.
    | feed_token is a secret verified in constant time and NEVER exposed in
    | public settings responses or logs.
    |
    */

    'merchant_center' => [
        'enabled' => filter_var(env('GOOGLE_MERCHANT_FEED_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'feed_token' => $optionalString(env('GOOGLE_MERCHANT_FEED_TOKEN')),
        'default_locale' => $optionalString(env('GOOGLE_MERCHANT_FEED_LOCALE'), 'en'),
        'supported_locales' => ['en', 'ar'],
        'physical_products_only' => true,
        'cache_ttl_minutes' => (int) env('GOOGLE_MERCHANT_FEED_CACHE_TTL_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | 5. Google Ads REST API & 6. OAuth 2.0 Credentials
    |--------------------------------------------------------------------------
    |
    | Uses Laravel's HTTP client against the official Google Ads REST API.
    | Note: v19, v20, v21, and v22 have reached sunset as of November 2026;
    | default active version is v26 (launched October 2026, supported through
    | November 2027) and remains configurable via GOOGLE_ADS_API_VERSION.
    |
    | OAuth credentials here (GOOGLE_ADS_CLIENT_*) are strictly isolated from
    | customer Socialite login credentials (GOOGLE_CLIENT_* in config/services.php).
    |
    */

    'ads' => [
        'enabled' => filter_var(env('GOOGLE_ADS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'api_version' => $optionalString(env('GOOGLE_ADS_API_VERSION'), 'v26'),
        'base_url' => $optionalString(env('GOOGLE_ADS_BASE_URL'), 'https://googleads.googleapis.com'),
        'developer_token' => $optionalString(env('GOOGLE_ADS_DEVELOPER_TOKEN')),
        'login_customer_id' => $optionalString(env('GOOGLE_ADS_LOGIN_CUSTOMER_ID')),
        'customer_id' => $optionalString(env('GOOGLE_ADS_CUSTOMER_ID')),
        'timeout_seconds' => (int) env('GOOGLE_ADS_TIMEOUT_SECONDS', 15),
        'connect_timeout_seconds' => (int) env('GOOGLE_ADS_CONNECT_TIMEOUT_SECONDS', 5),

        'oauth' => [
            'client_id' => $optionalString(env('GOOGLE_ADS_CLIENT_ID')),
            'client_secret' => $optionalString(env('GOOGLE_ADS_CLIENT_SECRET')),
            'redirect_uri' => $optionalString(env('GOOGLE_ADS_REDIRECT_URI')),
            'refresh_token' => $optionalString(env('GOOGLE_ADS_REFRESH_TOKEN')),
            'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'scope' => 'https://www.googleapis.com/auth/adwords',
            'state_ttl_minutes' => 10,
        ],

        /*
        |----------------------------------------------------------------------
        | 7. Ads Test-Account Restrictions & Mutation Safety Guards
        |----------------------------------------------------------------------
        |
        | test_mode_only and validate_only_default are enabled by default.
        | All mutations must target an explicitly allowlisted test customer ID,
        | verify `customer.test_account === true` immediately before mutation,
        | and force created campaign / ad-group statuses to PAUSED.
        |
        */

        'safety' => [
            'test_mode_only' => filter_var(env('GOOGLE_ADS_TEST_MODE_ONLY', true), FILTER_VALIDATE_BOOLEAN),
            'validate_only_default' => filter_var(env('GOOGLE_ADS_VALIDATE_ONLY_DEFAULT', true), FILTER_VALIDATE_BOOLEAN),
            'require_test_account_verification' => true,
            'forced_campaign_status' => 'PAUSED',
            'forced_ad_group_status' => 'PAUSED',
            'allowed_test_customer_ids' => $parseList(env('GOOGLE_ADS_ALLOWED_TEST_CUSTOMER_IDS', '')),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 8. Diagnostic Logging
    |--------------------------------------------------------------------------
    |
    | Structured, redacted diagnostics via GoogleIntegrationLogger.
    | Secrets, tokens, headers, OAuth state/verifiers, payment details, and
    | customer PII are stripped before reaching the log channel.
    |
    */

    'logging' => [
        'enabled' => filter_var(env('GOOGLE_LOGGING_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'channel' => env('GOOGLE_LOG_CHANNEL', env('LOG_CHANNEL', 'stack')),
    ],

];
