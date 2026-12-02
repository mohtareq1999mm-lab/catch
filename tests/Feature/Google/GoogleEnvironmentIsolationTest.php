<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use App\Services\Google\GoogleEnvironmentGuard;
use App\Services\Google\GoogleIntegrationLogger;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Marvel\Database\Models\Settings;
use Marvel\Database\Models\User;
use Marvel\Enums\Permission as PermissionEnum;
use Marvel\Enums\Role as RoleEnum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GoogleEnvironmentIsolationTest extends TestCase
{
    use DatabaseTransactions;

    private string $originalEnv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalEnv = (string) $this->app['env'];

        // Prevent any stray external HTTP call from ever occurring.
        Http::preventStrayRequests();

        $this->resetGoogleConfigToSafeDefaults();
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->originalEnv;

        parent::tearDown();
    }

    private function setRuntimeEnvironment(string $env): void
    {
        $this->app['env'] = $env;
    }

    private function resetGoogleConfigToSafeDefaults(): void
    {
        config([
            'google.enabled' => false,
            'google.expected_environment' => null,
            'google.gtm.enabled' => false,
            'google.gtm.container_id' => null,
            'google.gtm.development_allowed_ids' => [],
            'google.gtm.production_allowed_ids' => [],
            'google.ga4.enabled' => false,
            'google.ga4.measurement_id' => null,
            'google.ga4.debug_mode' => false,
            'google.ga4.development_allowed_ids' => [],
            'google.ga4.production_allowed_ids' => [],
            'google.merchant_center.enabled' => false,
            'google.merchant_center.feed_token' => null,
            'google.merchant_center.default_locale' => 'en',
            'google.merchant_center.physical_products_only' => true,
            'google.ads.enabled' => false,
            'google.ads.api_version' => 'v26',
            'google.ads.developer_token' => null,
            'google.ads.login_customer_id' => null,
            'google.ads.customer_id' => null,
            'google.ads.oauth.client_id' => null,
            'google.ads.oauth.client_secret' => null,
            'google.ads.oauth.redirect_uri' => null,
            'google.ads.oauth.refresh_token' => null,
            'google.ads.safety.test_mode_only' => true,
            'google.ads.safety.validate_only_default' => true,
            'google.ads.safety.allowed_test_customer_ids' => [],
            'services.google.client_id' => 'social-login-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'social-login-client-secret-value',
            'services.google.redirect' => 'http://127.0.0.1/login/google/callback',
        ]);
    }

    private function createSettingsRow(array $extraOptions = []): Settings
    {
        Settings::query()->delete();

        return Settings::create([
            'site_name' => ['en' => 'Meem Store', 'ar' => 'متجر ميم'],
            'site_desc' => ['en' => 'Commerce Description', 'ar' => 'وصف المتجر'],
            'meta_desc' => ['en' => 'Meta Description', 'ar' => 'وصف ميتا'],
            'site_copy_right' => ['en' => 'Copyright Meem', 'ar' => 'حقوق ميم'],
            'site_email' => 'info@meem.test',
            'email_support' => 'support@meem.test',
            'options' => array_merge(['currency' => 'KWD'], $extraOptions),
        ]);
    }

    private function createAdminWithSettingsPermission(): User
    {
        Permission::findOrCreate(PermissionEnum::VIEW_SETTINGS, 'api');
        Permission::findOrCreate(PermissionEnum::UPDATE_SETTINGS, 'api');

        $role = Role::firstOrCreate(
            ['name' => RoleEnum::SUPER_ADMIN, 'guard_name' => 'api'],
            ['display_name' => json_encode(['en' => 'Super Admin'])]
        );

        $role->givePermissionTo([
            PermissionEnum::VIEW_SETTINGS,
            PermissionEnum::UPDATE_SETTINGS,
        ]);

        $user = User::create([
            'name' => 'Admin User',
            'email' => 'admin-google-test@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $user->assignRole($role);

        return $user;
    }

    /** @test */
    public function all_integrations_are_disabled_by_default_with_safe_ads_defaults(): void
    {
        $rawConfig = require base_path('config/google.php');

        $this->assertFalse($rawConfig['enabled']);
        $this->assertFalse($rawConfig['gtm']['enabled']);
        $this->assertNull($rawConfig['gtm']['container_id']);
        $this->assertFalse($rawConfig['ga4']['enabled']);
        $this->assertNull($rawConfig['ga4']['measurement_id']);
        $this->assertFalse($rawConfig['ga4']['debug_mode']);
        $this->assertFalse($rawConfig['merchant_center']['enabled']);
        $this->assertNull($rawConfig['merchant_center']['feed_token']);
        $this->assertTrue($rawConfig['merchant_center']['physical_products_only']);
        $this->assertSame('en', $rawConfig['merchant_center']['default_locale']);

        // Ads test-only and validateOnly defaults must be true out of the box,
        // and sunset v19 must not be the default API version.
        $this->assertFalse($rawConfig['ads']['enabled']);
        $this->assertNotSame('v19', $rawConfig['ads']['api_version']);
        $this->assertSame('v26', $rawConfig['ads']['api_version']);
        $this->assertTrue($rawConfig['ads']['safety']['test_mode_only']);
        $this->assertTrue($rawConfig['ads']['safety']['validate_only_default']);
        $this->assertTrue($rawConfig['ads']['safety']['require_test_account_verification']);
        $this->assertSame('PAUSED', $rawConfig['ads']['safety']['forced_campaign_status']);
        $this->assertSame('PAUSED', $rawConfig['ads']['safety']['forced_ad_group_status']);

        $guard = app(GoogleEnvironmentGuard::class);
        $public = $guard->publicFrontendConfig();

        $this->assertSame('testing', $public['environment']);
        $this->assertFalse($public['gtm']['enabled']);
        $this->assertNull($public['gtm']['container_id']);
        $this->assertFalse($public['ga4']['enabled']);
        $this->assertNull($public['ga4']['measurement_id']);
        $this->assertFalse($public['ga4']['debug_mode']);
    }

    /** @test */
    public function valid_development_gtm_configuration_resolves_when_allowlisted(): void
    {
        $this->setRuntimeEnvironment('testing');

        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $gtm = $guard->resolveGtmConfig();

        $this->assertTrue($gtm['enabled']);
        $this->assertSame('GTM-ABC1234', $gtm['container_id']);
    }

    /** @test */
    public function valid_development_ga4_configuration_resolves_when_allowlisted(): void
    {
        $this->setRuntimeEnvironment('local');

        config([
            'google.enabled' => true,
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => 'G-1A2B3C4D5E',
            'google.ga4.debug_mode' => true,
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
            'google.ga4.production_allowed_ids' => ['G-9Z8Y7X6W5V'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $ga4 = $guard->resolveGa4Config();

        $this->assertTrue($ga4['enabled']);
        $this->assertSame('G-1A2B3C4D5E', $ga4['measurement_id']);
        $this->assertTrue($ga4['debug_mode']);
    }

    /** @test */
    public function production_gtm_id_is_rejected_in_development_environment(): void
    {
        $this->setRuntimeEnvironment('testing');

        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-PRD9999',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $gtm = $guard->resolveGtmConfig();

        $this->assertFalse($gtm['enabled']);
        $this->assertNull($gtm['container_id']);
    }

    /** @test */
    public function production_ga4_id_is_rejected_in_development_environment(): void
    {
        $this->setRuntimeEnvironment('local');

        config([
            'google.enabled' => true,
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => 'G-9Z8Y7X6W5V',
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
            'google.ga4.production_allowed_ids' => ['G-9Z8Y7X6W5V'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $ga4 = $guard->resolveGa4Config();

        $this->assertFalse($ga4['enabled']);
        $this->assertNull($ga4['measurement_id']);
        $this->assertFalse($ga4['debug_mode']);
    }

    /** @test */
    public function development_and_test_ids_are_rejected_in_production_environment(): void
    {
        $this->setRuntimeEnvironment('production');

        // Case 1: ID belongs to development allowlist.
        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => 'G-1A2B3C4D5E',
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
            'google.ga4.production_allowed_ids' => ['G-9Z8Y7X6W5V'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $this->assertFalse($guard->resolveGtmConfig()['enabled']);
        $this->assertNull($guard->resolveGtmConfig()['container_id']);
        $this->assertFalse($guard->resolveGa4Config()['enabled']);
        $this->assertNull($guard->resolveGa4Config()['measurement_id']);

        // Case 2: ID carries a test/dev marker even if mistakenly added to production_allowed_ids.
        config([
            'google.gtm.container_id' => 'GTM-DEV1234',
            'google.gtm.production_allowed_ids' => ['GTM-DEV1234'],
            'google.ga4.measurement_id' => 'G-TEST123456',
            'google.ga4.production_allowed_ids' => ['G-TEST123456'],
        ]);

        $this->assertFalse($guard->resolveGtmConfig()['enabled']);
        $this->assertNull($guard->resolveGtmConfig()['container_id']);
        $this->assertFalse($guard->resolveGa4Config()['enabled']);
        $this->assertNull($guard->resolveGa4Config()['measurement_id']);

        // Case 3: Valid production ID succeeds in production and forces debug_mode=false.
        config([
            'google.gtm.container_id' => 'GTM-PRD9999',
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
            'google.ga4.measurement_id' => 'G-9Z8Y7X6W5V',
            'google.ga4.debug_mode' => true,
            'google.ga4.production_allowed_ids' => ['G-9Z8Y7X6W5V'],
        ]);

        $this->assertTrue($guard->resolveGtmConfig()['enabled']);
        $this->assertSame('GTM-PRD9999', $guard->resolveGtmConfig()['container_id']);
        $this->assertTrue($guard->resolveGa4Config()['enabled']);
        $this->assertSame('G-9Z8Y7X6W5V', $guard->resolveGa4Config()['measurement_id']);
        $this->assertFalse($guard->resolveGa4Config()['debug_mode']);
    }

    /** @test */
    public function missing_ids_fail_closed(): void
    {
        $this->setRuntimeEnvironment('testing');

        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => '   ',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => null,
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);

        $this->assertSame(['enabled' => false, 'container_id' => null], $guard->resolveGtmConfig());
        $this->assertSame(['enabled' => false, 'measurement_id' => null, 'debug_mode' => false], $guard->resolveGa4Config());
    }

    /** @test */
    public function invalid_id_formats_and_unallowlisted_ids_fail_closed(): void
    {
        $this->setRuntimeEnvironment('testing');

        $invalidGtmIds = ['UA-123456-1', 'G-1A2B3C4D5E', 'gtm-abc1234', 'GTM-12', 'GTM-123456789012345', 'GTM-ABC<script>'];
        foreach ($invalidGtmIds as $badGtm) {
            config([
                'google.enabled' => true,
                'google.gtm.enabled' => true,
                'google.gtm.container_id' => $badGtm,
                'google.gtm.development_allowed_ids' => [$badGtm],
            ]);

            $this->assertFalse(app(GoogleEnvironmentGuard::class)->resolveGtmConfig()['enabled'], "Expected [$badGtm] to be rejected");
        }

        $invalidGa4Ids = ['GTM-ABC1234', 'UA-123456-1', 'g-1a2b3c4d5e', 'G-123', 'G-123456789012345678', 'G-ABC"onload=1'];
        foreach ($invalidGa4Ids as $badGa4) {
            config([
                'google.enabled' => true,
                'google.ga4.enabled' => true,
                'google.ga4.measurement_id' => $badGa4,
                'google.ga4.development_allowed_ids' => [$badGa4],
            ]);

            $this->assertFalse(app(GoogleEnvironmentGuard::class)->resolveGa4Config()['enabled'], "Expected [$badGa4] to be rejected");
        }

        // Valid format but empty allowlist -> fails closed.
        config([
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => [],
            'google.ga4.measurement_id' => 'G-1A2B3C4D5E',
            'google.ga4.development_allowed_ids' => [],
        ]);

        $this->assertFalse(app(GoogleEnvironmentGuard::class)->resolveGtmConfig()['enabled']);
        $this->assertFalse(app(GoogleEnvironmentGuard::class)->resolveGa4Config()['enabled']);
    }

    /** @test */
    public function conflicting_environment_configuration_fails_closed(): void
    {
        $this->setRuntimeEnvironment('testing');

        // Conflict 1: GOOGLE_INTEGRATION_ENV claims production while APP_ENV is testing.
        config([
            'google.enabled' => true,
            'google.expected_environment' => 'production',
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => 'G-1A2B3C4D5E',
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $this->assertFalse($guard->isEnvironmentConsistent());
        $this->assertFalse($guard->resolveGtmConfig()['enabled']);
        $this->assertFalse($guard->resolveGa4Config()['enabled']);

        // Conflict 2: Same ID appears in both development and production allowlists.
        config([
            'google.expected_environment' => 'development',
            'google.gtm.development_allowed_ids' => ['GTM-SHARED1'],
            'google.gtm.production_allowed_ids' => ['GTM-SHARED1'],
            'google.gtm.container_id' => 'GTM-SHARED1',
        ]);

        $this->assertFalse($guard->resolveGtmConfig()['enabled']);
        $this->assertNull($guard->resolveGtmConfig()['container_id']);

        // Conflict 3: Unrecognized APP_ENV fails closed.
        $this->setRuntimeEnvironment('custom_unknown_env');
        config([
            'google.expected_environment' => null,
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
            'google.gtm.container_id' => 'GTM-ABC1234',
        ]);

        $this->assertFalse($guard->isEnvironmentConsistent());
        $this->assertFalse($guard->resolveGtmConfig()['enabled']);
    }

    /** @test */
    public function settings_response_exposes_only_validated_public_config_and_never_exposes_secrets(): void
    {
        $this->setRuntimeEnvironment('testing');

        // Inject a malicious/stale DB `options.google` in Settings to verify
        // that database settings cannot override env-backed Google configuration.
        $this->createSettingsRow([
            'google' => [
                'isEnable' => true,
                'tagManagerId' => 'GTM-DBLEAK99',
            ],
        ]);

        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => 'G-1A2B3C4D5E',
            'google.ga4.debug_mode' => true,
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
            'google.ga4.production_allowed_ids' => ['G-9Z8Y7X6W5V'],
            'google.merchant_center.enabled' => true,
            'google.merchant_center.feed_token' => 'CANARY-MERCHANT-FEED-TOKEN-SECRET',
            'google.ads.enabled' => true,
            'google.ads.developer_token' => 'CANARY-ADS-DEVELOPER-TOKEN-SECRET',
            'google.ads.login_customer_id' => '1234567890',
            'google.ads.customer_id' => '0987654321',
            'google.ads.oauth.client_id' => 'CANARY-ADS-OAUTH-CLIENT-ID',
            'google.ads.oauth.client_secret' => 'CANARY-ADS-OAUTH-CLIENT-SECRET',
            'google.ads.oauth.refresh_token' => '1//CANARY-ADS-REFRESH-TOKEN-SECRET',
        ]);

        $response = $this->getJson('/api/v1/general/settings');
        $response->assertOk()->assertJsonPath('success', true);

        $googleBlock = $response->json('data.google');
        $this->assertSame([
            'environment' => 'testing',
            'gtm' => [
                'enabled' => true,
                'container_id' => 'GTM-ABC1234',
            ],
            'ga4' => [
                'enabled' => true,
                'measurement_id' => 'G-1A2B3C4D5E',
                'debug_mode' => true,
            ],
        ], $googleBlock);

        // Database options.google must never override data.google.gtm.container_id.
        $this->assertNotSame('GTM-DBLEAK99', $response->json('data.google.gtm.container_id'));

        // Verify zero secret leakage in public settings response.
        $rawBody = $response->getContent();
        foreach ([
            'CANARY-MERCHANT-FEED-TOKEN-SECRET',
            'CANARY-ADS-DEVELOPER-TOKEN-SECRET',
            'CANARY-ADS-OAUTH-CLIENT-ID',
            'CANARY-ADS-OAUTH-CLIENT-SECRET',
            'CANARY-ADS-REFRESH-TOKEN-SECRET',
            'GTM-PRD9999',
            'G-9Z8Y7X6W5V',
            'feed_token',
            'developer_token',
            'refresh_token',
            'client_secret',
            'login_customer_id',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $rawBody);
        }

        // Also verify admin GET /api/v1/settings response.
        $admin = $this->createAdminWithSettingsPermission();
        Sanctum::actingAs($admin);

        $adminResponse = $this->getJson('/api/v1/settings');
        $adminResponse->assertOk()->assertJsonPath('data.google.gtm.container_id', 'GTM-ABC1234');
        foreach ([
            'CANARY-MERCHANT-FEED-TOKEN-SECRET',
            'CANARY-ADS-DEVELOPER-TOKEN-SECRET',
            'CANARY-ADS-OAUTH-CLIENT-SECRET',
            'CANARY-ADS-REFRESH-TOKEN-SECRET',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, (string) $adminResponse->getContent());
        }
    }

    /** @test */
    public function social_login_configuration_remains_independent_and_reuse_for_ads_fails_closed(): void
    {
        $this->setRuntimeEnvironment('testing');

        config([
            'services.google.client_id' => 'social-client-id.apps.googleusercontent.com',
            'services.google.client_secret' => 'social-client-secret-12345',
            'services.google.redirect' => 'http://127.0.0.1/login/google/callback',
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.ads.oauth.client_id' => 'distinct-ads-client-id.apps.googleusercontent.com',
            'google.ads.oauth.client_secret' => 'distinct-ads-client-secret-67890',
        ]);

        $guard = app(GoogleEnvironmentGuard::class);
        $this->assertFalse($guard->hasSocialLoginCredentialConflict());
        $this->assertTrue($guard->isEnvironmentConsistent());
        $this->assertSame('social-client-id.apps.googleusercontent.com', config('services.google.client_id'));

        // Reusing Social Login client_id or client_secret for Google Ads OAuth fails closed.
        config(['google.ads.oauth.client_id' => 'social-client-id.apps.googleusercontent.com']);
        $this->assertTrue($guard->hasSocialLoginCredentialConflict());
        $this->assertFalse($guard->isEnvironmentConsistent());
        $this->assertFalse($guard->resolveGtmConfig()['enabled']);
    }

    /** @test */
    public function existing_settings_behavior_and_null_settings_fallback_remain_unchanged(): void
    {
        Settings::query()->delete();
        \Illuminate\Support\Facades\Cache::flush();

        // 1. When settings table is empty, GET /api/v1/general/settings still returns 200 with safe defaults.
        $emptyResponse = $this->getJson('/api/v1/general/settings');
        $emptyResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.site_name', null)
            ->assertJsonPath('data.google.gtm.enabled', false)
            ->assertJsonPath('data.google.ga4.enabled', false);
        $this->assertIsArray($emptyResponse->json('data.payment_gateways'));

        // 2. When settings row exists, existing fields remain intact.
        $this->createSettingsRow();
        \Illuminate\Support\Facades\Cache::flush();

        $populatedResponse = $this->getJson('/api/v1/general/settings');
        $populatedResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.site_email', 'info@meem.test')
            ->assertJsonPath('data.google.environment', 'testing');
    }

    /** @test */
    public function integration_logger_allows_only_approved_fields_and_redacts_secrets_and_pii(): void
    {
        config([
            'google.merchant_center.feed_token' => 'SUPER-SECRET-FEED-TOKEN-999',
            'google.ads.developer_token' => 'DEV-TOKEN-SECRET-888',
            'google.ads.oauth.client_secret' => 'CLIENT-SECRET-777',
            'google.ads.oauth.refresh_token' => '1//0gABCDEFG-REFRESH-SECRET',
        ]);

        $logger = new GoogleIntegrationLogger();

        $payload = $logger->buildPayload([
            'service' => 'google_ads',
            'operation' => 'verify_test_account',
            'status' => 'failed',
            'http_status' => 401,
            'customer_id' => '123-456-7890',
            'google_request_id' => 'req_abc_123',
            'error_code' => 'UNAUTHENTICATED',
            'sanitized_message' => 'Failed with Authorization: Bearer ya29.a0AfH6SMB_secret and refresh_token=1//0gABCDEFG-REFRESH-SECRET dev=DEV-TOKEN-SECRET-888 for buyer@example.com phone +96512345678',
            // Disallowed keys that must be completely dropped:
            'Authorization' => 'Bearer ya29.a0AfH6SMB_secret',
            'developer-token' => 'DEV-TOKEN-SECRET-888',
            'refresh_token' => '1//0gABCDEFG-REFRESH-SECRET',
            'access_token' => 'ya29.a0AfH6SMB_secret',
            'client_secret' => 'CLIENT-SECRET-777',
            'code' => '4/0AeaYSH_oauth_code',
            'code_verifier' => 'pkce_verifier_secret_value',
            'state' => 'oauth_state_secret_value',
            'user_email' => 'buyer@example.com',
            'user_phone' => '+96512345678',
            'card_number' => '4242424242424242',
        ]);

        // 1. Only the 10 approved fields may exist in the payload.
        $this->assertSame(GoogleIntegrationLogger::ALLOWED_FIELDS, array_keys($payload));

        // 2. Customer ID is masked to last 4 digits.
        $this->assertSame('***-***-7890', $payload['customer_id']);

        // 3. Sensitive values and PII inside the message or extra keys are completely absent.
        $serialized = json_encode($payload);
        foreach ([
            'ya29.a0AfH6SMB_secret',
            '1//0gABCDEFG-REFRESH-SECRET',
            'DEV-TOKEN-SECRET-888',
            'CLIENT-SECRET-777',
            'SUPER-SECRET-FEED-TOKEN-999',
            '4/0AeaYSH_oauth_code',
            'pkce_verifier_secret_value',
            'oauth_state_secret_value',
            'buyer@example.com',
            '+96512345678',
            '4242424242424242',
        ] as $secretOrPii) {
            $this->assertStringNotContainsString($secretOrPii, (string) $serialized);
        }

        // 4. Nested exception chains are scrubbed and nested array messages are omitted safely.
        $innerException = new \RuntimeException(
            'OAuth exchange failed: client_secret=GOCSPX-99887766secret code=4/0AeaYSH_inner_code code_verifier=pkce_secret_999 state=state_token_888 card=4111-1111-1111-1111'
        );
        $outerException = new \RuntimeException(
            'Google Ads call failed for customer_id=123-456-7890 with Authorization: Bearer ya29.outer_token_secret email=vip.customer@meem.test',
            0,
            $innerException
        );

        $exceptionPayload = $logger->buildPayload([
            'service' => 'google_ads',
            'operation' => 'oauth_exchange',
            'status' => 'failed',
            'exception' => $outerException,
            'nested_raw_response' => [
                'headers' => ['Authorization' => 'Bearer ya29.nested_header_secret'],
                'body' => ['refresh_token' => '1//nested_refresh_token'],
            ],
        ]);

        $this->assertSame(GoogleIntegrationLogger::ALLOWED_FIELDS, array_keys($exceptionPayload));
        $exceptionJson = (string) json_encode($exceptionPayload);
        foreach ([
            'GOCSPX-99887766secret',
            '4/0AeaYSH_inner_code',
            'pkce_secret_999',
            'state_token_888',
            '4111-1111-1111-1111',
            'ya29.outer_token_secret',
            'vip.customer@meem.test',
            'ya29.nested_header_secret',
            '1//nested_refresh_token',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $exceptionJson);
        }

        // 5. If a caller passes an array or object as sanitized_message, it is omitted (null).
        $nonStringMessagePayload = $logger->buildPayload([
            'service' => 'google_ads',
            'operation' => 'mutate',
            'status' => 'failed',
            'sanitized_message' => ['raw_body' => 'secret'],
        ]);
        $this->assertNull($nonStringMessagePayload['sanitized_message']);
    }
}
