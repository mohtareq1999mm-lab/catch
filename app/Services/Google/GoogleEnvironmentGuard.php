<?php

declare(strict_types=1);

namespace App\Services\Google;

/**
 * Enforces environment isolation and fail-closed validation for Google
 * integrations (GTM and GA4 public identifiers, environment consistency,
 * and cross-environment leakage prevention).
 *
 * Source of truth for runtime environment: Laravel's `app()->environment()`.
 * Source of truth for configuration: `config('google.*')` (never database
 * `settings.options`, preventing database snapshot restores from leaking
 * production IDs into development/testing or vice versa).
 */
class GoogleEnvironmentGuard
{
    public const TIER_PRODUCTION = 'production';
    public const TIER_DEVELOPMENT = 'development';
    public const TIER_UNKNOWN = 'unknown';

    /**
     * Non-production Laravel environment names treated as the development/testing tier.
     *
     * @var array<int, string>
     */
    private const DEVELOPMENT_ENVIRONMENTS = [
        'local',
        'testing',
        'development',
        'dev',
        'staging',
        'qa',
    ];

    /**
     * Strict format patterns for public Google tag identifiers.
     */
    private const GTM_CONTAINER_ID_PATTERN = '/^GTM-[A-Z0-9]{4,12}$/';
    private const GA4_MEASUREMENT_ID_PATTERN = '/^G-[A-Z0-9]{6,16}$/';

    /**
     * Reserved/test tokens that must never be accepted as production identifiers.
     *
     * @var array<int, string>
     */
    private const NON_PRODUCTION_ID_MARKERS = [
        'DEV',
        'TEST',
        'LOCAL',
        'STAGE',
        'STAGING',
        'SANDBOX',
        'DUMMY',
        'FAKE',
        'EXAMPLE',
        'XXXX',
    ];

    public function __construct(
        private ?GoogleIntegrationLogger $logger = null,
    ) {
        $this->logger ??= new GoogleIntegrationLogger();
    }

    /**
     * Actual Laravel environment string from `app()->environment()`.
     */
    public function runtimeEnvironment(): string
    {
        return strtolower(trim((string) app()->environment()));
    }

    /**
     * Resolve the canonical isolation tier ('production', 'development', or 'unknown')
     * strictly from Laravel's runtime environment.
     */
    public function runtimeTier(): string
    {
        $env = $this->runtimeEnvironment();

        if ($env === 'production' || $env === 'prod') {
            return self::TIER_PRODUCTION;
        }

        if (in_array($env, self::DEVELOPMENT_ENVIRONMENTS, true)) {
            return self::TIER_DEVELOPMENT;
        }

        return self::TIER_UNKNOWN;
    }

    public function isProduction(): bool
    {
        return $this->runtimeTier() === self::TIER_PRODUCTION;
    }

    public function isDevelopmentTier(): bool
    {
        return $this->runtimeTier() === self::TIER_DEVELOPMENT;
    }

    /**
     * Verify that the runtime environment is recognized and does not conflict
     * with an optional `google.expected_environment` assertion, and that no
     * Social Login OAuth credentials are reused for Google Ads.
     */
    public function isEnvironmentConsistent(): bool
    {
        $tier = $this->runtimeTier();
        if ($tier === self::TIER_UNKNOWN) {
            $this->logBlocked('environment', 'validate_runtime_tier', 'ERR_UNKNOWN_APP_ENV', 'Unrecognized APP_ENV fails closed.');

            return false;
        }

        $expected = $this->normalizeOptionalString(config('google.expected_environment'));
        if ($expected !== null) {
            $expectedLower = strtolower($expected);
            $expectedTier = match (true) {
                in_array($expectedLower, ['production', 'prod'], true) => self::TIER_PRODUCTION,
                in_array($expectedLower, self::DEVELOPMENT_ENVIRONMENTS, true) => self::TIER_DEVELOPMENT,
                default => self::TIER_UNKNOWN,
            };

            if ($expectedTier === self::TIER_UNKNOWN || $expectedTier !== $tier) {
                $this->logBlocked('environment', 'validate_expected_environment', 'ERR_ENV_CONFLICT', 'GOOGLE_INTEGRATION_ENV conflicts with actual APP_ENV.');

                return false;
            }
        }

        if ($this->hasSocialLoginCredentialConflict()) {
            $this->logBlocked('environment', 'validate_credential_separation', 'ERR_SOCIAL_LOGIN_CREDENTIAL_REUSE', 'Google Ads OAuth credentials must not reuse Social Login credentials.');

            return false;
        }

        return true;
    }

