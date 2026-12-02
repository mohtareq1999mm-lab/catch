<?php

declare(strict_types=1);

namespace App\Services\GoogleAds;

use Google\Ads\GoogleAds\Lib\OAuth2TokenBuilder;
use Google\Ads\GoogleAds\Lib\V25\GoogleAdsClient;
use Google\Ads\GoogleAds\Lib\V25\GoogleAdsClientBuilder;
use Google\Ads\GoogleAds\Util\FieldMasks;
use Google\Ads\GoogleAds\Util\V25\ResourceNames;
use Google\Ads\GoogleAds\V25\Common\ManualCpc;
use Google\Ads\GoogleAds\V25\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V25\Enums\BudgetDeliveryMethodEnum\BudgetDeliveryMethod;
use Google\Ads\GoogleAds\V25\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V25\Enums\EuPoliticalAdvertisingStatusEnum\EuPoliticalAdvertisingStatus;
use Google\Ads\GoogleAds\V25\Resources\Campaign;
use Google\Ads\GoogleAds\V25\Resources\Campaign\NetworkSettings;
use Google\Ads\GoogleAds\V25\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V25\Services\CampaignBudgetOperation;
use Google\Ads\GoogleAds\V25\Services\CampaignOperation;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignBudgetsRequest;
use Google\Ads\GoogleAds\V25\Services\MutateCampaignsRequest;
use Google\Ads\GoogleAds\V25\Services\SearchGoogleAdsStreamRequest;
use InvalidArgumentException;
use RuntimeException;

/**
 * Google Ads API v19+ integration service.
 *
 * Reads configuration exclusively from `config('google.ads.*')` (never hardcodes
 * credentials) and automatically falls back to REST transport when `ext-grpc`
 * is not loaded in the PHP runtime.
 */
class GoogleAdsService
{
    private ?GoogleAdsClient $client = null;

    /**
     * Build and return an authenticated GoogleAdsClient.
     *
     * @throws RuntimeException when required credentials are missing.
     */
    public function getClient(): GoogleAdsClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $developerToken = $this->requireConfigString('google.ads.developer_token', 'GOOGLE_ADS_DEVELOPER_TOKEN');
        $clientId = $this->requireConfigString('google.ads.oauth.client_id', 'GOOGLE_ADS_CLIENT_ID');
        $clientSecret = $this->requireConfigString('google.ads.oauth.client_secret', 'GOOGLE_ADS_CLIENT_SECRET');
        $refreshToken = $this->requireConfigString('google.ads.oauth.refresh_token', 'GOOGLE_ADS_REFRESH_TOKEN');
        $loginCustomerId = $this->normalizeCustomerId(
            $this->requireConfigString('google.ads.login_customer_id', 'GOOGLE_ADS_LOGIN_CUSTOMER_ID')
        );

        $oAuth2Credential = (new OAuth2TokenBuilder())
            ->withClientId($clientId)
            ->withClientSecret($clientSecret)
            ->withRefreshToken($refreshToken)
            ->build();

        $builder = (new GoogleAdsClientBuilder())
            ->withOAuth2Credential($oAuth2Credential)
            ->withDeveloperToken($developerToken)
            ->withLoginCustomerId((int) $loginCustomerId);

        if (! extension_loaded('grpc')) {
            $builder->withTransport('rest');
        }

        $this->client = $builder->build();

