<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\General;

use App\Http\Controllers\Controller;
use App\Http\Requests\OrderAnalyticsClaimRequest;
use App\Models\GuestIdentity;
use App\Services\General\OrderService;
use App\Services\Google\Ga4PurchasePayloadService;
use Illuminate\Http\JsonResponse;
use Marvel\Database\Models\Order;
use Marvel\Traits\ApiResponse;

/**
 * Thin controller for GA4 purchase event claim & acknowledgment.
 *
 * Enforces strict buyer ownership (authenticated user or verified guest session)
 * and authoritative paid-state (`payment_status === Order::PAYMENT_STATUS_SUCCESS`).
 * Foreign and nonexistent orders both return 404 to prevent order-ID enumeration.
 */
class OrderAnalyticsClaimController extends Controller
{
    use ApiResponse;

    public function __construct(
        private OrderService $orderService,
        private Ga4PurchasePayloadService $purchasePayloadService,
    ) {}

    /**
     * POST /api/v1/general/orders/{orderId}/analytics-claim
     */
    public function claimForAuthenticatedUser(OrderAnalyticsClaimRequest $request, int $orderId): JsonResponse
    {
        $order = $this->orderService->getOrderForUser($request, $orderId);

        if (! $order) {
            return $this->apiResponse(NOT_FOUND, 404, false);
        }

        return $this->handleClaimOrAcknowledge($request, $order);
    }

    /**
     * POST /api/v1/general/guest/orders/{orderId}/analytics-claim
     */
    public function claimForGuest(OrderAnalyticsClaimRequest $request, GuestIdentity $identity, int $orderId): JsonResponse
    {
        $order = $this->ownedGuestOrder((int) $identity->id, $orderId);

        if (! $order) {
            return $this->apiResponse(__('guest_checkout.order_not_found'), 404, false);
        }

        $order->load(['orderItems.product', 'orderItems.productVariant']);

        return $this->handleClaimOrAcknowledge($request, $order);
    }

    private function handleClaimOrAcknowledge(OrderAnalyticsClaimRequest $request, Order $order): JsonResponse
    {
        // Claim responses carry short-lived lease tokens and purchase payloads.
        // `cache.headers` only applies to cacheable methods, so a POST endpoint
        // must set the no-store directive on the response itself.
        return $this->claimOrAcknowledgeResponse($request, $order)
            ->withHeaders(['Cache-Control' => 'no-store, private']);
    }

    private function claimOrAcknowledgeResponse(OrderAnalyticsClaimRequest $request, Order $order): JsonResponse
    {
        $validated = $request->validated();

        if (! $this->purchasePayloadService->isOrderPaid($order)) {
            $unpaidResult = $this->purchasePayloadService->claim($order);

            return $this->apiResponse(
                __('message.ERROR.ORDER_NOT_PAID_FOR_ANALYTICS'),
                409,
                false,
                $unpaidResult
            );
        }

        $isAcknowledge = (bool) ($validated['acknowledge'] ?? false);
        $claimToken = isset($validated['claim_token']) && is_string($validated['claim_token'])
            ? trim($validated['claim_token'])
            : null;

        if ($isAcknowledge) {
            $ackResult = $this->purchasePayloadService->acknowledge($order, (string) $claimToken);

            if (! $ackResult['acknowledged']) {
                return $this->apiResponse(
                    __('message.ERROR.ANALYTICS_CLAIM_TOKEN_INVALID'),
                    409,
                    false,
                    $ackResult
                );
            }

            return $this->apiResponse(
                FETCH_DATA_SUCCESSFULLY,
                200,
                true,
                $ackResult
            );
        }

        $claimResult = $this->purchasePayloadService->claim($order, $claimToken);

        return $this->apiResponse(
            FETCH_DATA_SUCCESSFULLY,
            200,
            true,
            $claimResult
        );
    }

    private function ownedGuestOrder(int $guestId, int $orderId): ?Order
    {
        return Order::query()
            ->whereKey($orderId)
            ->where('guest_id', $guestId)
            ->whereNull('user_id')
            ->first();
    }
}

