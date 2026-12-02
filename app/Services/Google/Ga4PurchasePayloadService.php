<?php

declare(strict_types=1);

namespace App\Services\Google;

use App\Services\Payment\CurrencyPrecision;
use App\Services\Payment\PaymentCurrencyResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\OrderProduct;

/**
 * Authoritative GA4 `purchase` payload builder and recoverable lease-based
 * browser delivery claim coordinator.
 *
 * SECURITY & FINANCIAL AUTHORITY:
 * 1. An order is eligible ONLY when the persisted `payment_status` attribute
 *    (`$order->getAttributes()['payment_status']` / `$order->getRawOriginal('payment_status')`)
 *    strictly equals `Order::PAYMENT_STATUS_SUCCESS` ('payment-success'). Never calls
 *    the `$order->payment_status` Eloquent accessor (which infers 'payment-success'
 *    from `order.status === 'completed'`), never trusts `order.status` alone, and
 *    never trusts browser redirects or query parameters.
 * 2. The payload is strictly PII-free: constructed exclusively from persisted
 *    financial snapshots (`order_number`, `currency_code`, `total_price`,
 *    tax/shipping snapshots, `coupon`, and `order_products` snapshots).
 *    Customer name, email, phone, address, user_id, guest_id, notes, and
 *    payment credentials are NEVER read or serialized.
 * 3. Historical order prices are NEVER recalculated from live catalog prices
 *    or current exchange rates.
 *
 * DELIVERY SEMANTICS (AT-LEAST-ONCE WITH LEASE & ACK + GA4 TRANSACTION_ID DEDUP):
 * - Claiming issues a short-lived lease (`leased`, default 60s) with a
 *   cryptographic `claim_token` and the PII-free `payload`.
 * - While a lease is active and unexpired:
 *     - Re-presenting the SAME `claim_token` returns the payload (`claimed: true`)
 *       so an in-flight retry by the same holder is idempotent.
 *     - A concurrent tab/request without the active `claim_token` receives
 *       `status: in_progress`, `claimed: false`, `payload: null`.
 * - If the browser crashes before pushing to `dataLayer` and never acknowledges,
 *   the lease expires after `lease_ttl_seconds`. A subsequent page load then
 *   acquires a new lease (`attempt` incremented, fresh `claim_token`) and
 *   recovers the purchase event instead of losing it permanently.
 * - Once the browser pushes to `dataLayer` and sends `{acknowledge: true, claim_token}`,
 *   the state transitions to `acknowledged` (only if `claim_token` matches the
 *   current active lease). Stale tokens from expired leases are rejected.
 * - Note: Cache state lives in Redis (or the configured cache store). It is NOT
 *   claimed to be a permanent database-backed ledger; if Redis is flushed after
 *   acknowledgment, GA4 natively deduplicates any re-sent `purchase` event by
 *   the stable `transaction_id` (`order.order_number`).
 */
class Ga4PurchasePayloadService
{
    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_LEASED = 'leased';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_INVALID_TOKEN = 'invalid_claim_token';
    public const STATUS_UNAVAILABLE = 'unavailable';

    public function __construct(
        private PaymentCurrencyResolver $currencyResolver,
        private ?GoogleIntegrationLogger $logger = null,
    ) {
        $this->logger ??= new GoogleIntegrationLogger();
    }

    /**
     * Authoritative paid-state check.
     *
     * Reads strictly from the raw persisted `payment_status` attribute without
     * invoking `Order::getPaymentStatusAttribute()` so an order with a NULL,
     * empty, or pending `payment_status` column cannot be inferred as paid from
     * `order.status` ('completed' or 'delivered').
     */
    public function isOrderPaid(Order $order): bool
    {
        $attributes = $order->getAttributes();
        $persistedStatus = array_key_exists('payment_status', $attributes)
            ? $attributes['payment_status']
            : $order->getRawOriginal('payment_status');

        return is_string($persistedStatus)
            && $persistedStatus === Order::PAYMENT_STATUS_SUCCESS;
    }

