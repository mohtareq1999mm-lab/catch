<?php

declare(strict_types=1);

namespace Tests\Feature\Google;

use App\Services\Google\Ga4PurchasePayloadService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductVariant;
use Marvel\Database\Models\User;
use Marvel\Enums\ItemType;
use Marvel\Enums\ProductType;
use Tests\Feature\Guest\GuestCheckoutTestCase;

class Ga4PurchaseIntegrityTest extends GuestCheckoutTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Cache::flush();
    }

    private function createBuyer(string $suffix = '1'): User
    {
        return User::create([
            'name' => 'Secret Buyer Name ' . $suffix,
            'email' => "secret.buyer.{$suffix}@meem.test",
            'password' => bcrypt('password'),
            'phone_number' => '+9659988776' . $suffix,
            'email_verified_at' => now(),
            'is_active' => true,
        ]);
    }

    private function createOrderWithItems(array $orderOverrides = [], array $items = []): Order
    {
        $order = Order::create(array_merge([
            'user_id' => null,
            'guest_id' => null,
            'governorate_id' => $this->governorate->id,
            'name' => 'Confidential Customer Name',
            'user_phone' => '+96555443322',
            'user_email' => 'confidential.customer@meem.test',
            'address' => ['street' => '99 Private Avenue', 'city' => 'Kuwait City'],
            'notes' => 'Confidential gate code 9876',
            'fulfillment_type' => 'delivery',
            'payment_method' => 'online',
            'payment_gateway' => 'myfatoorah',
            'shipping_type' => 'local',
            'price' => 25.000,
            'shipping_price' => 2.000,
            'fast_shipping_fee' => 0.500,
            'total_price' => 29.000,
            'currency_code' => 'KWD',
            'base_currency_code' => 'KWD',
            'catalog_currency_code' => 'KWD',
            'currency_rate' => '1.0000000000',
            'converted_total_price' => 29.000,
            'coupon' => 'WELCOME10',
            'coupon_discount' => 1.000,
            'product_taxable_amount' => 25.000,
            'product_tax_amount' => 1.000,
            'order_tax_rate' => 2.0,
            'order_taxable_amount' => 25.000,
            'order_tax_amount' => 0.500,
            'status' => Order::ORDER_STATUS_PENDING,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
            'fulfillment_status' => Order::FULFILLMENT_STATUS_PENDING,
        ], $orderOverrides));

        if ($items === []) {
            $items = [
                [
                    'product_id' => $this->product->id,
                    'product_variant_id' => null,
                    'product_name' => 'Persisted Honey Jar',
                    'product_sku' => 'SKU-HONEY-01',
                    'product_quantity' => 2,
                    'product_price' => 12.500,
                    'product_total_price' => 25.000,
                ],
            ];
        }

        foreach ($items as $itemData) {
            $order->orderItems()->create($itemData);
        }

        return $order->fresh(['orderItems.product', 'orderItems.productVariant']);
    }

    /** @test */
    public function unpaid_online_order_is_rejected_and_consumes_no_claim(): void
    {
        $buyer = $this->createBuyer('unpaid-online');
        $order = $this->createOrderWithItems([
            'user_id' => $buyer->id,
            'payment_method' => 'online',
            'status' => Order::ORDER_STATUS_PENDING,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        Sanctum::actingAs($buyer);

        $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.payload', null);

        $this->assertNull(Cache::get(app(Ga4PurchasePayloadService::class)->stateCacheKey($order->id)));
    }

    /** @test */
    public function payment_failed_order_is_rejected_and_consumes_no_claim(): void
    {
        $buyer = $this->createBuyer('failed-online');
        $order = $this->createOrderWithItems([
            'user_id' => $buyer->id,
            'payment_method' => 'online',
            'status' => Order::ORDER_STATUS_CANCELLED,
            'payment_status' => Order::PAYMENT_STATUS_FAILED,
        ]);

        Sanctum::actingAs($buyer);

        $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.payload', null);
    }

    /** @test */
    public function unpaid_cod_order_in_processing_status_is_rejected(): void
    {
        $buyer = $this->createBuyer('unpaid-cod');
        // COD orders transition to `processing` for fulfillment release while
        // payment_status remains `payment-pending`. They must NEVER be treated as paid.
        $order = $this->createOrderWithItems([
            'user_id' => $buyer->id,
            'payment_method' => 'cod',
            'status' => Order::ORDER_STATUS_PROCESSING,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        Sanctum::actingAs($buyer);

        $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.payload', null);
    }

    /** @test */
    public function unpaid_cashier_order_is_rejected(): void
    {
        $buyer = $this->createBuyer('unpaid-cashier');
        $order = $this->createOrderWithItems([
            'user_id' => $buyer->id,
            'fulfillment_type' => 'pickup',
            'payment_method' => 'pay_at_cashier',
            'status' => Order::ORDER_STATUS_PROCESSING,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);

        Sanctum::actingAs($buyer);

        $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.eligible', false)
            ->assertJsonPath('data.claimed', false)
            ->assertJsonPath('data.payload', null);
    }

    /** @test */
    public function paid_authenticated_order_receives_exact_persisted_financial_payload_with_zero_pii(): void
    {
        $buyer = $this->createBuyer('paid-auth');

        $product = Product::create([
            'name' => 'Live Catalog Name After Edit',
            'slug' => 'live-catalog-product-' . uniqid(),
            'sku' => 'SKU-LIVE-999',
            'price' => 999.000, // Live price changed after order was placed
            'product_type' => ProductType::VARIABLE,
            'item_type' => ItemType::PHYSICAL,
            'status' => true,
            'in_stock' => true,
            'stock_quantity' => 20,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'VAR-SKU-500G',
            'price' => 888.000,
            'stock_quantity' => 10,
            'in_stock' => true,
        ]);

        $order = $this->createOrderWithItems([
            'user_id' => $buyer->id,
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
            'paid_at' => now(),
            'price' => 25.000,
            'shipping_price' => 2.000,
            'fast_shipping_fee' => 0.500,
            'total_price' => 29.125,
            'currency_code' => 'KWD',
            'coupon' => 'SAVE10',
            'product_tax_amount' => 1.125,
            'order_tax_amount' => 0.500,
        ], [
            [
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'product_name' => 'Historical Snapshot Honey 500g',
                'product_sku' => 'SKU-SNAPSHOT-100',
                'product_quantity' => 2,
                'product_price' => 12.500,
                'product_total_price' => 25.000,
            ],
        ]);

        // Mutate live product price after order creation to prove historical
        // order prices are NEVER recalculated from live product prices.
        $product->update(['price' => 1500.000]);
        $variant->update(['price' => 1500.000]);

        Sanctum::actingAs($buyer);

        $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.status', 'leased')
            ->assertJsonPath('data.transaction_id', $order->order_number)
            ->assertJsonPath('data.attempt', 1);

        $this->assertNotEmpty($response->json('data.claim_token'));
        $this->assertNotEmpty($response->json('data.lease_expires_at'));

        $payload = $response->json('data.payload');
        $this->assertSame([
            'transaction_id' => $order->order_number,
            'currency' => 'KWD',
            'value' => 29.125,
            'tax' => 1.625,      // 1.125 product_tax_amount + 0.500 order_tax_amount
            'shipping' => 2.5,   // 2.000 shipping_price + 0.500 fast_shipping_fee
            'coupon' => 'SAVE10',
            'items' => [
                [
                    'item_id' => 'SKU-SNAPSHOT-100',
                    'item_name' => 'Historical Snapshot Honey 500g',
                    'price' => 12.5,
                    'quantity' => 2,
                    'item_variant' => 'VAR-SKU-500G',
                ],
            ],
        ], $payload);

        // Zero PII assertion across the entire response body.
        $rawBody = strtolower((string) $response->getContent());
        foreach ([
            'confidential customer name',
            'secret buyer name',
            'confidential.customer@meem.test',
            'secret.buyer.paid-auth@meem.test',
            '+96555443322',
            '+9659988776',
            '99 private avenue',
            'kuwait city',
            'confidential gate code',
            'user_id',
            'guest_id',
            'user_email',
            'user_phone',
            'address',
        ] as $forbiddenPii) {
            $this->assertStringNotContainsString($forbiddenPii, $rawBody, "PII leaked in analytics response: {$forbiddenPii}");
        }
    }

    /** @test */
    public function paid_guest_order_receives_correct_payload_via_guest_session_cookie(): void
    {
        $this->startGuestSession();
        $guestId = $this->currentGuestId();

        $order = $this->createOrderWithItems([
            'user_id' => null,
            'guest_id' => $guestId,
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
            'paid_at' => now(),
            'price' => 100.00,
            'shipping_price' => 15.00,
            'fast_shipping_fee' => 0.00,
            'total_price' => 115.00,
            'currency_code' => 'EGP',
            'coupon' => null,
            'product_tax_amount' => 0.00,
            'order_tax_amount' => 0.00,
        ], [
            [
                'product_id' => $this->product->id,
                'product_variant_id' => null,
                'product_name' => 'Guest Coffee Beans',
                'product_sku' => 'SKU-COFFEE-1',
                'product_quantity' => 1,
                'product_price' => 100.00,
                'product_total_price' => 100.00,
            ],
        ]);

        $response = $this->asGuest()->postJson(
            self::PREFIX . "/orders/{$order->id}/analytics-claim",
            [],
            $this->csrfHeaders()
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.claimed', true)
            ->assertJsonPath('data.transaction_id', $order->order_number)
            ->assertJsonPath('data.payload.transaction_id', $order->order_number)
            ->assertJsonPath('data.payload.currency', 'EGP')
            ->assertJsonPath('data.payload.value', 115)
            ->assertJsonPath('data.payload.shipping', 15)
            ->assertJsonPath('data.payload.tax', 0);

        // Coupon is omitted when null/empty.
        $this->assertArrayNotHasKey('coupon', $response->json('data.payload'));
    }

    /** @test */
    public function authenticated_buyer_cannot_claim_another_users_order(): void
    {
        $owner = $this->createBuyer('owner');
        $attacker = $this->createBuyer('attacker');

        $order = $this->createOrderWithItems([
            'user_id' => $owner->id,
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
        ]);

        Sanctum::actingAs($attacker);

        $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim")
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        // Unauthenticated caller -> 401.
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim")
            ->assertStatus(401);
    }

    /** @test */
    public function guest_cannot_claim_another_guests_order_and_guest_id_spoofing_is_ignored(): void
    {
        // Guest A owns the paid order.
        $this->startGuestSession();
        $guestAId = $this->currentGuestId();

        $order = $this->createOrderWithItems([
            'user_id' => null,
            'guest_id' => $guestAId,
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_SUCCESS,
        ]);

        // Guest B starts a separate session and attempts to claim Guest A's order,
        // even passing guest_id = Guest A in the request body/query.
        $this->guestCookies = [];
        $this->startGuestSession(true);
        $guestBId = $this->currentGuestId();
        $this->assertNotSame($guestAId, $guestBId);

        $response = $this->asGuest()->postJson(
            self::PREFIX . "/orders/{$order->id}/analytics-claim?guest_id={$guestAId}",
            ['guest_id' => $guestAId],
            $this->csrfHeaders()
        );

        $response->assertStatus(404)
            ->assertJsonPath('success', false);

        // Guest A's claim was never touched by Guest B's rejected attempt.
        $this->assertNull(Cache::get(app(Ga4PurchasePayloadService::class)->stateCacheKey($order->id)));
    }

    /** @test */
    public function paid_order_authority_strictly_rejects_null_empty_pending_failed_and_completed_status_with_unpaid_payment_status(): void
    {
        $service = app(Ga4PurchasePayloadService::class);
        $buyer = $this->createBuyer('strict-authority');
        Sanctum::actingAs($buyer);

        $unpaidScenarios = [
            'payment_status=pending' => [
                'status' => Order::ORDER_STATUS_PENDING,
                'payment_status' => 'pending',
            ],
            'payment_status=payment-pending' => [
                'status' => Order::ORDER_STATUS_PENDING,
                'payment_status' => Order::PAYMENT_STATUS_PENDING,
            ],
            'payment_status=payment-failed' => [
                'status' => Order::ORDER_STATUS_CANCELLED,
                'payment_status' => Order::PAYMENT_STATUS_FAILED,
            ],
            'status=processing with payment-pending' => [
                'status' => Order::ORDER_STATUS_PROCESSING,
                'payment_status' => Order::PAYMENT_STATUS_PENDING,
            ],
            'status=completed with payment-pending' => [
                'status' => Order::ORDER_STATUS_COMPLETED,
                'payment_status' => Order::PAYMENT_STATUS_PENDING,
            ],
            'status=completed with payment-failed' => [
                'status' => Order::ORDER_STATUS_COMPLETED,
                'payment_status' => Order::PAYMENT_STATUS_FAILED,
            ],
            'status=completed with empty string payment_status' => [
                'status' => Order::ORDER_STATUS_COMPLETED,
                'payment_status' => '',
            ],
        ];

        foreach ($unpaidScenarios as $label => $overrides) {
            $order = $this->createOrderWithItems(array_merge([
                'user_id' => $buyer->id,
            ], $overrides));

            $this->assertFalse(
                $service->isOrderPaid($order),
                "Expected isOrderPaid() to be false for scenario: {$label}"
            );
            $this->assertNull(
                $service->buildPayload($order),
                "Expected buildPayload() to be null for scenario: {$label}"
            );

            $response = $this->postJson("/api/v1/general/orders/{$order->id}/analytics-claim");
            $response->assertStatus(409)
                ->assertJsonPath('success', false)
                ->assertJsonPath('data.eligible', false)
                ->assertJsonPath('data.claimed', false)
                ->assertJsonPath('data.status', 'unpaid')
                ->assertJsonPath('data.payload', null);

            $order->forceDelete();
        }

        // Explicitly test raw null payment_status attribute on an order whose status is 'completed' or 'delivered'
        // (regression guard against Order::getPaymentStatusAttribute() inferring 'payment-success' from order.status).
        $completedWithNullPaymentStatus = $this->createOrderWithItems([
            'user_id' => $buyer->id,
            'status' => Order::ORDER_STATUS_COMPLETED,
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
        ]);
        $completedWithNullPaymentStatus->setRawAttributes(array_merge(
            $completedWithNullPaymentStatus->getAttributes(),
            [
                'status' => Order::ORDER_STATUS_COMPLETED,
                'payment_status' => null,
            ]
        ));

        // Note: $completedWithNullPaymentStatus->payment_status accessor returns 'payment-success' when status='completed' and attribute is null,
        // but Ga4PurchasePayloadService::isOrderPaid() MUST return false because the persisted attribute is null!
        $this->assertSame(Order::PAYMENT_STATUS_SUCCESS, $completedWithNullPaymentStatus->payment_status);
        $this->assertFalse($service->isOrderPaid($completedWithNullPaymentStatus));
        $this->assertNull($service->buildPayload($completedWithNullPaymentStatus));

        $claimResultForNullAttr = $service->claim($completedWithNullPaymentStatus);
        $this->assertFalse($claimResultForNullAttr['eligible']);
        $this->assertFalse($claimResultForNullAttr['claimed']);
        $this->assertSame('unpaid', $claimResultForNullAttr['status']);
        $this->assertNull($claimResultForNullAttr['payload']);
    }
}

