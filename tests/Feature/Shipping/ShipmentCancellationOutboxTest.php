<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Enums\ShipmentStatus;
use App\Enums\Shipping\ShippingOutboxOperationType;
use App\Enums\Shipping\ShippingOutboxStatus;
use App\Jobs\Shipping\ProcessShippingOutboxJob;
use App\Models\Shipment;
use App\Models\Shipping\ShippingOutbox;
use App\Services\Shipment\Outbox\ShippingOutboxService;
use App\Services\Shipment\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\User;
use Tests\Support\Shipping\ConfirmingCancellationGateway;
use Tests\TestCase;

final class ShipmentCancellationOutboxTest extends TestCase
{
    use RefreshDatabase;

    private int $actorId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actorId = User::factory()->create()->id;
        ConfirmingCancellationGateway::$calls = 0;
        ConfirmingCancellationGateway::$lookupCalls = 0;
        ConfirmingCancellationGateway::$cancellationConfirmed = true;
        ConfirmingCancellationGateway::$confirmationProviderCode = null;
        ConfirmingCancellationGateway::$fail = false;
        ConfirmingCancellationGateway::$lastExternalId = '';
    }

    public function test_cancellation_commits_outbox_with_local_state_before_dispatch(): void
    {
        Bus::fake();
        $this->configureProvider();
        $shipment = $this->shipment();

        app(ShipmentService::class)->cancelShipment($shipment->id, 'customer asked', [
            'cancel_source' => 'admin_api',
            'cancelled_by' => $this->actorId,
        ]);

        $row = ShippingOutbox::query()->sole();
        $this->assertSame(ShipmentStatus::CANCELLED->value, $shipment->fresh()->status);
        $this->assertSame(ShippingOutboxOperationType::PROVIDER_CANCEL_SHIPMENT->value, $row->operation);
        $this->assertSame('shipment', $row->aggregate_type);
        $this->assertSame((string) $shipment->id, $row->aggregate_id);
        $this->assertSame('carrier_confirm', $row->provider_code);
        $this->assertSame('sandbox', $row->provider_mode);
        $this->assertSame('tracking-127', $row->payload['provider_shipment_id'] ?? null);
        $this->assertSame(ShippingOutboxStatus::PENDING->value, $row->status->value);
        $this->assertSame(0, ConfirmingCancellationGateway::$calls);
        Bus::assertDispatched(ProcessShippingOutboxJob::class, fn ($job) => $job->outboxId === $row->id);
    }

    public function test_dispatch_uses_the_confirming_provider_after_commit(): void
    {
        Bus::fake();
        $this->configureProvider();
        $shipment = $this->shipment();

        app(ShipmentService::class)->cancelShipment($shipment->id, 'customer asked', [
            'cancel_source' => 'admin_api',
            'cancelled_by' => $this->actorId,
        ]);
        $row = ShippingOutbox::query()->sole();

        $this->assertTrue(app(ShippingOutboxService::class)->processById($row->id));

        $this->assertSame(1, ConfirmingCancellationGateway::$calls);
        $this->assertSame('tracking-127', ConfirmingCancellationGateway::$lastExternalId);
        $this->assertSame(ShippingOutboxStatus::SUCCEEDED->value, $row->fresh()->status->value);
    }

    public function test_unknown_cancellation_is_reconciled_by_provider_lookup(): void
    {
        Bus::fake();
        $this->configureProvider();
        $shipment = $this->shipment();

        app(ShipmentService::class)->cancelShipment($shipment->id, 'customer asked', [
            'cancel_source' => 'admin_api',
            'cancelled_by' => $this->actorId,
        ]);
        $row = ShippingOutbox::query()->sole();
        $row->update([
            'status' => ShippingOutboxStatus::UNKNOWN,
            'last_error' => 'connection reset',
            'available_at' => now()->subMinute(),
        ]);

        $this->assertSame(ShippingOutboxStatus::UNKNOWN, $row->fresh()->status);
        $this->assertNull($row->fresh()->processing_started_at);
        $this->assertLessThanOrEqual(now()->timestamp, $row->fresh()->available_at->timestamp);

        $processed = app(ShippingOutboxService::class)->processById($row->id);

        $this->assertSame(1, ConfirmingCancellationGateway::$lookupCalls);
        $this->assertSame(0, ConfirmingCancellationGateway::$calls);
        $this->assertSame(ShippingOutboxStatus::SUCCEEDED->value, $row->fresh()->status->value);
        $this->assertTrue($processed);
    }

    public function test_provider_mismatch_after_cancel_is_unknown_and_never_retried_blindly(): void
    {
        Bus::fake();
        $this->configureProvider();
        $shipment = $this->shipment();

        app(ShipmentService::class)->cancelShipment($shipment->id, 'customer asked', [
            'cancel_source' => 'admin_api',
            'cancelled_by' => $this->actorId,
        ]);
        $row = ShippingOutbox::query()->sole();
        ConfirmingCancellationGateway::$confirmationProviderCode = 'other-provider';

        app(ShippingOutboxService::class)->processById($row->id);

        $this->assertSame(1, ConfirmingCancellationGateway::$calls);
        $this->assertSame(ShippingOutboxStatus::UNKNOWN->value, $row->fresh()->status->value);
        $this->assertSame('shipping.outbox.carrier_provider_mismatch', $row->fresh()->last_error);

        // Reconciliation queries the provider; it must not repeat the cancel.
        $row->fresh()->update([
            'available_at' => now()->subSecond(),
            'processing_started_at' => null,
        ]);
        app(ShippingOutboxService::class)->processById($row->id);

        $this->assertSame(1, ConfirmingCancellationGateway::$calls);
        $this->assertSame(1, ConfirmingCancellationGateway::$lookupCalls);
        $this->assertSame(ShippingOutboxStatus::SUCCEEDED->value, $row->fresh()->status->value);
    }

    public function test_canonical_provider_shipment_id_is_used_as_external_reference(): void
    {
        Bus::fake();
        $this->configureProvider();
        $shipment = $this->shipment();
        $shipment->update(['provider_shipment_id' => 'carrier-127']);

        app(ShipmentService::class)->cancelShipment($shipment->id, 'customer asked', [
            'cancel_source' => 'admin_api',
            'cancelled_by' => $this->actorId,
        ]);
        $row = ShippingOutbox::query()->sole();

        $this->assertSame('carrier-127', $row->payload['provider_shipment_id'] ?? null);
        $this->assertTrue(app(ShippingOutboxService::class)->processById($row->id));
        $this->assertSame('carrier-127', ConfirmingCancellationGateway::$lastExternalId);
    }

    public function test_unverified_cancel_capability_fails_terminally_without_provider_call(): void
    {
        Bus::fake();
        $this->configureProvider(false);
        $shipment = $this->shipment();

        app(ShipmentService::class)->cancelShipment($shipment->id, 'customer asked', [
            'cancel_source' => 'admin_api',
            'cancelled_by' => $this->actorId,
        ]);
        $row = ShippingOutbox::query()->sole();

        $processed = app(ShippingOutboxService::class)->processById($row->id);

        $this->assertFalse($processed);
        $this->assertSame(0, ConfirmingCancellationGateway::$calls);
        $this->assertSame(ShippingOutboxStatus::FAILED->value, $row->fresh()->status->value);
        $this->assertSame('shipping.outbox.carrier_cancel_unsupported', $row->fresh()->last_error);
        $this->assertNotNull($row->fresh()->processed_at);
    }

    private function configureProvider(bool $withCancelCapability = true): void
    {
        config([
            'shipping.providers.carrier_confirm' => [
                'adapter' => ConfirmingCancellationGateway::class,
                'mode' => 'sandbox',
                'service_level' => 'standard',
                'account_code' => 'carrier-confirm-test',
                'channels' => ['web'],
                'geographies' => ['EG'],
                'modes' => [
                    'sandbox' => [
                        'enabled' => true,
                        'base_url' => 'local://cancel-test',
                        'credentials' => ['api_key' => 'local-test'],
                        'capability_verification' => $withCancelCapability ? [
                            'cancel_shipment' => [
                                'verified_at' => '2026-01-01T00:00:00Z',
                                'evidence' => 'local cancellation fixture',
                            ],
                        ] : [],
                        'polling' => [
                            'supported' => false,
                            'cursor_type' => null,
                            'pagination' => null,
                            'overlap_window_seconds' => 0,
                        ],
                        'queues' => [
                            'dispatch' => 'shipping.cancel.dispatch',
                            'webhook' => 'shipping.cancel.webhook',
                        ],
                        'webhook' => ['version' => 'v1'],
                        'status_map' => ['version' => 1, 'statuses' => []],
                    ],
                ],
            ],
        ]);
    }

    private function shipment(): Shipment
    {
        $order = Order::query()->forceCreate([
            'tracking_number' => 'TRK-' . Str::upper(Str::random(8)),
        ]);

        return Shipment::query()->create([
            'order_id' => $order->id,
            'status' => ShipmentStatus::PICKED_UP->value,
            'provider_code' => 'carrier_confirm',
            'provider_mode' => 'sandbox',
            'tracking_number' => 'tracking-127',
        ]);
    }
}
