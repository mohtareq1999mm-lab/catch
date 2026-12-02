<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\QueueName;
use App\Models\GoogleAdCampaign;
use App\Services\GoogleAdsCampaignService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class PublishGoogleAdJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param array<int, string> $headlines
     * @param array<int, string> $descriptions
     */
    public function __construct(
        public readonly GoogleAdCampaign $adCampaign,
        public readonly string $productUrl,
        public readonly array $headlines,
        public readonly array $descriptions,
    ) {
        $this->onQueue(QueueName::medium());
    }

    public function handle(GoogleAdsCampaignService $service): void
    {
        $result = $service->createAndPublishProductAd(
            $this->adCampaign,
            $this->productUrl,
            $this->headlines,
            $this->descriptions
        );

        $this->adCampaign->update([
            'google_budget_resource' => $result['google_budget_resource'],
            'google_campaign_id' => $result['google_campaign_id'],
            'google_campaign_resource' => $result['google_campaign_resource'],
            'google_ad_group_resource' => $result['google_ad_group_resource'],
            'google_ad_resource' => $result['google_ad_resource'],
            'status' => GoogleAdCampaign::STATUS_ENABLED,
            'error_message' => null,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        $this->adCampaign->update([
            'status' => GoogleAdCampaign::STATUS_FAILED,
            'error_message' => mb_substr($exception->getMessage(), 0, 2000),
        ]);
    }
}
