<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ChargeOutcomeUnknownException;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Support\CurrencyExponent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TapService
{
    /** Prefix of our per-attempt wallet references (WalletPaymentService). */
    public const WALLET_REFERENCE_PREFIX = 'yc_';

    private const LOOKUP_PAGE_SIZE = 50;

    private const LOOKUP_MAX_PAGES = 20;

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
     * Verify a Tap payment status. Tap reports amount and currency as decimals.
     */
    public function verifyPayment(string $chargeId, PaymentGateway $gateway): PspPaymentStatus
    {
        // A wallet attempt whose charge answer never came is held under our reference (yc_...).
        if (str_starts_with($chargeId, self::WALLET_REFERENCE_PREFIX)) {
            $attemptAt = CheckoutSession::whereRelation('paymentTransactions', 'psp_transaction_id', $chargeId)->first()
                ?->paymentTransactions()->where('psp_transaction_id', $chargeId)->first()?->created_at ?? now();
            $found = $this->findWalletCharge($chargeId, $gateway, $attemptAt);

            if ($found) {
                return $found['paid']->verified('tap');
            }

            // Not at Tap once the charge request can no longer be in flight: it never went through.
            return new PspPaymentStatus($attemptAt->diffInSeconds(now(), true) < ChargeOutcomeUnknownException::IN_FLIGHT_SECONDS ? 'pending' : 'failed');
        }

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

        return PspPaymentStatus::fromDecimal($this->normalizeStatus($chargeId, $data['status'] ?? null), $data['amount'] ?? null, $data['currency'] ?? null)->verified('tap');
    }

    /**
     * @return string authorized|captured|failed|pending
     */
    private function normalizeStatus(string $chargeId, mixed $status): string
    {
        return match (strtolower((string) $status)) {
            'authorized', 'approved' => 'authorized',
            'captured', 'paid' => 'captured',
            'failed', 'cancelled', 'declined', 'voided', 'void', 'abandoned', 'restricted', 'timedout' => 'failed',
            'initiated', 'in_progress' => 'pending',
            default => throw $this->unknownStatus($chargeId, $status),
        };
    }

    private function unknownStatus(string $chargeId, mixed $status): PspApiException
    {
        Log::error('Tap verify payment unknown status', ['charge_id' => $chargeId, 'psp_status' => $status]);

        return new PspApiException('tap', 'Unknown payment status');
    }

    /**
     * Charge an Apple Pay or Google Pay token for the session amount: Tap turns the wallet token
     * into a card token, then charges it. $reference is ours, unique per attempt.
     *
     * @param  array  $token  Apple Pay's PKPaymentToken {paymentData, ...}, or the decoded Google Pay token
     * @return array{psp_transaction_id: string, status: string, psp_status: string, redirect_url: ?string, paid: PspPaymentStatus}
     *
     * @throws PspApiException
     */
    public function chargeWallet(CheckoutSession $session, PaymentGateway $gateway, string $wallet, array $token, string $reference, ?string $customerIp = null): array
    {
        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;

        if (! $secretKey) {
            throw new PspApiException('tap', 'Missing secret_key in gateway config');
        }

        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);

        $token = $this->walletRequest($session, $secretKey, "{$baseUrl}/v2/tokens", array_filter([
            'type' => $wallet === PaymentGatewayType::APPLE_PAY ? 'applepay' : 'googlepay',
            'token_data' => $wallet === PaymentGatewayType::APPLE_PAY ? $token['paymentData'] : $token,
            'client_ip' => $customerIp,
        ]), 'token');

        if (! is_string($token['id'] ?? null)) {
            throw new PspApiException('tap', 'Missing token id in response');
        }

        try {
            return $this->createWalletCharge($session, $config, $secretKey, $baseUrl, $wallet, $token['id'], $reference);
        } catch (PspApiException $e) {
            // Sent, but no clear answer (connection, timeout, 5xx, unreadable): it may have been charged.
            if ($e->isTransient() || $e->getCode() === 0) {
                throw ChargeOutcomeUnknownException::from($e);
            }

            throw $e;
        }
    }

    /**
     * @return array{psp_transaction_id: string, status: string, psp_status: string, redirect_url: ?string, paid: PspPaymentStatus}
     */
    private function createWalletCharge(CheckoutSession $session, array $config, string $secretKey, string $baseUrl, string $wallet, string $tokenId, string $reference): array
    {
        $charge = $this->walletRequest($session, $secretKey, "{$baseUrl}/v2/charges", [
            'amount' => $session->amount, // major units, like the card charge
            'currency' => $session->currency,
            'threeDSecure' => true,
            'save_card' => false,
            'description' => 'Order '.$session->session_uuid,
            'statement_descriptor' => 'YOTTOCODE',
            'metadata' => [
                'session_uuid' => $session->session_uuid,
                'payment_method' => $wallet,
            ],
            'reference' => [
                'transaction' => $reference,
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
                'id' => $tokenId,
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
        ], 'charge');

        $chargeId = $charge['id'] ?? null;

        if (! is_string($chargeId) || $chargeId === '') {
            throw new PspApiException('tap', 'Missing charge_id in response');
        }

        $status = $this->normalizeStatus($chargeId, $charge['status'] ?? null);

        Log::info('Tap wallet charge', [
            'session_uuid' => $session->session_uuid,
            'wallet' => $wallet,
            'charge_id' => $chargeId,
            'psp_status' => $charge['status'] ?? null,
        ]);

        return $this->walletResult($chargeId, $status, $charge);
    }

    /**
     * Look a wallet attempt up by our reference (reference.transaction) when its charge answer
     * never came: Tap lists the charges created around the attempt, page by page. Null when Tap
     * has no such charge.
     *
     * @return array{psp_transaction_id: string, status: string, psp_status: string, redirect_url: ?string, paid: PspPaymentStatus}|null
     *
     * @throws PspApiException when Tap can't be asked or its answer is not conclusive
     */
    public function findWalletCharge(string $reference, PaymentGateway $gateway, \DateTimeInterface $attemptAt): ?array
    {
        $secretKey = $gateway->getServerConfig()['secret_key'] ?? null;

        if (! $secretKey) {
            throw new PspApiException('tap', 'Missing secret_key in gateway config');
        }

        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);
        // The charge was created while the attempt's request could still be in flight; 5 min either side for clocks.
        $period = ['date' => [
            'from' => ($attemptAt->getTimestamp() - 300) * 1000,
            'to' => ($attemptAt->getTimestamp() + ChargeOutcomeUnknownException::IN_FLIGHT_SECONDS + 300) * 1000,
        ]];
        $startingAfter = null;

        for ($page = 1; $page <= self::LOOKUP_MAX_PAGES; $page++) {
            try {
                $response = Http::withHeaders(['Authorization' => "Bearer {$secretKey}"])
                    ->timeout(30)
                    ->post("{$baseUrl}/v2/charges/list", array_filter([
                        'period' => $period,
                        'limit' => self::LOOKUP_PAGE_SIZE,
                        'starting_after' => $startingAfter,
                    ]));
            } catch (\Throwable $e) {
                Log::error('Tap wallet lookup connection error', ['reference' => $reference, 'error' => $e->getMessage()]);
                throw new PspApiException('tap', 'Wallet lookup connection error', null, 0, $e);
            }

            if (! $response->successful()) {
                throw new PspApiException('tap', 'Wallet lookup returned '.$response->status(), null, $response->status());
            }

            $charges = $response->json('charges');

            if (! is_array($charges)) {
                throw new PspApiException('tap', 'Wallet lookup answer unreadable');
            }

            foreach ($charges as $charge) {
                if (($charge['reference']['transaction'] ?? null) === $reference && is_string($charge['id'] ?? null)) {
                    Log::info('Tap wallet lookup found the charge', ['reference' => $reference, 'charge_id' => $charge['id'], 'psp_status' => $charge['status'] ?? null]);

                    return $this->walletResult($charge['id'], $this->normalizeStatus($charge['id'], $charge['status'] ?? null), $charge);
                }
            }

            if (! $response->json('has_more')) {
                Log::info('Tap wallet lookup: no charge for the reference', ['reference' => $reference, 'pages' => $page]);

                return null;
            }

            $startingAfter = end($charges)['id'] ?? null;

            if (! is_string($startingAfter)) {
                throw new PspApiException('tap', 'Wallet lookup cannot page on');
            }
        }

        // Too many charges in the window to be sure it isn't there.
        throw new PspApiException('tap', 'Wallet lookup incomplete');
    }

    private function walletResult(string $chargeId, string $status, array $charge): array
    {
        return [
            'psp_transaction_id' => $chargeId,
            'status' => $status,
            'psp_status' => strtolower((string) ($charge['status'] ?? '')),
            'redirect_url' => $status === 'pending' ? ($charge['transaction']['url'] ?? null) : null,
            'paid' => PspPaymentStatus::fromDecimal($status, $charge['amount'] ?? null, $charge['currency'] ?? null),
        ];
    }

    /**
     * Wallet requests carry the shopper's wallet token: only status and error codes are logged.
     */
    private function walletRequest(CheckoutSession $session, string $secretKey, string $url, array $payload, string $step): array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post($url, $payload);
        } catch (\Throwable $e) {
            Log::error('Tap wallet connection error', [
                'session_uuid' => $session->session_uuid,
                'step' => $step,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('tap', "Wallet {$step} connection error", null, 0, $e);
        }

        if (! $response->successful()) {
            Log::error('Tap wallet error response', [
                'session_uuid' => $session->session_uuid,
                'step' => $step,
                'status' => $response->status(),
                'error_codes' => collect($response->json('errors') ?? [])->pluck('code')->filter()->values()->all(),
            ]);
            throw new PspApiException('tap', "Wallet {$step} returned ".$response->status(), null, $response->status());
        }

        return $response->json() ?? [];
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