    /**
     * Build the strictly PII-free GA4 `purchase` ecommerce payload from the
     * persisted Order and its OrderProduct snapshots.
     *
     * Returns null if the order is not authoritatively paid.
     *
     * Financial convention (GA4 standard):
     * - `currency`: authoritative order currency (`orders.currency_code` via PaymentCurrencyResolver).
     * - `value`: `orders.total_price` rounded to the order currency's ISO-4217 exponent
     *   (2dp or 3dp for KWD/BHD/OMR/JOD/TND). In Meem Commerce, `orders.total_price` is
     *   the grand total paid by the customer (net items + tax + shipping + fast_shipping_fee).
     * - `tax`: `orders.product_tax_amount + orders.order_tax_amount` (or `orders.tax_amount`
     *   when present and `order_tax_amount` is absent), in order currency.
     * - `shipping`: `orders.shipping_price + orders.fast_shipping_fee`, in order currency.
     * - `coupon`: `orders.coupon` when non-empty; omitted otherwise.
     * - `items`: each persisted `order_products` row with `item_id` (`product_sku` or
     *   `PRD-{product_id}`), `item_name` (persisted `product_name` or localized name),
     *   optional `item_variant` (`(string) product_variant_id`), `price` (persisted
     *   `product_price` in order currency), and `quantity` (`(int) product_quantity`).
     *
     * @return array{
     *     transaction_id: string,
     *     currency: string,
     *     value: float,
     *     tax: float,
     *     shipping: float,
     *     coupon?: string,
     *     items: array<int, array<string, mixed>>
     * }|null
     */
    public function buildPayload(Order $order): ?array
    {
        if (! $this->isOrderPaid($order)) {
            return null;
        }

        $currency = $this->resolveOrderCurrency($order);
        $totalValue = CurrencyPrecision::roundForCurrency((float) ($order->total_price ?? 0), $currency);
        $taxValue = $this->resolveOrderTax($order, $currency);
        $shippingValue = $this->resolveOrderShipping($order, $currency);

        $payload = [
            'transaction_id' => (string) $order->order_number,
            'currency' => $currency,
            'value' => $totalValue,
            'tax' => $taxValue,
            'shipping' => $shippingValue,
        ];

        $coupon = is_string($order->coupon) ? trim($order->coupon) : '';
        if ($coupon !== '') {
            $payload['coupon'] = $coupon;
        }

        $payload['items'] = $this->buildOrderItems($order, $currency);

        return $payload;
    }

