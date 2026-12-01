<?php

declare(strict_types=1);

namespace App\Services\Shipment\Outbox;

use App\Enums\Shipping\CarrierCapability;
use App\Enums\Shipping\ShippingOutboxOperationType;
use App\Exceptions\CarrierConfigurationException;
use App\Models\Shipping\ShippingOutbox;
use App\Services\Shipment\Contracts\ChecksCarrierCancellation;
use App\Services\Shipment\CarrierGatewayFactory;

/**
 * Reconciles an ambiguous provider cancellation by provider lookup.
 *
 * A provider adapter that cannot answer leaves the row UNKNOWN; it is never
 * treated as proof of success and never releases a blind retry.
 */
final class CarrierCancellationOutboxReconciler implements ShippingOutboxReconciler
{
    public function __construct(private readonly CarrierGatewayFactory $factories) {}

    public function reconcile(ShippingOutbox $outbox): ShippingOutboxResult
    {
        if ($outbox->operation !== ShippingOutboxOperationType::PROVIDER_CANCEL_SHIPMENT->value) {
            return ShippingOutboxResult::failed('shipping.outbox.unsupported_operation');
        }

        $shipment = ShippingOutboxTarget::shipment($outbox);
        if ($shipment === null) {
            return ShippingOutboxResult::failed('shipping.outbox.shipment_missing');
        }

        $externalId = ShippingOutboxTarget::externalShipmentId($outbox, $shipment);

        try {
            $gateway = $this->factories->makeForShipment($shipment, CarrierCapability::CANCEL_SHIPMENT);
        } catch (CarrierConfigurationException) {
            // No reliable lookup can be constructed. Keep the row UNKNOWN for
            // audited manual resolution; never release a blind retry.
            return ShippingOutboxResult::unknown('shipping.outbox.carrier_lookup_unsupported');
        }

        if (!$gateway instanceof ChecksCarrierCancellation) {
            return ShippingOutboxResult::unknown('shipping.outbox.carrier_lookup_unsupported');
        }

        return $gateway->cancellationConfirmed($externalId)
            ? ShippingOutboxResult::succeeded(['provider_shipment_id' => $externalId])
            : ShippingOutboxResult::retry('shipping.outbox.carrier_cancellation_absent');
    }
}
