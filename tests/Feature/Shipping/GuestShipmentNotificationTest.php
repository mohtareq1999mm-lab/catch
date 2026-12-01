<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Events\Shipment\ShipmentStatusChanged;
use App\Models\GuestIdentity;
use App\Models\OrderTrackingEvent;
use App\Models\Shipment;
use App\Models\Shipping\ShipmentNotification;
use App\Services\Shipment\ShipmentNotificationRecorder;
use App\Support\UniqueViolation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Marvel\Database\Models\Order;
use Tests\TestCase;

class GuestShipmentNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        Config::set('services.shipment_notifications.recipient_secret', 'test-recipient-secret');
    }

    public function test_guest_order_records_pending_email_and_sms_intents_for_approved_milestones(): void
    {
        $order = $this->createGuestOrder();
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);

        foreach (['picked_up', 'out_for_delivery', 'delivered', 'failed_delivery', 'delayed'] as $status) {
            $timelineEventId = $this->timelineEvent($order->id, 'pending', $status);
            $event = $this->event($order, $shipment, $timelineEventId, 'pending', $status);

            app(ShipmentNotificationRecorder::class)->record($event);
        }

        $this->assertSame(10, ShipmentNotification::query()->count());
        $this->assertSame(5, ShipmentNotification::query()->where('channel', 'email')->count());
        $this->assertSame(5, ShipmentNotification::query()->where('channel', 'sms')->count());
        $this->assertSame(0, ShipmentNotification::query()->where('channel', 'push')->count());
        $this->assertTrue(ShipmentNotification::query()->where('recipient_type', 'guest_contact')->exists());
        $this->assertTrue(ShipmentNotification::query()->where('status', 'pending')->count() === 10);
    }

    public function test_missing_guest_contact_produces_skipped_record_with_reason(): void
    {
        $order = $this->createGuestOrder(['user_email' => null, 'user_phone' => '']);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        app(ShipmentNotificationRecorder::class)->record($event);

        $rows = ShipmentNotification::query()->orderBy('channel')->get();
        $this->assertSame(2, $rows->count());
        $this->assertTrue($rows->every(fn ($r) => $r->status === 'skipped'));
        $this->assertSame(['missing_email', 'missing_phone'], $rows->pluck('failure_reason')->all());
        $this->assertTrue($rows->every(fn ($r) => $r->recipient_contact_encrypted === null));
    }

    public function test_invalid_guest_contact_produces_skipped_record_with_reason(): void
    {
        $order = $this->createGuestOrder(['user_email' => 'not-an-email', 'user_phone' => 'abc']);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        app(ShipmentNotificationRecorder::class)->record($event);

        $rows = ShipmentNotification::query()->orderBy('channel')->get();
        $this->assertSame(2, $rows->count());
        $this->assertTrue($rows->every(fn ($r) => $r->status === 'skipped'));
        $this->assertSame(['invalid_email', 'invalid_phone'], $rows->pluck('failure_reason')->all());
        $this->assertTrue($rows->every(fn ($r) => $r->recipient_contact_encrypted === null));
    }

    public function test_key_version_rotation_preserves_guest_dedupe_and_new_events_use_current_version(): void
    {
        Config::set('recipient_identity.key_version', 'v1');
        $order = $this->createGuestOrder(['user_email' => 'rotate@example.test', 'user_phone' => '+201001112233']);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $firstTimeline = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $firstTimeline, 'pending', 'picked_up');
        $recorder = app(ShipmentNotificationRecorder::class);

        $recorder->record($event);
        $firstRows = ShipmentNotification::query()
            ->where('timeline_event_id', $firstTimeline)
            ->orderBy('channel')
            ->get();
        $this->assertCount(2, $firstRows);
        $this->assertTrue($firstRows->every(fn ($row) => $row->recipient_fingerprint_version === 'v1'));

        Config::set('recipient_identity.key_version', 'v2');
        $beforeReplay = ShipmentNotification::query()->count();
        $recorder->record($event);

        $this->assertSame($beforeReplay, ShipmentNotification::query()->count());
        $replayed = ShipmentNotification::query()
            ->where('timeline_event_id', $firstTimeline)
            ->orderBy('channel')
            ->get();
        $this->assertCount(2, $replayed);
        $this->assertSame($firstRows->pluck('id')->all(), $replayed->pluck('id')->all());
        $this->assertSame($firstRows->pluck('recipient_id')->all(), $replayed->pluck('recipient_id')->all());
        $this->assertSame($firstRows->pluck('dedupe_key')->all(), $replayed->pluck('dedupe_key')->all());
        $this->assertTrue($replayed->every(fn ($row) => $row->recipient_fingerprint_version === 'v1'));

        $secondTimeline = $this->timelineEvent($order->id, 'picked_up', 'out_for_delivery');
        $recorder->record($this->event($order, $shipment, $secondTimeline, 'picked_up', 'out_for_delivery'));

        $latest = ShipmentNotification::query()
            ->where('timeline_event_id', $secondTimeline)
            ->orderBy('channel')
            ->get();
        $this->assertCount(2, $latest);
        $this->assertTrue($latest->every(fn ($row) => $row->recipient_fingerprint_version === 'v2'));
        foreach ($latest as $index => $row) {
            $this->assertNotSame('rotate@example.test', $row->recipient_id);
            $this->assertStringNotContainsString('rotate@example.test', (string) $row->recipient_id);
            $this->assertSame(64, strlen((string) $row->recipient_id));
            $this->assertNotSame($firstRows[$index]->recipient_id, $row->recipient_id);
        }
    }

    public function test_duplicate_dedupe_key_with_different_recipient_id_is_rejected_by_database(): void
    {
        Config::set('recipient_identity.key_version', 'v1');
        $order = $this->createGuestOrder(['user_email' => 'dedupe@example.test', 'user_phone' => '']);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        app(ShipmentNotificationRecorder::class)->record($event);
        $initial = ShipmentNotification::query()->where('channel', 'email')->firstOrFail();
        $this->assertNotNull($initial->dedupe_key);

        try {
            // A concurrent v2 writer computes a different versioned recipient_id
            // but must not be able to claim the same versionless dedupe key.
            ShipmentNotification::query()->create([
                'shipment_id' => $initial->shipment_id,
                'timeline_event_id' => $initial->timeline_event_id,
                'channel' => $initial->channel,
                'recipient_type' => $initial->recipient_type,
                'recipient_id' => hash('sha256', 'v2-rotated-recipient'),
                'recipient_fingerprint_version' => 'v2',
                'status' => $initial->status,
                'dedupe_key' => $initial->dedupe_key,
                'payload' => $initial->payload,
            ]);
            $this->fail('A duplicate dedupe_key with a different recipient_id was accepted.');
        } catch (QueryException $e) {
            $this->assertTrue(UniqueViolation::detect($e), 'Expected a unique-constraint violation.');
        }

        $this->assertSame(1, ShipmentNotification::query()->where('channel', 'email')->count());
        $stored = ShipmentNotification::query()->where('channel', 'email')->firstOrFail();
        $this->assertSame($initial->recipient_id, $stored->recipient_id);
        $this->assertSame($initial->dedupe_key, $stored->dedupe_key);
    }

    public function test_skipped_guest_rows_dedupe_across_key_version_rotation(): void
    {
        Config::set('recipient_identity.key_version', 'v1');
        $order = $this->createGuestOrder(['user_email' => 'not-an-email', 'user_phone' => '']);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');
        $recorder = app(ShipmentNotificationRecorder::class);

        $recorder->record($event);
        $initial = ShipmentNotification::query()->where('channel', 'email')->firstOrFail();
        $this->assertSame('skipped', $initial->status);
        $this->assertSame('v1', $initial->recipient_fingerprint_version);
        $this->assertNotNull($initial->dedupe_key);

        Config::set('recipient_identity.key_version', 'v2');
        $recorder->record($event);

        $rows = ShipmentNotification::query()->where('channel', 'email')->get();
        $this->assertCount(1, $rows);
        $stored = $rows->firstOrFail();
        $this->assertSame($initial->id, $stored->id);
        $this->assertSame($initial->recipient_id, $stored->recipient_id);
        $this->assertSame('v1', $stored->recipient_fingerprint_version);
        $this->assertSame($initial->dedupe_key, $stored->dedupe_key);
    }

    public function test_invalid_recipient_key_version_fails_closed_without_writing_notifications(): void
    {
        app()->setLocale('ar');
        Config::set('recipient_identity.key_version', 'v1/bad');
        $order = $this->createGuestOrder();
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        $expected = __('validation.recipient_identity.invalid_key_version');
        $this->assertNotSame('validation.recipient_identity.invalid_key_version', $expected);

        try {
            app(ShipmentNotificationRecorder::class)->record($event);
            $this->fail('Invalid recipient identity key version was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame($expected, $e->getMessage());
            $this->assertSame($expected, $e->errors()['key_version'][0]);
        }

        $this->assertSame(0, ShipmentNotification::query()->count());
    }

    public function test_plaintext_contacts_never_appear_in_notification_payload_or_failure_reason(): void
    {
        $email = 'secret-guest@example.test';
        $phone = '+201001112233';
        $order = $this->createGuestOrder(['user_email' => $email, 'user_phone' => $phone]);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        app(ShipmentNotificationRecorder::class)->record($event);

        $rawRows = DB::table('shipment_notifications')->orderBy('channel')->get();
        $this->assertSame(2, $rawRows->count());
        foreach ($rawRows as $rawRow) {
            $serializedRaw = json_encode((array) $rawRow);
            $this->assertStringNotContainsString($email, (string) $serializedRaw);
            $this->assertStringNotContainsString($phone, (string) $serializedRaw);
            $this->assertSame('pending', $rawRow->status);
            $this->assertNotNull($rawRow->recipient_contact_encrypted);
            $this->assertNotSame($email, $rawRow->recipient_contact_encrypted);
            $this->assertNotSame($phone, $rawRow->recipient_contact_encrypted);

            $decrypted = \Illuminate\Support\Facades\Crypt::decryptString((string) $rawRow->recipient_contact_encrypted);
            $this->assertTrue(in_array($decrypted, [$email, $phone], true));
        }

        foreach (ShipmentNotification::query()->get() as $row) {
            $serialized = json_encode($row->toArray());
            $this->assertStringNotContainsString($email, (string) $serialized);
            $this->assertStringNotContainsString($phone, (string) $serialized);
            $this->assertStringNotContainsString('secret-guest', (string) $serialized);
            $this->assertStringNotContainsString('recipient_contact_encrypted', (string) $serialized);
            $this->assertIsArray($row->payload);
            $this->assertSame($order->id, $row->payload['order_id']);
            $this->assertNull($row->failure_reason);
        }
    }

    public function test_guest_non_approved_milestone_records_no_guest_rows_and_leaves_legacy_notifications_unchanged(): void
    {
        $order = $this->createGuestOrder();
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $legacyBefore = DB::table('order_notifications')->count();
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'in_transit');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'in_transit');

        app(ShipmentNotificationRecorder::class)->record($event);

        $this->assertSame(0, ShipmentNotification::query()->count());
        $this->assertSame($legacyBefore, DB::table('order_notifications')->count());
    }

    public function test_missing_recipient_secret_fails_closed_in_non_local_env(): void
    {
        Config::set('app.env', 'production');
        Config::set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        Config::set('services.shipment_notifications.recipient_secret', '');

        $order = $this->createGuestOrder();
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        app(ShipmentNotificationRecorder::class)->record($event);

        $rows = ShipmentNotification::query()->orderBy('channel')->get();
        $this->assertSame(2, $rows->count());
        $this->assertTrue($rows->every(fn ($r) => $r->status === 'skipped'));
        $this->assertSame(['missing_recipient_secret', 'missing_recipient_secret'], $rows->pluck('failure_reason')->all());
        $this->assertTrue($rows->every(fn ($r) => $r->recipient_contact_encrypted === null));
        $serialized = json_encode($rows->toArray());
        $this->assertStringNotContainsString('guest@example.test', (string) $serialized);
        $this->assertStringNotContainsString('+201001112233', (string) $serialized);
    }

    public function test_missing_recipient_secret_fails_closed_without_app_key_fallback(): void
    {
        Config::set('app.env', 'local');
        Config::set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        Config::set('services.shipment_notifications.recipient_secret', '');

        $order = $this->createGuestOrder();
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'picked_up');

        app(ShipmentNotificationRecorder::class)->record($event);

        $rows = ShipmentNotification::query()->orderBy('channel')->get();
        $this->assertSame(2, $rows->count());
        $this->assertTrue($rows->every(fn ($r) => $r->status === 'skipped'));
        $this->assertSame(['missing_recipient_secret', 'missing_recipient_secret'], $rows->pluck('failure_reason')->all());
    }

    public function test_skipped_guest_fingerprints_do_not_collide_across_timeline_events(): void
    {
        $order = $this->createGuestOrder(['user_email' => null, 'user_phone' => '']);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $firstTimeline = $this->timelineEvent($order->id, 'pending', 'picked_up');
        $secondTimeline = $this->timelineEvent($order->id, 'picked_up', 'out_for_delivery');

        app(ShipmentNotificationRecorder::class)->record($this->event($order, $shipment, $firstTimeline, 'pending', 'picked_up'));
        app(ShipmentNotificationRecorder::class)->record($this->event($order, $shipment, $secondTimeline, 'picked_up', 'out_for_delivery'));

        $this->assertSame(4, ShipmentNotification::query()->count());
        $this->assertSame(2, ShipmentNotification::query()->where('timeline_event_id', $firstTimeline)->count());
        $this->assertSame(2, ShipmentNotification::query()->where('timeline_event_id', $secondTimeline)->count());
        $firstIds = ShipmentNotification::query()->where('timeline_event_id', $firstTimeline)->pluck('recipient_id')->sort()->values()->all();
        $secondIds = ShipmentNotification::query()->where('timeline_event_id', $secondTimeline)->pluck('recipient_id')->sort()->values()->all();
        $this->assertNotSame($firstIds, $secondIds);
    }

    public function test_legacy_registered_user_notification_behavior_is_unchanged(): void
    {
        $user = \Marvel\Database\Models\User::create([
            'name' => 'Notify User',
            'email' => 'notify-user@example.test',
            'password' => bcrypt('password'),
        ]);
        $order = Order::query()->forceCreate([
            'tracking_number' => 'TRK-' . Str::upper(Str::random(8)),
            'user_id' => $user->id,
        ]);
        $shipment = Shipment::query()->create(['order_id' => $order->id, 'status' => 'pending']);
        $timelineEventId = $this->timelineEvent($order->id, 'pending', 'in_transit');
        $event = $this->event($order, $shipment, $timelineEventId, 'pending', 'in_transit');

        app(ShipmentNotificationRecorder::class)->record($event);

        $this->assertSame(3, ShipmentNotification::query()->where('timeline_event_id', $timelineEventId)->count());
        $this->assertTrue(ShipmentNotification::query()->where('recipient_type', 'user')->where('recipient_id', (string) $user->id)->exists());
        $this->assertSame(0, DB::table('order_notifications')->count());
    }

    private function createGuestOrder(array $overrides = []): Order
    {
        $guest = GuestIdentity::query()->create([
            'token_hash' => hash('sha256', Str::random(40)),
            'expires_at' => now()->addDay(),
        ]);

        $defaults = [
            'tracking_number' => 'TRK-' . Str::upper(Str::random(8)),
            'guest_id' => $guest->id,
            'user_id' => null,
            'user_email' => 'guest@example.test',
            'user_phone' => '+201001112233',
        ];

        return Order::query()->forceCreate(array_merge($defaults, $overrides));
    }

    private function timelineEvent(int $orderId, string $old, string $new): int
    {
        return DB::table('order_tracking_events')->insertGetId([
            'order_id' => $orderId,
            'event_type' => 'shipment.status_changed',
            'old_status' => $old,
            'new_status' => $new,
            'source' => 'direct',
            'actor_type' => 'system',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function event(Order $order, Shipment $shipment, int $timelineEventId, string $old, string $new): ShipmentStatusChanged
    {
        return new ShipmentStatusChanged(
            order: $order,
            oldStatus: $old,
            newStatus: $new,
            timelineEventId: $timelineEventId,
            shipmentId: $shipment->id,
            orderId: $order->id,
            source: 'direct',
        );
    }
}
