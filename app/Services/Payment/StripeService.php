<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Support\CurrencyExponent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Stripe for shoppers (card 10.7), with the client's own Stripe keys from its PaymentGateway. Not the
 * platform's subscription billing (App\Services\Billing), which uses YottoCode's Stripe account.
 */
class StripeService
{
    /**
     * What a PaymentIntent may write to psp_session_data: its id, status, amounts and last error
     * codes. Never the client_secret (the app gets it from initialize, read again from Stripe).
     */
    public const PAYMENT_INTENT_FIELDS = [
        'id', 'status', 'amount', 'amount_received', 'currency', 'created', 'livemode', 'cancellation_reason',
        'last_payment_error.code', 'last_payment_error.decline_code', 'last_payment_error.type',
    ];

    /** Unpaid states a PaymentIntent can be cancelled in once its checkout has expired. */
    private const CANCELLABLE = ['requires_payment_method', 'requires_confirmation', 'requires_action'];

    /** Zero-decimal in ISO 4217, but Stripe takes them with two decimals (whole amounts, x100). */
    private const TWO_DECIMAL_AT_STRIPE = ['ISK', 'UGX'];

    /**
     * Create the session's PaymentIntent for Stripe's payment sheet (cards, Apple Pay, Google Pay):
     * the session total in Stripe's minor units, one PaymentIntent per session (idempotency key).
     *
     * @return array{payment_intent_id: string, client_secret: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function createPaymentIntent(CheckoutSession $session, PaymentGateway $gateway): array
    {
        $intent = $this->send($gateway, 'post', '/v1/payment_intents', [
            'amount' => self::toStripeAmount((string) $session->amount, $session->currency),
            'currency' => strtolower($session->currency),
            'automatic_payment_methods' => ['enabled' => 'true'],
            'description' => 'Checkout '.$session->session_uuid,
            'metadata' => [
                'tenant_id' => (string) $session->tenant_id,
                'session_id' => $session->session_uuid,
                'platform' => 'yottocode',
            ],
        ], "yottocode-checkout-{$session->session_uuid}");

        if (! is_string($intent['id'] ?? null) || ! is_string($intent['client_secret'] ?? null)) {
            throw new PspApiException('stripe', 'Missing PaymentIntent id or client_secret in response');
        }

        Log::info('Stripe PaymentIntent created', [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $session->tenant_id,
            'payment_intent_id' => $intent['id'],
            'psp_status' => $intent['status'] ?? null,
        ]);

        return [
            'payment_intent_id' => $intent['id'],
            'client_secret' => $intent['client_secret'],
            'psp_session_data' => self::paymentIntentData($intent),
        ];
    }

    /**
     * The PaymentIntent as Stripe has it now (with its client_secret).
     *
     * @throws PspApiException 404 when Stripe doesn't know it
     */
    public function retrieve(string $paymentIntentId, PaymentGateway $gateway): array
    {
        return $this->send($gateway, 'get', '/v1/payment_intents/'.rawurlencode($paymentIntentId));
    }

    /**
     * Status and paid amount of a PaymentIntent. One still unpaid once its checkout has expired is
     * cancelled first, so the shopper can no longer pay it without an order: then it is failed.
     *
     * @throws PspApiException
     */
    public function verifyPayment(string $paymentIntentId, PaymentGateway $gateway, CheckoutSession $session): PspPaymentStatus
    {
        $intent = $this->retrieve($paymentIntentId, $gateway);

        if (in_array($intent['status'] ?? null, self::CANCELLABLE, true) && $session->expires_at?->isPast()) {
            try {
                $intent = $this->send($gateway, 'post', '/v1/payment_intents/'.rawurlencode($paymentIntentId).'/cancel', ['cancellation_reason' => 'abandoned']);
                Log::info('Stripe PaymentIntent of an expired checkout cancelled', ['session_uuid' => $session->session_uuid, 'payment_intent_id' => $paymentIntentId]);
            } catch (PspApiException $e) {
                if ($e->getCode() !== 400) {
                    throw $e;
                }

                // Moved on meanwhile (paid or cancelled): its state now decides.
                $intent = $this->retrieve($paymentIntentId, $gateway);
            }
        }

        Log::info('Stripe verify payment', [
            'session_uuid' => $session->session_uuid,
            'payment_intent_id' => $paymentIntentId,
            'psp_status' => $intent['status'] ?? null,
        ]);

        return self::paymentStatus($intent)->verified('stripe');
    }

