<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use App\Enums\GoogleAdCampaignType;
use App\Jobs\PublishGoogleAdJob;
use App\Models\GoogleAdCampaign;
use App\Services\GoogleAds\GoogleAdsService;
use App\Services\GoogleAdsCampaignService;
use Google\Ads\GoogleAds\Lib\V25\GoogleAdsClient;
use Google\Ads\GoogleAds\V25\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V25\Services\Client\AdGroupAdServiceClient;
use Google\Ads\GoogleAds\V25\Services\Client\AdGroupCriterionServiceClient;
use Google\Ads\GoogleAds\V25\Services\Client\AdGroupServiceClient;
use Google\Ads\GoogleAds\V25\Services\Client\CampaignBudgetServiceClient;
use Google\Ads\GoogleAds\V25\Services\Client\CampaignServiceClient;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupAdsResponse;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupCriteriaResponse;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupsResponse;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignBudgetsResponse;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignsResponse;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupAdResult;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupResult;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignBudgetResult;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignResult;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\User;
use Mockery;
use Tests\TestCase;

class GoogleAdsCampaignTypesTest extends TestCase
{
    use DatabaseTransactions;

    private Product $product;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('scout.driver', 'null');
        Config::set('google.ads.customer_id', '123-456-7890');
        Config::set('services.google_ads.customer_id', '123-456-7890');

        $this->ensureMinimalSchema();

        $this->admin = User::query()->create([
            'name' => 'Google Ads Admin',
            'email' => 'gads-admin-' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
        ]);

