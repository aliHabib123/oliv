<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Support\CurrencyExponent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TabbyService
{
    /**
     * Initialize a Tabby payment session.
     *
     * @return array{payment_id: string, web_url: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function initializePayment(CheckoutSession $session, PaymentGateway $gateway): array
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;

        if (! $secretKey) {
            throw new PspApiException('tabby', 'Missing secret_key in gateway config');
        }

        $baseUrl = PaymentGatewayType::TABBY->getApiUrl($gateway->is_test_mode);

        $payload = $this->buildCreateSessionPayload($session, $config);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/api/v2/checkout", $payload);
        } catch (\Throwable $e) {
            Log::error('Tabby API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('tabby', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        if (! $response->successful()) {
            Log::error('Tabby API error response', [
                'session_uuid' => $session->session_uuid,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
            throw new PspApiException('tabby', 'API returned '.$response->status(), $response->json());
        }

        $data = $response->json();
        $paymentId = $data['payment']['id'] ?? $data['id'] ?? null;
        $webUrl = $data['configuration']['available_products']['installments'][0]['web_url']
            ?? $data['checkout_url'] ?? null;

        if (! $paymentId || ! $webUrl) {
            throw new PspApiException('tabby', 'Missing payment_id or web_url in response', $data);
        }

        return [
            'payment_id' => $paymentId,
            'web_url' => $webUrl,
            'psp_session_data' => $data,
        ];
    }

    /**
     * Verify a Tabby payment status. Tabby reports amount and currency as decimals.
     */
    public function verifyPayment(string $paymentId, PaymentGateway $gateway): PspPaymentStatus
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;
        $baseUrl = PaymentGatewayType::TABBY->getApiUrl($gateway->is_test_mode);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
            ])
                ->timeout(30)
                ->get("{$baseUrl}/api/v2/payments/{$paymentId}");
        } catch (\Throwable $e) {
            Log::error('Tabby verify connection error', ['payment_id' => $paymentId, 'error' => $e->getMessage()]);
            throw new PspApiException('tabby', 'Verification connection error', null, 0, $e);
        }

        Log::info('Tabby verifyPayment response', [
            'payment_id' => $paymentId,
            'http_status' => $response->status(),
            'psp_status' => $response->json('status'),
        ]);

        if (! $response->successful()) {
            throw new PspApiException('tabby', 'Verification failed with status '.$response->status(), $response->json(), $response->status());
        }

        $data = $response->json();
        $status = strtolower($data['status'] ?? '');

        Log::info('Tabby verifyPayment mapped status', [
            'payment_id' => $paymentId,
            'raw_status' => $data['status'] ?? null,
            'normalized_status' => $status,
        ]);

        $raw = $status;
        $status = match ($status) {
            'authorized', 'approved' => 'authorized',
            'closed', 'captured' => 'captured',
            'rejected', 'expired', 'error', 'canceled', 'cancelled' => 'failed',
            'created', 'new' => 'pending',
            default => throw $this->unknownStatus($paymentId, $data['status'] ?? null),
        };

        $paid = PspPaymentStatus::fromDecimal($status, $data['amount'] ?? null, $data['currency'] ?? null)->verified('tabby');

        // Card 10.8: created/new is a payment the shopper has not completed at Tabby yet.
        return in_array($raw, ['created', 'new'], true) ? $paid->forShopper() : $paid;
    }

    /**
     * "Test connection" (card 4.2): lists at most one payment with the secret key. Tabby has one
     * host for both environments; the key's sk_test_ prefix says which one it belongs to.
     *
     * @throws ConnectionException
     */
    public function testConnection(PaymentGateway $gateway): ConnectionTestResult
    {
        $secretKey = (string) $gateway->getServerConfig()['secret_key'];

        if (str_starts_with($secretKey, 'sk_test_') !== $gateway->is_test_mode) {
            return ConnectionTestResult::wrongMode('Tabby', 'secret key', $gateway->is_test_mode, 'sk_test_');
        }

        // Card 6.2: both keys must match Test Mode, or a live secret key with a sandbox public key would pass live.
        if (str_starts_with((string) ($gateway->getServerConfig()['public_key'] ?? ''), 'pk_test_') !== $gateway->is_test_mode) {
            return ConnectionTestResult::wrongMode('Tabby', 'public key', $gateway->is_test_mode, 'pk_test_');
        }

        $response = Http::withHeaders(['Authorization' => "Bearer {$secretKey}"])
            ->timeout(15)
            ->get(PaymentGatewayType::TABBY->getApiUrl($gateway->is_test_mode).'/api/v2/payments', ['limit' => 1]);

        return match (true) {
            $response->successful() => ConnectionTestResult::ok('Tabby', $gateway->is_test_mode),
            in_array($response->status(), [401, 403], true) => ConnectionTestResult::rejected('Tabby', 'secret key', $gateway->is_test_mode),
            default => ConnectionTestResult::unexpected('Tabby', $response, $response->json('error') ?? $response->json('message')),
        };
    }

    private function unknownStatus(string $paymentId, mixed $status): PspApiException
    {
        Log::error('Tabby verifyPayment unknown status', ['payment_id' => $paymentId, 'psp_status' => $status]);

        return new PspApiException('tabby', 'Unknown payment status');
    }

    private function buildCreateSessionPayload(CheckoutSession $session, array $config): array
    {
        $lineItems = collect($session->line_items)->map(fn (array $item) => [
            'title' => $item['title'] ?? $item['variant_id'] ?? 'Item',
            'quantity' => $item['quantity'],
            'unit_price' => CurrencyExponent::format($item['price'] ?? 0, $session->currency),
            'category' => $item['category'] ?? 'general',
        ])->all();

        return [
            'payment' => [
                'amount' => $session->amount,
                'currency' => $session->currency,
                'buyer' => [
                    'email' => $session->customer_email,
                    'phone' => $session->customer_phone,
                    'name' => trim(
                        ($session->shipping_address['first_name'] ?? '').' '.
                        ($session->shipping_address['last_name'] ?? '')
                    ),
                ],
                'shipping_address' => [
                    'address' => $session->shipping_address['address1'] ?? '',
                    'city' => $session->shipping_address['city'] ?? '',
                    'zip' => $session->shipping_address['zip'] ?? '',
                ],
                'order' => [
                    'reference_id' => $session->session_uuid,
                    'items' => $lineItems,
                ],
            ],
            'lang' => 'en',
            'merchant_code' => $config['merchant_code'] ?? 'default',
            'merchant_urls' => [
                'success' => PaymentReturnUrls::url('tabby', 'success'),
                'cancel' => PaymentReturnUrls::url('tabby', 'cancel'),
                'failure' => PaymentReturnUrls::url('tabby', 'failure'),
            ],
        ];
    }
}
