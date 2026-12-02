<?php

declare(strict_types=1);

namespace App\Listeners\Google;

use App\Enums\QueueName;
use App\Events\Refund\RefundProcessed;
use App\Services\Google\Ga4MeasurementProtocolService;
use App\Services\Google\GoogleIntegrationLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queued listener to dispatch authoritative GA4 `refund` event upon refund execution.
 *
 * Runs strictly after DB transaction commit via RefundProcessed's ShouldDispatchAfterCommit.
 */
class SendGa4RefundOnRefundProcessed implements ShouldQueue
{
    use InteractsWithQueue;

    public $afterCommit = true;

    public function __construct(
        private Ga4MeasurementProtocolService $measurementProtocolService,
        private GoogleIntegrationLogger $logger,
    ) {}

    public function viaQueue(): string
    {
        return QueueName::medium();
    }

    public function handle(RefundProcessed $event): void
    {
        $order = $event->order;
        $refund = $event->refund;

        if (! $order || ! $refund) {
            Log::warning('SendGa4RefundOnRefundProcessed skipped: null order or refund in event.');

            return;
        }

        try {
            $result = $this->measurementProtocolService->sendRefund(
                $order,
                (float) ($refund->amount ?? 0),
                $refund->id !== null ? (string) $refund->id : null,
            );

            // A contended or transiently failed dispatch must be retried by the
            // queue instead of being acknowledged as delivered.
            if ($this->shouldRetry($result)) {
                $this->release(30);
            }
        } catch (Throwable $e) {
            // Never log raw exception text: route it through the sanitizing logger.
            $this->logger->record([
                'service' => 'ga4_mp',
                'operation' => 'listener_send_refund',
                'status' => 'failed',
                'error_code' => 'ERR_LISTENER_EXCEPTION',
                'sanitized_message' => $e,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function shouldRetry(array $result): bool
    {
        $status = $result['status'] ?? null;

        if ($status === 'in_progress') {
            return true;
        }

        if ($status !== 'failed') {
            return false;
        }

        $code = $result['response_code'] ?? null;

        return $code === null || (int) $code >= 500 || (int) $code === 429;
    }
}