    /**
     * A PaymentIntent (from Stripe's API or a signed webhook) as a PspPaymentStatus: succeeded is
     * captured, requires_capture authorized, canceled failed. A declined attempt leaves it
     * requires_payment_method, which the shopper may still pay in the sheet: pending.
     *
     * @throws PspApiException on a status we don't know
     */
    public static function paymentStatus(array $intent): PspPaymentStatus
    {
        $status = match ($intent['status'] ?? null) {
            'succeeded' => 'captured',
            'requires_capture' => 'authorized',
            'canceled' => 'failed',
            'processing', 'requires_payment_method', 'requires_confirmation', 'requires_action' => 'pending',
            default => null,
        };

        if ($status === null) {
            Log::error('Stripe unknown PaymentIntent status', ['payment_intent_id' => $intent['id'] ?? null, 'psp_status' => $intent['status'] ?? null]);

            throw new PspApiException('stripe', 'Unknown payment status');
        }

        $amount = match ($status) {
            'captured' => $intent['amount_received'] ?? null,
            'authorized' => $intent['amount_capturable'] ?? null,
            default => $intent['amount'] ?? null,
        };
        $currency = is_string($intent['currency'] ?? null) ? strtoupper($intent['currency']) : null;

        $paid = PspPaymentStatus::fromMinor($status, self::fromStripeAmount($amount, $currency), $currency);

        // Card 10.8: waiting for a payment method, its confirmation or 3-D Secure from the shopper: nothing taken.
        return in_array($intent['status'] ?? null, self::CANCELLABLE, true) ? $paid->forShopper() : $paid;
    }

    /**
     * A decimal amount in Stripe's minor units: the ISO 4217 ones, except ISK and UGX (x100).
     * Stripe takes three-decimal currencies (KWD, BHD, OMR, JOD, TND) only in whole tens of fils.
     *
     * @throws PspApiException when Stripe can't take the amount
     */
    public static function toStripeAmount(string $amount, string $currency): int
    {
        try {
            $minor = CurrencyExponent::toMinor($amount, $currency);
        } catch (\InvalidArgumentException $e) {
            throw new PspApiException('stripe', 'Amount not chargeable: '.$e->getMessage());
        }

        if (CurrencyExponent::for($currency) === 3 && $minor % 10 !== 0) {
            throw new PspApiException('stripe', "Stripe takes {$currency} amounts in tens of the minor unit; got {$amount}");
        }

        return in_array(strtoupper($currency), self::TWO_DECIMAL_AT_STRIPE, true) ? $minor * 100 : $minor;
    }

    /** Stripe's minor units back to ISO 4217 ones; null when it isn't a whole amount there. */
    public static function fromStripeAmount(mixed $amount, ?string $currency): ?int
    {
        if (! is_int($amount) || $amount < 0) {
            return null;
        }

        if ($currency !== null && in_array($currency, self::TWO_DECIMAL_AT_STRIPE, true)) {
            return $amount % 100 === 0 ? intdiv($amount, 100) : null;
        }

        return $amount;
    }

    /**
     * The PAYMENT_INTENT_FIELDS of a PaymentIntent, plain values only.
     */
    public static function paymentIntentData(array $intent): array
    {
        $data = [];

        foreach (self::PAYMENT_INTENT_FIELDS as $field) {
            $value = data_get($intent, $field);

            if (is_scalar($value)) {
                data_set($data, $field, $value);
            }
        }

        return $data;
    }

