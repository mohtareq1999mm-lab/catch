<?php

declare(strict_types=1);

namespace App\Services\Google;

use App\Models\OrderAnalytics;
use App\Services\Payment\CurrencyPrecision;
use App\Services\Payment\PaymentCurrencyResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Marvel\Database\Models\Order;
use Throwable;

/**
 * Server-side Google Analytics 4 Measurement Protocol event dispatcher.
 *
 * Dispatches authoritative `purchase` and `refund` events directly to Google Analytics 4
 * using the official Web Stream Measurement Protocol endpoint (`/mp/collect`).
 *
 * Guarantees:
 * - Fail-closed environment validation via GoogleEnvironmentGuard.
 * - Authoritative paid-state verification (isOrderPaid) before Purchase dispatch.
 * - Strict single-dispatch idempotency via `order_analytics.purchase_dispatched_at`.
 * - PII-free payload construction (financial & SKU snapshots only; zero customer personal data).
 * - Non-blocking: failures, timeouts, and network issues never roll back payments or transactions.
 * - Diagnostic audit logging through GoogleIntegrationLogger (redacted, no secrets or PII).
 */
class Ga4MeasurementProtocolService
{
    public function __construct(
        private GoogleEnvironmentGuard $guard,
        private Ga4PurchasePayloadService $purchasePayloadService,
        private PaymentCurrencyResolver $currencyResolver,
        private ?GoogleIntegrationLogger $logger = null,
    ) {
        $this->logger ??= new GoogleIntegrationLogger();
    }

