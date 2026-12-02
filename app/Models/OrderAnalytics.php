<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Marvel\Database\Models\Order;

/**
 * Persists Google Analytics session and client identity snapshots for an Order.
 *
 * @property int $id
 * @property int $order_id
 * @property ?string $client_id
 * @property ?string $session_id
 * @property ?array $consent
 * @property ?\Carbon\Carbon $purchase_dispatched_at
 * @property ?int $purchase_response_status
 * @property ?string $purchase_response_body
 * @property ?\Carbon\Carbon $refund_dispatched_at
 * @property ?int $refund_response_status
 * @property ?string $refund_response_body
 * @property ?array<int, string> $refund_dispatched_ids
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read Order $order
 */
class OrderAnalytics extends Model
{
    protected $table = 'order_analytics';

    protected $fillable = [
        'order_id',
        'client_id',
        'session_id',
        'consent',
        'purchase_dispatched_at',
        'purchase_response_status',
        'purchase_response_body',
        'refund_dispatched_at',
        'refund_response_status',
        'refund_response_body',
        'refund_dispatched_ids',
    ];

    protected $casts = [
        'consent' => 'array',
        'purchase_dispatched_at' => 'datetime',
        'refund_dispatched_at' => 'datetime',
        'purchase_response_status' => 'integer',
        'refund_response_status' => 'integer',
        'refund_dispatched_ids' => 'array',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function isPurchaseDispatched(): bool
    {
        return $this->purchase_dispatched_at !== null;
    }

    /**
     * Whether the given refund identifier was already delivered to GA4.
     *
     * A refund event is idempotent per refund ID, so multiple partial refunds
     * on the same order can each be dispatched exactly once.
     */
    public function hasRefundDispatched(string $refundEventId): bool
    {
        if ($refundEventId === '') {
            return false;
        }

        return in_array($refundEventId, $this->refund_dispatched_ids ?? [], true);
    }
}
