<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\GoogleAdCampaignType;
use App\Models\GoogleAdCampaign;
use App\Services\GoogleAds\GoogleAdsService;
use Google\Ads\GoogleAds\Lib\V25\GoogleAdsClient;
use Google\Ads\GoogleAds\Util\FieldMasks;
use Google\Ads\GoogleAds\Util\V25\ResourceNames;
use Google\Ads\GoogleAds\V25\Common\AdTextAsset;
use Google\Ads\GoogleAds\V25\Common\KeywordInfo;
use Google\Ads\GoogleAds\V25\Common\ManualCpc;
use Google\Ads\GoogleAds\V25\Common\MaximizeConversions;
use Google\Ads\GoogleAds\V25\Common\ResponsiveDisplayAdInfo;
use Google\Ads\GoogleAds\V25\Common\ResponsiveSearchAdInfo;
use Google\Ads\GoogleAds\V25\Common\ShoppingProductAdInfo;
use Google\Ads\GoogleAds\V25\Enums\AdGroupAdStatusEnum\AdGroupAdStatus;
use Google\Ads\GoogleAds\V25\Enums\AdGroupCriterionStatusEnum\AdGroupCriterionStatus;
use Google\Ads\GoogleAds\V25\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V25\Enums\BudgetDeliveryMethodEnum\BudgetDeliveryMethod;
use Google\Ads\GoogleAds\V25\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V25\Enums\EuPoliticalAdvertisingStatusEnum\EuPoliticalAdvertisingStatus;
use Google\Ads\GoogleAds\V25\Enums\KeywordMatchTypeEnum\KeywordMatchType;
use Google\Ads\GoogleAds\V25\Resources\Ad;
use Google\Ads\GoogleAds\V25\Resources\AdGroup;
use Google\Ads\GoogleAds\V25\Resources\AdGroupAd;
use Google\Ads\GoogleAds\V25\Resources\AdGroupCriterion;
use Google\Ads\GoogleAds\V25\Resources\Campaign;
use Google\Ads\GoogleAds\V25\Resources\Campaign\NetworkSettings;
use Google\Ads\GoogleAds\V25\Resources\Campaign\ShoppingSetting;
use Google\Ads\GoogleAds\V25\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V25\Services\AdGroupAdOperation;
use Google\Ads\GoogleAds\V25\Services\AdGroupCriterionOperation;
use Google\Ads\GoogleAds\V25\Services\AdGroupOperation;
use Google\Ads\GoogleAds\V25\Services\CampaignBudgetOperation;
use Google\Ads\GoogleAds\V25\Services\CampaignOperation;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupAdsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupCriteriaRequest;
use Google\Ads\GoogleAds\V25\Services\MutateAdGroupsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignBudgetsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignsRequest;
use InvalidArgumentException;
use RuntimeException;

/**
 * Product-level Google Ads campaign orchestration (Google Ads API V25).
 *
 * Supports SEARCH, DISPLAY, SHOPPING, and PERFORMANCE_MAX campaign types.
 * Reuses `App\Services\GoogleAds\GoogleAdsService` for OAuth2/REST client construction.
 */
class GoogleAdsCampaignService
{
    public function __construct(
        private GoogleAdsService $googleAdsService,
    ) {}