    /**
     * Dispatch an authoritative server-side `purchase` event to GA4.
     *
     * @return array{status: string, dispatched: bool, response_code: ?int, error: ?string}
     */
    public function sendPurchase(Order $order): array
    {
        // 1. Authoritative paid-state verification
        if (! $this->purchasePayloadService->isOrderPaid($order)) {
            $this->logger?->record([
                'service' => 'ga4_mp',
                'operation' => 'send_purchase',
                'status' => 'blocked',
                'error_code' => 'ERR_ORDER_NOT_PAID',
                'sanitized_message' => 'Order is not authoritatively paid for Measurement Protocol dispatch.',
            ]);

            return [
                'status' => 'unpaid',
                'dispatched' => false,
                'response_code' => null,
                'error' => 'Order is not authoritatively paid',
            ];
        }

        // 2. Fail-closed configuration resolution
        $config = $this->guard->resolveGa4MeasurementProtocolConfig();
        if (! $config['enabled'] || $config['measurement_id'] === null || $config['api_secret'] === null) {
            return [
                'status' => 'disabled',
                'dispatched' => false,
                'response_code' => null,
                'error' => 'GA4 Measurement Protocol is disabled or misconfigured',
            ];
        }

        // 3. Serialize dispatch per order, then decide/inspect state in a short
        //    transaction. The external HTTP call deliberately runs OUTSIDE any
        //    database transaction so locks are never held across network I/O.
        try {
            return $this->withDispatchLock('purchase', (int) $order->id, function () use ($order, $config): array {
                $decision = DB::transaction(function () use ($order): array {
                    $record = OrderAnalytics::query()
                        ->where('order_id', $order->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $record) {
                        $record = new OrderAnalytics(['order_id' => $order->id]);
                        $record->save();
                        $record = OrderAnalytics::query()->whereKey($record->getKey())->lockForUpdate()->first();
                    }

                    if ($record->isPurchaseDispatched()) {
                        return [
                            'state' => 'already_dispatched',
                            'record_id' => (int) $record->id,
                            'response_code' => $record->purchase_response_status,
                        ];
                    }

                    // 4. Resolve client_id (client-provided or deterministic fallback)
                    $clientId = $this->resolveClientId($record, $order);

                    // 5. Construct PII-free purchase payload
                    $rawPayload = $this->purchasePayloadService->buildPayload($order);
                    if (! $rawPayload) {
                        return [
                            'state' => 'payload_generation_failed',
                            'record_id' => (int) $record->id,
                            'response_code' => null,
                        ];
                    }

                    $eventParams = $rawPayload;
                    if (! empty($record->session_id)) {
                        $eventParams['session_id'] = (string) $record->session_id;
                    }

                    $requestBody = [
                        'client_id' => $clientId,
                        'events' => [
                            [
                                'name' => 'purchase',
                                'params' => $eventParams,
                            ],
                        ],
                    ];

                    if (! empty($record->consent) && is_array($record->consent)) {
                        $requestBody['consent'] = $this->formatConsent($record->consent);
                    }

                    return [
                        'state' => 'ready',
                        'record_id' => (int) $record->id,
                        'response_code' => null,
                        'request_body' => $requestBody,
                    ];
                });

                if ($decision['state'] === 'already_dispatched') {
                    $this->logger?->record([
                        'service' => 'ga4_mp',
                        'operation' => 'send_purchase',
                        'status' => 'blocked',
                        'error_code' => 'ERR_ALREADY_DISPATCHED',
                        'sanitized_message' => 'Purchase event was already dispatched for this order.',
                    ]);

                    return [
                        'status' => 'already_dispatched',
                        'dispatched' => false,
                        'response_code' => $decision['response_code'],
                        'error' => null,
                    ];
                }

                if ($decision['state'] !== 'ready') {
                    return [
                        'status' => 'payload_generation_failed',
                        'dispatched' => false,
                        'response_code' => null,
                        'error' => 'Could not construct purchase payload',
                    ];
                }

                // 6. Dispatch HTTP POST to GA4 Measurement Protocol (no DB transaction held)
                $response = Http::timeout($config['timeout_seconds'])
                    ->retry($config['retry_attempts'], 100, throw: false)
                    ->post($this->buildTargetUrl($config), $decision['request_body']);

                $statusCode = $response->status();
                $successful = $response->successful();
                $responseBody = $this->sanitizeResponseBody($response->body());

                // 7. Persist the outcome. Only a successful delivery is marked as
                //    dispatched; failed attempts stay retryable so events are not lost.
                DB::transaction(function () use ($decision, $statusCode, $responseBody, $successful): void {
                    $record = OrderAnalytics::query()->whereKey($decision['record_id'])->lockForUpdate()->first();
                    if (! $record) {
                        return;
                    }

                    $record->purchase_response_status = $statusCode;
                    $record->purchase_response_body = $responseBody;
                    if ($successful && ! $record->isPurchaseDispatched()) {
                        $record->purchase_dispatched_at = now();
                    }
                    $record->save();
                });

                $this->logger?->record([
                    'service' => 'ga4_mp',
                    'operation' => 'send_purchase',
                    'status' => $successful ? 'success' : 'failed',
                    'http_status' => $statusCode,
                    'error_code' => $successful ? null : 'ERR_HTTP_REJECTED',
                    'sanitized_message' => $successful
                        ? 'GA4 Measurement Protocol purchase event dispatched.'
                        : 'GA4 Measurement Protocol rejected the purchase event.',
                ]);

                return [
                    'status' => $successful ? 'dispatched' : 'failed',
                    'dispatched' => $successful,
                    'response_code' => $statusCode,
                    'error' => $successful ? null : 'GA4 Measurement Protocol returned HTTP ' . $statusCode,
                ];
            });
        } catch (Throwable $e) {
            $this->logger?->record([
                'service' => 'ga4_mp',
                'operation' => 'send_purchase',
                'status' => 'failed',
                'error_code' => 'ERR_HTTP_DISPATCH_EXCEPTION',
                'sanitized_message' => 'GA4 Measurement Protocol purchase exception: ' . $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'dispatched' => false,
                'response_code' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Dispatch an authoritative server-side `refund` event to GA4.
     *
     * @return array{status: string, dispatched: bool, response_code: ?int, error: ?string}
     */
    public function sendRefund(
        Order $order,
        float $amount,
        ?string $refundEventId = null,
    ): array {
        $refundEventId = is_string($refundEventId) && trim($refundEventId) !== ''
            ? trim($refundEventId)
            : null;

        $config = $this->guard->resolveGa4MeasurementProtocolConfig();
        if (! $config['enabled'] || $config['measurement_id'] === null || $config['api_secret'] === null) {
            return [
                'status' => 'disabled',
                'dispatched' => false,
                'response_code' => null,
                'error' => 'GA4 Measurement Protocol is disabled or misconfigured',
            ];
        }

        try {
            return $this->withDispatchLock('refund', (int) $order->id, function () use ($order, $amount, $config, $refundEventId): array {
                $decision = DB::transaction(function () use ($order, $amount, $refundEventId): array {
                    $record = OrderAnalytics::query()
                        ->where('order_id', $order->id)
                        ->lockForUpdate()
                        ->first();

                    if (! $record) {
                        $record = new OrderAnalytics(['order_id' => $order->id]);
                        $record->save();
                        $record = OrderAnalytics::query()->whereKey($record->getKey())->lockForUpdate()->first();
                    }

                    if ($refundEventId !== null && $record->hasRefundDispatched($refundEventId)) {
                        return [
                            'state' => 'already_dispatched',
                            'record_id' => (int) $record->id,
                            'response_code' => $record->refund_response_status,
                        ];
                    }

                    $clientId = $this->resolveClientId($record, $order);
                    $currency = $this->currencyResolver->forOrder($order);
                    $roundedAmount = CurrencyPrecision::roundForCurrency($amount, $currency);

                    $eventParams = [
                        'transaction_id' => (string) $order->order_number,
                        'currency' => $currency,
                        'value' => $roundedAmount,
                    ];

                    if (! empty($record->session_id)) {
                        $eventParams['session_id'] = (string) $record->session_id;
                    }

                    $requestBody = [
                        'client_id' => $clientId,
                        'events' => [
                            [
                                'name' => 'refund',
                                'params' => $eventParams,
                            ],
                        ],
                    ];

                    if (! empty($record->consent) && is_array($record->consent)) {
                        $requestBody['consent'] = $this->formatConsent($record->consent);
                    }

                    return [
                        'state' => 'ready',
                        'record_id' => (int) $record->id,
                        'response_code' => null,
                        'request_body' => $requestBody,
                    ];
                });

                if ($decision['state'] === 'already_dispatched') {
                    $this->logger?->record([
                        'service' => 'ga4_mp',
                        'operation' => 'send_refund',
                        'status' => 'blocked',
                        'error_code' => 'ERR_ALREADY_DISPATCHED',
                        'sanitized_message' => 'Refund event was already dispatched for this refund.',
                    ]);

                    return [
                        'status' => 'already_dispatched',
                        'dispatched' => false,
                        'response_code' => $decision['response_code'],
                        'error' => null,
                    ];
                }

                // Dispatch HTTP POST to GA4 Measurement Protocol (no DB transaction held).
                $response = Http::timeout($config['timeout_seconds'])
                    ->retry($config['retry_attempts'], 100, throw: false)
                    ->post($this->buildTargetUrl($config), $decision['request_body']);

                $statusCode = $response->status();
                $successful = $response->successful();
                $responseBody = $this->sanitizeResponseBody($response->body());

                DB::transaction(function () use ($decision, $refundEventId, $statusCode, $responseBody, $successful): void {
                    $record = OrderAnalytics::query()->whereKey($decision['record_id'])->lockForUpdate()->first();
                    if (! $record) {
                        return;
                    }

                    $record->refund_response_status = $statusCode;
                    $record->refund_response_body = $responseBody;

                    if ($successful) {
                        $record->refund_dispatched_at = now();

                        if ($refundEventId !== null) {
                            $dispatchedIds = $record->refund_dispatched_ids ?? [];
                            if (! in_array($refundEventId, $dispatchedIds, true)) {
                                $dispatchedIds[] = $refundEventId;
                            }
                            // Bound the ledger defensively; orders have few refunds.
                            $record->refund_dispatched_ids = array_slice(array_values($dispatchedIds), -100);
                        }
                    }

                    $record->save();
                });

                $this->logger?->record([
                    'service' => 'ga4_mp',
                    'operation' => 'send_refund',
                    'status' => $successful ? 'success' : 'failed',
                    'http_status' => $statusCode,
                    'error_code' => $successful ? null : 'ERR_HTTP_REJECTED',
                    'sanitized_message' => $successful
                        ? 'GA4 Measurement Protocol refund event dispatched.'
                        : 'GA4 Measurement Protocol rejected the refund event.',
                ]);

                return [
                    'status' => $successful ? 'dispatched' : 'failed',
                    'dispatched' => $successful,
                    'response_code' => $statusCode,
                    'error' => $successful ? null : 'GA4 Measurement Protocol returned HTTP ' . $statusCode,
                ];
            });
        } catch (Throwable $e) {
            $this->logger?->record([
                'service' => 'ga4_mp',
                'operation' => 'send_refund',
                'status' => 'failed',
                'error_code' => 'ERR_HTTP_DISPATCH_EXCEPTION',
                'sanitized_message' => 'GA4 Measurement Protocol refund exception: ' . $e->getMessage(),
            ]);

            return [
                'status' => 'failed',
                'dispatched' => false,
                'response_code' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Persist only a bounded, redacted diagnostic excerpt of the upstream body.
     */
    private function sanitizeResponseBody(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        $clean = $this->logger?->sanitizeMessage(substr($body, 0, 1000));

        return $clean !== null ? substr($clean, 0, 1000) : null;
    }

    /**
     * Serialize a Measurement Protocol dispatch per order.
     *
     * Returns an `in_progress` result instead of blocking when another worker
     * already owns the dispatch, so concurrent callbacks never double-send.
     *
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function withDispatchLock(string $scope, int $orderId, callable $callback): array
    {
        $lockKey = 'google:ga4:dispatch:' . $scope . ':' . $orderId;

        // The lock must outlive the worst-case HTTP budget, otherwise it can
        // expire mid-flight and reopen the duplicate-send window.
        $timeoutSeconds = max(1, (int) config('google.ga4.measurement_protocol.timeout_seconds', 5));
        $retryAttempts = max(1, (int) config('google.ga4.measurement_protocol.retry_attempts', 3));
        $httpBudget = ($timeoutSeconds * $retryAttempts) + 10;
        $configuredLock = max(5, (int) config('google.ga4.measurement_protocol.dispatch_lock_seconds', 30));
        $lockSeconds = max($configuredLock, $httpBudget);

        try {
            $lock = Cache::lock($lockKey, $lockSeconds);
        } catch (\BadMethodCallException) {
            // Cache store without lock support: fall back to the transactional guard.
            return $callback();
        }

        if (! $lock->get()) {
            $this->logger?->record([
                'service' => 'ga4_mp',
                'operation' => 'send_' . $scope,
                'status' => 'blocked',
                'error_code' => 'ERR_DISPATCH_IN_PROGRESS',
                'sanitized_message' => 'Another dispatch attempt is already in progress for this order.',
            ]);

            return [
                'status' => 'in_progress',
                'dispatched' => false,
                'response_code' => null,
                'error' => 'Dispatch already in progress',
            ];
        }

        try {
            return $callback();
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
                // Best-effort release; the lock has a short TTL fallback.
            }
        }
    }

    /**
     * Resolve a valid client_id from order analytics snapshot or a deterministic non-random fallback.
     */
    public function resolveClientId(?OrderAnalytics $analytics, Order $order): string
    {
        $candidate = $analytics?->client_id ? trim($analytics->client_id) : '';

        if ($candidate !== '' && preg_match('/^[A-Za-z0-9_\-\.]+$/', $candidate) === 1) {
            return $candidate;
        }

        // Deterministic pseudo-anonymous fallback based on immutable order identity
        // (Ensures the same order always yields the same client_id across retries,
        // without using random values or exposing user PII).
        $prefix = (string) config('google.ga4.measurement_protocol.fallback_client_id_prefix', 'meem_anon_');
        $hash = hash('sha256', 'meem_order_' . $order->id . '_' . $order->order_number);

        return $prefix . substr($hash, 0, 24);
    }

    /**
     * Build the query-authenticated Measurement Protocol endpoint URL.
     *
     * @param array{endpoint: string, debug_endpoint: string, measurement_id: string, api_secret: string, debug_mode: bool} $config
     */
    private function buildTargetUrl(array $config): string
    {
        $base = $config['debug_mode'] ? $config['debug_endpoint'] : $config['endpoint'];

        return $base . '?' . http_build_query([
            'measurement_id' => $config['measurement_id'],
            'api_secret' => $config['api_secret'],
        ]);
    }

    /**
     * Normalize consent array for GA4 Measurement Protocol.
     *
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    private function formatConsent(array $raw): array
    {
        $formatted = [];

        if (isset($raw['ad_user_data']) && is_string($raw['ad_user_data'])) {
            $formatted['ad_user_data'] = strtoupper(trim($raw['ad_user_data'])) === 'GRANTED' ? 'GRANTED' : 'DENIED';
        }

        if (isset($raw['ad_personalization']) && is_string($raw['ad_personalization'])) {
            $formatted['ad_personalization'] = strtoupper(trim($raw['ad_personalization'])) === 'GRANTED' ? 'GRANTED' : 'DENIED';
        }

        return $formatted;
    }
}
