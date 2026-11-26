<?php

namespace App\Support;

use App\Services\Commerce\Data\Money;
use InvalidArgumentException;

/**
 * Decimal-string amounts in a currency's minor units (AED 2: 60.00 = 6000; KWD 3: 10.500 = 10500),
 * for portal settings and request amounts. The exponents are Money's.
 */
final class CurrencyExponent
{
    /** Store currency when a client has not picked one (no currency is configured anywhere else yet). */
    public const DEFAULT_CURRENCY = 'AED';

    public static function for(string $currency): int
    {
        return Money::exponent($currency);
    }

    /**
     * "10.5" KWD -> 10500. Exact (string arithmetic, no floats); more decimals than the
     * currency has is an error, never a silent rounding.
     */
    public static function toMinor(string|int $amount, string $currency): int
    {
        $exponent = self::for($currency);

        if (! preg_match('/^(\d+)(?:\.(\d*))?$/', trim((string) $amount), $m)) {
            throw new InvalidArgumentException("Not a plain non-negative amount: {$amount}");
        }

        $fraction = rtrim($m[2] ?? '', '0');

        if (strlen($fraction) > $exponent) {
            throw new InvalidArgumentException("{$currency} has {$exponent} decimals; got {$amount}");
        }

        return (int) ($m[1].str_pad($fraction, $exponent, '0'));
    }

    /** "10.5" KWD -> "10.500", AED -> "10.50": the amount with exactly the currency's decimals. */
    public static function format(string|int|float $amount, string $currency): string
    {
        $amount = is_float($amount) ? number_format($amount, 6, '.', '') : trim((string) $amount);

        return Money::fromDecimal($amount, $currency)->toDecimal();
    }

    /** Whether a plain amount has no more decimals than the currency ("10.500" AED fits, "10.505" doesn't). */
    public static function fits(string|int $amount, string $currency): bool
    {
        try {
            self::toMinor($amount, $currency);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** 10500 KWD -> "10.5"; 6000 AED -> "60" (trailing zeros dropped, for form inputs). */
    public static function fromMinor(int $minor, string $currency): string
    {
        $exponent = self::for($currency);

        if ($exponent === 0) {
            return (string) $minor;
        }

        $value = bcdiv((string) $minor, bcpow('10', (string) $exponent), $exponent);

        return rtrim(rtrim($value, '0'), '.');
    }

    /**
     * Compares a request amount (decimal string, any precision) with a minor-unit amount
     * of the same currency: -1, 0 or 1, like the spaceship operator.
     */
    public static function compare(string $amount, int $minor, string $currency): int
    {
        $exponent = self::for($currency);
        $amount = trim($amount);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $amount)) {
            $amount = number_format((float) $amount, 10, '.', '');
        }

        $minimum = bcdiv((string) $minor, bcpow('10', (string) $exponent), $exponent);

        return bccomp($amount, $minimum, max($exponent, 6));
    }
}