        return $this->client;
    }

    /**
     * Create a new Search campaign with a dedicated non-shared daily budget.
     *
     * @return array{id: string, resource_name: string, budget_resource_name: string}
     */
    public function createSearchCampaign(string $name, float $dailyBudgetAmount): array
    {
        if ($dailyBudgetAmount <= 0) {
            throw new InvalidArgumentException('Daily budget amount must be greater than zero.');
        }

        $customerId = $this->getCustomerId();
        $client = $this->getClient();

        // 1. Create non-shared CampaignBudget (amount in micros).
        $budget = new CampaignBudget([
            'name' => $name . ' Budget #' . uniqid(),
            'delivery_method' => BudgetDeliveryMethod::STANDARD,
            'amount_micros' => (int) round($dailyBudgetAmount * 1_000_000),
            'explicitly_shared' => false,
        ]);

        $budgetOperation = new CampaignBudgetOperation();
        $budgetOperation->setCreate($budget);

        $budgetResponse = $client->getCampaignBudgetServiceClient()->mutateCampaignBudgets(
            MutateCampaignBudgetsRequest::build($customerId, [$budgetOperation])
        );

        $budgetResourceName = $budgetResponse->getResults()[0]->getResourceName();

        // 2. Create Search Campaign linked to the budget, defaulting to PAUSED.
        $networkSettings = new NetworkSettings([
            'target_google_search' => true,
            'target_search_network' => true,
            'target_content_network' => false,
            'target_partner_search_network' => false,
        ]);

        $campaign = new Campaign([
            'name' => $name,
            'advertising_channel_type' => AdvertisingChannelType::SEARCH,
            'status' => CampaignStatus::PAUSED,
            'manual_cpc' => new ManualCpc(),
            'campaign_budget' => $budgetResourceName,
            'network_settings' => $networkSettings,
            'contains_eu_political_advertising' => EuPoliticalAdvertisingStatus::DOES_NOT_CONTAIN_EU_POLITICAL_ADVERTISING,
        ]);

        $campaignOperation = new CampaignOperation();
        $campaignOperation->setCreate($campaign);

        $campaignResponse = $client->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$campaignOperation])
        );

        $campaignResourceName = $campaignResponse->getResults()[0]->getResourceName();
        $parts = explode('/', $campaignResourceName);
        $campaignId = (string) end($parts);

        return [
            'id' => $campaignId,
            'resource_name' => $campaignResourceName,
            'budget_resource_name' => $budgetResourceName,
        ];
    }

    /**
     * Update a campaign's status between ENABLED and PAUSED.
     */
    public function updateCampaignStatus(string $campaignId, string $status): string
    {
        $normalized = strtoupper(trim($status));
        $enumStatus = match ($normalized) {
            'ENABLED' => CampaignStatus::ENABLED,
            'PAUSED' => CampaignStatus::PAUSED,
            default => throw new InvalidArgumentException("Unsupported campaign status [{$status}]. Use ENABLED or PAUSED."),
        };

        $customerId = $this->getCustomerId();
        $resourceName = ResourceNames::forCampaign($customerId, (int) $campaignId);

        $campaign = new Campaign([
            'resource_name' => $resourceName,
            'status' => $enumStatus,
        ]);

        $operation = new CampaignOperation();
        $operation->setUpdate($campaign);
        $operation->setUpdateMask(FieldMasks::allSetFieldsOf($campaign));

        $response = $this->getClient()->getCampaignServiceClient()->mutateCampaigns(
            MutateCampaignsRequest::build($customerId, [$operation])
        );

        return $response->getResults()[0]->getResourceName();
    }

    /**
     * Update a campaign budget's daily amount (in account currency, converted to micros).
     */
    public function updateCampaignBudget(string $budgetId, float $newDailyBudgetAmount): string
    {
        if ($newDailyBudgetAmount <= 0) {
            throw new InvalidArgumentException('Daily budget amount must be greater than zero.');
        }

        $customerId = $this->getCustomerId();
        $resourceName = ResourceNames::forCampaignBudget($customerId, (int) $budgetId);

        $budget = new CampaignBudget([
            'resource_name' => $resourceName,
            'amount_micros' => (int) round($newDailyBudgetAmount * 1_000_000),
        ]);

        $operation = new CampaignBudgetOperation();
        $operation->setUpdate($budget);
        $operation->setUpdateMask(FieldMasks::allSetFieldsOf($budget));

        $response = $this->getClient()->getCampaignBudgetServiceClient()->mutateCampaignBudgets(
            MutateCampaignBudgetsRequest::build($customerId, [$operation])
        );

        return $response->getResults()[0]->getResourceName();
    }

    /**
     * List campaigns with budget and basic performance metrics via GAQL searchStream.
     *
     * @return array<int, array{
     *     id: string,
     *     name: string,
     *     status: string,
     *     daily_budget: float,
     *     clicks: int,
     *     impressions: int,
     *     cost: float
     * }>
     */
    public function listCampaigns(): array
    {
        $customerId = $this->getCustomerId();
        $query = 'SELECT campaign.id, campaign.name, campaign.status, campaign_budget.amount_micros, '
            . 'metrics.clicks, metrics.impressions, metrics.cost_micros '
            . 'FROM campaign ORDER BY campaign.id DESC';

        $stream = $this->getClient()->getGoogleAdsServiceClient()->searchStream(
            SearchGoogleAdsStreamRequest::build($customerId, $query)
        );

        $campaigns = [];
        foreach ($stream->iterateAllElements() as $googleAdsRow) {
            $campaign = $googleAdsRow->getCampaign();
            $budget = $googleAdsRow->getCampaignBudget();
            $metrics = $googleAdsRow->getMetrics();

            $campaigns[] = [
                'id' => (string) $campaign->getId(),
                'name' => (string) $campaign->getName(),
                'status' => CampaignStatus::name($campaign->getStatus()),
                'daily_budget' => round(($budget ? $budget->getAmountMicros() : 0) / 1_000_000, 2),
                'clicks' => (int) ($metrics ? $metrics->getClicks() : 0),
                'impressions' => (int) ($metrics ? $metrics->getImpressions() : 0),
                'cost' => round(($metrics ? $metrics->getCostMicros() : 0) / 1_000_000, 2),
            ];
        }

        return $campaigns;
    }

    private function getCustomerId(): string
    {
        return $this->normalizeCustomerId(
            $this->requireConfigString('google.ads.customer_id', 'GOOGLE_ADS_CUSTOMER_ID')
        );
    }

    private function normalizeCustomerId(string $raw): string
    {
        $digits = str_replace('-', '', trim($raw));
        if (! preg_match('/^\d{10}$/', $digits)) {
            throw new InvalidArgumentException("Invalid Google Ads Customer ID [{$raw}]. Expected 10 digits.");
        }

        return $digits;
    }

    private function requireConfigString(string $configKey, string $envName): string
    {
        $value = config($configKey);
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("Missing required Google Ads configuration: {$envName} ({$configKey}).");
        }

        return trim($value);
    }
}
