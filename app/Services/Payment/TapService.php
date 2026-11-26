<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Support\CurrencyExponent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TapService
{
    /**
     * Initialize a Tap payment session.
     *
     * @return array{charge_id: string, payment_url: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function initializePayment(CheckoutSession $session, PaymentGateway $gateway): array
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;

        if (! $secretKey) {
            throw new PspApiException('tap', 'Missing secret_key in gateway config');
        }

        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);
        $payload = $this->buildChargePayload($session, $config);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/v2/charges", $payload);
        } catch (\Throwable $e) {
            Log::error('Tap API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('tap', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        if (! $response->successful()) {
            Log::error('Tap API error response', [
                'session_uuid' => $session->session_uuid,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
            throw new PspApiException('tap', 'API returned '.$response->status(), $response->json());
        }

        $data = $response->json();
        $chargeId = $data['id'] ?? null;
        $paymentUrl = $data['transaction']['url'] ?? null;

        if (! $chargeId || ! $paymentUrl) {
            throw new PspApiException('tap', 'Missing charge_id or payment_url in response', $data);
        }

        return [
            'charge_id' => $chargeId,
            'payment_url' => $paymentUrl,
            'psp_session_data' => $data,
        ];
    }

    /**
     * Verify a Tap payment status.
     *
     * @return string normalized status: authorized|captured|failed|pending
     */
    public function verifyPayment(string $chargeId, PaymentGateway $gateway): string
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;
        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);

        Log::info('Tap verify payment request', [
            'charge_id' => $chargeId,
            'is_test_mode' => $gateway->is_test_mode,
            'url' => "{$baseUrl}/v2/charges/{$chargeId}",
        ]);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
            ])
                ->timeout(30)
                ->get("{$baseUrl}/v2/charges/{$chargeId}");
        } catch (\Throwable $e) {
            Log::error('Tap verify connection error', ['charge_id' => $chargeId, 'error' => $e->getMessage()]);
            throw new PspApiException('tap', 'Verification connection error', null, 0, $e);
        }

        Log::info('Tap verify payment response', [
            'charge_id' => $chargeId,
            'http_status' => $response->status(),
            'psp_status' => $response->json('status'),
        ]);

        if (! $response->successful()) {
            throw new PspApiException('tap', 'Verification failed with status '.$response->status(), $response->json(), $response->status());
        }

        $data = $response->json();
        $status = strtolower($data['status'] ?? '');

        return match ($status) {
            'authorized', 'approved' => 'authorized',
            'captured', 'paid' => 'captured',
            'failed', 'cancelled', 'declined', 'voided', 'void', 'abandoned', 'restricted', 'timedout' => 'failed',
            'initiated', 'in_progress' => 'pending',
            default => throw $this->unknownStatus($chargeId, $data['status'] ?? null),
        };
    }

    private function unknownStatus(string $chargeId, mixed $status): PspApiException
    {
        Log::error('Tap verify payment unknown status', ['charge_id' => $chargeId, 'psp_status' => $status]);

        return new PspApiException('tap', 'Unknown payment status');
    }

    /**
     * Create a refund for a Tap charge.
     *
     * @return array{refund_id: string, status: string}
     *
     * @throws PspApiException
     */
    public function createRefund(string $chargeId, float $amount, PaymentGateway $gateway): array
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;
        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);

        $payload = [
            'charge_id' => $chargeId,
            'amount' => $amount,
            'currency' => 'SAR', // Default currency, should be dynamic based on original charge
            'reason' => 'Customer requested refund',
            'metadata' => [
                'refund_source' => 'yottocode_platform',
                'created_at' => now()->toISOString(),
            ],
        ];

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/v2/refunds", $payload);
        } catch (\Throwable $e) {
            Log::error('Tap refund connection error', ['charge_id' => $chargeId, 'error' => $e->getMessage()]);
            throw new PspApiException('tap', 'Refund connection error', null, 0, $e);
        }

        if (! $response->successful()) {
            Log::error('Tap refund error response', [
                'charge_id' => $chargeId,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
            throw new PspApiException('tap', 'Refund API returned '.$response->status(), $response->json());
        }

        $data = $response->json();
        $refundId = $data['id'] ?? null;
        $status = strtolower($data['status'] ?? '');

        return [
            'refund_id' => $refundId,
            'status' => $status,
            'psp_session_data' => $data,
        ];
    }

    private function buildChargePayload(CheckoutSession $session, array $config): array
    {
        $lineItems = collect($session->line_items)->map(fn (array $item) => [
            'name' => $item['title'] ?? $item['variant_id'] ?? 'Item',
            'description' => $item['description'] ?? '',
            'amount' => CurrencyExponent::format($item['price'] ?? 0, $session->currency), // Tap takes major units in the currency's decimals
            'currency' => $session->currency,
            'quantity' => $item['quantity'] ?? 1,
            'images' => $item['images'] ?? [],
        ])->all();

        return [
            'amount' => $session->amount,
            'currency' => $session->currency,
            'threeDSecure' => true,
            'save_card' => false,
            'description' => 'Order '.$session->session_uuid,
            'statement_descriptor' => 'YOTTOCODE',
            'metadata' => [
                'session_uuid' => $session->session_uuid,
                'customer_email' => $session->customer_email,
                'platform' => 'yottocode',
            ],
            'reference' => [
                'transaction' => 'txn_'.$session->session_uuid,
                'order' => 'ORD_'.$session->session_uuid,
            ],
            'receipt' => [
                'email' => true,
                'sms' => false,
            ],
            'customer' => [
                'first_name' => $session->shipping_address['first_name'] ?? '',
                'last_name' => $session->shipping_address['last_name'] ?? '',
                'email' => $session->customer_email,
                'phone' => [
                    'country_code' => $session->shipping_address['country_code'] ?? '965',
                    'number' => $this->extractPhoneNumber($session->customer_phone),
                ],
            ],
            'source' => [
                'id' => 'src_all',
            ],
            'post' => [
                'url' => config('app.url').'/api/v1/payments/tap/callback?session='.$session->session_uuid,
            ],
            'redirect' => [
                'url' => PaymentReturnUrls::url('tap', 'redirect'),
            ],
            'merchant' => [
                'id' => $config['merchant_id'] ?? null,
            ],
            'products' => $lineItems,
        ];
    }

    /**
     * Extract phone number without country code.
     */
    private function extractPhoneNumber(?string $phone): string
    {
        if (! $phone) {
            return '';
        }

        // Remove country code, spaces, dashes, parentheses
        return preg_replace('/^(\+?\d{1,3}[\s-]?)?[\s\-\(\)]*/', '', $phone);
    }

    /**
     * Initialize an Apple Pay payment with Tap.
     *
     * @return array{charge_id: string, payment_url: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function initializeApplePayPayment(CheckoutSession $session, PaymentGateway $gateway, array $applePayToken): array
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;

        if (! $secretKey) {
            throw new PspApiException('tap', 'Missing secret_key in gateway config');
        }

        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);
        $payload = $this->buildApplePayChargePayload($session, $config, $applePayToken);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/v2/charges", $payload);
        } catch (\Throwable $e) {
            Log::error('Tap Apple Pay API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('tap', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        if (! $response->successful()) {
            Log::error('Tap Apple Pay API error response', [
                'session_uuid' => $session->session_uuid,
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
            throw new PspApiException('tap', 'API returned '.$response->status(), $response->json());
        }

        $data = $response->json();
        $chargeId = $data['id'] ?? null;
        $status = strtolower($data['status'] ?? '');

        if (! $chargeId) {
            throw new PspApiException('tap', 'Missing charge_id in response', $data);
        }

        return [
            'charge_id' => $chargeId,
            'status' => $status,
            'psp_session_data' => $data,
        ];
    }

    /**
     * Generate HMAC-SHA256 hash for Tap SDK authentication.
     *
     * @param  string  $amount  Formatted to the currency's decimals (e.g. "118.00" AED, "11.800" KWD)
     * @param  string  $currency  ISO currency code uppercase (e.g. "AED")
     * @param  string  $transactionReference  Unique ref from the app (e.g. "yottocode_1776077904637")
     * @param  string  $postUrl  Webhook URL or empty string
     * @return string HMAC-SHA256 hex digest
     */
    public function generateHash(
        string $amount,
        string $currency,
        string $transactionReference,
        string $postUrl,
        PaymentGateway $gateway
    ): string {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;

        if (! $secretKey) {
            throw new PspApiException('tap', 'Missing secret_key in gateway config');
        }

        $publicKey = $config['public_key'] ?? '';

        // Build the hash string in the format Tap expects
        // Format: x_publickey<public_key>x_amount<amount>x_currency<currency>x_transaction<transaction_ref>x_post<post_url>
        $hashString = 'x_publickey'.$publicKey
            .'x_amount'.number_format((float) $amount, CurrencyExponent::for($currency), '.', '')
            .'x_currency'.strtoupper($currency)
            .'x_transaction'.$transactionReference
            .'x_post'.$postUrl;

        Log::info('Tap hash generation', [
            'transaction_reference' => $transactionReference,
            'hash_string' => $hashString,
        ]);

        return hash_hmac('sha256', $hashString, $secretKey);
    }

    private function buildApplePayChargePayload(CheckoutSession $session, array $config, array $applePayToken): array
    {
        return [
            'amount' => $session->amount,
            'currency' => $session->currency,
            'threeDSecure' => false, // Apple Pay handles authentication
            'save_card' => false,
            'description' => 'Order '.$session->session_uuid,
            'statement_descriptor' => 'YOTTOCODE',
            'metadata' => [
                'session_uuid' => $session->session_uuid,
                'payment_method' => 'apple_pay',
            ],
            'reference' => [
                'transaction' => 'txn_'.$session->session_uuid,
                'order' => 'ORD_'.$session->session_uuid,
            ],
            'receipt' => [
                'email' => true,
                'sms' => false,
            ],
            'customer' => [
                'first_name' => $session->shipping_address['first_name'] ?? '',
                'last_name' => $session->shipping_address['last_name'] ?? '',
                'email' => $session->customer_email,
            ],
            'source' => [
                'id' => 'src_apple_pay',
                'token' => $applePayToken,
            ],
            'post' => [
                'url' => config('app.url').'/api/v1/payments/tap/apple-pay/callback?session='.$session->session_uuid,
            ],
            'redirect' => [
                'url' => PaymentReturnUrls::url('tap', 'redirect'),
            ],
            'merchant' => [
                'id' => $config['merchant_id'] ?? null,
            ],
        ];
    }
}