    /**
     * One call to Stripe's API with the gateway's secret key (form-encoded, as Stripe takes it).
     * Errors are logged with Stripe's error type and code only.
     *
     * @throws PspApiException
     */
    private function send(PaymentGateway $gateway, string $method, string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        $secretKey = trim((string) ($gateway->getServerConfig()['secret_key'] ?? ''));

        if ($secretKey === '') {
            throw new PspApiException('stripe', 'Missing secret_key in gateway config');
        }

        $request = Http::withToken($secretKey)->acceptJson()->timeout(30);

        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        $url = PaymentGatewayType::STRIPE->getApiUrl($gateway->is_test_mode).$path;

        try {
            /** @var Response $response */
            $response = $method === 'get' ? $request->get($url, $data) : $request->asForm()->post($url, $data);
        } catch (\Throwable $e) {
            Log::error('Stripe API connection error', ['tenant_id' => $gateway->tenant_id, 'path' => $path, 'error' => $e->getMessage()]);

            throw new PspApiException('stripe', 'Connection error', null, 0, $e);
        }

        if (! $response->successful()) {
            Log::error('Stripe API error response', [
                'tenant_id' => $gateway->tenant_id,
                'path' => $path,
                'status' => $response->status(),
                'error_type' => $response->json('error.type'),
                'error_code' => $response->json('error.code'),
            ]);

            throw new PspApiException('stripe', 'API returned '.$response->status(), null, $response->status());
        }

        return $response->json() ?? [];
    }

    /**
     * "Test connection" (card 4.2): lists at most one PaymentIntent with the secret key, the access
     * checkout needs. Stripe has one host for both modes; the keys' prefixes say which one they are for.
     *
     * @throws ConnectionException
     */
    public function testConnection(PaymentGateway $gateway): ConnectionTestResult
    {
        $config = $gateway->getServerConfig();
        $secretKey = trim((string) ($config['secret_key'] ?? ''));

        if (! preg_match('/^(sk|rk)_(test|live)_/', $secretKey)) {
            return ConnectionTestResult::failed('The secret key is not a Stripe secret key: it starts with sk_ (or rk_ for a restricted key). The publishable key (pk_) goes in its own field.');
        }

        if (preg_match('/^(sk|rk)_test_/', $secretKey) !== (int) $gateway->is_test_mode) {
            return ConnectionTestResult::wrongMode('Stripe', 'secret key', $gateway->is_test_mode, 'sk_test_');
        }

        if (str_starts_with(trim((string) ($config['publishable_key'] ?? '')), 'pk_test_') !== $gateway->is_test_mode) {
            return ConnectionTestResult::wrongMode('Stripe', 'publishable key', $gateway->is_test_mode, 'pk_test_');
        }

        $webhookSecret = trim((string) ($config['webhook_secret'] ?? ''));

        if ($webhookSecret === '') {
            return ConnectionTestResult::failed('Add the webhook signing secret (whsec_) first: create the webhook endpoint in the Stripe Dashboard, then paste its signing secret. Without it, payments the app could not confirm are not settled.');
        }

        if (! str_starts_with($webhookSecret, 'whsec_')) {
            return ConnectionTestResult::failed('The webhook signing secret is not a Stripe one: it starts with whsec_. Copy it from the webhook endpoint in the Stripe Dashboard.');
        }

        $response = Http::withToken($secretKey)
            ->acceptJson()
            ->timeout(15)
            ->get(PaymentGatewayType::STRIPE->getApiUrl($gateway->is_test_mode).'/v1/payment_intents', ['limit' => 1]);

        return match (true) {
            $response->successful() => ConnectionTestResult::ok('Stripe', $gateway->is_test_mode),
            $response->status() === 401 => ConnectionTestResult::rejected('Stripe', 'secret key', $gateway->is_test_mode),
            $response->status() === 403 => ConnectionTestResult::failed('Stripe refused the key access to payments. Give the restricted key write access to PaymentIntents in the Stripe Dashboard, or save the secret key (sk_).'),
            default => ConnectionTestResult::unexpected('Stripe', $response, $response->json('error.message')),
        };
    }
}
