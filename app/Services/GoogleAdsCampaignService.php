<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GoogleAdCampaign;
use App\Services\GoogleAds\GoogleAdsService;
use Google\Ads\GoogleAds\Util\FieldMasks;
use Google\Ads\GoogleAds\Util\V25\ResourceNames;
use Google\Ads\GoogleAds\V25\Common\AdTextAsset;
use Google\Ads\GoogleAds\V25\Common\ManualCpc;
use Google\Ads\GoogleAds\V25\Common\ResponsiveSearchAdInfo;
use Google\Ads\GoogleAds\V25\Enums\AdGroupAdStatusEnum\AdGroupAdStatus;
use Google\Ads\GoogleAds\V25\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V25\Enums\AdGroupTypeEnum\AdGroupType;
use Google\Ads\GoogleAds\V25\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V25\Enums\BudgetDeliveryMethodEnum\BudgetDeliveryMethod;
use Google\Ads\GoogleAds\V25\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V25\Enums\EuPoliticalAdvertisingStatusEnum\EuPoliticalAdvertisingStatus;
use Google\Ads\GoogleAds\V25\Resources\Ad;
use Google\Ads\GoogleAds\V25\Resources\AdGroup;
use Google\Ads\GoogleAds\V25\Resources\AdGroupAd;
use Google\Ads\GoogleAds\V25\Resources\Campaign;
use Google\Ads\GoogleAds\V25\Resources\Campaign\NetworkSettings;
use Google\Ads\GoogleAds\V25\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V25\Services\AdGroupAdOperation;
use Google\Ads\GoogleAds\V25\Services\AdGroupOperation;
use Google\Ads\GoogleAds\V25\Services\CampaignBudgetOperation;
use Google\Ads\GoogleAds\V25\Services\CampaignOperation;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupAdsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignBudgetsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignsRequest;
use InvalidArgumentException;
use RuntimeException;

/**
 * Product-level Google Search Ad campaign orchestration (Google Ads API V25).
 *
 * Reuses `App\Services\GoogleAds\GoogleAdsService` for OAuth2/REST client construction.
 */
class GoogleAdsCampaignService
{
    public function __construct(
        private GoogleAdsService $googleAdsService,
    ) {}