    /**
     * Create budget, PAUSED campaign, AdGroup/Ad (when applicable),
     * then enable the campaign.
     *
     * @param array<int, string> $headlines
     * @param array<int, string> $descriptions
     * @return array{
     *     google_budget_resource: string,
     *     google_campaign_id: string,
     *     google_campaign_resource: string,
     *     google_ad_group_resource: ?string,
     *     google_ad_resource: ?string,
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
        $campaignType = GoogleAdCampaignType::tryFrom((string) ($adCampaign->campaign_type ?: 'SEARCH'))
            ?? GoogleAdCampaignType::SEARCH;
        $settings = $adCampaign->campaign_settings ?? [];

        $campaignLabel = sprintf(
            'Product #%d - %d [%s] - %s',
            $adCampaign->product_id,
            $adCampaign->id,
            $campaignType->value,
            now()->format('YmdHis')
        );

        // 1. Create non-shared CampaignBudget (amount in micros).
        $budgetResource = $this->createCampaignBudget($client, $customerId, $campaignLabel, (float) $adCampaign->daily_budget);

        // 2. Create Campaign initially PAUSED according to campaign_type.
        $campaign = $this->buildCampaign($campaignType, $campaignLabel, $budgetResource, $settings);
        $campaignOperation = new CampaignOperation();
        $campaignOperation->setCreate($campaign);

        $campaignResponse = $client->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$campaignOperation])
        );
        $campaignResource = $campaignResponse->getResults()[0]->getResourceName();
        $campaignIdParts = explode('/', $campaignResource);
        $googleCampaignId = (string) end($campaignIdParts);

        $adGroupResource = null;
        $adResource = null;

        // 3. Create AdGroup + Ad (+ Keywords for SEARCH) for AdGroup-based campaign types.
        if ($campaignType->adGroupType() !== null) {
            $cpcBidMicros = isset($settings['cpc_bid'])
                ? (int) round((float) $settings['cpc_bid'] * 1_000_000)
                : 1_000_000;

            $adGroup = new AdGroup([
                'name' => $campaignLabel . ' AdGroup',
                'campaign' => $campaignResource,
                'status' => AdGroupStatus::ENABLED,
                'type' => $campaignType->adGroupType(),
                'cpc_bid_micros' => $cpcBidMicros,
            ]);

            $adGroupOperation = new AdGroupOperation();
            $adGroupOperation->setCreate($adGroup);

            $adGroupResponse = $client->getAdGroupServiceClient()->mutateAdGroups(
                MutateAdGroupsRequest::build($customerId, [$adGroupOperation])
            );
            $adGroupResource = $adGroupResponse->getResults()[0]->getResourceName();

            $ad = $this->buildAd($campaignType, $productUrl, $headlines, $descriptions, $settings);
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

            if ($campaignType === GoogleAdCampaignType::SEARCH && ! empty($settings['keywords']) && is_array($settings['keywords'])) {
                $this->attachSearchKeywords($client, $customerId, $adGroupResource, $settings['keywords']);
            }
        }

        // 4. Enable the Campaign.
        $this->setCampaignStatus($client, $customerId, $campaignResource, CampaignStatus::ENABLED);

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

        $this->setCampaignStatus(
            $this->googleAdsService->getClient(),
            $customerId,
            $resourceName,
            $targetStatus === GoogleAdCampaign::STATUS_ENABLED
                ? CampaignStatus::ENABLED
                : CampaignStatus::PAUSED
        );

        $adCampaign->update([
            'status' => $targetStatus,
            'error_message' => null,
        ]);

        return $adCampaign->fresh();
    }

    private function createCampaignBudget(
        GoogleAdsClient $client,
        string $customerId,
        string $campaignLabel,
        float $dailyBudget
    ): string {
        $budget = new CampaignBudget([
            'name' => $campaignLabel . ' Budget',
            'delivery_method' => BudgetDeliveryMethod::STANDARD,
            'amount_micros' => (int) round($dailyBudget * 1_000_000),
            'explicitly_shared' => false,
        ]);

        $budgetOperation = new CampaignBudgetOperation();
        $budgetOperation->setCreate($budget);

        $budgetResponse = $client->getCampaignBudgetServiceClient()->mutateCampaignBudgets(
            MutateCampaignBudgetsRequest::build($customerId, [$budgetOperation])
        );

        return $budgetResponse->getResults()[0]->getResourceName();
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function buildCampaign(
        GoogleAdCampaignType $campaignType,
        string $campaignLabel,
        string $budgetResource,
        array $settings
    ): Campaign {
        $data = [
            'name' => $campaignLabel,
            'advertising_channel_type' => $campaignType->channelType(),
            'status' => CampaignStatus::PAUSED,
            'campaign_budget' => $budgetResource,
            'contains_eu_political_advertising' => EuPoliticalAdvertisingStatus::DOES_NOT_CONTAIN_EU_POLITICAL_ADVERTISING,
        ];

        match ($campaignType) {
            GoogleAdCampaignType::SEARCH => $data += [
                'manual_cpc' => new ManualCpc(),
                'network_settings' => new NetworkSettings([
                    'target_google_search' => true,
                    'target_search_network' => true,
                    'target_content_network' => false,
                    'target_partner_search_network' => false,
                ]),
            ],
            GoogleAdCampaignType::DISPLAY => $data += [
                'manual_cpc' => new ManualCpc(),
                'network_settings' => new NetworkSettings([
                    'target_google_search' => false,
                    'target_search_network' => false,
                    'target_content_network' => true,
                    'target_partner_search_network' => false,
                ]),
            ],
            GoogleAdCampaignType::SHOPPING => $data += [
                'manual_cpc' => new ManualCpc(),
                'shopping_setting' => new ShoppingSetting([
                    'merchant_id' => (int) ($settings['merchant_id'] ?? 0),
                    'feed_label' => strtoupper((string) ($settings['sales_country'] ?? 'KW')),
                    'campaign_priority' => (int) ($settings['campaign_priority'] ?? 0),
                ]),
            ],
            GoogleAdCampaignType::PERFORMANCE_MAX => $data += [
                'maximize_conversions' => new MaximizeConversions(),
            ],
        };

        return new Campaign($data);
    }

    /**
     * @param array<int, string> $headlines
     * @param array<int, string> $descriptions
     * @param array<string, mixed> $settings
     */
    private function buildAd(
        GoogleAdCampaignType $campaignType,
        string $productUrl,
        array $headlines,
        array $descriptions,
        array $settings
    ): Ad {
        $headlineAssets = array_map(
            static fn (string $text): AdTextAsset => new AdTextAsset(['text' => mb_substr(trim($text), 0, 30)]),
            array_values($headlines)
        );

        $descriptionAssets = array_map(
            static fn (string $text): AdTextAsset => new AdTextAsset(['text' => mb_substr(trim($text), 0, 90)]),
            array_values($descriptions)
        );

        return match ($campaignType) {
            GoogleAdCampaignType::SEARCH => new Ad([
                'final_urls' => [$productUrl],
                'responsive_search_ad' => new ResponsiveSearchAdInfo([
                    'headlines' => $headlineAssets,
                    'descriptions' => $descriptionAssets,
                ]),
            ]),
            GoogleAdCampaignType::DISPLAY => new Ad([
                'final_urls' => [$productUrl],
                'responsive_display_ad' => new ResponsiveDisplayAdInfo([
                    'headlines' => $headlineAssets,
                    'long_headline' => new AdTextAsset([
                        'text' => mb_substr(trim((string) ($settings['long_headline'] ?? ($headlines[0] ?? ''))), 0, 90),
                    ]),
                    'descriptions' => $descriptionAssets,
                    'business_name' => mb_substr(trim((string) ($settings['business_name'] ?? config('app.name', 'Store'))), 0, 25),
                ]),
            ]),
            GoogleAdCampaignType::SHOPPING => new Ad([
                'shopping_product_ad' => new ShoppingProductAdInfo(),
            ]),
            GoogleAdCampaignType::PERFORMANCE_MAX => throw new InvalidArgumentException('PERFORMANCE_MAX does not use AdGroup/Ad.'),
        };
    }

