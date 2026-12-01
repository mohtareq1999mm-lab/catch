<?php

declare(strict_types=1);

namespace Tests\Support\Shipping;

use App\DTOs\Shipping\CarrierGatewayContext;
use App\DTOs\Shipping\CarrierShipment;
use App\Enums\Shipping\CarrierCapability;
use App\Services\Shipment\Contracts\CarrierGatewayContract;
use App\Services\Shipment\Contracts\CancelsCarrierShipments;
use App\Services\Shipment\Contracts\ChecksCarrierCancellation;
use RuntimeException;

/**
 * #187: deterministic cancellation double. `fail` simulates the provider
 * refusing the cancellation; otherwise the gateway confirms cancellation.
 */
class ConfirmingCancellationGateway implements CarrierGatewayContract, CancelsCarrierShipments, ChecksCarrierCancellation
{
    public static bool $fail = false;
    public static bool $cancellationConfirmed = true;
    public static ?string $confirmationProviderCode = null;
    public static int $calls = 0;
    public static int $lookupCalls = 0;
    public static string $lastExternalId = '';

    public function __construct(private readonly CarrierGatewayContext $context) {}

    public function context(): CarrierGatewayContext
    {
        return $this->context;
    }

    /** @return list<CarrierCapability> */
    public function capabilities(): array
    {
        return [CarrierCapability::CANCEL_SHIPMENT];
    }

    public function cancelShipment(string $externalShipmentId): CarrierShipment
    {
        self::$calls++;
        self::$lastExternalId = $externalShipmentId;

        if (self::$fail) {
            throw new RuntimeException('provider rejected cancellation');
        }

        return new CarrierShipment(
            self::$confirmationProviderCode ?? $this->context->providerCode,
            $this->context->mode,
            ['shipment_id' => $externalShipmentId],
            null,
            'redacted://shipping/cancel/local-test',
        );
    }

    public function cancellationConfirmed(string $externalShipmentId): bool
    {
        self::$lookupCalls++;
        self::$lastExternalId = $externalShipmentId;

        return self::$cancellationConfirmed;
    }
}
