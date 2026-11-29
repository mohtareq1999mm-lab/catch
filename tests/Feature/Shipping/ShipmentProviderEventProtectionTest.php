<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Enums\ShipmentStatus;
use App\Enums\Shipping\ProviderEventExceptionType;
use App\Enums\Shipping\ShipmentExceptionSeverity;
use App\Enums\Shipping\ShipmentExceptionStatus;
use App\Models\Shipment;
use App\Models\Shipping\ShipmentException;
use App\Models\Shipping\ShippingProviderEvent;
use App\Models\Shipping\ShippingWebhookEvent;
use App\Services\Shipment\ShipmentService;
use App\Services\Shipment\ShippingProviderEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\User;
use Tests\Support\Shipping\RecordingShipmentService;
use Tests\TestCase;

class ShipmentProviderEventProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.connections.pusher.driver' => 'log',
            'shipping.providers.test_carrier.mode' => 'sandbox',
            'shipping.providers.test_carrier.modes.sandbox.status_map' => [
                'version' => 7,
                'status_map_owner' => 'shipping-platform',
                'statuses' => [
                    'label_created' => ShipmentStatus::LABEL_CREATED->value,
                    'picked_up' => ShipmentStatus::PICKED_UP->value,
                    'in_transit' => ShipmentStatus::IN_TRANSIT->value,
                    'delivered' => ShipmentStatus::DELIVERED->value,
                    'cancelled' => ShipmentStatus::CANCELLED->value,
                    'returned' => ShipmentStatus::RETURNED->value,
                ],
            ],
        ]);
    }

    public function test_terminal_reversal_attempt_is_retained_as_investigation_without_transition(): void
    {
        $shipment = $this->createShipment(ShipmentStatus::DELIVERED->value);
        $webhook = $this->createInboxRow($shipment, 'in_transit', 'evt_terminal_reversal_154');
        $recorder = $this->bindRecordingService();
        $timelineBefore = DB::table('order_tracking_events')->count();

        $event = $this->processor()->process($webhook);

        $this->assertSame(ShipmentStatus::DELIVERED->value, $shipment->fresh()->status);
        $this->assertNull($event->applied_at);
        $this->assertSame(ProviderEventExceptionType::TERMINAL_STATE_REVERSAL->value, $event->exception_classification);
        $this->assertSame([], $recorder->calls);
        $this->assertSame($timelineBefore, DB::table('order_tracking_events')->count());

        $exception = ShipmentException::where('provider_event_id', $event->id)->firstOrFail();
        $this->assertSame(ProviderEventExceptionType::TERMINAL_STATE_REVERSAL->value, $exception->type);
        $this->assertSame(ShipmentExceptionSeverity::HIGH->value, $exception->severity);
        $this->assertSame(ShipmentExceptionStatus::OPEN->value, $exception->status);
    }

    public function test_duplicate_provider_event_identity_is_stored_once_and_not_reprocessed(): void
    {
        $shipment = $this->createShipment(ShipmentStatus::PENDING->value);
        $webhook = $this->createInboxRow($shipment, 'label_created', 'evt_duplicate_154');

        $first = $this->processor()->process($webhook);
        $second = $this->processor()->process($webhook->fresh());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ShippingProviderEvent::count());
        $this->assertSame(1, ShippingProviderEvent::whereNotNull('applied_at')->count());
        $this->assertSame(ShipmentStatus::LABEL_CREATED->value, $shipment->fresh()->status);
    }

    public function test_out_of_order_older_event_is_retained_without_reapplying_transition(): void
    {
        $shipment = $this->createShipment(ShipmentStatus::IN_TRANSIT->value);
        $older = $this->createInboxRow($shipment, 'picked_up', 'evt_older_154', 'test_carrier', 'sandbox', now()->subMinutes(5), now()->subMinutes(5));

        $event = $this->processor()->process($older);

        $this->assertSame(ShipmentStatus::IN_TRANSIT->value, $shipment->fresh()->status);
        $this->assertNull($event->applied_at);
        $this->assertSame(ProviderEventExceptionType::OUT_OF_ORDER_EVENT->value, $event->exception_classification);
        $this->assertSame(1, ShipmentException::where('provider_event_id', $event->id)->count());
        $this->assertSame(0, ShippingProviderEvent::whereNotNull('applied_at')->count());
    }

    /**
     * #239: ordering identity is a numeric tuple [occurred, received, id].
     * A same-second event with a larger id than the already-applied event
     * (here: 10 vs the explicit seed id 9) must not be misclassified by
     * lexicographic key comparison (":9" > ":10" as strings).
     */
    public function test_same_second_event_with_larger_id_is_not_out_of_order(): void
    {
        $shipment = $this->createShipment(ShipmentStatus::PENDING->value);
        $sameSecond = now();

        // Seed an already-applied event with a one-digit id in the same second.
        $seedWebhook = $this->createInboxRow($shipment, 'label_created', 'evt_seed_239', 'test_carrier', 'sandbox', $sameSecond, $sameSecond);
        $this->createAppliedProviderEvent($seedWebhook->id, $shipment->id, $sameSecond, 9);

        $newer = $this->createInboxRow($shipment, 'label_created', 'evt_same_second_larger_id_239', 'test_carrier', 'sandbox', $sameSecond, $sameSecond);

        $event = $this->processor()->process($newer);

        // Larger id (auto-increment jumped past the seeded id 9), same second.
        $this->assertGreaterThan(9, $event->id);
        // The stored string ordering_key stays the evidence format for the
        // future inbox drain worker (occurred:received:<webhook inbox id>);
        // it is written, not compared.
        $this->assertSame(
            $sameSecond->getTimestamp().':'.$sameSecond->getTimestamp().':'.$newer->id,
            (string) $event->ordering_key,
        );
        $this->assertNotNull($event->applied_at);
        $this->assertNull($event->exception_classification);
        $this->assertSame(ShipmentStatus::LABEL_CREATED->value, $shipment->fresh()->status);
        $this->assertSame(0, ShipmentException::where('provider_event_id', $event->id)->count());
    }

    /**
     * #239: the reverse ordering direction. An event older than the
     * already-applied one must be retained as OUT_OF_ORDER_EVENT even when
     * its id is larger: the occurred_at component is compared first, before
     * the id. (Same-second smaller ids cannot occur through the processor
     * because provider event ids are auto-increment; the tuple contract is
     * pinned here through the occurred_at dimension.)
     */
    public function test_older_occurred_event_with_larger_id_is_out_of_order(): void
    {
        $shipment = $this->createShipment(ShipmentStatus::PENDING->value);
        $later = now();
        $earlier = $later->copy()->subSecond();

        $seedWebhook = $this->createInboxRow($shipment, 'picked_up', 'evt_seed_reverse_239', 'test_carrier', 'sandbox', $later, $later);
        $this->createAppliedProviderEvent($seedWebhook->id, $shipment->id, $later, 9);

        $older = $this->createInboxRow($shipment, 'label_created', 'evt_older_occurred_239', 'test_carrier', 'sandbox', $earlier, $earlier);

        $event = $this->processor()->process($older);

        $this->assertGreaterThan(9, $event->id);
        $this->assertNull($event->applied_at);
        $this->assertSame(ProviderEventExceptionType::OUT_OF_ORDER_EVENT->value, $event->exception_classification);
        $this->assertSame(ShipmentStatus::PENDING->value, $shipment->fresh()->status);
        $this->assertSame(1, ShipmentException::where('provider_event_id', $event->id)->count());
    }

    /**
     * #239 review: the canonical tie-breaker is the webhook-inbox id written
     * into `ordering_key`, not the provider-event row id. Seed an applied event
     * with a high inbox id but a low provider-event id; the newer inbox row has
     * a low inbox id but a higher provider-event id. Only the canonical id
     * classifies it as out of order.
     */
    public function test_ordering_tie_breaker_uses_webhook_inbox_id(): void
    {
        $shipment = $this->createShipment(ShipmentStatus::PENDING->value);
        $sameSecond = now();

        $newer = $this->createInboxRow($shipment, 'label_created', 'evt_tie_break_new_239', 'test_carrier', 'sandbox', $sameSecond, $sameSecond);
        $seedWebhook = $this->createInboxRow($shipment, 'label_created', 'evt_tie_break_seed_239', 'test_carrier', 'sandbox', $sameSecond, $sameSecond, 100);
        $this->createAppliedProviderEvent($seedWebhook->id, $shipment->id, $sameSecond, 9);

        $event = $this->processor()->process($newer);

        $this->assertGreaterThan(9, $event->id);
        $this->assertLessThan($seedWebhook->id, $event->webhook_event_id);
        $this->assertNull($event->applied_at);
        $this->assertSame(ProviderEventExceptionType::OUT_OF_ORDER_EVENT->value, $event->exception_classification);
        $this->assertSame(1, ShipmentException::where('provider_event_id', $event->id)->count());
    }

    private function processor(): ShippingProviderEventProcessor
    {
        return app(ShippingProviderEventProcessor::class);
    }

    private function bindRecordingService(): RecordingShipmentService
    {
        $recorder = app(RecordingShipmentService::class);
        app()->instance(ShipmentService::class, $recorder);

        return $recorder;
    }

    private function createShipment(string $status = ShipmentStatus::PENDING->value): Shipment
    {
        $user = User::create([
            'name' => 'Provider Event User',
            'email' => 'provider-event-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('password'),
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'name' => 'Provider Event Customer',
            'user_phone' => '01000000000',
            'user_email' => $user->email,
            'status' => 'pending',
            'payment_status' => Order::PAYMENT_STATUS_PENDING,
            'fulfillment_status' => 'pending',
            'price' => 100,
            'total_price' => 100,
            'payment_method' => 'cod',
            'address' => ['city' => 'Cairo'],
        ]);

        return Shipment::create([
            'order_id' => $order->id,
            'status' => $status,
            'provider_code' => 'test_carrier',
            'provider_mode' => 'sandbox',
        ]);
    }

    private function createInboxRow(
        Shipment $shipment,
        string $rawStatus,
        string $eventKey,
        string $providerCode = 'test_carrier',
        string $mode = 'sandbox',
        $occurredAt = null,
        $receivedAt = null,
        ?int $id = null,
    ): ShippingWebhookEvent {
        $attributes = [
            'provider_code' => $providerCode,
            'mode' => $mode,
            'account_code' => 'test-account',
            'webhook_version' => 'v1',
            'event_key' => $eventKey,
            'event_type' => 'shipment.status_changed',
            'provider_shipment_ref' => 'carrier-ref-154',
            'shipment_id' => $shipment->id,
            'redacted_payload' => [
                'status' => $rawStatus,
                'event_type' => 'shipment.status_changed',
            ],
            'raw_status' => $rawStatus,
            'status' => 'received',
            'received_at' => $receivedAt ?? now(),
            'occurred_at' => $occurredAt ?? now(),
        ];
        if ($id !== null) {
            $attributes['id'] = $id;
        }

        return ShippingWebhookEvent::create($attributes);
    }

    /**
     * Seed an already-applied provider event with an explicit id so the next
     * processor-created row jumps the digit-count boundary (9 -> 10).
     */
    private function createAppliedProviderEvent(
        int $webhookEventId,
        int $shipmentId,
        $at,
        int $id,
    ): void {
        DB::table('shipping_provider_events')->insert([
            'id' => $id,
            'webhook_event_id' => $webhookEventId,
            'shipment_id' => $shipmentId,
            'provider_code' => 'test_carrier',
            'mode' => 'sandbox',
            'account_code' => 'test-account',
            'provider_event_key' => 'evt_seed_239_'.$id,
            'raw_status' => 'label_created',
            'mapping_version' => '7',
            'mapped_status' => 'label_created',
            'payload_reference' => 'shipping_webhook_event:'.$webhookEventId,
            'payload_hash' => hash('sha256', 'seed-239-'.$id),
            'applied_at' => $at,
            'occurred_at' => $at,
            'received_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}