    /**
     * @param array<int, string> $keywords
     */
    private function attachSearchKeywords(
        GoogleAdsClient $client,
        string $customerId,
        string $adGroupResource,
        array $keywords
    ): void {
        $operations = [];

        foreach ($keywords as $keywordText) {
            $trimmed = mb_substr(trim((string) $keywordText), 0, 80);
            if ($trimmed === '') {
                continue;
            }

            $criterion = new AdGroupCriterion([
                'ad_group' => $adGroupResource,
                'status' => AdGroupCriterionStatus::ENABLED,
                'keyword' => new KeywordInfo([
                    'text' => $trimmed,
                    'match_type' => KeywordMatchType::BROAD,
                ]),
            ]);

            $operation = new AdGroupCriterionOperation();
            $operation->setCreate($criterion);
            $operations[] = $operation;
        }

        if ($operations !== []) {
            $client->getAdGroupCriterionServiceClient()->mutateAdGroupCriteria(
                MutateAdGroupCriteriaRequest::build($customerId, $operations)
            );
        }
    }

    private function setCampaignStatus(
        GoogleAdsClient $client,
        string $customerId,
        string $campaignResource,
        int $status
    ): void {
        $campaign = new Campaign([
            'resource_name' => $campaignResource,
            'status' => $status,
        ]);

        $operation = new CampaignOperation();
        $operation->setUpdate($campaign);
        $operation->setUpdateMask(FieldMasks::allSetFieldsOf($campaign));

        $client->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$operation])
        );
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
