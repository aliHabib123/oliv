<?php

namespace Tests\Feature\Commerce;

use App\Services\Commerce\Data\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    public static function decimals(): array
    {
        return [
            'two-digit currency' => ['149.0', 'AED', 14900, '149.00'],
            'short fraction' => ['89.5', 'aed', 8950, '89.50'],
            'no fraction' => ['12', 'USD', 1200, '12.00'],
            'three-digit currency' => ['1.25', 'KWD', 1250, '1.250'],
            'zero-digit currency' => ['1500.0', 'JPY', 1500, '1500'],
            'rounds half up' => ['10.005', 'USD', 1001, '10.01'],
            'negative' => ['-5.10', 'SAR', -510, '-5.10'],
            'leading dot' => ['.99', 'USD', 99, '0.99'],
        ];
    }

    #[DataProvider('decimals')]
    public function test_converts_between_decimal_and_minor_units(string $decimal, string $currency, int $minor, string $back): void
    {
        $money = Money::fromDecimal($decimal, $currency);

        $this->assertSame($minor, $money->amount);
        $this->assertSame(strtoupper($currency), $money->currency);
        $this->assertSame($back, $money->toDecimal());
    }

    public function test_rejects_non_numeric_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromDecimal('12,50', 'AED');
    }

    public function test_serializes_as_amount_and_currency(): void
    {
        $this->assertSame(['amount' => 1250, 'currency' => 'AED'], (new Money(1250, 'aed'))->toArray());
    }
}