    /**
     * Acquire or recover a lease to deliver the GA4 purchase event for a paid order.
     *
     * Unpaid orders NEVER create or mutate any cache claim state.
     *
     * @return array{
     *     eligible: bool,
     *     claimed: bool,
     *     status: string,
     *     transaction_id: ?string,
     *     claim_token: ?string,
     *     lease_expires_at: ?string,
     *     attempt: int,
     *     payload: ?array<string, mixed>
     * }
     */
    public function claim(Order $order, ?string $presentedClaimToken = null): array
    {
        if (! $this->isOrderPaid($order)) {
            return [
                'eligible' => false,
                'claimed' => false,
                'status' => self::STATUS_UNPAID,
                'transaction_id' => null,
                'claim_token' => null,
                'lease_expires_at' => null,
                'attempt' => 0,
                'payload' => null,
            ];
        }

        try {
            return $this->withOrderLock(
                (int) $order->id,
                function () use ($order, $presentedClaimToken): array {
                    $stateKey = $this->stateCacheKey((int) $order->id);
                    $now = Carbon::now();
                    $existing = Cache::get($stateKey);

                    if (is_array($existing)) {
                        $status = (string) ($existing['status'] ?? '');

                        // 1. Already acknowledged by the browser -> idempotent no-op.
                        if ($status === self::STATUS_ACKNOWLEDGED) {
                            return [
                                'eligible' => true,
                                'claimed' => false,
                                'status' => self::STATUS_ACKNOWLEDGED,
                                'transaction_id' => (string) $order->order_number,
                                'claim_token' => null,
                                'lease_expires_at' => null,
                                'attempt' => (int) ($existing['attempt'] ?? 1),
                                'payload' => null,
                            ];
                        }

                        // 2. Active lease check.
                        if ($status === self::STATUS_LEASED) {
                            $expiresAtTimestamp = (int) ($existing['lease_expires_at_ts'] ?? 0);
                            $activeToken = (string) ($existing['claim_token'] ?? '');

                            if ($expiresAtTimestamp > $now->getTimestamp() && $activeToken !== '') {
                                // Same holder re-presenting its active claim token -> return the leased payload.
                                if (
                                    is_string($presentedClaimToken)
                                    && $presentedClaimToken !== ''
                                    && hash_equals($activeToken, $presentedClaimToken)
                                ) {
                                    return [
                                        'eligible' => true,
                                        'claimed' => true,
                                        'status' => self::STATUS_LEASED,
                                        'transaction_id' => (string) $order->order_number,
                                        'claim_token' => $activeToken,
                                        'lease_expires_at' => (string) ($existing['lease_expires_at'] ?? Carbon::createFromTimestamp($expiresAtTimestamp)->toIso8601String()),
                                        'attempt' => (int) ($existing['attempt'] ?? 1),
                                        'payload' => $this->buildPayload($order),
                                    ];
                                }

                                // Another tab/request without the active claim token -> conflict / in_progress.
                                return [
                                    'eligible' => true,
                                    'claimed' => false,
                                    'status' => self::STATUS_IN_PROGRESS,
                                    'transaction_id' => (string) $order->order_number,
                                    'claim_token' => null,
                                    'lease_expires_at' => (string) ($existing['lease_expires_at'] ?? Carbon::createFromTimestamp($expiresAtTimestamp)->toIso8601String()),
                                    'attempt' => (int) ($existing['attempt'] ?? 1),
                                    'payload' => null,
                                ];
                            }
                        }
                    }

                    // 3. No state or previous lease expired -> issue a new lease.
                    $previousAttempt = is_array($existing) ? (int) ($existing['attempt'] ?? 0) : 0;
                    $attempt = $previousAttempt + 1;
                    $claimToken = bin2hex(random_bytes(24));
                    $leaseTtlSeconds = $this->leaseTtlSeconds();
                    $expiresAt = $now->copy()->addSeconds($leaseTtlSeconds);

                    $newState = [
                        'status' => self::STATUS_LEASED,
                        'claim_token' => $claimToken,
                        'attempt' => $attempt,
                        'leased_at' => $now->toIso8601String(),
                        'lease_expires_at' => $expiresAt->toIso8601String(),
                        'lease_expires_at_ts' => $expiresAt->getTimestamp(),
                    ];

                    $stored = Cache::put($stateKey, $newState, $now->copy()->addDays($this->acknowledgedTtlDays()));
                    if ($stored === false) {
                        $this->logCacheFailure('claim_put_returned_false', (int) $order->id);

                        return $this->failClosedClaimResult($order);
                    }

                    return [
                        'eligible' => true,
                        'claimed' => true,
                        'status' => self::STATUS_LEASED,
                        'transaction_id' => (string) $order->order_number,
                        'claim_token' => $claimToken,
                        'lease_expires_at' => $expiresAt->toIso8601String(),
                        'attempt' => $attempt,
                        'payload' => $this->buildPayload($order),
                    ];
                },
                function () use ($order): array {
                    // Lock is held by a concurrent request. Report the active
                    // lease metadata when available so the documented
                    // `in_progress` shape stays stable for the frontend.
                    $existing = Cache::get($this->stateCacheKey((int) $order->id));
                    $status = is_array($existing) ? (string) ($existing['status'] ?? '') : '';
                    $leaseExpiresAt = is_array($existing) ? ($existing['lease_expires_at'] ?? null) : null;

                    return [
                        'eligible' => true,
                        'claimed' => false,
                        'status' => $status === self::STATUS_ACKNOWLEDGED
                            ? self::STATUS_ACKNOWLEDGED
                            : self::STATUS_IN_PROGRESS,
                        'transaction_id' => (string) $order->order_number,
                        'claim_token' => null,
                        'lease_expires_at' => is_string($leaseExpiresAt) && $leaseExpiresAt !== '' ? $leaseExpiresAt : null,
                        'attempt' => is_array($existing) ? (int) ($existing['attempt'] ?? 0) : 0,
                        'payload' => null,
                    ];
                }
            );
        } catch (\Throwable $exception) {
            $this->logCacheFailure('claim_cache_exception', (int) $order->id, $exception::class);

            return $this->failClosedClaimResult($order);
        }
    }

