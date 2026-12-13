<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;

/**
 * Money in the neutral commerce layer is always an integer amount in the currency's
 * minor units (cents, fils, halalas) plus an ISO 4217 code. 12.50 AED is
 * new Money(1250, 'AED'); 1.250 KWD is new Money(1250, 'KWD'). Never use floats.
 *
 * @implements Arrayable<string, int|string>
 */
final readonly class Money implements Arrayable
{
    /**
     * ISO 4217 currencies whose minor unit is not 2 digits.
     */
    private const EXPONENTS = [
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0,
        'KRW' => 0, 'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0,
        'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
    ];

    public string $currency;

    public function __construct(public int $amount, string $currency)
    {
        $this->currency = strtoupper($currency);
    }

    /**
     * Build from a decimal string such as "29.90". Extra fraction digits are rounded half up.
     */
    public static function fromDecimal(string|int $amount, string $currency): self
    {
        $amount = trim((string) $amount);

        if (! preg_match('/^(-)?(\d*)(?:\.(\d*))?$/', $amount, $m) || ($m[2] ?? '') === '' && ($m[3] ?? '') === '') {
            throw new InvalidArgumentException("Invalid money amount [{$amount}].");
        }

        $exponent = self::exponent($currency);
        $fraction = str_pad($m[3] ?? '', $exponent + 1, '0');

        $minor = (int) ($m[2] ?: '0') * 10 ** $exponent
            + (int) ($exponent > 0 ? substr($fraction, 0, $exponent) : '0')
            + ((int) $fraction[$exponent] >= 5 ? 1 : 0);

        return new self($m[1] === '-' ? -$minor : $minor, $currency);
    }

    public static function exponent(string $currency): int
    {
        return self::EXPONENTS[strtoupper($currency)] ?? 2;
    }

    public function toDecimal(): string
    {
        $exponent = self::exponent($this->currency);

        if ($exponent === 0) {
            return (string) $this->amount;
        }

        $abs = abs($this->amount);
        $divisor = 10 ** $exponent;

        return ($this->amount < 0 ? '-' : '').intdiv($abs, $divisor).'.'.str_pad((string) ($abs % $divisor), $exponent, '0', STR_PAD_LEFT);
    }

    public function toArray(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }
}
