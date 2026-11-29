<?php

declare(strict_types=1);

namespace App\Enums\Shipping;

/**
 * #161: fixed webhook-to-shipment match states persisted by the inbox.
 */
enum ShippingWebhookMatchStatus: string
{
    case MATCHED = 'matched';
    case MATCHED_UUID = 'matched_uuid';
    case MATCHED_MANUAL = 'matched_manual';
    case AMBIGUOUS = 'ambiguous';
    case UNMATCHED = 'unmatched';

    /** Internal sentinel used while trying the next matching strategy. */
    case UNRESOLVED = 'unresolved';

    public function isCorrectable(): bool
    {
        return $this === self::UNMATCHED || $this === self::AMBIGUOUS;
    }
}
