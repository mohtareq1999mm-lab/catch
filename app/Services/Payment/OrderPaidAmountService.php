<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\CollectibleCodAmount;
use App\Exceptions\CodAmountEvidenceException;
use App\Models\Currency;
use App\Services\Refund\RefundService;
use App\Support\Money\ExactMoney;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\Refund;
use Marvel\Database\Models\Transaction;

/**
 * #150/#168: shared read-only authority for collectible COD money.
 *
 * #168 eligibility gate: COD collectible is computed only when
 * payment_method is exactly 'cod'. Ineligible methods (online,
 * pay_at_cashier, legacy null/unknown) snapshot zero and never reach the
 * COD formula. The gate runs before the COD amount and evidence calculation,
 * so ineligible rows cannot fail on missing capture/refund evidence. Snapshot
 * currency/precision metadata is normalized separately and never calculates money.
 *
 * Evidence is restricted to the Marvel order (grand total and currency),
 * the latest qualifying captured Marvel transaction, and the refund ledger.
 * Canonical approved refunds
 * are the single authority whenever at least one exists. Only when no
 * canonical row exists are executed legacy gateway_response['_refunds'] rows
 * consulted, so a refund cannot be counted twice by appearing in both places.
 *
 * No client amount, fee rule, tax rule, currency conversion, fallback paid
 * total, or default currency is accepted. Ambiguous evidence fails closed.
 */
final class OrderPaidAmountService
{
    /** Paid statuses that represent money that was actually captured. */
    private const CAPTURED_STATUSES = ['paid', 'partially_refunded', 'refunded'];

    /** A present capture_state must prove success; unknowns are not money. */
    private const SUCCESSFUL_CAPTURE_STATES = ['succeeded'];

    /** Order payment states that claim captured money must prove it with a row. */
    private const PAID_CLAIM_STATUSES = [
        Order::PAYMENT_STATUS_SUCCESS,
        Order::PAYMENT_STATUS_REFUNDED,
    ];

    /** #124/#168: exact COD allowlist. */
    private const COD_PAYMENT_METHOD = 'cod';

    public function forOrder(Order|int $order): CollectibleCodAmount
    {
        $order = $this->resolveOrder($order);

        // #124/#168: eligibility is an exact-match gate and runs before any
        // currency, precision, evidence, or collectible-formula work.
        if (! $this->isCodPaymentMethod($order)) {
            return $this->ineligibleSnapshot($order);
        }

        $currencyCode = $this->currencyCode($order);
        $decimalPlaces = $this->decimalPlaces($currencyCode);

        $orderTotalMinor = $this->toMinorUnits($this->rawAmount($order, 'total_price'), $decimalPlaces);
        $capturedMinor = $this->capturedMinor($order, $currencyCode, $decimalPlaces);
        $refundedMinor = $this->refundedMinor($order, $currencyCode, $decimalPlaces);

        if ($refundedMinor > $capturedMinor) {
            throw CodAmountEvidenceException::inconsistentEvidence();
        }

        return new CollectibleCodAmount(
            orderId: (int) $order->getKey(),
            currencyCode: $currencyCode,
            decimalPlaces: $decimalPlaces,
            orderTotalMinor: $orderTotalMinor,
            capturedMinor: $capturedMinor,
            refundedMinor: $refundedMinor,
            collectibleMinor: $orderTotalMinor - $capturedMinor + $refundedMinor,
        );
    }

    private function isCodEligible(Order $order): bool
    {
        // Exact canonical value only; normalization would admit legacy variants.
        return $order->payment_method === self::COD_PAYMENT_METHOD;
    }

    /**
     * Metadata-only zero snapshot for ineligible methods. Currency and precision
     * are normalized for display; no amount or evidence calculation is performed.
     */
    private function ineligibleSnapshot(Order $order): CollectibleCodAmount
    {
        $currencyCode = strtoupper(trim((string) ($order->currency_code ?? '')));
        $decimalPlaces = 0;
        if (preg_match('/^[A-Z]{3}$/', $currencyCode)) {
            $decimalPlaces = ExactMoney::currencyDecimalPlaces($currencyCode) ?? 0;
        } else {
            $currencyCode = '';
        }

        return new CollectibleCodAmount(
            orderId: (int) $order->getKey(),
            currencyCode: $currencyCode,
            decimalPlaces: $decimalPlaces,
            orderTotalMinor: 0,
            capturedMinor: 0,
            refundedMinor: 0,
            collectibleMinor: 0,
        );
    }

    private function resolveOrder(Order|int $order): Order
    {
        if ($order instanceof Order) {
            if (!$order->exists) {
                throw CodAmountEvidenceException::missingOrder();
            }

            return $order;
        }

        if ($order <= 0) {
            throw CodAmountEvidenceException::missingOrder();
        }

        $resolved = Order::query()->find($order);
        if ($resolved === null) {
            throw CodAmountEvidenceException::missingOrder();
        }

        return $resolved;
    }

    private function currencyCode(Order $order): string
    {
        $code = strtoupper(trim((string) ($order->currency_code ?? '')));
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            throw CodAmountEvidenceException::missingCurrency();
        }

