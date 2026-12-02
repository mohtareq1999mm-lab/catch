<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use App\Events\PaymentSucceeded;
use App\Events\Refund\RefundProcessed;
use App\Listeners\Google\SendGa4PurchaseOnPaymentSucceeded;
use App\Listeners\Google\SendGa4RefundOnRefundProcessed;
use App\Models\OrderAnalytics;
use App\Services\Google\Ga4MeasurementProtocolService;
use App\Services\Google\GoogleEnvironmentGuard;
use App\Services\Google\GoogleIntegrationLogger;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mockery;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\Refund;
use Marvel\Database\Models\User;
use Tests\Feature\Guest\GuestCheckoutTestCase;

class Ga4MeasurementProtocolTest extends GuestCheckoutTestCase
{
    private const DEV_MEASUREMENT_ID = 'G-DEV123456';
    private const DEV_API_SECRET = 'dev_api_secret_sample_token';
    private const TEST_CLIENT_ID = '1234567890.1716382910';
    private const TEST_SESSION_ID = '1716382910';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'google.enabled' => true,
            'google.expected_environment' => 'testing',
            'google.ga4.enabled' => true,
            'google.ga4.measurement_id' => self::DEV_MEASUREMENT_ID,
            'google.ga4.debug_mode' => false,
            'google.ga4.development_allowed_ids' => [self::DEV_MEASUREMENT_ID],
            'google.ga4.production_allowed_ids' => ['G-PRD999999'],
            'google.ga4.measurement_protocol.enabled' => true,
            'google.ga4.measurement_protocol.api_secret' => self::DEV_API_SECRET,
            'google.ga4.measurement_protocol.endpoint' => 'https://www.google-analytics.com/mp/collect',
            'google.ga4.measurement_protocol.debug_endpoint' => 'https://www.google-analytics.com/debug/mp/collect',
            'google.ga4.measurement_protocol.timeout_seconds' => 5,
            'google.ga4.measurement_protocol.retry_attempts' => 1,
        ]);
    }

    private function createPaidOrder(array $overrides = []): Order
    {
        $user = User::create([
            'name' => 'Confidential Customer',
            'email' => 'customer.' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $order = Order::create(array_merge([
            'user_id' => $user->id,
            'governorate_id' => $this->governorate->id,
            'name' => 'Confidential Customer',
            'user_phone' => '+96555443322',
            'user_email' => $user->email,
            'address' => ['street' => '99 Private Ave', 'city' => 'Kuwait City'],
            'notes' => 'Ring confidential bell',
            'fulfillment_type' => 'delivery',
            'payment_method' => 'online',
            'payment_gateway' => 'myfatoorah',
            'shipping_type' => 'local',
            'price' => 30.000,
            'shipping_price' => 2.500,
            'fast_shipping_fee' => 0.000,
            'total_price' => 32.500,
            'currency_code' => 'KWD',
            'base_currency_code' => 'KWD',
            'catalog_currency_code' => 'KWD',
            'status' => Order::ORDER_STATUS_PROCESSING,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
            'paid_at' => now(),
        ], $overrides));

        $order->orderItems()->create([
            'product_id' => $this->product->id,
            'product_name' => 'Organic Kuwaiti Sidr Honey',
            'product_sku' => 'HONEY-SIDR-01',
            'product_quantity' => 2,
            'product_price' => 15.000,
            'product_total_price' => 30.000,
        ]);

        return $order->fresh(['orderItems.product']);
    }

    /** 1. Valid confirmed Purchase */
    public function test_valid_confirmed_purchase_dispatches_measurement_protocol(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $analytics = OrderAnalytics::create([
            'order_id' => $order->id,
            'client_id' => self::TEST_CLIENT_ID,
            'session_id' => self::TEST_SESSION_ID,
            'consent' => ['ad_user_data' => 'GRANTED', 'ad_personalization' => 'GRANTED'],
        ]);

        $service = app(Ga4MeasurementProtocolService::class);
        $result = $service->sendPurchase($order);

        $this->assertTrue($result['dispatched']);
        $this->assertSame(204, $result['response_code']);
        $this->assertNotNull($analytics->fresh()->purchase_dispatched_at);

        Http::assertSent(function (Request $request) use ($order) {
            $data = $request->data();
            $event = $data['events'][0] ?? [];

            return str_contains($request->url(), 'measurement_id=' . self::DEV_MEASUREMENT_ID)
                && str_contains($request->url(), 'api_secret=' . self::DEV_API_SECRET)
                && $data['client_id'] === self::TEST_CLIENT_ID
                && ($event['name'] ?? null) === 'purchase'
                && ($event['params']['transaction_id'] ?? null) === (string) $order->order_number
                && ($event['params']['currency'] ?? null) === 'KWD'
                && ($event['params']['value'] ?? null) === 32.500
                && ($event['params']['session_id'] ?? null) === self::TEST_SESSION_ID;
        });
    }

    /** 2. Failed payment is blocked from dispatch */
    public function test_failed_payment_never_dispatches_purchase(): void
    {
        Http::fake();

        $order = $this->createPaidOrder([
            'status' => Order::ORDER_STATUS_CANCELLED,
            'payment_status' => Order::PAYMENT_STATUS_FAILED,
        ]);

        $service = app(Ga4MeasurementProtocolService::class);
        $result = $service->sendPurchase($order);

        $this->assertFalse($result['dispatched']);
        $this->assertSame('unpaid', $result['status']);
        Http::assertNothingSent();
    }

    /** 3. Duplicate payment webhook / callback idempotency */
    public function test_duplicate_webhook_does_not_re_dispatch_purchase(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $analytics = OrderAnalytics::create([
            'order_id' => $order->id,
            'client_id' => self::TEST_CLIENT_ID,
        ]);

        $service = app(Ga4MeasurementProtocolService::class);

        // First dispatch succeeds
        $res1 = $service->sendPurchase($order);
        $this->assertTrue($res1['dispatched']);

        // Second duplicate dispatch is blocked by atomic purchase_dispatched_at timestamp
        $res2 = $service->sendPurchase($order);
        $this->assertFalse($res2['dispatched']);
        $this->assertSame('already_dispatched', $res2['status']);

        Http::assertSentCount(1);
    }

    /** 4. Duplicate event dispatch is blocked */
    public function test_duplicate_event_listener_execution_is_idempotent(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $listener = app(SendGa4PurchaseOnPaymentSucceeded::class);

        $event = new PaymentSucceeded($order);
        $listener->handle($event);
        $listener->handle($event);

        Http::assertSentCount(1);
    }

    /** 5. Google HTTP failure is handled gracefully without throwing */
    public function test_google_http_failure_handled_gracefully(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('Bad Request', 400),
        ]);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        $result = $service->sendPurchase($order);

        // A rejected delivery must stay retryable: it is recorded but not marked dispatched.
        $this->assertFalse($result['dispatched']);
        $this->assertSame('failed', $result['status']);
        $this->assertSame(400, $result['response_code']);
        $this->assertNull(OrderAnalytics::query()->where('order_id', $order->id)->first()?->purchase_dispatched_at);
        $this->assertSame(400, OrderAnalytics::query()->where('order_id', $order->id)->first()?->purchase_response_status);
    }

    /** 5b. A failed dispatch can be retried and then succeed exactly once */
    public function test_failed_dispatch_is_retried_and_then_marked_dispatched(): void
    {
        Http::fakeSequence('https://www.google-analytics.com/mp/collect*')
            ->push('Bad Request', 400)
            ->push('', 204);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        $first = $service->sendPurchase($order);
        $this->assertFalse($first['dispatched']);
        $this->assertNull(OrderAnalytics::query()->where('order_id', $order->id)->first()?->purchase_dispatched_at);

        $second = $service->sendPurchase($order);
        $this->assertTrue($second['dispatched']);
        $this->assertNotNull(OrderAnalytics::query()->where('order_id', $order->id)->first()?->purchase_dispatched_at);

        $third = $service->sendPurchase($order);
        $this->assertFalse($third['dispatched']);
        $this->assertSame('already_dispatched', $third['status']);

        Http::assertSentCount(2);
    }

    /** 6. Queue retry / exception safety */
    public function test_queue_listener_catches_network_exceptions_safely(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => function () {
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out');
            },
        ]);

        $order = $this->createPaidOrder();
        $listener = app(SendGa4PurchaseOnPaymentSucceeded::class);

        // Does not bubble unhandled exception
        $listener->handle(new PaymentSucceeded($order));
        $this->assertTrue(true);
    }

    /** 7. Missing client_id falls back deterministically without generating random IDs */
    public function test_missing_client_id_falls_back_deterministically(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        // Analytics row has NO client_id
        $analytics = OrderAnalytics::create([
            'order_id' => $order->id,
            'client_id' => null,
        ]);

        $result = $service->sendPurchase($order);
        $this->assertTrue($result['dispatched']);

        $expectedFallback = $service->resolveClientId($analytics, $order);
        $this->assertStringStartsWith('meem_anon_', $expectedFallback);

        Http::assertSent(function (Request $request) use ($expectedFallback) {
            return $request->data()['client_id'] === $expectedFallback;
        });
    }

    /** 8. Missing API Secret fails closed */
    public function test_missing_api_secret_fails_closed(): void
    {
        Http::fake();
        config(['google.ga4.measurement_protocol.api_secret' => null]);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        $result = $service->sendPurchase($order);

        $this->assertFalse($result['dispatched']);
        $this->assertSame('disabled', $result['status']);
        Http::assertNothingSent();
    }

    /** 9. Invalid environment ID fails closed */
    public function test_invalid_measurement_id_fails_closed(): void
    {
        Http::fake();
        config(['google.ga4.measurement_id' => 'INVALID_FORMAT']);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        $result = $service->sendPurchase($order);

        $this->assertFalse($result['dispatched']);
        $this->assertSame('disabled', $result['status']);
        Http::assertNothingSent();
    }

    /** 10. Production/non-production isolation */
    public function test_production_id_rejected_in_development_tier(): void
    {
        Http::fake();
        // G-PRD999999 is in production allowlist; in testing tier it must fail closed
        config(['google.ga4.measurement_id' => 'G-PRD999999']);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        $result = $service->sendPurchase($order);

        $this->assertFalse($result['dispatched']);
        $this->assertSame('disabled', $result['status']);
        Http::assertNothingSent();
    }

    /** 11. Analytics disabled fails closed */
    public function test_analytics_disabled_fails_closed(): void
    {
        Http::fake();
        config(['google.ga4.measurement_protocol.enabled' => false]);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);

        $result = $service->sendPurchase($order);

        $this->assertFalse($result['dispatched']);
        $this->assertSame('disabled', $result['status']);
        Http::assertNothingSent();
    }

    /** 12. Consent denied is formatted and transmitted accurately */
    public function test_consent_denied_is_formatted_accurately(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        OrderAnalytics::create([
            'order_id' => $order->id,
            'client_id' => self::TEST_CLIENT_ID,
            'consent' => [
                'ad_user_data' => 'DENIED',
                'ad_personalization' => 'denied',
            ],
        ]);

        $service = app(Ga4MeasurementProtocolService::class);
        $service->sendPurchase($order);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return isset($data['consent'])
                && $data['consent']['ad_user_data'] === 'DENIED'
                && $data['consent']['ad_personalization'] === 'DENIED';
        });
    }

    /** 13. Correct currency and amount with KWD 3-decimal precision */
    public function test_correct_currency_and_precision(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder([
            'total_price' => 14.550,
            'currency_code' => 'KWD',
        ]);
        $service = app(Ga4MeasurementProtocolService::class);
        $service->sendPurchase($order);

        Http::assertSent(function (Request $request) {
            $event = $request->data()['events'][0]['params'];

            return $event['currency'] === 'KWD'
                && $event['value'] === 14.550;
        });
    }

    /** 14. Correct transaction_id matching order_number */
    public function test_correct_transaction_id(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $service = app(Ga4MeasurementProtocolService::class);
        $service->sendPurchase($order);

        Http::assertSent(function (Request $request) use ($order) {
            $event = $request->data()['events'][0]['params'];

            return $event['transaction_id'] === (string) $order->order_number;
        });
    }

    /** 15. Zero PII in outgoing payload */
    public function test_outgoing_payload_contains_zero_pii(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder([
            'name' => 'John Customer Doe',
            'user_phone' => '+96598765432',
            'user_email' => 'john.doe@secretcompany.test',
            'address' => ['street' => '123 Classified Boulevard', 'building' => 'Penthouse 4'],
            'notes' => 'Leave at door code 1234',
        ]);

        $service = app(Ga4MeasurementProtocolService::class);
        $service->sendPurchase($order);

        Http::assertSent(function (Request $request) {
            $rawJson = json_encode($request->data());

            $piiStrings = [
                'John Customer Doe',
                '+96598765432',
                'john.doe@secretcompany.test',
                '123 Classified Boulevard',
                'Penthouse 4',
                'Leave at door code 1234',
            ];

            foreach ($piiStrings as $pii) {
                if (str_contains($rawJson, $pii)) {
                    return false;
                }
            }

            return true;
        });
    }

    /** Refund event verification */
    public function test_refund_processed_dispatches_measurement_protocol(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $refund = new Refund([
            'order_id' => $order->id,
            'amount' => 15.000,
            'status' => 'approved',
        ]);
        $refund->id = 888;

        $listener = app(SendGa4RefundOnRefundProcessed::class);
        $event = new RefundProcessed($refund, $order, 'partial');

        $listener->handle($event);

        Http::assertSent(function (Request $request) use ($order) {
            $data = $request->data();
            $event = $data['events'][0] ?? [];

            return ($event['name'] ?? null) === 'refund'
                && ($event['params']['transaction_id'] ?? null) === (string) $order->order_number
                && ($event['params']['currency'] ?? null) === 'KWD'
                && ($event['params']['value'] ?? null) === 15.000;
        });
    }

    /** Refund dispatch is idempotent per refund ID (no double counting) */
    public function test_refund_listener_does_not_double_dispatch_the_same_refund(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $refund = new Refund([
            'order_id' => $order->id,
            'amount' => 7.500,
            'status' => 'approved',
        ]);
        $refund->id = 991;

        $listener = app(SendGa4RefundOnRefundProcessed::class);
        $event = new RefundProcessed($refund, $order, 'partial');

        $listener->handle($event);
        $listener->handle($event);

        Http::assertSentCount(1);

        $analytics = OrderAnalytics::query()->where('order_id', $order->id)->first();
        $this->assertNotNull($analytics?->refund_dispatched_at);
        $this->assertSame(['991'], $analytics?->refund_dispatched_ids);
    }

    /** Multiple distinct partial refunds each dispatch exactly once */
    public function test_distinct_refunds_are_dispatched_independently(): void
    {
        Http::fake([
            'https://www.google-analytics.com/mp/collect*' => Http::response('', 204),
        ]);

        $order = $this->createPaidOrder();
        $listener = app(SendGa4RefundOnRefundProcessed::class);

        foreach ([1001, 1002] as $refundId) {
            $refund = new Refund([
                'order_id' => $order->id,
                'amount' => 5.000,
                'status' => 'approved',
            ]);
            $refund->id = $refundId;

            $listener->handle(new RefundProcessed($refund, $order, 'partial'));
        }

        Http::assertSentCount(2);

        $analytics = OrderAnalytics::query()->where('order_id', $order->id)->first();
        $this->assertSame(['1001', '1002'], $analytics?->refund_dispatched_ids);
    }

    /** A contended purchase dispatch releases the queue job instead of dropping the event */
    public function test_purchase_listener_releases_job_when_dispatch_is_in_progress(): void
    {
        $order = $this->createPaidOrder();

        $service = Mockery::mock(Ga4MeasurementProtocolService::class);
        $service->shouldReceive('sendPurchase')
            ->once()
            ->with($order)
            ->andReturn([
                'status' => 'in_progress',
                'dispatched' => false,
                'response_code' => null,
                'error' => 'Dispatch already in progress',
            ]);

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('release')->once()->with(30);

        $listener = new SendGa4PurchaseOnPaymentSucceeded($service, app(GoogleIntegrationLogger::class));
        $listener->setJob($job);
        $listener->handle(new PaymentSucceeded($order));
    }

    /** A contended refund dispatch releases the queue job instead of dropping the event */
    public function test_refund_listener_releases_job_when_dispatch_is_in_progress(): void
    {
        $order = $this->createPaidOrder();
        $refund = new Refund([
            'order_id' => $order->id,
            'amount' => 12.500,
            'status' => 'approved',
        ]);
        $refund->id = 4242;

        $service = Mockery::mock(Ga4MeasurementProtocolService::class);
        $service->shouldReceive('sendRefund')
            ->once()
            ->with($order, 12.5, '4242')
            ->andReturn([
                'status' => 'in_progress',
                'dispatched' => false,
                'response_code' => null,
                'error' => 'Dispatch already in progress',
            ]);

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('release')->once()->with(30);

        $listener = new SendGa4RefundOnRefundProcessed($service, app(GoogleIntegrationLogger::class));
        $listener->setJob($job);
        $listener->handle(new RefundProcessed($refund, $order, 'partial'));
    }

    /** A terminal 4xx rejection is not retried (no infinite redelivery) */
    public function test_purchase_listener_does_not_release_job_on_terminal_rejection(): void
    {
        $order = $this->createPaidOrder();

        $service = Mockery::mock(Ga4MeasurementProtocolService::class);
        $service->shouldReceive('sendPurchase')
            ->once()
            ->with($order)
            ->andReturn([
                'status' => 'failed',
                'dispatched' => false,
                'response_code' => 400,
                'error' => 'GA4 Measurement Protocol returned HTTP 400',
            ]);

        $job = Mockery::mock(Job::class);
        $job->shouldReceive('release')->never();

        $listener = new SendGa4PurchaseOnPaymentSucceeded($service, app(GoogleIntegrationLogger::class));
        $listener->setJob($job);
        $listener->handle(new PaymentSucceeded($order));
    }
}
