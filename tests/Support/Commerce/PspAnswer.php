<?php

namespace Tests\Support\Commerce;

use App\Support\CurrencyExponent;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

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

    /**
     * Wraps an Http::fake closure: Tamara's POST /orders/{id}/authorise answers "authorised" (card
     * 3.13; the amount then comes from the order), every other request goes to $answer.
     */
    public static function withTamaraAuthorise(Closure $answer): Closure
    {
        return fn (Request $request) => str_ends_with($request->url(), '/authorise')
            ? Http::response(['order_id' => 'psp-tx-1', 'status' => 'authorised', 'auto_captured' => false])
            : $answer($request);
    }
}
