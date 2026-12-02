<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use App\Services\Google\Ga4PurchasePayloadService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\User;
use Tests\Feature\Guest\GuestCheckoutTestCase;

class Ga4PurchaseDeliveryTest extends GuestCheckoutTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Cache::flush();

        config([
            'google.ga4.purchase_claim.lease_ttl_seconds' => 60,
            'google.ga4.purchase_claim.acknowledged_ttl_days' => 90,
            'google.ga4.purchase_claim.lock_seconds' => 5,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createPaidUserOrder(): array
    {
        $user = User::create([
            'name' => 'Delivery Buyer',
            'email' => 'delivery.buyer.' . uniqid() . '@meem.test',
            'password' => bcrypt('password'),
            'email_verified_at' => now(),
            'is_active' => true,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'governorate_id' => $this->governorate->id,
            'name' => 'Delivery Buyer',
            'user_phone' => '+96511223344',
            'user_email' => $user->email,
            'address' => ['street' => '1 Delivery St', 'city' => 'Kuwait'],
            'fulfillment_type' => 'delivery',
            'payment_method' => 'online',
            'payment_gateway' => 'myfatoorah',
            'shipping_type' => 'local',
            'price' => 40.000,
            'shipping_price' => 2.000,
            'fast_shipping_fee' => 0.000,
            'total_price' => 42.000,
            'currency_code' => 'KWD',
            'base_currency_code' => 'KWD',
            'catalog_currency_code' => 'KWD',
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
            'paid_at' => now(),
        ]);

        $order->orderItems()->create([
            'product_id' => $this->product->id,
            'product_name' => 'Delivery Test Product',
            'product_sku' => 'SKU-DELIV-01',
            'product_quantity' => 2,
            'product_price' => 20.000,
            'product_total_price' => 40.000,
        ]);

        return [$user, $order->fresh(['orderItems'])];
    }

    /** @test */
    public function concurrent_second_tab_cannot_receive_conflicting_active_claim_while_lease_is_valid(): void
    {
        [$user, $order] = $this->createPaidUserOrder();
        Sanctum::actingAs($user);

        // Tab 1 acquires the lease.
        $tab1 = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $tab1->assertOk()
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.status', 'leased')
            ->assertJsonPath('data.attempt', 1);

        $claimToken = $tab1->json('data.claim_token');
        $this->assertNotEmpty($claimToken);
        $this->assertNotNull($tab1->json('data.payload'));

        // Tab 2 requests a claim while Tab 1's lease is active (no claim_token).
        $tab2 = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $tab2->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.claim_token', null)
            ->assertJsonPath('data.payload', null);

        // Tab 1 re-presenting its own active claim_token gets the idempotent leased payload.
        $tab1Retry = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim", [
            'claim_token' => $claimToken,
        ]);
        $tab1Retry->assertOk()
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.status', 'leased')
            ->assertJsonPath('data.claim_token', $claimToken)
            ->assertJsonPath('data.payload.transaction_id', $order->order_number);
    }

    /** @test */
    public function browser_crash_before_acknowledgment_recovers_after_lease_expiration_with_new_claim_token(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00'));

        [$user, $order] = $this->createPaidUserOrder();
        Sanctum::actingAs($user);

        // 1. Browser claims the purchase event, then crashes before pushing/acknowledging.
        $firstClaim = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $firstClaim->assertOk()
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.status', 'leased')
            ->assertJsonPath('data.attempt', 1);

        $firstToken = $firstClaim->json('data.claim_token');

        // 2. Before lease expires (at +30s), another request without the token sees `in_progress`.
        Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:30'));
        $midLease = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $midLease->assertOk()
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.status', 'in_progress');

        // 3. After lease expires (at +61s), the user reloads the confirmation page.
        // The purchase event is RECOVERED with attempt=2, a new claim_token, and the exact same transaction_id.
        Carbon::setTestNow(Carbon::parse('2026-11-24 12:01:01'));
        $recoveredClaim = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $recoveredClaim->assertOk()
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.status', 'leased')
            ->assertJsonPath('data.attempt', 2)
            ->assertJsonPath('data.transaction_id', $order->order_number)
            ->assertJsonPath('data.payload.transaction_id', $order->order_number);

        $secondToken = $recoveredClaim->json('data.claim_token');
        $this->assertNotEmpty($secondToken);
        $this->assertNotSame($firstToken, $secondToken);

        // 4. The stale token from attempt 1 CANNOT acknowledge attempt 2's active lease.
        $staleAck = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim", [
            'acknowledge' => true,
            'claim_token' => $firstToken,
        ]);
        $staleAck->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.acknowledged', false)
            ->assertJsonPath('data.status', 'invalid_claim_token');

        // 5. The new token from attempt 2 succeeds in acknowledging the delivery.
        $validAck = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim", [
            'acknowledge' => true,
            'claim_token' => $secondToken,
        ]);
        $validAck->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.acknowledged', true)
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.attempt', 2);

        // 6. Subsequent claims after acknowledgment never re-emit the payload, even after another hour.
        Carbon::setTestNow(Carbon::parse('2026-11-24 13:30:00'));
        $afterAck = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $afterAck->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.payload', null);
    }

    /** @test */
    public function unpaid_order_rejections_do_not_prevent_claiming_once_payment_succeeds(): void
    {
        [$user, $order] = $this->createPaidUserOrder();
        $order->update([
            'status' => Order::ORDER_STATUS_PENDING,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        Sanctum::actingAs($user);

        // 1. While unpaid, claim returns 409 unpaid.
        $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim")
            ->assertStatus(409)
            ->assertJsonPath('data.status', 'unpaid');

        // 2. Order transitions to paid.
        $order->update([
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
            'paid_at' => now(),
        ]);

        // 3. Subsequent claim immediately succeeds with attempt=1.
        $paidClaim = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $paidClaim->assertOk()
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.status', 'leased')
            ->assertJsonPath('data.attempt', 1)
            ->assertJsonPath('data.payload.transaction_id', $order->order_number);
    }

    /** @test */
    public function analytics_claims_and_errors_never_mutate_order_or_payment_state_or_block_order_retrieval(): void
    {
        [$user, $order] = $this->createPaidUserOrder();
        Sanctum::actingAs($user);

        $beforeStatus = $order->status;
        $beforePaymentStatus = $order->payment_status;
        $beforeTotal = $order->total_price;

        // Invalid token acknowledgment -> 409.
        $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim", [
            'acknowledge' => true,
            'claim_token' => 'invalid-token-value',
        ])->assertStatus(409);

        // Normal order detail endpoint still works and order state is completely unchanged.
        $orderShow = $this->getJson("/api/v1/general/orders/{$order->id}");
        $orderShow->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.status', $beforeStatus)
            ->assertJsonPath('data.payment_status', $beforePaymentStatus);

        $order->refresh();
        $this->assertSame($beforeStatus, $order->status);
        $this->assertSame($beforePaymentStatus, $order->payment_status);
        $this->assertSame($beforeTotal, $order->total_price);
    }

    /** @test */
    public function lock_contention_fails_closed_with_in_progress_and_never_runs_unlocked_or_exposes_payload(): void
    {
        [$user, $order] = $this->createPaidUserOrder();
        Sanctum::actingAs($user);

        // Pre-acquire the per-order cache lock to simulate an in-flight concurrent request holding the lock.
        $lock = Cache::lock('google:ga4:purchase_lock:' . $order->id, 10);
        $this->assertTrue($lock->get());

        try {
            $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
            $response->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.eligible', true)
                ->assertJsonPath('data.claimed', false)
                ->assertJsonPath('data.status', 'in_progress')
                ->assertJsonPath('data.claim_token', null)
                ->assertJsonPath('data.payload', null);

            // No lease state was written while the lock was held by another worker.
            $this->assertNull(Cache::get(app(Ga4PurchasePayloadService::class)->stateCacheKey($order->id)));
        } finally {
            $lock->release();
        }
    }

    /** @test */
    public function lock_contention_reports_active_lease_metadata_and_no_store_headers(): void
    {
        [$user, $order] = $this->createPaidUserOrder();
        Sanctum::actingAs($user);

        $leaseExpiresAt = now()->addMinute()->toIso8601String();
        Cache::put(app(Ga4PurchasePayloadService::class)->stateCacheKey($order->id), [
            'status' => 'leased',
            'claim_token' => 'held-by-another-worker',
            'attempt' => 3,
            'leased_at' => now()->toIso8601String(),
            'lease_expires_at' => $leaseExpiresAt,
            'lease_expires_at_ts' => now()->addMinute()->getTimestamp(),
        ], now()->addDay());

        $lock = Cache::lock('google:ga4:purchase_lock:' . $order->id, 10);
        $this->assertTrue($lock->get());

        try {
            $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
            $response->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.claimed', false)
                ->assertJsonPath('data.status', 'in_progress')
                ->assertJsonPath('data.claim_token', null)
                ->assertJsonPath('data.lease_expires_at', $leaseExpiresAt)
                ->assertJsonPath('data.attempt', 3)
                ->assertJsonPath('data.payload', null);
        } finally {
            $lock->release();
        }
    }

    /** @test */
    public function cache_failure_fails_closed_with_unavailable_status_and_never_exposes_purchase_payload(): void
    {
        [$user, $order] = $this->createPaidUserOrder();
        Sanctum::actingAs($user);

        // Simulate a Redis / Cache outage throwing an exception on lock/get/put.
        Cache::shouldReceive('lock')
            ->once()
            ->andThrow(new \RuntimeException('Redis connection refused'));

        $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.status', 'unavailable')
            ->assertJsonPath('data.claim_token', null)
            ->assertJsonPath('data.payload', null);
    }
}

