<?php

declare(strict_types=1);

namespace App\Services\Shipment\Outbox;

use App\Models\Shipment;
use App\Models\Shipping\ShippingOutbox;

/**
 * Resolves the durable identifiers an outbox processor is allowed to use.
 *
 * Outbox payloads are references only; all business data must be re-read from
 * the authoritative row at processing time.
 */
final class ShippingOutboxTarget
{
    public static function shipment(ShippingOutbox $outbox): ?Shipment
    {
        return Shipment::query()->find((int) $outbox->aggregate_id);
    }

    public static function externalShipmentId(ShippingOutbox $outbox, ?Shipment $shipment = null): string
    {
        $payloadId = $outbox->payload['provider_shipment_id'] ?? null;
        if (is_int($payloadId) && $payloadId > 0) {
            return (string) $payloadId;
        }
        if (is_string($payloadId) && trim($payloadId) !== '') {
            return trim($payloadId);
        }

        $tracking = $shipment?->tracking_number;
        if (is_string($tracking) && trim($tracking) !== '') {
            return trim($tracking);
        }

        return (string) $outbox->aggregate_id;
    }
}
