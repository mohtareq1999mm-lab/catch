<?php

declare(strict_types=1);

namespace App\Support\Money;

use App\Models\Currency;

/**
 * Shared exact-money primitives for services that must never round or guess.
 *
 * Callers remain responsible for their own evidence rules (fraction-length
 * rejection vs trailing-zero canonicalisation) and for translating a null
 * result into their domain-specific fail-closed exception.
 */
final class ExactMoney
{
    private const MAX_DECIMAL_PLACES = 4;

    /** Currency precision metadata, or null when it is missing or unusable. */
    public static function currencyDecimalPlaces(string $code): ?int
    {
        $currency = Currency::query()->where('code', $code)->first();
        if ($currency === null || $currency->decimal_places === null) {
            return null;
        }

        $decimalPlaces = (int) $currency->decimal_places;

        return $decimalPlaces >= 0 && $decimalPlaces <= self::MAX_DECIMAL_PLACES
            ? $decimalPlaces
            : null;
    }

    /**
     * Normalised unsigned decimal string -> integer minor units.
     *
     * Rejects a fraction longer than the precision, pads shorter fractions,
     * strips leading zeros and checks PHP_INT_MAX without rounding or float
     * arithmetic. Returns null for any invalid input.
     */
    public static function minorUnits(string $normalizedDecimal, int $decimalPlaces): ?int
    {
        if ($decimalPlaces < 0 || $decimalPlaces > self::MAX_DECIMAL_PLACES) {
            return null;
        }

        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', $normalizedDecimal, $matches)) {
            return null;
        }

        $fraction = $matches[2] ?? '';
        if (strlen($fraction) > $decimalPlaces) {
            return null;
        }

        $digits = $decimalPlaces === 0
            ? $matches[1]
            : $matches[1].str_pad($fraction, $decimalPlaces, '0');
        $digits = ltrim($digits, '0') ?: '0';
        $max = (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)
        ) {
            return null;
        }

        return (int) $digits;
    }
}