        $this->product = Product::query()->create([
            'name' => 'Sidr Honey Test',
            'slug' => 'sidr-honey-test-' . uniqid(),
            'price' => 25.00,
        ]);
    }

    public function test_campaign_types_endpoint_requires_auth_and_returns_supported_types(): void
    {
        $this->getJson('/api/v1/google-ads/campaign-types')->assertStatus(401);

        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/google-ads/campaign-types');

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.value', 'SEARCH')
            ->assertJsonPath('data.1.value', 'DISPLAY')
            ->assertJsonPath('data.2.value', 'SHOPPING')
            ->assertJsonPath('data.3.value', 'PERFORMANCE_MAX');
    }

    public function test_store_defaults_to_search_and_supports_keywords_and_cpc_bid(): void
    {
        Bus::fake();
        Sanctum::actingAs($this->admin);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'daily_budget' => 50,
            'cpc_bid' => 1.5,
            'headlines' => ['Buy Sidr Honey', 'Pure Kuwaiti Honey', 'Fast Delivery'],
            'descriptions' => ['100% pure organic Sidr honey.', 'Order online today.'],
            'keywords' => ['sidr honey', 'organic honey'],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.campaign_type', 'SEARCH')
            ->assertJsonPath('data.campaign_settings.cpc_bid', 1.5)
            ->assertJsonPath('data.campaign_settings.keywords', ['sidr honey', 'organic honey'])
            ->assertJsonPath('data.status', GoogleAdCampaign::STATUS_PROCESSING);

        Bus::assertDispatched(PublishGoogleAdJob::class);
    }

    public function test_store_validates_and_queues_display_campaign(): void
    {
        Bus::fake();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'campaign_type' => 'DISPLAY',
            'daily_budget' => 30,
            'headlines' => ['Sidr Honey Offer'],
            'descriptions' => ['Fresh harvest delivered daily.'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['long_headline', 'business_name']);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'campaign_type' => 'DISPLAY',
            'daily_budget' => 30,
            'headlines' => ['Sidr Honey Offer'],
            'long_headline' => 'Discover Authentic Kuwaiti Sidr Honey Delivered To Your Door',
            'descriptions' => ['Fresh harvest delivered daily.'],
            'business_name' => 'Meem Store',
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('data.campaign_type', 'DISPLAY')
            ->assertJsonPath('data.campaign_settings.business_name', 'Meem Store');

        Bus::assertDispatched(PublishGoogleAdJob::class);
    }

    public function test_store_validates_and_queues_shopping_campaign_without_ad_text(): void
    {
        Bus::fake();
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'campaign_type' => 'SHOPPING',
            'daily_budget' => 40,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['merchant_id']);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'campaign_type' => 'SHOPPING',
            'daily_budget' => 40,
            'merchant_id' => '555666777',
            'sales_country' => 'kw',
            'campaign_priority' => 2,
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('data.campaign_type', 'SHOPPING')
            ->assertJsonPath('data.campaign_settings.merchant_id', '555666777')
            ->assertJsonPath('data.campaign_settings.sales_country', 'KW')
            ->assertJsonPath('data.campaign_settings.campaign_priority', 2);

        Bus::assertDispatched(PublishGoogleAdJob::class);
    }

    public function test_store_validates_and_queues_performance_max_campaign(): void
    {
        Bus::fake();
        Sanctum::actingAs($this->admin);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'campaign_type' => 'PERFORMANCE_MAX',
            'daily_budget' => 100,
            'headlines' => ['Best Sidr Honey', 'Pure Natural Taste', 'Shop Meem Store'],
            'descriptions' => ['Premium Sidr honey from trusted farms.', 'Same-day delivery available.'],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('data.campaign_type', 'PERFORMANCE_MAX');

        Bus::assertDispatched(PublishGoogleAdJob::class);
    }

    public function test_store_rejects_invalid_campaign_type(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'campaign_type' => 'INVALID_TYPE',
            'daily_budget' => 25,
            'headlines' => ['H1', 'H2', 'H3'],
            'descriptions' => ['D1', 'D2'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['campaign_type']);
    }

    public function test_service_publishes_search_display_shopping_and_pmax_campaigns(): void
    {
        $service = $this->makeServiceWithMockedClient($captured);

        // 1. SEARCH with keywords
        $searchCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'campaign_type' => GoogleAdCampaignType::SEARCH->value,
            'daily_budget' => 25,
            'campaign_settings' => ['keywords' => ['sidr honey'], 'cpc_bid' => 2.0],
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);
        $resSearch = $service->createAndPublishProductAd(
            $searchCampaign,
            'https://example.com/products/sidr',
            ['H1', 'H2', 'H3'],
            ['D1', 'D2']
        );
        $this->assertSame('ENABLED', $resSearch['status']);
        $this->assertNotNull($resSearch['google_ad_group_resource']);
        $this->assertSame(AdvertisingChannelType::SEARCH, $captured['channel_types'][0]);

        // 2. DISPLAY
        $displayCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'campaign_type' => GoogleAdCampaignType::DISPLAY->value,
            'daily_budget' => 30,
            'campaign_settings' => ['long_headline' => 'Long Headline', 'business_name' => 'Meem'],
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);
        $resDisplay = $service->createAndPublishProductAd(
            $displayCampaign,
            'https://example.com/products/sidr',
            ['H1'],
            ['D1']
        );
        $this->assertNotNull($resDisplay['google_ad_resource']);
        $this->assertSame(AdvertisingChannelType::DISPLAY, $captured['channel_types'][1]);

        // 3. SHOPPING
        $shoppingCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'campaign_type' => GoogleAdCampaignType::SHOPPING->value,
            'daily_budget' => 40,
            'campaign_settings' => ['merchant_id' => '987654321', 'sales_country' => 'KW', 'campaign_priority' => 1],
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);
        $resShopping = $service->createAndPublishProductAd(
            $shoppingCampaign,
            'https://example.com/products/sidr',
            [],
            []
        );
        $this->assertNotNull($resShopping['google_ad_resource']);
        $this->assertSame(AdvertisingChannelType::SHOPPING, $captured['channel_types'][2]);

        // 4. PERFORMANCE_MAX (no AdGroup/Ad)
        $pmaxCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'campaign_type' => GoogleAdCampaignType::PERFORMANCE_MAX->value,
            'daily_budget' => 80,
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);
        $resPmax = $service->createAndPublishProductAd(
            $pmaxCampaign,
            'https://example.com/products/sidr',
            ['H1', 'H2', 'H3'],
            ['D1', 'D2']
        );
        $this->assertNull($resPmax['google_ad_group_resource']);
        $this->assertNull($resPmax['google_ad_resource']);
        $this->assertSame(AdvertisingChannelType::PERFORMANCE_MAX, $captured['channel_types'][3]);
    }

    public function test_toggle_returns_422_when_campaign_is_not_published_yet(): void
    {
        Sanctum::actingAs($this->admin);

        $adCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'campaign_type' => GoogleAdCampaignType::SEARCH->value,
            'daily_budget' => 25,
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);

        $this->patchJson("/api/v1/google-ads/{$adCampaign->id}/toggle")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    private function makeServiceWithMockedClient(?array &$captured = null): GoogleAdsCampaignService
    {
        $captured = ['channel_types' => []];

        $budgetClient = Mockery::mock(CampaignBudgetServiceClient::class);
        $budgetClient->shouldReceive('mutateCampaignBudgets')->andReturn(
            new MutateCampaignBudgetsResponse([
                'results' => [new MutateCampaignBudgetResult(['resource_name' => 'customers/1234567890/campaignBudgets/111'])],
            ])
        );

        $campaignClient = Mockery::mock(CampaignServiceClient::class);
        $campaignClient->shouldReceive('mutateCampaigns')->andReturnUsing(function ($request) use (&$captured) {
            $op = $request->getOperations()[0];
            if ($op->getCreate() !== null) {
                $captured['channel_types'][] = $op->getCreate()->getAdvertisingChannelType();
            }

            return new MutateCampaignsResponse([
                'results' => [new MutateCampaignResult(['resource_name' => 'customers/1234567890/campaigns/222'])],
            ]);
        });

        $adGroupClient = Mockery::mock(AdGroupServiceClient::class);
        $adGroupClient->shouldReceive('mutateAdGroups')->andReturn(
            new MutateAdGroupsResponse([
                'results' => [new MutateAdGroupResult(['resource_name' => 'customers/1234567890/adGroups/333'])],
            ])
        );

        $adGroupAdClient = Mockery::mock(AdGroupAdServiceClient::class);
        $adGroupAdClient->shouldReceive('mutateAdGroupAds')->andReturn(
            new MutateAdGroupAdsResponse([
                'results' => [new MutateAdGroupAdResult(['resource_name' => 'customers/1234567890/adGroupAds/333~444'])],
            ])
        );

        $criterionClient = Mockery::mock(AdGroupCriterionServiceClient::class);
        $criterionClient->shouldReceive('mutateAdGroupCriteria')->andReturn(new MutateAdGroupCriteriaResponse());

        $client = Mockery::mock(GoogleAdsClient::class);
        $client->shouldReceive('getCampaignBudgetServiceClient')->andReturn($budgetClient);
        $client->shouldReceive('getCampaignServiceClient')->andReturn($campaignClient);
        $client->shouldReceive('getAdGroupServiceClient')->andReturn($adGroupClient);
        $client->shouldReceive('getAdGroupAdServiceClient')->andReturn($adGroupAdClient);
        $client->shouldReceive('getAdGroupCriterionServiceClient')->andReturn($criterionClient);

        $googleAdsService = Mockery::mock(GoogleAdsService::class);
        $googleAdsService->shouldReceive('getClient')->andReturn($client);

        return new GoogleAdsCampaignService($googleAdsService);
    }

    private function ensureMinimalSchema(): void
    {
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('products')) {
            Schema::create('products', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('slug')->unique();
                $table->string('sku')->nullable();
                $table->decimal('price', 10, 2)->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('google_ad_campaigns')) {
            Schema::create('google_ad_campaigns', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_id');
                $table->string('campaign_type', 32)->default('SEARCH');
                $table->string('google_budget_resource')->nullable();
                $table->string('google_campaign_id')->nullable();
                $table->string('google_campaign_resource')->nullable();
                $table->string('google_ad_group_resource')->nullable();
                $table->string('google_ad_resource')->nullable();
                $table->decimal('daily_budget', 10, 2);
                $table->string('product_url', 2048)->nullable();
                $table->json('headlines')->nullable();
                $table->json('descriptions')->nullable();
                $table->json('campaign_settings')->nullable();
                $table->string('status', 32)->default('PROCESSING');
                $table->text('error_message')->nullable();
                $table->timestamps();
            });
        } elseif (! Schema::hasColumn('google_ad_campaigns', 'campaign_type')) {
            Schema::table('google_ad_campaigns', function (Blueprint $table) {
                $table->string('campaign_type', 32)->default('SEARCH');
                $table->json('campaign_settings')->nullable();
            });
        }
    }
}
