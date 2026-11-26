<?php

namespace Tests\Support\Commerce;

use App\Support\CurrencyExponent;

/**
 * A PSP status answer with the paid amount each PSP reports (card 3.12: no amount, no order).
 * Tabby and Tap: top-level amount/currency; Tamara: total_amount; APS (response_code answers):
 * minor-unit authorized/captured amounts and our merchant reference.
 */
final class PspAnswer
{
    public static function with(array $answer, string $amount = '298.00', string $currency = 'AED', ?string $apsReference = 'psp-tx-1'): array
    {
        if (array_key_exists('response_code', $answer)) {
            $minor = (string) CurrencyExponent::toMinor($amount, $currency);

            return [
                'authorized_amount' => $minor,
                'captured_amount' => $minor,
                ...($apsReference === null ? [] : ['merchant_reference' => $apsReference]),
                ...$answer,
            ];
        }

        return [
            'amount' => $amount,
            'currency' => $currency,
            'total_amount' => ['amount' => (float) $amount, 'currency' => $currency],
            ...$answer,
        ];
    }
}
