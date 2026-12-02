<?php

namespace App\Services\Checkout;

use App\DTOs\CheckoutTotals;
use App\DTOs\CurrencyConversionResult;
use App\Events\OrderCreated;
use App\Exceptions\CurrencyRateNotFoundException;
use App\Services\Currency\CurrencyService;
use Illuminate\Support\Facades\Schema;
use Marvel\Database\Models\Cart;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\PickupLocation;

class OrderCreationService
{
    public function __construct(
        private \App\Services\General\PromotionService $promotionService,
        private CurrencyService $currencyService,
    ) {}

    public function findPendingOrderForUser(int $userId): ?Order
    {
        return Order::query()
            ->where('user_id', $userId)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Guest counterpart of findPendingOrderForUser. guest_id is the verified
     * owner; UNIQUE pending-guest guard backs concurrent retries.
     */
    public function findPendingOrderForGuest(int $guestId): ?Order
    {
        return Order::query()
            ->where('guest_id', $guestId)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->first();
    }

    public function createOrder(array $orderData, Cart $cart, CheckoutTotals $checkoutTotals, ?string $shippingMethod = null, ?\DateTime $eta = null, ?float $fastShippingFee = null, ?float $shippingPrice = null, ?int $governorateId = null, ?string $shippingType = null, ?int $flowId = null, ?string $flowCode = null, ?array $shippingBreakdownComponents = null): ?Order
    {
        $shippingPrice = (float) ($shippingPrice ?? 0);
        $fastShippingFee = (float) ($fastShippingFee ?? 0);
        // Authoritative formula: net total + taxes + shipping + fast shipping.
        // Rounded to the CATALOG currency exponent (3dp for KWD/BHD/OMR/JOD/TND).
        $totalPrice = \App\Services\Payment\CurrencyPrecision::roundForCurrency(
            (float) $checkoutTotals->finalTotal
            + $checkoutTotals->productTaxAmount()
            + $checkoutTotals->orderTaxAmount()
            + $shippingPrice
            + $fastShippingFee,
            $this->currencyService->getCatalogCode()
        );

        $currencySnapshot = $this->resolveCurrencySnapshot($totalPrice);
        $shippingBreakdown = $this->buildShippingBreakdown($currencySnapshot['currency_code'] ?? $this->currencyService->getCatalogCode(), $shippingPrice, $fastShippingFee, $shippingBreakdownComponents);
        $pickupLocationId = $orderData['pickup_location_id'] ?? null;
        $pickupSnapshot = $this->resolvePickupLocationSnapshot($pickupLocationId);

        $orderDataForCreate = [
            'user_id' => $orderData['user_id'] ?? auth()->id(),
            'governorate_id' => $governorateId ?? $orderData['governorate_id'] ?? null,
            'name' => $orderData['name'] ?? null,
            'user_phone' => $orderData['user_phone'] ?? null,
            'user_email' => $orderData['user_email'] ?? null,
            'address' => $orderData['address'] ?? null,
            'notes' => $orderData['notes'] ?? null,
'shipping_method' => $shippingMethod ?? 'SCHEDULED',
            'expected_delivery_at' => $eta,
            'fast_shipping_fee' => $this->convertToEffective($fastShippingFee ?? 0),
            'cod_fee' => $shippingBreakdown['cod_fee'] ?? null,
            'shipping_breakdown' => $shippingBreakdown ?? null,
            'fulfillment_type' => $orderData['fulfillment_type'] ?? 'delivery',
            'payment_method' => $orderData['payment_method'] ?? 'online',
            'payment_gateway' => $orderData['payment_gateway'] ?? null,
            'pickup_location_id' => $pickupLocationId,
            'pickup_location_name' => $pickupSnapshot['name'],
            'pickup_location_address' => $pickupSnapshot['address'],
            'pickup_location_phone' => $pickupSnapshot['phone'],
'pickup_location_coordinates' => $pickupSnapshot['coordinates'],
            'price' => $this->convertToEffective($checkoutTotals->subtotal),
            'shipping_price' => $this->convertToEffective($shippingPrice),
            'total_price' => $totalPrice,
            'coupon' => $checkoutTotals->coupon ?? $cart->coupon ?? null,
            'coupon_discount' => $this->convertToEffective($checkoutTotals->couponDiscount ?: null),
            'coupon_discount_type' => $checkoutTotals->couponDiscountType,
            'coupon_discount_max_amount' => $checkoutTotals->couponDiscountMaxAmount,
            'promotion_id' => $checkoutTotals->promotionId(),
            'promotion_code' => $checkoutTotals->promotionCode(),
            'promotion_type' => $checkoutTotals->promotionType(),
            'promotion_discount' => $this->convertToEffective($checkoutTotals->promotionDiscount),
            'status' => Order::ORDER_STATUS_PENDING,
        ];

        if (Schema::hasColumn('orders', 'order_tax_rate')) {
            $orderDataForCreate = array_merge($orderDataForCreate, [
                'product_taxable_amount' => $this->snapshotTaxableAmount($checkoutTotals->tax?->productTaxableAmount ?? 0, $currencySnapshot['currency_code']),
                'product_tax_amount' => $this->snapshotTaxAmount($checkoutTotals->productTaxAmount(), $currencySnapshot['currency_code']),
                'order_tax_rate' => $checkoutTotals->tax?->orderTaxRate,
                'order_taxable_amount' => $this->snapshotTaxableAmount($checkoutTotals->tax?->orderTaxableAmount ?? 0, $currencySnapshot['currency_code']),
                'order_tax_amount' => $this->snapshotTaxAmount($checkoutTotals->orderTaxAmount(), $currencySnapshot['currency_code']),
            ]);
        }

        if (Schema::hasColumn('orders', 'currency_code')) {
            $orderDataForCreate = array_merge($orderDataForCreate, [
                'total_price' => $currencySnapshot['total_price'],
                'currency_code' => $currencySnapshot['currency_code'],
                'base_currency_code' => $currencySnapshot['base_currency_code'],
                'catalog_currency_code' => $currencySnapshot['catalog_currency_code'],
                'currency_rate' => $currencySnapshot['currency_rate'],
                'currency_rate_date' => $currencySnapshot['currency_rate_date'],
                'converted_total_price' => $currencySnapshot['converted_total_price'],
            ]);
        }

        if (Schema::hasColumn('orders', 'payment_status')) {
            $orderDataForCreate['payment_status'] = Order::PAYMENT_STATUS_PENDING;
        }
        if (Schema::hasColumn('orders', 'guest_id')) {
            // Guest orders keep user_id NULL; the verified guest identity is
            // the auditable owner. Never fabricate a registered customer.
            $orderDataForCreate['guest_id'] = $orderData['guest_id'] ?? null;
        }
        if (Schema::hasColumn('orders', 'fulfillment_status')) {
            $orderDataForCreate['fulfillment_status'] = Order::FULFILLMENT_STATUS_PENDING;
        }

        // P2 creation guarantee (C2/D2), event-independent: the flow columns
        // ride the creation INSERT itself (resolved by the flow authority),
        // so this door never yields a flow-less row even when model events
        // are faked or suppressed. Fail-closed: an unavailable flow or an
        // unknown starting status aborts BEFORE the INSERT.
        if (\App\Services\OrderFlow\OrderFlowService::orderFlowColumnsAvailable()) {
            $orderDataForCreate = array_merge(
                $orderDataForCreate,
                app(\App\Services\OrderFlow\OrderFlowService::class)->columnsForNewOrder(
                    $shippingType,
                    $orderDataForCreate['status'] ?? null,
                    $flowId,
                    $flowCode
                )
            );
        }

        $order = Order::create($orderDataForCreate);

        if (!$order) {
            return null;
        }

        $this->persistOrderAnalytics($order, $orderData);

        // Order Status Flow assignment (local default). Guarded for rolling
        // deploy / suites without the flow tables: legacy pending applies.
        // Fail-closed: unsupported/unavailable shipping types AND flow
        // misconfiguration (empty flow) abort creation via
        // InvalidArgumentException BEFORE any further side effects, so no
        // flow-less order can ever persist when the columns exist.
        if (\App\Services\OrderFlow\OrderFlowService::orderFlowColumnsAvailable()) {
            try {
                app(\App\Services\OrderFlow\OrderFlowService::class)->assignFlowToOrder($order, $shippingType, $flowId, $flowCode);
                $order->refresh();
            } catch (\InvalidArgumentException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw new \InvalidArgumentException($e->getMessage(), 0, $e);
            }
        }

        // Record initial creation history (immutable audit). Guard for rolling deploy / tests without migration.
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('order_status_history')) {
                $order->recordStatusChange(
                    oldStatus: null,
                    newStatus: $order->status,
                    changedBy: $order->user_id,
                    changedByType: $order->guest_id ? 'guest' : 'user',
                    notes: 'Order created',
                    metadata: [
                        'payment_method' => $order->payment_method,
                        'total' => $order->total_price,
                        'currency' => $order->currency_code,
                        'governorate_id' => $order->governorate_id,
                        'shipping_type' => $order->shipping_type ?? null,
                        'flow_id' => $order->flow_id ?? null,
                    ],
                    oldPaymentStatus: null,
                    newPaymentStatus: $order->payment_status ?? null,
                    oldFulfillmentStatus: null,
                    newFulfillmentStatus: $order->fulfillment_status ?? null
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $order;
    }

    public function updateOrder(Order $order, array $orderData, Cart $cart, CheckoutTotals $checkoutTotals, ?string $shippingMethod = null, ?\DateTime $eta = null, ?float $fastShippingFee = null, ?float $shippingPrice = null, ?int $governorateId = null, ?array $shippingBreakdownComponents = null): Order
    {
        $shippingPrice = (float) ($shippingPrice ?? 0);
        $storedEffectiveFastShippingFee = (float) ($order->fast_shipping_fee ?? 0);
        $orderCurrencyCode = $order->currency_code ?? $this->currencyService->getCatalogCode();
        $catalogFastShippingFee = $fastShippingFee !== null
            ? (float) $fastShippingFee
            : $this->convertEffectiveToCatalog($storedEffectiveFastShippingFee, $orderCurrencyCode);
        $effectiveFastShippingFee = $fastShippingFee !== null
            ? (float) ($this->convertToEffective((float) $fastShippingFee) ?? 0.0)
            : $storedEffectiveFastShippingFee;

        // Authoritative formula: net total + taxes + shipping + fast shipping.
        // Rounded to the CATALOG currency exponent (3dp for KWD/BHD/OMR/JOD/TND).
        $totalPrice = \App\Services\Payment\CurrencyPrecision::roundForCurrency(
            (float) $checkoutTotals->finalTotal
            + $checkoutTotals->productTaxAmount()
            + $checkoutTotals->orderTaxAmount()
            + $shippingPrice
            + $catalogFastShippingFee,
            $this->currencyService->getCatalogCode()
        );

        $currencySnapshot = $this->resolveCurrencySnapshot($totalPrice);
        $shippingBreakdown = $this->buildShippingBreakdown($currencySnapshot['currency_code'] ?? $this->currencyService->getCatalogCode(), $shippingPrice, $catalogFastShippingFee, $shippingBreakdownComponents);

        $pickupLocationId = $orderData['pickup_location_id'] ?? $order->pickup_location_id;
        $pickupSnapshot = $this->resolvePickupLocationSnapshot($pickupLocationId);

        $updateData = [
            'governorate_id' => $governorateId ?? $orderData['governorate_id'] ?? $order->governorate_id,
            'name' => $orderData['name'] ?? $order->name,
            'user_phone' => $orderData['user_phone'] ?? $order->user_phone,
            'user_email' => $orderData['user_email'] ?? $order->user_email,
            'address' => $orderData['address'] ?? $order->address,
            'notes' => $orderData['notes'] ?? $order->notes,
            'shipping_method' => $shippingMethod ?? $order->shipping_method,
'expected_delivery_at' => $eta ?? $order->expected_delivery_at,
            'fast_shipping_fee' => $effectiveFastShippingFee,
            'cod_fee' => $shippingBreakdown['cod_fee'] ?? null,
            'shipping_breakdown' => $shippingBreakdown ?? null,
            'fulfillment_type' => $orderData['fulfillment_type'] ?? $order->fulfillment_type,
            'payment_method' => $orderData['payment_method'] ?? $order->payment_method,
            'payment_gateway' => $orderData['payment_gateway'] ?? $order->payment_gateway,
            'pickup_location_id' => $pickupLocationId,
            'pickup_location_name' => $pickupSnapshot['name'],
            'pickup_location_address' => $pickupSnapshot['address'],
            'pickup_location_phone' => $pickupSnapshot['phone'],
'pickup_location_coordinates' => $pickupSnapshot['coordinates'],
            'price' => $this->convertToEffective($checkoutTotals->subtotal),
            'shipping_price' => $this->convertToEffective($shippingPrice),
            'total_price' => $totalPrice,
            'coupon' => $checkoutTotals->coupon ?? $cart->coupon ?? $order->coupon,
            'coupon_discount' => $checkoutTotals->couponDiscount !== null
                ? $this->convertToEffective($checkoutTotals->couponDiscount)
                : $order->coupon_discount,
            'coupon_discount_type' => $checkoutTotals->couponDiscountType ?? $order->coupon_discount_type,
            'coupon_discount_max_amount' => $checkoutTotals->couponDiscountMaxAmount ?? $order->coupon_discount_max_amount,
            'promotion_id' => $checkoutTotals->promotionId() ?? $order->promotion_id,
            'promotion_code' => $checkoutTotals->promotionCode() ?? $order->promotion_code,
            'promotion_type' => $checkoutTotals->promotionType() ?? $order->promotion_type,
            'promotion_discount' => $checkoutTotals->promotionDiscount !== null
                ? $this->convertToEffective($checkoutTotals->promotionDiscount)
                : $order->promotion_discount,
        ];

        if (Schema::hasColumn('orders', 'order_tax_rate')) {
            $updateData = array_merge($updateData, [
                'product_taxable_amount' => $this->snapshotTaxableAmount($checkoutTotals->tax?->productTaxableAmount ?? 0, $currencySnapshot['currency_code']),
                'product_tax_amount' => $this->snapshotTaxAmount($checkoutTotals->productTaxAmount(), $currencySnapshot['currency_code']),
                'order_tax_rate' => $checkoutTotals->tax?->orderTaxRate,
                'order_taxable_amount' => $this->snapshotTaxableAmount($checkoutTotals->tax?->orderTaxableAmount ?? 0, $currencySnapshot['currency_code']),
                'order_tax_amount' => $this->snapshotTaxAmount($checkoutTotals->orderTaxAmount(), $currencySnapshot['currency_code']),
            ]);
        }

        if (Schema::hasColumn('orders', 'currency_code')) {
            $updateData = array_merge($updateData, [
                'total_price' => $currencySnapshot['total_price'],
                'currency_code' => $currencySnapshot['currency_code'],
                'base_currency_code' => $currencySnapshot['base_currency_code'],
                'catalog_currency_code' => $currencySnapshot['catalog_currency_code'],
                'currency_rate' => $currencySnapshot['currency_rate'],
                'currency_rate_date' => $currencySnapshot['currency_rate_date'],
                'converted_total_price' => $currencySnapshot['converted_total_price'],
            ]);
        }

        $order->update($updateData);
        $this->persistOrderAnalytics($order, $orderData);

        return $order->fresh();
    }

    private function persistOrderAnalytics(Order $order, array $orderData): void
    {
        if (! Schema::hasTable('order_analytics')) {
            return;
        }

        $analyticsInput = $orderData['analytics'] ?? null;
        if (! is_array($analyticsInput)) {
            return;
        }

        $clientId = isset($analyticsInput['client_id']) && is_string($analyticsInput['client_id'])
            ? trim($analyticsInput['client_id'])
            : null;
        $sessionId = isset($analyticsInput['session_id']) && is_string($analyticsInput['session_id'])
            ? trim($analyticsInput['session_id'])
            : null;
        $consent = isset($analyticsInput['consent']) && is_array($analyticsInput['consent'])
            ? $analyticsInput['consent']
            : null;

        \App\Models\OrderAnalytics::updateOrCreate(
            ['order_id' => $order->id],
            [
                'client_id' => $clientId !== '' ? $clientId : null,
                'session_id' => $sessionId !== '' ? $sessionId : null,
                'consent' => $consent,
            ]
        );
    }

    public function createOrderItems(Order $order, Cart $cart, array $giftItems = [], ?CheckoutTotals $checkoutTotals = null): bool
    {
        // Resolved once — schema lookups must not run per order item.
        $hasItemTypeColumn = \Illuminate\Support\Facades\Schema::hasColumn('order_products', 'item_type');
        $hasProductTaxColumns = \Illuminate\Support\Facades\Schema::hasColumn('order_products', 'product_tax_amount');
        $lineTaxes = $checkoutTotals?->tax?->lineTaxes ?? [];

        foreach ($cart->items as $item) {
            // Gift lines come exclusively from promotion descriptors now;
            // legacy gift cart rows are never snapshotted.
            if ((bool) ($item->is_gift ?? false)) {
                continue;
            }

            try {
$quantity = max(1, (int) ($item->quantity ?? 0));
                $lineTotal = (float) ($item->total_price ?? 0);
                $catalogUnitPrice = $quantity > 0 ? $lineTotal / $quantity : 0;
                $promotionDiscountAmount = \App\Services\Payment\CurrencyPrecision::roundForCurrency(max(0, ((float) ($item->price ?? 0) * $quantity) - $lineTotal), $this->currencyService->getCatalogCode());

                $product = $item->product ?? null;
                $variant = $item->productVariant ?? null;
                $productName = $product->name ?? 'No Name';
                $productSku = $product->sku ?? null;

                $pricingService = app(\Marvel\Services\Pricing\ProductPricingService::class);
                $flashSale = $pricingService->resolveActiveFlashSale($product);

                if ($variant && $variant->price !== null) {
                    $basePrice = (float) $variant->price;
                    $flashSalePrice = $pricingService->calculateFlashSalePrice($flashSale, $basePrice);
                    $discountPrice = $flashSalePrice === null && $product->has_discount && $pricingService->isDiscountActive($product)
                        ? $pricingService->calculateDiscountedPrice($basePrice, $product->discount_type ?? 'percentage', $product->discount_amount ?? 0)
                        : null;
                } else {
                    $pricing = $pricingService->calculateProductPricing($product, $flashSale);
                    $flashSalePrice = $pricing['price_after_flash_sale'];
                    $discountPrice = $flashSalePrice === null && $product->has_discount && $pricingService->isDiscountActive($product)
                        ? $pricingService->calculateDiscountedPrice($product->price, $product->discount_type ?? 'percentage', $product->discount_amount ?? 0)
                        : null;
                }

                $orderItemData = [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name' => $productName,
                    'product_quantity' => $quantity,
                    'product_price' => $this->convertToEffective($catalogUnitPrice, $order->currency_code),
                    'product_total_price' => $this->convertToEffective($lineTotal, $order->currency_code),
                    'product_sku' => $productSku,
                    'product_flash_sale_price' => $flashSalePrice !== null ? $this->convertToEffective($flashSalePrice, $order->currency_code) : null,
                    'product_discount_price' => $discountPrice !== null ? $this->convertToEffective($discountPrice, $order->currency_code) : null,
                    'promotion_discount_amount' => $this->convertToEffective($promotionDiscountAmount, $order->currency_code),
                    'attributes' => $item->attributes ?? null,
                    'is_gift' => (bool) ($item->is_gift ?? false),
                    'promotion_id' => $item->promotion_id,
                ];

                // Per-line product tax snapshot — in order (effective) currency.
                if ($hasProductTaxColumns) {
                    $lineTax = $lineTaxes[(int) $item->id] ?? null;
                    $orderItemData['product_tax_rate'] = isset($lineTax['rate']) ? $lineTax['rate'] : null;
                    $orderItemData['product_tax_amount'] = isset($lineTax['amount']) && $lineTax['amount'] !== null
                        ? $this->snapshotTaxAmount((float) $lineTax['amount'], $order->currency_code)
                        : 0;
                    if (Schema::hasColumn('order_products', 'product_taxable_amount')) {
                        $orderItemData['product_taxable_amount'] = isset($lineTax['taxable']) && $lineTax['taxable'] !== null
                            ? $this->snapshotTaxableAmount((float) $lineTax['taxable'], $order->currency_code)
                            : 0;
                    }
                }

                // Rolling-deploy safety: only snapshot when the column exists.
                if ($hasItemTypeColumn) {
                    $orderItemData['item_type'] = $product?->item_type ?? \Marvel\Enums\ItemType::PHYSICAL;
                }

                if (Schema::hasColumn('order_products', 'currency_code')) {
                    $orderItemData = array_merge($orderItemData, [
                        'currency_code' => $order->currency_code ?? $this->currencyService->getEffectiveCode(),
                        'catalog_currency_code' => $this->currencyService->getCatalogCode(),
                        'catalog_price' => \App\Services\Payment\CurrencyPrecision::roundForCurrency($catalogUnitPrice, $this->currencyService->getCatalogCode()),
                        'catalog_total_price' => \App\Services\Payment\CurrencyPrecision::roundForCurrency($lineTotal, $this->currencyService->getCatalogCode()),
                    ]);
                }

                $orderItem = $order->orderItems()->create($orderItemData);

                if (!$orderItem) {
                    return false;
                }
            } catch (\Exception $e) {
                report($e);
                return false;
            }
        }

        if (!empty($giftItems)) {
            foreach ($giftItems as $gift) {
                try {
                    $giftProduct = \Marvel\Database\Models\Product::query()->active()->find((int) ($gift['product_id'] ?? 0));
                    if (!$giftProduct) {
                        return false;
                    }

                    $giftVariantId = isset($gift['product_variant_id']) && $gift['product_variant_id'] !== null
                        ? (int) $gift['product_variant_id']
                        : null;
                    $giftVariant = $giftVariantId ? \Marvel\Database\Models\ProductVariant::query()->find($giftVariantId) : null;
                    if ($giftVariantId && !$giftVariant) {
                        return false;
                    }

                    $quantity = max(1, (int) ($gift['quantity'] ?? 1));

                    $orderItemData = [
                        'product_id' => $giftProduct->id,
                        'product_variant_id' => $giftVariant?->id,
                        'product_name' => $giftProduct->name ?? 'No Name',
                        'product_quantity' => $quantity,
                        'product_price' => 0,
                        'product_total_price' => 0,
                        'product_sku' => $giftProduct->sku ?? null,
                        'promotion_discount_amount' => 0,
                        'attributes' => null,
                        'is_gift' => true,
                        'promotion_id' => $gift['promotion_id'] ?? null,
                    ];

                    if ($hasProductTaxColumns) {
                        $orderItemData['product_tax_rate'] = null;
                        $orderItemData['product_tax_amount'] = 0;
                        if (Schema::hasColumn('order_products', 'product_taxable_amount')) {
                            $orderItemData['product_taxable_amount'] = 0;
                        }
                    }

                    if ($hasItemTypeColumn) {
                        $orderItemData['item_type'] = $giftProduct->item_type ?? \Marvel\Enums\ItemType::PHYSICAL;
                    }

                    if (Schema::hasColumn('order_products', 'currency_code')) {
                        $orderItemData = array_merge($orderItemData, [
                            'currency_code' => $order->currency_code ?? $this->currencyService->getEffectiveCode(),
                            'catalog_currency_code' => $this->currencyService->getCatalogCode(),
                            'catalog_price' => 0,
                            'catalog_total_price' => 0,
                        ]);
                    }

                    $orderItem = $order->orderItems()->create($orderItemData);

                    if (!$orderItem) {
                        return false;
                    }
                } catch (\Exception $e) {
                    report($e);
                    return false;
                }
            }
        }
        return true;
    }

    public function syncOrderItems(Order $order, Cart $cart, array $giftItems = [], ?CheckoutTotals $checkoutTotals = null): bool
    {
        $order->orderItems()->delete();

        return $this->createOrderItems($order, $cart, $giftItems, $checkoutTotals);
    }

    public function updateTransactionAmount(Order $order): void
    {
        $pendingTransaction = $order->transactions()
            ->where('status', 'pending')
            ->latest()
            ->first();

        if ($pendingTransaction) {
            $pendingTransaction->update([
                'amount' => (float) $order->total_price,
            ]);
        }
    }

    /**
     * @param array<string, mixed>|null $components
     * @return array<string, mixed>
     */
    private function buildShippingBreakdown(string $currencyCode, float $shippingPrice, float $fastShippingFee, ?array $components = null): array
    {
        if (is_array($components) && array_key_exists('cod_fee', $components) && $components['cod_fee'] !== null) {
            throw new \InvalidArgumentException('shipping_breakdown.cod_fee is disabled.');
        }

        $baseShipping = (float) ($components['base_shipping'] ?? $shippingPrice);
        $thresholdWaiver = (float) ($components['threshold_waiver'] ?? 0.0);
        $couponWaiver = (float) ($components['coupon_waiver'] ?? 0.0);

        // Components must reconcile to persisted shipping scalar; when they do not,
        // fall back to the scalar as the authoritative net/base to avoid inventing waivers.
        $netFromComponents = round($baseShipping - $thresholdWaiver - $couponWaiver, 3);
        if (abs($netFromComponents - round($shippingPrice, 3)) > 0.0005) {
            \Illuminate\Support\Facades\Log::warning('Shipping breakdown components did not reconcile to shipping scalar; falling back to scalar.', [
                'currency' => $currencyCode,
                'shipping_price' => $shippingPrice,
                'base_shipping' => $baseShipping,
                'threshold_waiver' => $thresholdWaiver,
                'coupon_waiver' => $couponWaiver,
                'net_from_components' => $netFromComponents,
            ]);
            $baseShipping = $shippingPrice;
            $thresholdWaiver = 0.0;
            $couponWaiver = 0.0;
        }

        return app(\App\Services\Shipping\ShippingBreakdownService::class)->build([
            'currency' => $currencyCode,
            'base_shipping' => $baseShipping,
            'threshold_waiver' => $thresholdWaiver,
            'coupon_waiver' => $couponWaiver,
            'cod_fee' => null,
            'fast_shipping_fee' => $fastShippingFee,
        ], allowCodFee: false);
    }

    private function resolveCurrencySnapshot(float $totalPrice): array
    {
        if (!Schema::hasColumn('orders', 'currency_code')) {
            return [
                'currency_code' => null,
                'base_currency_code' => null,
                'catalog_currency_code' => null,
                'currency_rate' => null,
                'currency_rate_date' => null,
                'total_price' => $totalPrice,
                'converted_total_price' => $totalPrice,
            ];
        }

$catalogCode = $this->currencyService->getCatalogCode();
        $baseCode = $this->currencyService->getBaseCode();

        $catalogTotal = \App\Services\Payment\CurrencyPrecision::roundForCurrency($totalPrice, $catalogCode);
        $baseConversion = $this->safeConvert($catalogTotal, $catalogCode, $baseCode);

        return [
            'currency_code' => $catalogCode,
            'base_currency_code' => $baseCode,
            'catalog_currency_code' => $catalogCode,
            'currency_rate' => $baseConversion->rate,
            'currency_rate_date' => $baseConversion->effectiveDate,
            'total_price' => $catalogTotal,
            'converted_total_price' => \App\Services\Payment\CurrencyPrecision::roundForCurrency((float) $baseConversion->convertedAmount, $baseCode),
        ];
    }

    private function safeConvert(float $amount, string $fromCode, string $toCode): CurrencyConversionResult
    {
        try {
            return $this->currencyService->convert($amount, $fromCode, $toCode);
        } catch (CurrencyRateNotFoundException $e) {
            throw new \InvalidArgumentException(
                __('message.' . CURRENCY_RATE_UNAVAILABLE_AT_CHECKOUT, ['currency' => $toCode]),
                0,
                $e
            );
        }
    }

    private function convertToEffective(float|string|null $catalogAmount, ?string $toCode = null): ?float
    {
        if ($catalogAmount === null || $catalogAmount === '') {
            return null;
        }

        $toCode = strtoupper($toCode ?? $this->currencyService->getCatalogCode());

        try {
            return $this->currencyService->convertPrice(
                (string) $catalogAmount,
                $this->currencyService->getCatalogCode(),
                $toCode
            );
        } catch (CurrencyRateNotFoundException $e) {
            throw new \InvalidArgumentException(
                __('message.' . CURRENCY_RATE_UNAVAILABLE_AT_CHECKOUT, ['currency' => $toCode]),
                0,
                $e
            );
        }
    }

    private function convertEffectiveToCatalog(float|string|null $effectiveAmount, ?string $fromCode = null): float
    {
        if ($effectiveAmount === null || $effectiveAmount === '') {
            return 0.0;
        }

        $fromCode = strtoupper($fromCode ?? $this->currencyService->getCatalogCode());
        $catalogCode = $this->currencyService->getCatalogCode();

        try {
            $converted = $this->currencyService->convertPrice(
                (string) $effectiveAmount,
                $fromCode,
                $catalogCode
            );
        } catch (CurrencyRateNotFoundException $e) {
            throw new \InvalidArgumentException(
                __('message.' . CURRENCY_RATE_UNAVAILABLE_AT_CHECKOUT, ['currency' => $fromCode]),
                0,
                $e
            );
        }

        return (float) ($converted ?? 0.0);
    }

    private function snapshotTaxAmount(float $catalogAmount, ?string $effectiveCode): float
    {
        if ($effectiveCode === null) {
            return \App\Services\Payment\CurrencyPrecision::roundForCurrency($catalogAmount, $this->currencyService->getCatalogCode());
        }
        $converted = $this->convertToEffective($catalogAmount, $effectiveCode);
        return $converted === null ? 0.0 : \App\Services\Payment\CurrencyPrecision::roundForCurrency($converted, $effectiveCode);
    }

    private function snapshotTaxableAmount(float $catalogAmount, ?string $effectiveCode): float
    {
        if ($effectiveCode === null) {
            return \App\Services\Payment\CurrencyPrecision::roundForCurrency($catalogAmount, $this->currencyService->getCatalogCode());
        }
        $converted = $this->convertToEffective($catalogAmount, $effectiveCode);
        return $converted === null ? 0.0 : \App\Services\Payment\CurrencyPrecision::roundForCurrency($converted, $effectiveCode);
    }


    private function resolvePickupLocationSnapshot(?int $pickupLocationId): array
    {
        if (!$pickupLocationId) {
            return [
                'name' => null,
                'address' => null,
                'phone' => null,
                'coordinates' => null,
            ];
        }

        $location = PickupLocation::withTrashed()->find($pickupLocationId);

        if (!$location) {
            return [
                'name' => null,
                'address' => null,
                'phone' => null,
                'coordinates' => null,
            ];
        }

        $coordinates = null;
        if ($location->latitude && $location->longitude) {
            $coordinates = $location->latitude . ',' . $location->longitude;
        }

        return [
            'name' => $location->store_name,
            'address' => $location->address,
            'phone' => $location->phone,
            'coordinates' => $coordinates,
        ];
    }

    public function finalizeOrder(Order $order, CheckoutTotals $checkoutTotals): void
    {
        try {
            OrderCreated::dispatch($order);
        } catch (\Throwable $e) {
            report($e);
        }
    }

}
