<?php

namespace Tests\Unit;

use App\Support\CurrencyExponent;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CurrencyExponentTest extends TestCase
{
    public function test_exponents(): void
    {
        $this->assertSame([2, 2, 3, 3, 3, 0], array_map(CurrencyExponent::for(...), ['AED', 'usd', 'KWD', 'BHD', 'omr', 'JPY']));
    }

    public function test_to_and_from_minor_units(): void
    {
        $this->assertSame(6000, CurrencyExponent::toMinor('60', 'AED'));
        $this->assertSame(6025, CurrencyExponent::toMinor('60.25', 'AED'));
        $this->assertSame(6020, CurrencyExponent::toMinor('60.200', 'AED'), 'Trailing zeros are not extra decimals.');
        $this->assertSame(10505, CurrencyExponent::toMinor('10.505', 'KWD'));
        $this->assertSame(1500, CurrencyExponent::toMinor('1500', 'JPY'));

        $this->assertSame('60', CurrencyExponent::fromMinor(6000, 'AED'));
        $this->assertSame('150.5', CurrencyExponent::fromMinor(15050, 'AED'));
        $this->assertSame('10.505', CurrencyExponent::fromMinor(10505, 'KWD'));
        $this->assertSame('0.005', CurrencyExponent::fromMinor(5, 'KWD'));
        $this->assertSame('1500', CurrencyExponent::fromMinor(1500, 'JPY'));
    }

    public function test_too_many_decimals_is_an_error_not_a_rounding(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CurrencyExponent::toMinor('60.255', 'AED');
    }

    public function test_compare(): void
    {
        $this->assertSame(-1, CurrencyExponent::compare('59.999', 6000, 'AED'));
        $this->assertSame(0, CurrencyExponent::compare('60', 6000, 'AED'));
        $this->assertSame(1, CurrencyExponent::compare('10.506', 10505, 'KWD'));
        $this->assertSame(0, CurrencyExponent::compare('6e1', 6000, 'AED'));
    }

    public function test_format_and_fits(): void
    {
        $this->assertSame(['10.505', '10.500', '10.50', '10.50', '1500', '19.99'], [
            CurrencyExponent::format('10.505', 'KWD'),
            CurrencyExponent::format('10.5', 'kwd'),
            CurrencyExponent::format('10.5', 'AED'),
            CurrencyExponent::format('10.500', 'AED'),
            CurrencyExponent::format(1500, 'JPY'),
            CurrencyExponent::format(19.99, 'AED'),
        ]);

        $this->assertTrue(CurrencyExponent::fits('10.505', 'BHD'));
        $this->assertTrue(CurrencyExponent::fits('10.500', 'AED'));
        $this->assertFalse(CurrencyExponent::fits('10.505', 'AED'));
        $this->assertFalse(CurrencyExponent::fits('10.5051', 'OMR'));
        $this->assertFalse(CurrencyExponent::fits('1e1', 'AED'));
    }
}
