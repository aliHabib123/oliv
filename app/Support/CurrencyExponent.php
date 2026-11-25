<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Minor-unit exponent per ISO 4217 currency (AED 2: 60.00 = 6000; KWD 3: 10.500 = 10500).
 *
 * TODO(card 2.1): card 2.1 adds a Money helper with Money::EXPONENTS. Once 2.1 is merged,
 * replace this class with Money (same map) and drop it.
 */
final class CurrencyExponent
{
    public const DEFAULT = 2;

    public const EXPONENTS = [
        'BHD' => 3,
        'KWD' => 3,
        'OMR' => 3,
        'JPY' => 0,
    ];

    /** Store currency when a client has not picked one (no currency is configured anywhere else yet). */
    public const DEFAULT_CURRENCY = 'AED';

    public static function for(string $currency): int
    {
        return self::EXPONENTS[strtoupper($currency)] ?? self::DEFAULT;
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
