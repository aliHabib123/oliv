<?php

namespace App\Services\Payment;

use App\Exceptions\PaymentUnverifiedException;
use App\Services\Commerce\Data\Money;
use App\Support\CurrencyExponent;

/**
 * A PSP's answer on a payment (card 3.12): the normalized status plus the amount and currency it
 * reports. amount is a decimal string with exactly the currency's decimals ("10.50" AED,
 * "10.500" KWD); null when the PSP's answer has none or a zero one (never guessed).
 */
final readonly class PspPaymentStatus
{
    public ?string $currency;

    /**
     * @param  string  $status  authorized|captured|failed|pending
     * @param  bool  $waitingForShopper  pending only: the PSP says the shopper has not approved or completed
     *                                   the payment, so nothing can have been taken yet (card 10.8)
     */
    public function __construct(public string $status, public ?string $amount = null, ?string $currency = null, public bool $waitingForShopper = false)
    {
        $this->currency = $currency === null ? null : strtoupper($currency);
    }

    /** The same pending answer, known to wait for the shopper (nothing taken). Other statuses unchanged. */
    public function forShopper(): self
    {
        return $this->status === 'pending' ? new self($this->status, $this->amount, $this->currency, true) : $this;
    }

    /**
     * Tabby, Tamara and Tap report decimals ("10.5", 10.5).
     */
    public static function fromDecimal(string $status, mixed $amount, mixed $currency): self
    {
        $currency = self::currency($currency);
        $amount = self::plainAmount($amount);

        if ($amount === null || bccomp($amount, '0', 6) === 0) {
            return new self($status, null, $currency);
        }

        return new self($status, $currency ? CurrencyExponent::format($amount, $currency) : $amount, $currency);
    }

    /**
     * APS reports minor units (1050 = 10.50 AED, 10500 = 10.500 KWD). $exponentCurrency gives the
     * exponent when the answer has no currency; the currency itself stays null (not reported).
     */
    public static function fromMinor(string $status, mixed $minor, mixed $currency, ?string $exponentCurrency = null): self
    {
        $currency = self::currency($currency);
        $exponentCurrency = $currency ?? $exponentCurrency;

        $isMinor = (is_int($minor) && $minor >= 0) || (is_string($minor) && ctype_digit(trim($minor)));

        if (! $isMinor || (int) trim((string) $minor) === 0 || $exponentCurrency === null) {
            return new self($status, null, $currency);
        }

        return new self($status, (new Money((int) trim((string) $minor), $exponentCurrency))->toDecimal(), $currency);
    }

    /**
     * A status call's answer: paid with no amount to compare is not proof of payment (fails closed).
     *
     * @throws PaymentUnverifiedException
     */
    public function verified(string $pspType): self
    {
        if ($this->isPaid() && $this->amount === null) {
            throw new PaymentUnverifiedException($pspType, 'Reported paid without an amount');
        }

        return $this;
    }

    /**
     * Whether the reported amount (and currency, when reported) is $amount in $currency, at the
     * currency's exponent. False without an amount.
     */
    public function isFor(string $amount, string $currency): bool
    {
        return $this->amount !== null
            && ($this->currency === null || $this->currency === strtoupper($currency))
            && Money::fromDecimal($this->amount, $currency)->amount === Money::fromDecimal($amount, $currency)->amount;
    }

    public function isPaid(): bool
    {
        return in_array($this->status, ['authorized', 'captured'], true);
    }

    public function toArray(): array
    {
        return ['status' => $this->status, 'amount' => $this->amount, 'currency' => $this->currency];
    }

    private static function currency(mixed $currency): ?string
    {
        return is_string($currency) && preg_match('/^[A-Za-z]{3}$/', trim($currency)) ? strtoupper(trim($currency)) : null;
    }

    private static function plainAmount(mixed $amount): ?string
    {
        if (is_int($amount) || is_float($amount)) {
            $amount = is_float($amount) ? rtrim(rtrim(number_format($amount, 6, '.', ''), '0'), '.') : (string) $amount;
        }

        if (! is_string($amount) || ! preg_match('/^\d+(\.\d+)?$/', trim($amount))) {
            return null;
        }

        return trim($amount);
    }
}
