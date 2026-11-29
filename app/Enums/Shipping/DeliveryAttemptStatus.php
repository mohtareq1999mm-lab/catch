<?php

declare(strict_types=1);

namespace App\Enums\Shipping;

enum DeliveryAttemptStatus: string
{
    case DELIVERED = 'delivered';
    case CUSTOMER_UNAVAILABLE = 'customer_unavailable';
    case WRONG_ADDRESS = 'wrong_address';
    case REFUSED = 'refused';
    case CASH_NOT_READY = 'cash_not_ready';
    case OTHER = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case) => $case->value, self::cases());
    }

    public function requiresReason(): bool
    {
        return $this === self::OTHER;
    }

    /**
     * Pure taxonomy normalization: trim inputs, preserve invalid status text for
     * FormRequest validation, and strip reasons that must not be persisted.
     *
     * @param array<string,mixed> $input
     * @return array{status:?string,failure_reason:?string}
     */
    public static function normalizeAttempt(array $input): array
    {
        $rawStatus = is_string($input['status'] ?? null) ? trim($input['status']) : '';
        $status = self::tryFrom($rawStatus);

        $rawReason = is_string($input['failure_reason'] ?? null) ? trim($input['failure_reason']) : null;
        $reason = ($rawReason === null || $rawReason === '') ? null : $rawReason;

        return [
            'status' => $status?->value ?? ($rawStatus === '' ? null : $rawStatus),
            'failure_reason' => $status === null || $status === self::DELIVERED ? null : $reason,
        ];
    }
}
