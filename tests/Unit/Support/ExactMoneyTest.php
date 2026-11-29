<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Currency;
use App\Support\Money\ExactMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ExactMoneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_currency_decimal_places_returns_valid_metadata(): void
    {
        $this->createCurrency('KWD', 3);

        $this->assertSame(3, ExactMoney::currencyDecimalPlaces('KWD'));
    }

    public function test_currency_decimal_places_returns_null_when_the_currency_is_missing(): void
    {
        $this->assertNull(ExactMoney::currencyDecimalPlaces('USD'));
    }

    public function test_currency_decimal_places_returns_null_when_metadata_is_null(): void
    {
        $this->createCurrency('JOD', null);

        $this->assertNull(ExactMoney::currencyDecimalPlaces('JOD'));
    }

    public function test_currency_decimal_places_returns_null_when_precision_is_out_of_range(): void
    {
        $this->createCurrency('XYZ', 5);

        $this->assertNull(ExactMoney::currencyDecimalPlaces('XYZ'));
    }

    public function test_minor_units_pads_the_fraction_and_strips_leading_zeros(): void
    {
        $this->assertSame(10000, ExactMoney::minorUnits('100', 2));
        $this->assertSame(10025, ExactMoney::minorUnits('100.25', 2));
        $this->assertSame(40125, ExactMoney::minorUnits('00040.125', 3));
        $this->assertSame(7, ExactMoney::minorUnits('0007', 0));
    }

    public function test_minor_units_accepts_the_largest_integer_without_overflow(): void
    {
        $this->assertSame(PHP_INT_MAX, ExactMoney::minorUnits((string) PHP_INT_MAX, 0));
    }

    public function test_minor_units_returns_null_for_invalid_input(): void
    {
        $this->assertNull(ExactMoney::minorUnits('', 2));
        $this->assertNull(ExactMoney::minorUnits('  10.25  ', 2));
        $this->assertNull(ExactMoney::minorUnits('-10.25', 2));
        $this->assertNull(ExactMoney::minorUnits('10.', 2));
        $this->assertNull(ExactMoney::minorUnits('10.125', 2));
        $this->assertNull(ExactMoney::minorUnits('10.000', 0));
        $this->assertNull(ExactMoney::minorUnits('1e2', 2));
        $this->assertNull(ExactMoney::minorUnits('10.25', -1));
        $this->assertNull(ExactMoney::minorUnits('10.25', 5));
        $this->assertNull(ExactMoney::minorUnits('9223372036854775808', 0));
    }

    private function createCurrency(string $code, ?int $decimalPlaces): void
    {
        if ($decimalPlaces === null) {
            // The production schema defaults this column to 2; relax it only in
            // this test DB so the helper's null-metadata branch is exercised.
            DB::statement('ALTER TABLE currencies MODIFY decimal_places TINYINT UNSIGNED NULL DEFAULT 2');
        }

        Currency::create([
            'code' => $code,
            'name' => ['en' => $code],
            'decimal_places' => $decimalPlaces,
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }
}
