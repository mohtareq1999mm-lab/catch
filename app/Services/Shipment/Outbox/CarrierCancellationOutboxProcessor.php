<?php

declare(strict_types=1);

namespace App\Services\Shipment\Outbox;

use App\Enums\Shipping\CarrierCapability;
use App\Enums\Shipping\ShippingOutboxOperationType;
use App\Exceptions\CarrierConfigurationException;
use App\Models\Shipping\ShippingOutbox;
use App\Services\Shipment\Contracts\CancelsCarrierShipments;
use App\Services\Shipment\CarrierGatewayFactory;

/**
 * Production processor for provider cancellation intents.
 *
 * The service calls this only after the outbox row and its local state change
 * have committed. Transport errors are deliberately allowed to escape so the
 * outbox service can classify ambiguous outcomes as UNKNOWN.
 */
final class CarrierCancellationOutboxProcessor implements ShippingOutboxProcessor
{
    public function __construct(private readonly CarrierGatewayFactory $factories) {}

    public function process(ShippingOutbox $outbox): ShippingOutboxResult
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
            // Configuration cannot become valid through retries. Fail the row
            // terminally instead of scheduling 25 identical provider lookups.
            return ShippingOutboxResult::terminalFailed('shipping.outbox.carrier_cancel_unsupported');
        }

        if (!$gateway instanceof CancelsCarrierShipments) {
            return ShippingOutboxResult::terminalFailed('shipping.outbox.carrier_cancel_unsupported');
        }

        $confirmation = $gateway->cancelShipment($externalId);
        if ($confirmation->providerCode !== $shipment->provider_code) {
            // The remote call already happened. Its provider identity is
            // ambiguous, so reconciliation must run before any second call.
            return ShippingOutboxResult::unknown('shipping.outbox.carrier_provider_mismatch');
        }

        return ShippingOutboxResult::succeeded([
            'provider_shipment_id' => $externalId,
            'provider_code' => $confirmation->providerCode,
        ]);
    }
}
