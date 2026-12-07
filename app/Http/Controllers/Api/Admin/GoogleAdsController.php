<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Enums\GoogleAdCampaignType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreGoogleAdCampaignRequest;
use App\Jobs\PublishGoogleAdJob;
use App\Models\GoogleAdCampaign;
use App\Services\GoogleAdsCampaignService;
use Illuminate\Http\JsonResponse;
use Marvel\Database\Models\Product;
use Marvel\Traits\ApiResponse;
use Throwable;

class GoogleAdsController extends Controller
{
    use ApiResponse;

    /**
     * GET /api/v1/google-ads/campaign-types
     */
    public function campaignTypes(): JsonResponse
    {
        return $this->apiResponse(
            FETCH_DATA_SUCCESSFULLY,
            200,
            true,
            GoogleAdCampaignType::frontendOptions()
        );
    }

    /**
     * GET /api/v1/products/{product}/google-ads
     */
    public function index(int $product): JsonResponse
    {
        $productModel = Product::findOrFail($product);

        $campaigns = GoogleAdCampaign::query()
            ->where('product_id', $productModel->id)
            ->latest()
            ->get();

        return $this->apiResponse(FETCH_DATA_SUCCESSFULLY, 200, true, $campaigns);
    }

    /**
     * POST /api/v1/products/{product}/google-ads
     */
    public function store(StoreGoogleAdCampaignRequest $request, int $product): JsonResponse
    {
        $productModel = Product::findOrFail($product);
        $validated = $request->validated();

        $campaignType = $request->resolvedCampaignType();
        $productUrl = $validated['product_url'] ?? $this->buildDefaultProductUrl($productModel);
        $headlines = array_values($validated['headlines'] ?? []);
        $descriptions = array_values($validated['descriptions'] ?? []);
        $campaignSettings = $this->extractCampaignSettings($validated);

        $adCampaign = GoogleAdCampaign::create([
            'product_id' => $productModel->id,
            'campaign_type' => $campaignType->value,
            'daily_budget' => $validated['daily_budget'],
            'product_url' => $productUrl,
            'headlines' => $headlines,
            'descriptions' => $descriptions,
            'campaign_settings' => $campaignSettings ?: null,
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);

        PublishGoogleAdJob::dispatch(
            $adCampaign,
            $productUrl,
            $headlines,
            $descriptions,
        );

        return $this->apiResponse('Google Ad campaign queued for publishing.', 202, true, $adCampaign);
    }

    /**
     * PATCH /api/v1/google-ads/{adCampaign}/toggle
     */
    public function toggleStatus(GoogleAdCampaign $adCampaign, GoogleAdsCampaignService $service): JsonResponse
    {
        try {
            $updated = $service->toggleCampaignStatus($adCampaign);

            return $this->apiResponse('Google Ad campaign status updated successfully.', 200, true, $updated);
        } catch (Throwable $e) {
            return $this->apiResponse($e->getMessage(), 422, false);
        }
    }

    /**
     * @param array<string, mixed> $validated
     * @return array<string, mixed>
     */
    private function extractCampaignSettings(array $validated): array
    {
        $settings = [];

        if (isset($validated['cpc_bid'])) {
            $settings['cpc_bid'] = (float) $validated['cpc_bid'];
        }
        if (! empty($validated['keywords'])) {
            $settings['keywords'] = array_values($validated['keywords']);
        }
        if (! empty($validated['long_headline'])) {
            $settings['long_headline'] = $validated['long_headline'];
        }
        if (! empty($validated['business_name'])) {
            $settings['business_name'] = $validated['business_name'];
        }
        if (! empty($validated['merchant_id'])) {
            $settings['merchant_id'] = (string) $validated['merchant_id'];
        }
        if (! empty($validated['sales_country'])) {
            $settings['sales_country'] = strtoupper((string) $validated['sales_country']);
        }
        if (isset($validated['campaign_priority'])) {
            $settings['campaign_priority'] = (int) $validated['campaign_priority'];
        }

        return $settings;
    }

    private function buildDefaultProductUrl(Product $product): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

        return "{$base}/products/{$product->slug}";
    }
}