    /**
     * Acknowledge that the browser pushed the leased GA4 `purchase` payload
     * into `window.dataLayer`.
     *
     * Requires the exact `claim_token` of the currently active lease. An old
     * token from an expired/superseded lease cannot acknowledge a newer lease.
     *
     * @return array{
     *     eligible: bool,
     *     acknowledged: bool,
     *     status: string,
     *     transaction_id: ?string,
     *     attempt: int
     * }
     */
    public function acknowledge(Order $order, string $claimToken): array
    {
        if (! $this->isOrderPaid($order)) {
            return [
                'eligible' => false,
                'acknowledged' => false,
                'status' => self::STATUS_UNPAID,
                'transaction_id' => null,
                'attempt' => 0,
            ];
        }

        $claimToken = trim($claimToken);
        if ($claimToken === '') {
            return [
                'eligible' => true,
                'acknowledged' => false,
                'status' => self::STATUS_INVALID_TOKEN,
                'transaction_id' => (string) $order->order_number,
                'attempt' => 0,
            ];
        }

        try {
            return $this->withOrderLock(
                (int) $order->id,
                function () use ($order, $claimToken): array {
                    $stateKey = $this->stateCacheKey((int) $order->id);
                    $existing = Cache::get($stateKey);

                    if (! is_array($existing)) {
                        return [
                            'eligible' => true,
                            'acknowledged' => false,
                            'status' => self::STATUS_INVALID_TOKEN,
                            'transaction_id' => (string) $order->order_number,
                            'attempt' => 0,
                        ];
                    }

                    $status = (string) ($existing['status'] ?? '');
                    $activeToken = (string) ($existing['claim_token'] ?? '');
                    $attempt = (int) ($existing['attempt'] ?? 1);

                    // Idempotent repeat acknowledgment with the same winning token.
                    if ($status === self::STATUS_ACKNOWLEDGED && $activeToken !== '' && hash_equals($activeToken, $claimToken)) {
                        return [
                            'eligible' => true,
                            'acknowledged' => true,
                            'status' => self::STATUS_ACKNOWLEDGED,
                            'transaction_id' => (string) $order->order_number,
                            'attempt' => $attempt,
                        ];
                    }

                    if ($status !== self::STATUS_LEASED || $activeToken === '' || ! hash_equals($activeToken, $claimToken)) {
                        return [
                            'eligible' => true,
                            'acknowledged' => false,
                            'status' => self::STATUS_INVALID_TOKEN,
                            'transaction_id' => (string) $order->order_number,
                            'attempt' => $attempt,
                        ];
                    }

                    $now = Carbon::now();
                    $acknowledgedState = [
                        'status' => self::STATUS_ACKNOWLEDGED,
                        'claim_token' => $activeToken,
                        'attempt' => $attempt,
                        'acknowledged_at' => $now->toIso8601String(),
                    ];

                    $stored = Cache::put($stateKey, $acknowledgedState, $now->copy()->addDays($this->acknowledgedTtlDays()));
                    if ($stored === false) {
                        $this->logCacheFailure('acknowledge_put_returned_false', (int) $order->id);

                        return $this->failClosedAcknowledgeResult($order, self::STATUS_UNAVAILABLE);
                    }

                    return [
                        'eligible' => true,
                        'acknowledged' => true,
                        'status' => self::STATUS_ACKNOWLEDGED,
                        'transaction_id' => (string) $order->order_number,
                        'attempt' => $attempt,
                    ];
                },
                fn (): array => $this->failClosedAcknowledgeResult($order, self::STATUS_IN_PROGRESS)
            );
        } catch (\Throwable $exception) {
            $this->logCacheFailure('acknowledge_cache_exception', (int) $order->id, $exception::class);

            return $this->failClosedAcknowledgeResult($order, self::STATUS_UNAVAILABLE);
        }
    }

