<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\GoogleAds\GoogleAdsService;
use Google\Ads\GoogleAds\Lib\V25\GoogleAdsException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Interactive verification command for the Google Ads API integration.
 */
class TestGoogleAdsIntegration extends Command
{
    protected $signature = 'google-ads:test';

    protected $description = 'Create a PAUSED test Search campaign and list campaigns from the Google Ads Test Account';

    public function handle(GoogleAdsService $googleAdsService): int
    {
        $this->info('Starting Google Ads API live verification...');

        if (! extension_loaded('grpc')) {
            $this->warn('ext-grpc is not loaded — GoogleAdsService will use REST transport.');
        }

        try {
            $campaignName = 'Meem Backend Test Campaign - ' . now()->format('His');
            $this->line("Creating PAUSED Search campaign: {$campaignName} (50.00/day)...");

            $created = $googleAdsService->createSearchCampaign($campaignName, 50.00);

            $this->info("Created Campaign ID: {$created['id']}");
            $this->info("Resource Name:       {$created['resource_name']}");
            $this->info("Budget Resource:     {$created['budget_resource_name']}");
            $this->newLine();

            $this->line('Fetching campaigns from Google Ads...');
            $campaigns = $googleAdsService->listCampaigns();

            $this->table(
                ['ID', 'Name', 'Status', 'Daily Budget', 'Clicks', 'Impressions', 'Cost'],
                array_map(static fn (array $c): array => [
                    $c['id'],
                    $c['name'],
                    $c['status'],
                    number_format($c['daily_budget'], 2),
                    $c['clicks'],
                    $c['impressions'],
                    number_format($c['cost'], 2),
                ], $campaigns)
            );

            $this->info('Google Ads integration verification completed successfully.');

            return self::SUCCESS;
        } catch (GoogleAdsException $e) {
            $this->error("GoogleAdsException (Request ID: {$e->getRequestId()}): {$e->getMessage()}");

            foreach ($e->getGoogleAdsFailure()?->getErrors() ?? [] as $error) {
                $errorCode = $error->getErrorCode()?->getErrorCode() ?? 'unknown';
                $this->error("  - [{$errorCode}] {$error->getMessage()}");
            }

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error("Error: {$e->getMessage()}");

            return self::FAILURE;
        }
    }
}