        return $code;
    }

    private function isCodPaymentMethod(Order $order): bool
    {
        return is_string($order->payment_method) && $order->payment_method === self::COD_PAYMENT_METHOD;
    }

    private function decimalPlaces(string $currencyCode): int
    {
        $decimalPlaces = ExactMoney::currencyDecimalPlaces($currencyCode);
        if ($decimalPlaces !== null) {
            return $decimalPlaces;
        }

        // Preserve the distinct fail-closed messages for missing metadata and
        // for an out-of-range precision value.
        $currency = Currency::query()->where('code', $currencyCode)->first();
        if ($currency === null || $currency->decimal_places === null) {
            throw CodAmountEvidenceException::missingPrecision();
        }

        throw CodAmountEvidenceException::invalidPrecision();
    }

    private function capturedMinor(Order $order, string $currencyCode, int $decimalPlaces): int
    {
        $captured = $this->qualifyingCapturedTransactions($order, $currencyCode, $decimalPlaces);

        if ($captured === [] && in_array((string) $order->payment_status, self::PAID_CLAIM_STATUSES, true)) {
            throw CodAmountEvidenceException::missingPaidEvidence();
        }

        return $captured === [] ? 0 : $captured[array_key_first($captured)]['minor'];
    }

    /**
     * Qualifying captured transactions ordered by recency, matching the
     * order->transactions()->latest() rule used by PaymentCompletionService's
     * duplicate detection. Only the first (latest) row is authoritative for
     * collectible COD; older distinct captures are not summed.
     *
     * Duplicate rows sharing one stable identity are counted once, and a
     * conflicting duplicate amount fails closed. Captures lacking both stable
     * identities cannot be proven distinct; any ambiguous no-identity evidence
     * fails closed (AC2/AC4).
     *
     * Identity key: gateway_transaction_id, then idempotency_key.
     *
     * @return array<string, array{id: int, minor: int}>
     */
    private function qualifyingCapturedTransactions(Order $order, string $currencyCode, int $decimalPlaces): array
    {
        $captured = [];
        $ambiguousNoIdentity = 0;

        Transaction::query()
            ->where('order_id', $order->getKey())
            ->whereIn('status', self::CAPTURED_STATUSES)
            ->latest()
            ->orderBy('id', 'desc')
            ->get()
            ->each(function (Transaction $transaction) use ($order, $currencyCode, $decimalPlaces, &$captured, &$ambiguousNoIdentity): void {
                $state = strtolower(trim((string) ($transaction->capture_state ?? '')));
                if ($state !== '' && !in_array($state, self::SUCCESSFUL_CAPTURE_STATES, true)) {
                    return;
                }

                $this->assertTransactionEvidenceBelongsToOrder($transaction, $order, $currencyCode);

                $minor = $this->toMinorUnits(
                    $this->rawAmount($transaction, 'amount'),
                    $decimalPlaces
                );

                $identity = $this->captureIdentity($transaction);
                if ($identity === null) {
                    $ambiguousNoIdentity++;
                    if ($ambiguousNoIdentity > 1) {
                        throw CodAmountEvidenceException::inconsistentEvidence();
                    }

                    $identity = 'transaction:'.(int) $transaction->getKey();
                }

                if (isset($captured[$identity])) {
                    if ($captured[$identity]['minor'] !== $minor) {
                        throw CodAmountEvidenceException::inconsistentEvidence();
                    }

                    // Duplicate evidence row for same capture identity: ignore, do not inflate.
                    return;
                }

                $captured[$identity] = [
                    'id' => (int) $transaction->getKey(),
                    'minor' => $minor,
                ];
            });

        return $captured;
    }

    private function captureIdentity(Transaction $transaction): ?string
    {
        $gatewayId = trim((string) ($transaction->gateway_transaction_id ?? ''));
        if ($gatewayId !== '') {
            return 'gateway:'.$gatewayId;
        }

        $idempotencyKey = trim((string) ($transaction->idempotency_key ?? ''));
        if ($idempotencyKey !== '') {
            return 'idempotency:'.$idempotencyKey;
        }

        return null;
    }

    private function assertTransactionEvidenceBelongsToOrder(Transaction $transaction, Order $order, string $currencyCode): void
    {
        $transactionOrderId = (int) ($transaction->order_id ?? 0);
        if ($transactionOrderId !== (int) $order->getKey()) {
            throw CodAmountEvidenceException::inconsistentEvidence();
        }

        $transactionCurrency = strtoupper(trim((string) ($transaction->currency ?? '')));
        if ($transactionCurrency !== $currencyCode) {
            throw CodAmountEvidenceException::mixedCurrency();
        }
    }

    /**
     * Canonical approved refunds are the single authority whenever at least
     * one exists. Each row is counted once by its primary-key identity, never
     * by amount, and legacy gateway ledger entries are ignored rather than
     * added a second time. Legacy entries are consulted only when the
     * canonical ledger is empty.
     */
    private function refundedMinor(Order $order, string $currencyCode, int $decimalPlaces): int
    {
        $refunds = Refund::query()
            ->where('order_id', $order->getKey())
            ->where('status', RefundService::STATUS_APPROVED)
            ->orderBy('id')
            ->get();

        if ($refunds->isNotEmpty()) {
            $refundedMinor = 0;
            foreach ($refunds as $refund) {
                $refundCurrency = strtoupper(trim((string) (
                    $refund->getRawOriginal('currency') ?? $refund->currency ?? ''
                )));
                if ($refundCurrency !== $currencyCode) {
                    throw CodAmountEvidenceException::mixedCurrency();
                }

                $refundedMinor += $this->toMinorUnits(
                    $this->rawAmount($refund, 'amount'),
                    $decimalPlaces
                );
            }

            return $refundedMinor;
        }

        return $this->legacyRefundedMinor($order, $currencyCode, $decimalPlaces);
    }

    /**
     * Executed provider-ledger refunds on captured transactions. PaymentRefundService
     * writes these only after a successful provider call; each entry is counted
     * once by stable identity (id, then idempotency key, then provider reference);
     * duplicate identities with conflicting amounts fail closed.
     */
    private function legacyRefundedMinor(Order $order, string $currencyCode, int $decimalPlaces): int
    {
        $refundedMinor = 0;
        $identities = [];

        Transaction::query()
            ->where('order_id', $order->getKey())
            ->whereIn('status', self::CAPTURED_STATUSES)
            ->orderBy('id')
            ->each(function (Transaction $transaction) use ($order, $currencyCode, $decimalPlaces, &$refundedMinor, &$identities): void {
                $state = strtolower(trim((string) ($transaction->capture_state ?? '')));
                if ($state !== '' && !in_array($state, self::SUCCESSFUL_CAPTURE_STATES, true)) {
                    return;
                }

                $this->assertTransactionEvidenceBelongsToOrder($transaction, $order, $currencyCode);

                $response = $transaction->gateway_response;
                if (!is_array($response)) {
                    return;
                }

                $ledger = $response['_refunds'] ?? [];
                if (!is_array($ledger)) {
                    return;
                }

                foreach ($ledger as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }

                    $identity = $this->legacyRefundIdentity($entry);
                    if ($identity === null) {
                        throw CodAmountEvidenceException::inconsistentEvidence();
                    }
                    $entryCurrency = strtoupper(trim((string) ($entry['currency'] ?? '')));
                    if ($entryCurrency !== $currencyCode) {
                        throw CodAmountEvidenceException::mixedCurrency();
                    }

                    $minor = $this->toMinorUnits($entry['amount'] ?? null, $decimalPlaces);
                    if (isset($identities[$identity])) {
                        if ($identities[$identity] !== $minor) {
                            throw CodAmountEvidenceException::inconsistentEvidence();
                        }

                        continue;
                    }
                    $identities[$identity] = $minor;

                    $refundedMinor += $minor;
                }
            });

        return $refundedMinor;
    }

    private function legacyRefundIdentity(array $entry): ?string
    {
        foreach ([
            ['id', 'id:'],
            ['idempotency_key', 'idempotency:'],
            ['provider_ref', 'provider:'],
        ] as [$field, $prefix]) {
            $value = $entry[$field] ?? null;
            if (!is_int($value) && !is_string($value)) {
                continue;
            }

            $value = trim((string) $value);
            if ($value !== '') {
                return $prefix.$value;
            }
        }

        return null;
    }

    private function rawAmount(Order|Refund|Transaction $model, string $column): mixed
    {
        $raw = $model->getRawOriginal($column);

        return $raw ?? $model->{$column};
    }

    /**
     * Exact decimal string -> integer minor units. Ints, finite floats and
     * strings are normalised without rounding; trailing fractional zeros are
     * canonicalised because MySQL stores money with fixed scale, but a
     * non-zero fraction beyond the currency's precision is never rounded.
     * Padding and the PHP_INT_MAX guard are delegated to ExactMoney.
     */
    private function toMinorUnits(mixed $amount, int $decimalPlaces): int
    {
        if (is_float($amount) && !is_finite($amount)) {
            throw CodAmountEvidenceException::invalidAmount();
        }

        if (!is_int($amount) && !is_float($amount) && !is_string($amount)) {
            throw CodAmountEvidenceException::invalidAmount();
        }

        $raw = $this->exactDecimalString($amount);
        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', $raw, $matches)) {
            throw CodAmountEvidenceException::invalidAmount();
        }

        $fraction = rtrim($matches[2] ?? '', '0');
        if (strlen($fraction) > $decimalPlaces) {
            throw CodAmountEvidenceException::invalidAmount();
        }

        $normalized = $fraction === '' ? $matches[1] : $matches[1].'.'.$fraction;
        $minorUnits = ExactMoney::minorUnits($normalized, $decimalPlaces);
        if ($minorUnits === null) {
            throw CodAmountEvidenceException::invalidAmount();
        }

        return $minorUnits;
    }

    private function exactDecimalString(int|float|string $amount): string
    {
        if (is_string($amount)) {
            return trim($amount);
        }
        if (is_int($amount)) {
            return (string) $amount;
        }

        try {
            return (string) json_encode($amount, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw CodAmountEvidenceException::invalidAmount();
        }
    }
}
