<?php

declare(strict_types=1);

namespace App\Services\Shipment\Contracts;

/**
 * Provider lookup seam for reconciling an ambiguous cancellation.
 *
 * Adapters opt in explicitly. An adapter that cannot answer must never be
 * treated as proof that the cancellation succeeded or that a retry is safe.
 */
interface ChecksCarrierCancellation
{
    public function cancellationConfirmed(string $externalShipmentId): bool;
}