    /**
     * Detect if Google Ads OAuth configuration reuses customer Social Login
     * (`services.google.client_id` or `services.google.client_secret`).
     */
    public function hasSocialLoginCredentialConflict(): bool
    {
        $socialClientId = $this->normalizeOptionalString(config('services.google.client_id'));
        $socialClientSecret = $this->normalizeOptionalString(config('services.google.client_secret'));

        $adsClientId = $this->normalizeOptionalString(config('google.ads.oauth.client_id'));
        $adsClientSecret = $this->normalizeOptionalString(config('google.ads.oauth.client_secret'));

        if ($adsClientId !== null && $socialClientId !== null && hash_equals($socialClientId, $adsClientId)) {
            return true;
        }

        if ($adsClientSecret !== null && $socialClientSecret !== null && hash_equals($socialClientSecret, $adsClientSecret)) {
            return true;
        }

        return false;
    }

    /**
     * Validate and resolve the Google Tag Manager configuration for the current
     * runtime environment. Fails closed (`enabled = false`, `container_id = null`)
     * on any missing, malformed, unallowlisted, or cross-environment ID.
     *
     * @return array{enabled: bool, container_id: ?string}
     */
    public function resolveGtmConfig(): array
    {
        $closed = [
            'enabled' => false,
            'container_id' => null,
        ];

        if (! (bool) config('google.enabled', false)) {
            return $closed;
        }

        if (! (bool) config('google.gtm.enabled', false)) {
            return $closed;
        }

        if (! $this->isEnvironmentConsistent()) {
            return $closed;
        }

        $containerId = $this->normalizeOptionalString(config('google.gtm.container_id'));
        if ($containerId === null) {
            $this->logBlocked('gtm', 'resolve_container_id', 'ERR_GTM_ID_MISSING', 'GTM is enabled but container_id is missing.');

            return $closed;
        }

        if (preg_match(self::GTM_CONTAINER_ID_PATTERN, $containerId) !== 1) {
            $this->logBlocked('gtm', 'resolve_container_id', 'ERR_GTM_ID_INVALID_FORMAT', 'GTM container_id failed format validation.');

            return $closed;
        }

        $devAllowed = $this->normalizeIdList(config('google.gtm.development_allowed_ids', []));
        $prodAllowed = $this->normalizeIdList(config('google.gtm.production_allowed_ids', []));

        if (! $this->passesAllowlistIsolation('gtm', $containerId, $devAllowed, $prodAllowed)) {
            return $closed;
        }

        return [
            'enabled' => true,
            'container_id' => $containerId,
        ];
    }

