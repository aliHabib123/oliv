<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Stripe for shoppers (card 10.7), with the client's own Stripe keys from its PaymentGateway. Not the
 * platform's subscription billing (App\Services\Billing), which uses YottoCode's Stripe account.
 */
class StripeService
{
    /**
     * "Test connection" (card 4.2): lists at most one PaymentIntent with the secret key, the access
     * checkout needs. Stripe has one host for both modes; the keys' prefixes say which one they are for.
     *
     * @throws ConnectionException
     */
    public function testConnection(PaymentGateway $gateway): ConnectionTestResult
    {
        $config = $gateway->getServerConfig();
        $secretKey = trim((string) $config['secret_key']);

        if (! preg_match('/^(sk|rk)_(test|live)_/', $secretKey)) {
            return ConnectionTestResult::failed('The secret key is not a Stripe secret key: it starts with sk_ (or rk_ for a restricted key). The publishable key (pk_) goes in its own field.');
        }

        if (preg_match('/^(sk|rk)_test_/', $secretKey) !== (int) $gateway->is_test_mode) {
            return ConnectionTestResult::wrongMode('Stripe', 'secret key', $gateway->is_test_mode, 'sk_test_');
        }

        if (str_starts_with(trim((string) ($config['publishable_key'] ?? '')), 'pk_test_') !== $gateway->is_test_mode) {
            return ConnectionTestResult::wrongMode('Stripe', 'publishable key', $gateway->is_test_mode, 'pk_test_');
        }

        if (filled($config['webhook_secret'] ?? null) && ! str_starts_with(trim((string) $config['webhook_secret']), 'whsec_')) {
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
