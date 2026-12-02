<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use App\Jobs\PublishGoogleAdJob;
use App\Models\GoogleAdCampaign;
use App\Services\GoogleAdsCampaignService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Marvel\Database\Models\User;
use Mockery;
use RuntimeException;
use Tests\Feature\Guest\GuestCheckoutTestCase;

class GoogleAdsProductCampaignTest extends GuestCheckoutTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('google_ad_campaigns')) {
            $this->markTestSkipped('google_ad_campaigns table is not migrated in the verification database.');
        }
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $this->postJson('/api/v1/products/1/google-ads', [])->assertStatus(401);
        $this->getJson('/api/v1/products/1/google-ads')->assertStatus(401);
    }

    public function test_admin_can_queue_product_google_ad_campaign_with_auto_url(): void
    {
        Bus::fake();

        $admin = User::factory()->create();
        Sanctum::actingAs($admin);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'daily_budget' => 50,
            'headlines' => ['Buy Organic Honey', 'Pure Kuwaiti Sidr', 'Free Local Delivery'],
            'descriptions' => ['100% pure Sidr honey harvested fresh.', 'Order online today with fast shipping.'],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.product_id', $this->product->id)
            ->assertJsonPath('data.status', GoogleAdCampaign::STATUS_PROCESSING);

        Bus::assertDispatched(PublishGoogleAdJob::class);
    }

    public function test_store_validates_headline_and_description_limits(): void
    {
        $admin = User::factory()->create();
        Sanctum::actingAs($admin);

        $response = $this->postJson("/api/v1/products/{$this->product->id}/google-ads", [
            'daily_budget' => 0,
            'headlines' => ['Only one headline'],
            'descriptions' => ['Only one description'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['daily_budget', 'headlines', 'descriptions']);
    }

    public function test_admin_can_list_and_toggle_product_google_ad_campaign(): void
    {
        $admin = User::factory()->create();
        Sanctum::actingAs($admin);

        $adCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'google_campaign_id' => '24574041740',
            'google_campaign_resource' => 'customers/3626225594/campaigns/24574041740',
            'daily_budget' => 50.00,
            'status' => GoogleAdCampaign::STATUS_ENABLED,
        ]);

        $this->getJson("/api/v1/products/{$this->product->id}/google-ads")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $mock = Mockery::mock(GoogleAdsCampaignService::class);
        $mock->shouldReceive('toggleCampaignStatus')
            ->once()
            ->andReturnUsing(function (GoogleAdCampaign $c) {
                $c->update(['status' => GoogleAdCampaign::STATUS_PAUSED]);

                return $c->fresh();
            });
        $this->app->instance(GoogleAdsCampaignService::class, $mock);

        $this->patchJson("/api/v1/google-ads/{$adCampaign->id}/toggle")
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', GoogleAdCampaign::STATUS_PAUSED);
    }

    public function test_publish_job_marks_campaign_failed_on_exception(): void
    {
        $adCampaign = GoogleAdCampaign::create([
            'product_id' => $this->product->id,
            'daily_budget' => 50.00,
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);

        $job = new PublishGoogleAdJob(
            $adCampaign,
            'https://example.com/products/test',
            ['H1', 'H2', 'H3'],
            ['Desc 1', 'Desc 2']
        );

        $job->failed(new RuntimeException('Google Ads API quota exceeded'));

        $this->assertSame(GoogleAdCampaign::STATUS_FAILED, $adCampaign->fresh()->status);
        $this->assertSame('Google Ads API quota exceeded', $adCampaign->fresh()->error_message);
    }
}