    /**
     * Validate and resolve the Google Analytics 4 configuration for the current
     * runtime environment. Fails closed (`enabled = false`, `measurement_id = null`,
     * `debug_mode = false`) on any missing, malformed, unallowlisted, or
     * cross-environment ID.
     *
     * @return array{enabled: bool, measurement_id: ?string, debug_mode: bool}
     */
    public function resolveGa4Config(): array
    {
        $closed = [
            'enabled' => false,
            'measurement_id' => null,
            'debug_mode' => false,
        ];

        if (! (bool) config('google.enabled', false)) {
            return $closed;
        }

        if (! (bool) config('google.ga4.enabled', false)) {
            return $closed;
        }

        if (! $this->isEnvironmentConsistent()) {
            return $closed;
        }

        $measurementId = $this->normalizeOptionalString(config('google.ga4.measurement_id'));
        if ($measurementId === null) {
            $this->logBlocked('ga4', 'resolve_measurement_id', 'ERR_GA4_ID_MISSING', 'GA4 is enabled but measurement_id is missing.');

            return $closed;
        }

        if (preg_match(self::GA4_MEASUREMENT_ID_PATTERN, $measurementId) !== 1) {
            $this->logBlocked('ga4', 'resolve_measurement_id', 'ERR_GA4_ID_INVALID_FORMAT', 'GA4 measurement_id failed format validation.');

            return $closed;
        }

        $devAllowed = $this->normalizeIdList(config('google.ga4.development_allowed_ids', []));
        $prodAllowed = $this->normalizeIdList(config('google.ga4.production_allowed_ids', []));

        if (! $this->passesAllowlistIsolation('ga4', $measurementId, $devAllowed, $prodAllowed)) {
            return $closed;
        }

        // debug_mode is strictly forbidden in production so production traffic
        // cannot accidentally pollute GA4 DebugView.
        $debugMode = $this->isProduction()
            ? false
            : (bool) config('google.ga4.debug_mode', false);

        return [
            'enabled' => true,
            'measurement_id' => $measurementId,
            'debug_mode' => $debugMode,
        ];
    }

    /**
     * Validate and resolve the Google Analytics 4 Measurement Protocol server-side
     * configuration for the current runtime environment.
     *
     * Fails closed on:
     * - google.enabled is false
     * - google.ga4.enabled is false
     * - google.ga4.measurement_protocol.enabled is false
     * - environment inconsistency
     * - invalid or unallowlisted measurement_id
     * - missing or empty api_secret
     *
     * @return array{
     *     enabled: bool,
     *     measurement_id: ?string,
     *     api_secret: ?string,
     *     endpoint: string,
     *     debug_endpoint: string,
     *     timeout_seconds: int,
     *     retry_attempts: int,
     *     debug_mode: bool
     * }
     */
    public function resolveGa4MeasurementProtocolConfig(): array
    {
        $closed = [
            'enabled' => false,
            'measurement_id' => null,
            'api_secret' => null,
            'endpoint' => 'https://www.google-analytics.com/mp/collect',
            'debug_endpoint' => 'https://www.google-analytics.com/debug/mp/collect',
            'timeout_seconds' => 5,
            'retry_attempts' => 3,
            'debug_mode' => false,
        ];

        $ga4Config = $this->resolveGa4Config();
        if (! $ga4Config['enabled'] || $ga4Config['measurement_id'] === null) {
            return $closed;
        }

        if (! (bool) config('google.ga4.measurement_protocol.enabled', false)) {
            return $closed;
        }

        $apiSecret = $this->normalizeOptionalString(config('google.ga4.measurement_protocol.api_secret'));
        if ($apiSecret === null) {
            $this->logBlocked('ga4_mp', 'resolve_api_secret', 'ERR_GA4_MP_SECRET_MISSING', 'GA4 Measurement Protocol is enabled but api_secret is missing.');

            return $closed;
        }

        return [
            'enabled' => true,
            'measurement_id' => $ga4Config['measurement_id'],
            'api_secret' => $apiSecret,
            'endpoint' => (string) config('google.ga4.measurement_protocol.endpoint', 'https://www.google-analytics.com/mp/collect'),
            'debug_endpoint' => (string) config('google.ga4.measurement_protocol.debug_endpoint', 'https://www.google-analytics.com/debug/mp/collect'),
            'timeout_seconds' => (int) config('google.ga4.measurement_protocol.timeout_seconds', 5),
            'retry_attempts' => (int) config('google.ga4.measurement_protocol.retry_attempts', 3),
            'debug_mode' => $ga4Config['debug_mode'],
        ];
    }

