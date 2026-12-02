<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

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

        $productUrl = $validated['product_url'] ?? $this->buildDefaultProductUrl($productModel);

        $adCampaign = GoogleAdCampaign::create([
            'product_id' => $productModel->id,
            'daily_budget' => $validated['daily_budget'],
            'product_url' => $productUrl,
            'headlines' => array_values($validated['headlines']),
            'descriptions' => array_values($validated['descriptions']),
            'status' => GoogleAdCampaign::STATUS_PROCESSING,
        ]);

        PublishGoogleAdJob::dispatch(
            $adCampaign,
            $productUrl,
            array_values($validated['headlines']),
            array_values($validated['descriptions']),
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

    private function buildDefaultProductUrl(Product $product): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');

        return "{$base}/products/{$product->slug}";
    }
}
