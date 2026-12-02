<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleTagManagerInstallationTest extends TestCase
{
    private string $originalEnv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalEnv = (string) $this->app['env'];
        Http::preventStrayRequests();

        $this->resetGoogleConfig();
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

    private function resetGoogleConfig(): void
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
        ]);
    }

    /** @test */
    public function gtm_disabled_renders_no_gtm_script_and_no_noscript_iframe(): void
    {
        config([
            'google.enabled' => false,
            'google.gtm.enabled' => false,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
        ]);

        $response = $this->get('/');
        $response->assertOk();

        $html = (string) $response->getContent();

        $this->assertStringNotContainsString('googletagmanager.com/gtm.js', $html);
        $this->assertStringNotContainsString('googletagmanager.com/ns.html', $html);
        $this->assertStringNotContainsString('GTM-ABC1234', $html);
        $this->assertStringNotContainsString('gtag/js', $html);
        $this->assertStringContainsString('<h1>Marvel Laravel</h1>', $html);
    }

    /** @test */
    public function valid_enabled_gtm_renders_exactly_one_loader_in_head_and_one_noscript_iframe_after_body_open(): void
    {
        $this->setRuntimeEnvironment('testing');

        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
        ]);

        $response = $this->get('/');
        $response->assertOk();

        $html = (string) $response->getContent();

        // 1. Exactly one GTM loader script and one noscript iframe.
        $this->assertSame(1, substr_count($html, 'https://www.googletagmanager.com/gtm.js?id='));
        $this->assertSame(1, substr_count($html, 'https://www.googletagmanager.com/ns.html?id='));

        // 2. Head placement: GTM loader appears between <head> and </head>.
        $headStart = strpos($html, '<head>');
        $headEnd = strpos($html, '</head>');
        $loaderPos = strpos($html, 'https://www.googletagmanager.com/gtm.js?id=');
        $this->assertNotFalse($headStart);
        $this->assertNotFalse($headEnd);
        $this->assertNotFalse($loaderPos);
        $this->assertGreaterThan($headStart, $loaderPos);
        $this->assertLessThan($headEnd, $loaderPos);

        // 3. Body placement: noscript iframe appears after <body class="welcome"> and before <h1>Marvel Laravel</h1>.
        $bodyStart = strpos($html, '<body class="welcome">');
        $iframePos = strpos($html, '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-ABC1234"');
        $h1Pos = strpos($html, '<h1>Marvel Laravel</h1>');
        $this->assertNotFalse($bodyStart);
        $this->assertNotFalse($iframePos);
        $this->assertNotFalse($h1Pos);
        $this->assertGreaterThan($bodyStart, $iframePos);
        $this->assertLessThan($h1Pos, $iframePos);

        // 4. Both head and body use the exact same validated container ID.
        $this->assertStringContainsString("})(window,document,'script','dataLayer',\"GTM-ABC1234\");", $html);
        $this->assertStringContainsString('src="https://www.googletagmanager.com/ns.html?id=GTM-ABC1234"', $html);

        // 5. No independent gtag.js is loaded even when GA4 is also enabled.
        config([
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => 'G-1A2B3C4D5E',
            'google.ga4.development_allowed_ids' => ['G-1A2B3C4D5E'],
        ]);
        $htmlWithGa4 = (string) $this->get('/')->getContent();
        $this->assertStringNotContainsString('googletagmanager.com/gtag/js', $htmlWithGa4);
        $this->assertStringNotContainsString('gtag(', $htmlWithGa4);
    }

    /** @test */
    public function invalid_id_or_missing_id_renders_nothing(): void
    {
        $this->setRuntimeEnvironment('testing');

        foreach ([null, '', '   ', 'UA-12345-1', 'G-1A2B3C4D5E', 'GTM-BAD<script>'] as $invalidId) {
            config([
                'google.enabled' => true,
                'google.gtm.enabled' => true,
                'google.gtm.container_id' => $invalidId,
                'google.gtm.development_allowed_ids' => is_string($invalidId) ? [$invalidId] : [],
            ]);

            $html = (string) $this->get('/')->getContent();
            $this->assertStringNotContainsString('googletagmanager.com/gtm.js', $html);
            $this->assertStringNotContainsString('googletagmanager.com/ns.html', $html);
        }
    }

    /** @test */
    public function production_id_in_development_and_development_id_in_production_render_nothing(): void
    {
        // 1. Production ID in testing/development -> renders nothing.
        $this->setRuntimeEnvironment('testing');
        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-PRD9999',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
        ]);

        $devHtml = (string) $this->get('/')->getContent();
        $this->assertStringNotContainsString('googletagmanager.com/gtm.js', $devHtml);
        $this->assertStringNotContainsString('googletagmanager.com/ns.html', $devHtml);
        $this->assertStringNotContainsString('GTM-PRD9999', $devHtml);

        // 2. Development ID in production -> renders nothing.
        $this->setRuntimeEnvironment('production');
        config([
            'google.enabled' => true,
            'google.gtm.enabled' => true,
            'google.gtm.container_id' => 'GTM-ABC1234',
            'google.gtm.development_allowed_ids' => ['GTM-ABC1234'],
            'google.gtm.production_allowed_ids' => ['GTM-PRD9999'],
        ]);

        $prodHtml = (string) $this->get('/')->getContent();
        $this->assertStringNotContainsString('googletagmanager.com/gtm.js', $prodHtml);
        $this->assertStringNotContainsString('googletagmanager.com/ns.html', $prodHtml);
        $this->assertStringNotContainsString('GTM-ABC1234', $prodHtml);
    }

    /** @test */
    public function existing_welcome_page_content_remains_intact(): void
    {
        $response = $this->get('/');
        $response->assertOk();

        $html = (string) $response->getContent();
        $this->assertStringContainsString('<title>Marvel Laravel</title>', $html);
        $this->assertStringContainsString('<h1>Marvel Laravel</h1>', $html);
        $this->assertStringContainsString('https://chawkbazar-laravel-doc.vercel.app/', $html);
        $this->assertStringContainsString('http://redqsupport.ticksy.com/', $html);
        $this->assertStringContainsString('https://redq.io/', $html);
    }
}

