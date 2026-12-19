<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Models\PaymentGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * "Test connection" in the portal (card 4.2): one read-only call to the provider with the saved
 * keys, against sandbox or live per Test Mode. No payment is made. Each provider's call lives on
 * its service (testConnection()).
 */
class PaymentConnectionTester
{
    public const SUPPORTED = [
        PaymentGatewayType::TABBY,
        PaymentGatewayType::TAMARA,
        PaymentGatewayType::TAP,
        PaymentGatewayType::AMAZON_PAYMENT_SERVICES,
        PaymentGatewayType::STRIPE,
        PaymentGatewayType::PAYPAL,
    ];

    public static function supports(PaymentGateway $gateway): bool
    {
        return in_array(PaymentGatewayType::tryFrom($gateway->gateway_type), self::SUPPORTED, true);
    }

    public function test(PaymentGateway $gateway): ConnectionTestResult
    {
        $type = PaymentGatewayType::tryFrom($gateway->gateway_type);

        if (! self::supports($gateway)) {
            return ConnectionTestResult::failed('Test connection is not available for '.($type?->getLabel() ?? 'this provider').' yet.');
        }

        $definitions = $type->getFieldDefinitions();
        $missing = array_values(array_filter($type->getRequiredFields(), fn (string $field) => blank($gateway->getServerConfig()[$field] ?? null)));

        if ($missing) {
            return ConnectionTestResult::failed('Fill in and save '.implode(', ', array_map(fn (string $field) => $definitions[$field]['label'], $missing)).' first.');
        }

        try {
            $result = match ($type) {
                PaymentGatewayType::TABBY => app(TabbyService::class)->testConnection($gateway),
                PaymentGatewayType::TAMARA => app(TamaraService::class)->testConnection($gateway),
                PaymentGatewayType::TAP => app(TapService::class)->testConnection($gateway),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => app(AmazonPaymentService::class)->testConnection($gateway),
                PaymentGatewayType::STRIPE => app(StripeService::class)->testConnection($gateway),
                PaymentGatewayType::PAYPAL => app(PayPalService::class)->testConnection($gateway),
            };
        } catch (ConnectionException) {
            $result = ConnectionTestResult::unreachable($type->getLabel());
        }

        $result = $result->withoutSecretsOf($gateway);

        Log::info('Payment connection test', [
            'tenant_id' => $gateway->tenant_id,
            'payment_gateway_id' => $gateway->id,
            'gateway_type' => $gateway->gateway_type,
            'is_test_mode' => $gateway->is_test_mode,
            'ok' => $result->ok,
        ]);

        // Card 5.4: Setup's Payments step (done before the client can submit the app) counts a gateway whose last test passed.
        if ($gateway->exists) {
            $gateway->forceFill(['connection_tested_at' => $result->ok ? now() : null])->save();
        }

        return $result;
    }
}