    private function resolveOrderCurrency(Order $order): string
    {
        $persisted = is_string($order->currency_code) ? strtoupper(trim($order->currency_code)) : '';
        if (preg_match('/^[A-Z]{3}$/', $persisted) === 1) {
            return $persisted;
        }

        return $this->currencyResolver->forOrder($order);
    }

    private function resolveOrderTax(Order $order, string $currency): float
    {
        $attributes = $order->getAttributes();

        $productTax = (float) ($attributes['product_tax_amount'] ?? $order->product_tax_amount ?? 0);
        if (array_key_exists('order_tax_amount', $attributes) || $order->order_tax_amount !== null) {
            $orderLevelTax = (float) ($attributes['order_tax_amount'] ?? $order->order_tax_amount ?? 0);
        } else {
            $orderLevelTax = (float) ($attributes['tax_amount'] ?? 0);
        }

        return CurrencyPrecision::roundForCurrency(max(0.0, $productTax + $orderLevelTax), $currency);
    }

    private function resolveOrderShipping(Order $order, string $currency): float
    {
        $shipping = (float) ($order->shipping_price ?? 0);
        $fastFee = (float) ($order->fast_shipping_fee ?? 0);

        return CurrencyPrecision::roundForCurrency(max(0.0, $shipping + $fastFee), $currency);
    }

    /**
     * Build GA4 `items` array strictly from persisted `order_products` rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildOrderItems(Order $order, string $currency): array
    {
        $items = $order->relationLoaded('orderItems')
            ? $order->orderItems
            : $order->orderItems()->with(['product', 'productVariant'])->get();

        $result = [];

        /** @var OrderProduct $line */
        foreach ($items as $line) {
            $sku = is_string($line->product_sku) && trim($line->product_sku) !== ''
                ? trim($line->product_sku)
                : null;

            if ($sku === null && $line->relationLoaded('product') && $line->product && is_string($line->product->sku) && trim($line->product->sku) !== '') {
                $sku = trim($line->product->sku);
            }

            $itemId = $sku ?? ('PRD-' . (string) $line->product_id);
            $itemName = $this->resolvePersistedItemName($line);
            $quantity = max(1, (int) ($line->product_quantity ?? 1));
            $unitPrice = CurrencyPrecision::roundForCurrency((float) ($line->product_price ?? 0), $currency);

            $gaItem = [
                'item_id' => $itemId,
                'item_name' => $itemName,
                'price' => $unitPrice,
                'quantity' => $quantity,
            ];

            if ($line->product_variant_id !== null) {
                $variantSku = null;
                if ($line->relationLoaded('productVariant') && $line->productVariant && is_string($line->productVariant->sku) && trim($line->productVariant->sku) !== '') {
                    $variantSku = trim($line->productVariant->sku);
                }
                $gaItem['item_variant'] = $variantSku ?? (string) $line->product_variant_id;
            }

            $result[] = $gaItem;
        }

