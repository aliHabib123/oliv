<?php

namespace App\Services\Payment;

use App\Support\CurrencyExponent;
use Illuminate\Http\Request;

class WebhookVerificationService
{
    /**
     * Verify Tabby webhook HMAC signature.
     */
    public function verifyTabbySignature(Request $request, string $webhookSecret): bool
    {
        $signature = $request->header('X-Tabby-Signature', '');
        $payload = $request->getContent();

        if (empty($signature) || empty($webhookSecret)) {
            return false;
        }

        $computed = hash_hmac('sha256', $payload, $webhookSecret);

        return hash_equals($computed, $signature);
    }

    /**
     * Verify Tamara webhook HMAC signature.
     */
    public function verifyTamaraSignature(Request $request, string $webhookSecret): bool
    {
        $signature = $request->header('X-Tamara-Signature', '');
        $payload = $request->getContent();

        if (empty($signature) || empty($webhookSecret)) {
            return false;
        }

        $computed = hash_hmac('sha256', $payload, $webhookSecret);

        return hash_equals($computed, $signature);
    }

    /**
     * Verify a Tap charge webhook: the "hashstring" header is an HMAC-SHA256, keyed with the
     * secret API key, of the charge's id, amount (in the currency's decimals), currency,
     * gateway and payment references, status and creation time.
     */
    public function verifyTapSignature(Request $request, string $secretKey): bool
    {
        $signature = (string) $request->header('hashstring', '');
        $fields = ['id', 'amount', 'currency', 'reference.gateway', 'reference.payment', 'status', 'transaction.created'];

        foreach ($fields as $field) {
            if (! is_scalar($request->input($field)) && $request->input($field) !== null) {
                return false;
            }
        }

        $currency = strtoupper((string) $request->input('currency', ''));

        if ($signature === '' || $secretKey === '' || $currency === '' || ! is_numeric($request->input('amount')) || blank($request->input('id'))) {
            return false;
        }

        $hashString = 'x_id'.$request->input('id')
            .'x_amount'.number_format((float) $request->input('amount'), CurrencyExponent::for($currency), '.', '')
            .'x_currency'.$currency
            .'x_gateway_reference'.$request->input('reference.gateway')
            .'x_payment_reference'.$request->input('reference.payment')
            .'x_status'.$request->input('status')
            .'x_created'.$request->input('transaction.created');

        return hash_equals(hash_hmac('sha256', $hashString, $secretKey), $signature);
    }

    /**
     * Verify a Stripe webhook: the Stripe-Signature header holds the time (t=) and one or more
     * HMAC-SHA256 signatures (v1=) of "<t>.<raw body>", keyed with the endpoint's signing secret
     * (whsec_). Older than $toleranceSeconds is refused, so a captured event can't be replayed.
     */
    public function verifyStripeSignature(Request $request, string $signingSecret, int $toleranceSeconds = 300): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', (string) $request->header('Stripe-Signature', '')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($signingSecret === '' || $timestamp === null || $signatures === [] || abs(time() - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $signingSecret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