    /**
     * Safe public configuration contract for `SettingResource` (`data.google`).
     *
     * Contains ONLY the runtime environment name and validated public GTM/GA4
     * frontend identifiers. Never includes Ads, OAuth, Merchant feed tokens,
     * developer tokens, refresh tokens, or allowlist internals.
     *
     * @return array{
     *     environment: string,
     *     gtm: array{enabled: bool, container_id: ?string},
     *     ga4: array{enabled: bool, measurement_id: ?string, debug_mode: bool}
     * }
     */
    public function publicFrontendConfig(): array
    {
        return [
            'environment' => $this->runtimeEnvironment(),
            'gtm' => $this->resolveGtmConfig(),
            'ga4' => $this->resolveGa4Config(),
        ];
    }

    /**
     * Enforce strict allowlist isolation between development and production tiers.
     *
     * Rules:
     * 1. Overlap between development_allowed_ids and production_allowed_ids is a
     *    configuration conflict and fails closed.
     * 2. In development tier:
     *    - ID must not be in production_allowed_ids.
     *    - development_allowed_ids must be non-empty and contain the ID.
     * 3. In production tier:
     *    - ID must not be in development_allowed_ids.
     *    - ID must not contain any non-production test/dev marker (DEV, TEST, LOCAL, etc.).
     *    - production_allowed_ids must be non-empty and contain the ID.
     *
     * @param  array<int, string>  $devAllowed
     * @param  array<int, string>  $prodAllowed
     */
    private function passesAllowlistIsolation(
        string $service,
        string $id,
        array $devAllowed,
        array $prodAllowed,
    ): bool {
        $overlap = array_intersect($devAllowed, $prodAllowed);
        if ($overlap !== []) {
            $this->logBlocked($service, 'validate_allowlist_isolation', 'ERR_ALLOWLIST_OVERLAP', 'Development and production allowlists must not share IDs.');

            return false;
        }

        if ($this->isDevelopmentTier()) {
            if (in_array($id, $prodAllowed, true)) {
                $this->logBlocked($service, 'validate_allowlist_isolation', 'ERR_PROD_ID_IN_DEV', 'Production ID rejected in non-production environment.');

                return false;
            }

            if ($devAllowed === [] || ! in_array($id, $devAllowed, true)) {
                $this->logBlocked($service, 'validate_allowlist_isolation', 'ERR_DEV_ID_NOT_ALLOWLISTED', 'ID is not in the development allowlist.');

                return false;
            }

            return true;
        }

        if ($this->isProduction()) {
            if (in_array($id, $devAllowed, true)) {
                $this->logBlocked($service, 'validate_allowlist_isolation', 'ERR_DEV_ID_IN_PROD', 'Development ID rejected in production environment.');

                return false;
            }

            if ($this->looksLikeNonProductionId($id)) {
                $this->logBlocked($service, 'validate_allowlist_isolation', 'ERR_TEST_MARKER_ID_IN_PROD', 'Development/test marker ID rejected in production environment.');

                return false;
            }

            if ($prodAllowed === [] || ! in_array($id, $prodAllowed, true)) {
                $this->logBlocked($service, 'validate_allowlist_isolation', 'ERR_PROD_ID_NOT_ALLOWLISTED', 'ID is not in the production allowlist.');

                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Check whether the suffix of a GTM/GA4 ID carries an explicit dev/test marker.
     */
    private function looksLikeNonProductionId(string $id): bool
    {
        $parts = explode('-', strtoupper($id), 2);
        $suffix = $parts[1] ?? strtoupper($id);

        foreach (self::NON_PRODUCTION_ID_MARKERS as $marker) {
            if (str_contains($suffix, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeIdList(mixed $list): array
    {
        if (is_string($list)) {
            $list = explode(',', $list);
        }

        if (! is_array($list)) {
            return [];
        }

        $normalized = [];
        foreach ($list as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }

            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function logBlocked(string $service, string $operation, string $errorCode, string $message): void
    {
        try {
            $this->logger?->record([
                'service' => $service,
                'operation' => $operation,
                'status' => 'blocked',
                'error_code' => $errorCode,
                'sanitized_message' => $message,
            ]);
        } catch (\Throwable) {
            // Diagnostics must never break fail-closed resolution.
        }
    }
}