    /**
     * Create budget, PAUSED Search campaign, AdGroup, and Responsive Search Ad,
     * then enable the campaign.
     *
     * @param array<int, string> $headlines
     * @param array<int, string> $descriptions
     * @return array{
     *     google_budget_resource: string,
     *     google_campaign_id: string,
     *     google_campaign_resource: string,
     *     google_ad_group_resource: string,
     *     google_ad_resource: string,
     *     status: string
     * }
     */
    public function createAndPublishProductAd(
        GoogleAdCampaign $adCampaign,
        string $productUrl,
        array $headlines,
        array $descriptions,
    ): array {
        $customerId = $this->resolveCustomerId();
        $client = $this->googleAdsService->getClient();
        $campaignLabel = 'Product #' . $adCampaign->product_id . ' - ' . $adCampaign->id . ' - ' . now()->format('YmdHis');

        // 1. Create non-shared CampaignBudget (amount in micros).
        $budget = new CampaignBudget([
            'name' => $campaignLabel . ' Budget',
            'delivery_method' => BudgetDeliveryMethod::STANDARD,
            'amount_micros' => (int) round((float) $adCampaign->daily_budget * 1_000_000),
            'explicitly_shared' => false,
        ]);

        $budgetOperation = new CampaignBudgetOperation();
        $budgetOperation->setCreate($budget);

        $budgetResponse = $client->getCampaignBudgetServiceClient()->mutateCampaignBudgets(
            MutateCampaignBudgetsRequest::build($customerId, [$budgetOperation])
        );
        $budgetResource = $budgetResponse->getResults()[0]->getResourceName();

        // 2. Create SEARCH Campaign initially PAUSED.
        $campaign = new Campaign([
            'name' => $campaignLabel,
            'advertising_channel_type' => AdvertisingChannelType::SEARCH,
            'status' => CampaignStatus::PAUSED,
            'manual_cpc' => new ManualCpc(),
            'campaign_budget' => $budgetResource,
            'network_settings' => new NetworkSettings([
                'target_google_search' => true,
                'target_search_network' => true,
                'target_content_network' => false,
                'target_partner_search_network' => false,
            ]),
            'contains_eu_political_advertising' => EuPoliticalAdvertisingStatus::DOES_NOT_CONTAIN_EU_POLITICAL_ADVERTISING,
        ]);

        $campaignOperation = new CampaignOperation();
        $campaignOperation->setCreate($campaign);

        $campaignResponse = $client->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$campaignOperation])
        );
        $campaignResource = $campaignResponse->getResults()[0]->getResourceName();
        $campaignIdParts = explode('/', $campaignResource);
        $googleCampaignId = (string) end($campaignIdParts);

        // 3. Create AdGroup linked to Campaign.
        $adGroup = new AdGroup([
            'name' => $campaignLabel . ' AdGroup',
            'campaign' => $campaignResource,
            'status' => AdGroupStatus::ENABLED,
            'type' => AdGroupType::SEARCH_STANDARD,
            'cpc_bid_micros' => 1_000_000,
        ]);

        $adGroupOperation = new AdGroupOperation();
        $adGroupOperation->setCreate($adGroup);

        $adGroupResponse = $client->getAdGroupServiceClient()->mutateAdGroups(
            MutateAdGroupsRequest::build($customerId, [$adGroupOperation])
        );
        $adGroupResource = $adGroupResponse->getResults()[0]->getResourceName();

        // 4. Create Responsive Search Ad inside AdGroupAd.
        $headlineAssets = array_map(
            static fn (string $text): AdTextAsset => new AdTextAsset(['text' => mb_substr(trim($text), 0, 30)]),
            array_values($headlines)
        );

        $descriptionAssets = array_map(
            static fn (string $text): AdTextAsset => new AdTextAsset(['text' => mb_substr(trim($text), 0, 90)]),
            array_values($descriptions)
        );

        $ad = new Ad([
            'final_urls' => [$productUrl],
            'responsive_search_ad' => new ResponsiveSearchAdInfo([
                'headlines' => $headlineAssets,
                'descriptions' => $descriptionAssets,
            ]),
        ]);

        $adGroupAd = new AdGroupAd([
            'ad_group' => $adGroupResource,
            'status' => AdGroupAdStatus::ENABLED,
            'ad' => $ad,
        ]);

        $adGroupAdOperation = new AdGroupAdOperation();
        $adGroupAdOperation->setCreate($adGroupAd);

        $adGroupAdResponse = $client->getAdGroupAdServiceClient()->mutateAdGroupAds(
            MutateAdGroupAdsRequest::build($customerId, [$adGroupAdOperation])
        );
        $adResource = $adGroupAdResponse->getResults()[0]->getResourceName();

        // 5. Enable the Campaign now that AdGroup and RSA are ready.
        $enableCampaign = new Campaign([
            'resource_name' => $campaignResource,
            'status' => CampaignStatus::ENABLED,
        ]);

        $enableOperation = new CampaignOperation();
        $enableOperation->setUpdate($enableCampaign);
        $enableOperation->setUpdateMask(FieldMasks::allSetFieldsOf($enableCampaign));

        $client->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$enableOperation])
        );

        return [
            'google_budget_resource' => $budgetResource,
            'google_campaign_id' => $googleCampaignId,
            'google_campaign_resource' => $campaignResource,
            'google_ad_group_resource' => $adGroupResource,
            'google_ad_resource' => $adResource,
            'status' => GoogleAdCampaign::STATUS_ENABLED,
        ];
    }

    /**
     * Toggle campaign status between ENABLED and PAUSED.
     */
    public function toggleCampaignStatus(GoogleAdCampaign $adCampaign): GoogleAdCampaign
    {
        if (! $adCampaign->google_campaign_id) {
            throw new InvalidArgumentException('Campaign has not been published to Google Ads yet.');
        }

        $targetStatus = $adCampaign->status === GoogleAdCampaign::STATUS_ENABLED
            ? GoogleAdCampaign::STATUS_PAUSED
            : GoogleAdCampaign::STATUS_ENABLED;

        $customerId = $this->resolveCustomerId();
        $resourceName = ResourceNames::forCampaign($customerId, (int) $adCampaign->google_campaign_id);

        $campaign = new Campaign([
            'resource_name' => $resourceName,
            'status' => $targetStatus === GoogleAdCampaign::STATUS_ENABLED
                ? CampaignStatus::ENABLED
                : CampaignStatus::PAUSED,
        ]);

        $operation = new CampaignOperation();
        $operation->setUpdate($campaign);
        $operation->setUpdateMask(FieldMasks::allSetFieldsOf($campaign));

        $this->googleAdsService->getClient()->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$operation])
        );

        $adCampaign->update([
            'status' => $targetStatus,
            'error_message' => null,
        ]);

        return $adCampaign->fresh();
    }

    private function resolveCustomerId(): string
    {
        $raw = config('services.google_ads.customer_id') ?? config('google.ads.customer_id');
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException('Missing required GOOGLE_ADS_CUSTOMER_ID configuration.');
        }

        $digits = str_replace('-', '', trim($raw));
        if (! preg_match('/^\d{10}$/', $digits)) {
            throw new InvalidArgumentException("Invalid Google Ads Customer ID [{$raw}]. Expected 10 digits.");
        }

        return $digits;
    }
}