        return $result;
    }

    private function resolvePersistedItemName(OrderProduct $line): string
    {
        $rawName = $line->getAttributes()['product_name'] ?? $line->product_name;

        if (is_string($rawName) && trim($rawName) !== '') {
            $trimmed = trim($rawName);
            if (str_starts_with($trimmed, '{')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $locale = app()->getLocale();
                    $localized = $decoded[$locale] ?? $decoded['en'] ?? reset($decoded);
                    if (is_string($localized) && trim($localized) !== '') {
                        return trim($localized);
                    }
                }
            }

            return $trimmed;
        }

        if ($line->relationLoaded('product') && $line->product) {
            $name = $line->product->getTranslation('name', app()->getLocale()) ?: $line->product->name;
            if (is_string($name) && trim($name) !== '') {
                return trim($name);
            }
        }

        return 'Product #' . (string) $line->product_id;
    }

    /**
     * Execute a closure under a per-order cache lock when supported by the cache store.
     *
     * If the lock is actively held by a concurrent request (`$lock->get() === false`),
     * executes `$onLockContended` (fail-closed) rather than running `$callback` unlocked.
     *
     * @template T
     * @param  callable(): T  $callback
     * @param  callable(): T  $onLockContended
     * @return T
     */
    private function withOrderLock(int $orderId, callable $callback, callable $onLockContended): mixed
    {
        $lockKey = $this->lockCacheKey($orderId);
        $lockSeconds = max(3, (int) config('google.ga4.purchase_claim.lock_seconds', 5));

        try {
            $lock = Cache::lock($lockKey, $lockSeconds);
        } catch (\BadMethodCallException) {
            return $callback();
        }

        if ($lock->get()) {
            try {
                return $callback();
            } finally {
                try {
                    $lock->release();
                } catch (\Throwable) {
                    // Best-effort lock release; lock has a short TTL fallback.
                }
            }
        }

        // Lock contended by a concurrent request: fail closed via caller handler.
        return $onLockContended();
    }

    /**
     * @return array{
     *     eligible: bool,
     *     claimed: bool,
     *     status: string,
     *     transaction_id: ?string,
     *     claim_token: ?string,
     *     lease_expires_at: ?string,
     *     attempt: int,
     *     payload: null
     * }
     */
    private function failClosedClaimResult(Order $order): array
    {
        return [
            'eligible' => true,
            'claimed' => false,
            'status' => self::STATUS_UNAVAILABLE,
            'transaction_id' => (string) $order->order_number,
            'claim_token' => null,
            'lease_expires_at' => null,
            'attempt' => 0,
            'payload' => null,
        ];
    }

    /**
     * @return array{
     *     eligible: bool,
     *     acknowledged: bool,
     *     status: string,
     *     transaction_id: ?string,
     *     attempt: int
     * }
     */
    private function failClosedAcknowledgeResult(Order $order, string $status): array
    {
        return [
            'eligible' => true,
            'acknowledged' => false,
            'status' => $status,
            'transaction_id' => (string) $order->order_number,
            'attempt' => 0,
        ];
    }

    private function logCacheFailure(string $operation, int $orderId, ?string $exceptionClass = null): void
    {
        // Map to the logger's allowlisted fields; unknown keys are dropped.
        $this->logger?->record([
            'service' => 'ga4',
            'operation' => $operation,
            'status' => 'failed',
            'error_code' => 'ERR_CACHE_FAILURE',
            'sanitized_message' => ($exceptionClass ?? 'Cache store operation failed')
                . ' for order ' . $orderId,
        ]);
    }

    public function stateCacheKey(int $orderId): string
    {
        return 'google:ga4:purchase_delivery:' . $orderId;
    }

    private function lockCacheKey(int $orderId): string
    {
        return 'google:ga4:purchase_lock:' . $orderId;
    }

    private function leaseTtlSeconds(): int
    {
        return max(10, (int) config('google.ga4.purchase_claim.lease_ttl_seconds', 60));
    }

    private function acknowledgedTtlDays(): int
    {
        return max(1, (int) config('google.ga4.purchase_claim.acknowledged_ttl_days', 90));
    }
}

