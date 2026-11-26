<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ChargeOutcomeUnknownException;
use App\Exceptions\PaymentUnverifiedException;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Support\CurrencyExponent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AmazonPaymentService
{
    /**
     * An APS response code is two digits for the command and three for the message. These messages
     * are temporary APS/acquirer failures (technical problem, connection or confirmation lost,
     * timeouts, still processing), not a refusal of the shopper's card: retry, never decline.
     */
    public const SYSTEM_ERROR_MESSAGES = ['006', '071', '777', '778', '779', '780', '781', '784'];

    /** Signature mismatch, invalid merchant identifier or access code, inactive merchant account. */
    public const CREDENTIAL_ERROR_MESSAGES = ['008', '009', '010', '015'];

    /** Order not found: APS has no payment for the reference, so nothing was charged. */
    public const NOT_FOUND_MESSAGES = ['036'];

    /**
     * CHECK_STATUS fields with the paid amount in minor units, per status; the first positive one
     * is used (card 3.12). Assumed from the APS docs (authorized_amount, captured_amount), not yet
     * confirmed in sandbox: adjust here.
     */
    public const CHECK_STATUS_AMOUNT_FIELDS = [
        'authorized' => ['authorized_amount', 'amount'],
        'captured' => ['captured_amount', 'authorized_amount', 'amount'],
    ];

    /** The APS docs list no currency in CHECK_STATUS; read when present, else the session currency gives the exponent. */
    public const CHECK_STATUS_CURRENCY_FIELD = 'currency';

    /**
     * Our reference for an app (SDK) payment, sent to APS as merchant_reference. Unique per
     * attempt: APS refuses a reference it has seen before.
     */
    public static function newMerchantReference(): string
    {
        return 'yc_'.str_replace('-', '', (string) Str::uuid());
    }

    /**
     * APS fort ids are numeric. Anything else we hold for an APS payment is a merchant reference
     * (ours, or one the app chose).
     */
    public static function isFortId(string $id): bool
    {
        return ctype_digit($id);
    }

    public static function isSystemError(string $responseCode): bool
    {
        return strlen($responseCode) === 5 && in_array(substr($responseCode, 2), self::SYSTEM_ERROR_MESSAGES, true);
    }

    public static function isCredentialError(string $responseCode): bool
    {
        return strlen($responseCode) === 5 && in_array(substr($responseCode, 2), self::CREDENTIAL_ERROR_MESSAGES, true);
    }

    private static function errorReason(string $responseCode): ?string
    {
        return match (true) {
            self::isSystemError($responseCode) => PspApiException::SYSTEM_ERROR,
            self::isCredentialError($responseCode) => PspApiException::CREDENTIALS_REJECTED,
            default => null,
        };
    }

    /**
     * Initialize an Amazon Payment Services (PayFort) payment.
     *
     * @return array{fort_id: string, payment_url: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function initializePayment(CheckoutSession $session, PaymentGateway $gateway): array
    {
        $config = $gateway->getServerConfig();
        $merchantIdentifier = $config['merchant_identifier'] ?? null;
        $accessCode = $config['access_code'] ?? null;
        $shaRequestPhrase = $config['sha_request_phrase'] ?? null;

        if (! $merchantIdentifier || ! $accessCode || ! $shaRequestPhrase) {
            throw new PspApiException('amazon_payment_services', 'Missing required credentials in gateway config');
        }

        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);
        $payload = $this->buildTokenizationPayload($session, $config, $gateway->is_test_mode);

        return [
            'merchant_identifier' => $merchantIdentifier,
            'access_code' => $accessCode,
            'payment_url' => $baseUrl.'/FortAPI/paymentPage',
            'tokenization_url' => $baseUrl.'/FortAPI/paymentApi',
            'request_params' => $payload,
            'psp_session_data' => [
                'merchant_reference' => $payload['merchant_reference'],
                'amount' => $session->amount,
                'currency' => $session->currency,
            ],
        ];
    }

    /**
     * Create a charge/purchase request to APS.
     *
     * @return array{fort_id: string, status: string, response_code: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function createCharge(CheckoutSession $session, PaymentGateway $gateway, string $tokenName): array
    {
        $config = $gateway->getServerConfig();
        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);

        $payload = $this->buildPurchasePayload($session, $config, $tokenName);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/FortAPI/paymentApi", $payload);
        } catch (\Throwable $e) {
            Log::error('APS API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('amazon_payment_services', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        $data = $response->json();
        $responseCode = $data['response_code'] ?? '';
        $status = $data['status'] ?? '';

        // APS response codes: 14000 = success, 20064 = 3DS required
        if (! in_array($responseCode, ['14000', '20064'])) {
            Log::error('APS API error response', [
                'session_uuid' => $session->session_uuid,
                'response_code' => $responseCode,
                'response_message' => $data['response_message'] ?? '',
                'body' => $data,
            ]);
            throw new PspApiException('amazon_payment_services', $data['response_message'] ?? 'Payment failed', $data, reason: self::errorReason((string) $responseCode));
        }

        return [
            'fort_id' => $data['fort_id'] ?? '',
            'status' => $status,
            'response_code' => $responseCode,
            '3ds_url' => $data['3ds_url'] ?? null,
            'psp_session_data' => $data,
        ];
    }

    /**
     * Verify an APS payment status, by fort id or, before APS gave us one, by merchant reference.
     * The answer must be for one of the session's merchant references (and the fort id asked for);
     * the session currency gives the exponent of the minor-unit amount when APS reports no currency.
     *
     * @throws PaymentUnverifiedException when the answer is for another payment, or paid without an amount
     */
    public function verifyPayment(string $fortId, PaymentGateway $gateway, CheckoutSession $session): PspPaymentStatus
    {
        $currency = $session->currency;
        $idField = self::isFortId($fortId) ? 'fort_id' : 'merchant_reference';

        $config = $gateway->getServerConfig();
        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);

        $payload = [
            'query_command' => 'CHECK_STATUS',
            'merchant_identifier' => $config['merchant_identifier'],
            'access_code' => $config['access_code'],
            $idField => $fortId,
            'language' => 'en',
        ];

        $payload['signature'] = $this->generateSignature($payload, $config['sha_request_phrase'], $config['sha_type'] ?? 'SHA-256');

        Log::info('APS CHECK_STATUS request', [$idField => $fortId]);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/FortAPI/paymentApi", $payload);
        } catch (\Throwable $e) {
            Log::error('APS verify connection error', ['fort_id' => $fortId, 'error' => $e->getMessage()]);
            throw new PspApiException('amazon_payment_services', 'Verification connection error', null, 0, $e);
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            throw new PspApiException('amazon_payment_services', 'Verification failed with status '.$response->status(), null, $response->status());
        }

        $data = $response->json();
        $transactionStatus = strtolower($data['transaction_status'] ?? '');
        $responseCode = $data['response_code'] ?? '';

        Log::info('APS CHECK_STATUS response', [
            'fort_id' => $fortId,
            'response_code' => $responseCode,
            'transaction_status' => $transactionStatus,
            'response_message' => $data['response_message'] ?? '',
        ]);

        // Response codes: 12000 = CHECK_STATUS success, 14000 = transaction success
        if (in_array($responseCode, ['12000', '14000'])) {
            $status = match ($transactionStatus) {
                '02', 'authorized' => 'authorized',
                '04', '14', 'captured', 'purchase' => 'captured',
                // Authorization/capture/purchase failed, refunded, voided, incomplete, check-status failed, tokenization failed
                '03', '05', '06', '08', '10', '11', '13', '17' => 'failed',
                // Uncertain, pending, on hold
                '15', '19', '20' => 'pending',
                // Anything else, including 07 refund failed and 09 void failed, needs staff to look
                default => throw $this->unknownStatus($fortId, $transactionStatus),
            };

            $this->ensureSessionPayment($data, $idField === 'fort_id' ? $fortId : null, $session);

            return self::checkStatusResult($status, $data, $currency)->verified('amazon_payment_services');
        }

        if (strlen((string) $responseCode) === 5 && in_array(substr((string) $responseCode, 2), self::NOT_FOUND_MESSAGES, true)) {
            Log::info('APS CHECK_STATUS order not found', ['fort_id' => $fortId, 'response_code' => $responseCode]);

            throw new PspApiException('amazon_payment_services', 'Order not found', null, 404);
        }

        if (self::isSystemError((string) $responseCode)) {
            Log::warning('APS CHECK_STATUS system error, retryable', ['fort_id' => $fortId, 'response_code' => $responseCode]);

            throw new PspApiException('amazon_payment_services', 'Check status system error', reason: PspApiException::SYSTEM_ERROR);
        }

        // Signature mismatch or a bad request: our problem, not the shopper's payment.
        Log::error('APS CHECK_STATUS request rejected', ['fort_id' => $fortId, 'response_code' => $responseCode]);

        throw new PspApiException('amazon_payment_services', 'Check status rejected', reason: self::errorReason((string) $responseCode));
    }

    /**
     * The merchant references we gave APS for the session's payments (SDK, hosted page, wallet).
     *
     * @return list<string>
     */
    public static function sessionReferences(CheckoutSession $session): array
    {
        return $session->paymentTransactions()
            ->whereIn('psp_type', ['amazon_payment_services', 'aps'])
            ->get(['psp_transaction_id', 'psp_session_data'])
            ->flatMap(fn ($transaction) => [
                $transaction->psp_transaction_id,
                $transaction->psp_session_data['merchant_reference'] ?? null,
                $transaction->psp_session_data['wallet_reference'] ?? null,
            ])
            ->filter(fn ($reference) => is_string($reference) && $reference !== '' && ! self::isFortId($reference))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @throws PaymentUnverifiedException
     */
    private function ensureSessionPayment(array $data, ?string $fortId, CheckoutSession $session): void
    {
        $reference = $data['merchant_reference'] ?? null;
        $answeredFortId = $data['fort_id'] ?? null;

        $ours = is_string($reference) && in_array($reference, self::sessionReferences($session), true)
            && ($fortId === null || blank($answeredFortId) || (string) $answeredFortId === $fortId);

        if (! $ours) {
            Log::error('APS CHECK_STATUS answer is not for this session\'s payment', [
                'session_uuid' => $session->session_uuid,
                'fort_id' => $fortId,
                'answered_fort_id' => $answeredFortId,
                'merchant_reference' => is_string($reference) ? $reference : null,
            ]);

            throw new PaymentUnverifiedException('amazon_payment_services', 'Check status answer for another payment');
        }
    }

    private static function checkStatusResult(string $status, array $data, ?string $currency): PspPaymentStatus
    {
        $minor = null;

        foreach (self::CHECK_STATUS_AMOUNT_FIELDS[$status] ?? [] as $field) {
            $value = $data[$field] ?? null;

            if ((is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0) {
                $minor = $value;
                break;
            }
        }

        return PspPaymentStatus::fromMinor($status, $minor, $data[self::CHECK_STATUS_CURRENCY_FIELD] ?? null, $currency);
    }

    private function unknownStatus(string $fortId, string $status): PspApiException
    {
        Log::error('APS CHECK_STATUS unknown transaction status', ['fort_id' => $fortId, 'transaction_status' => $status]);

        return new PspApiException('amazon_payment_services', 'Unknown payment status');
    }

    /**
     * Generate an SDK token for mobile SDK integration.
     *
     * @return array{sdk_token: string, merchant_identifier: string}
     *
     * @throws PspApiException
     */
    public function generateSdkToken(CheckoutSession $session, PaymentGateway $gateway, string $deviceId): array
    {
        $config = $gateway->getServerConfig();
        $merchantIdentifier = $config['merchant_identifier'] ?? null;
        $accessCode = $config['access_code'] ?? null;
        $shaRequestPhrase = $config['sha_request_phrase'] ?? null;

        if (! $merchantIdentifier || ! $accessCode || ! $shaRequestPhrase) {
            throw new PspApiException('amazon_payment_services', 'Missing required credentials in gateway config');
        }

        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);

        $payload = [
            'service_command' => 'SDK_TOKEN',
            'merchant_identifier' => $merchantIdentifier,
            'access_code' => $accessCode,
            'device_id' => $deviceId,
            'language' => 'en',
        ];

        $payload['signature'] = $this->generateSignature($payload, $shaRequestPhrase, $config['sha_type'] ?? 'SHA-256');

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/FortAPI/paymentApi", $payload);
        } catch (\Throwable $e) {
            Log::error('APS SDK token API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('amazon_payment_services', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        $data = $response->json();
        $responseCode = $data['response_code'] ?? '';

        if ($responseCode !== '22000') {
            Log::error('APS SDK token error response', [
                'session_uuid' => $session->session_uuid,
                'response_code' => $responseCode,
                'response_message' => $data['response_message'] ?? '',
            ]);
            throw new PspApiException('amazon_payment_services', $data['response_message'] ?? 'Failed to generate SDK token', ['response_code' => $responseCode]);
        }

        return [
            'sdk_token' => $data['sdk_token'] ?? '',
            'merchant_identifier' => $merchantIdentifier,
        ];
    }

    /**
     * Temporary APS failures (technical problem, connection or confirmation lost, timeouts, still
     * processing): a wallet purchase answered with one may still have gone through. Card 3.6 has
     * the same list as SYSTEM_ERROR_MESSAGES; use isSystemError() once it is merged.
     */
    private const UNCLEAR_MESSAGES = ['006', '071', '777', '778', '779', '780', '781', '784'];

    /**
     * Charge an Apple Pay token for the session amount (PURCHASE, digital_wallet APPLE_PAY). APS
     * decrypts the token with the client's Apple Pay certificate in the APS portal. $reference is
     * our merchant reference, unique per attempt.
     *
     * @param  array  $token  {paymentData: {data, signature, header, version}, paymentMethod?}
     * @return array{psp_transaction_id: string, status: string, psp_status: string, redirect_url: ?string, paid: PspPaymentStatus}
     *
     * @throws PspApiException
     */
    public function chargeApplePay(CheckoutSession $session, PaymentGateway $gateway, array $token, string $reference, ?string $customerIp = null): array
    {
        [$config, $accessCode, $shaRequestPhrase] = $this->applePayCredentials($gateway);

        $paymentData = $token['paymentData'];
        $paymentMethod = $token['paymentMethod'] ?? [];

        $payload = [
            'digital_wallet' => 'APPLE_PAY',
            'command' => 'PURCHASE',
            'access_code' => $accessCode,
            'merchant_identifier' => $config['merchant_identifier'],
            'merchant_reference' => $reference,
            'amount' => (string) CurrencyExponent::toMinor($session->amount, $session->currency),
            'currency' => $session->currency,
            'language' => 'en',
            'customer_email' => $session->customer_email,
            'apple_data' => $paymentData['data'],
            'apple_signature' => $paymentData['signature'],
            'apple_header' => [
                'apple_transactionId' => $paymentData['header']['transactionId'] ?? '',
                'apple_ephemeralPublicKey' => $paymentData['header']['ephemeralPublicKey'] ?? '',
                'apple_publicKeyHash' => $paymentData['header']['publicKeyHash'] ?? '',
            ],
            'apple_paymentMethod' => [
                'apple_displayName' => $paymentMethod['displayName'] ?? '',
                'apple_network' => $paymentMethod['network'] ?? '',
                'apple_type' => $paymentMethod['type'] ?? '',
            ],
        ];

        if ($customerIp) {
            $payload['customer_ip'] = $customerIp;
        }

        $payload['signature'] = $this->generateSignature($payload, $shaRequestPhrase, $config['sha_type'] ?? 'SHA-256');

        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/FortAPI/paymentApi", $payload);
        } catch (\Throwable $e) {
            Log::error('APS Apple Pay connection error', [
                'session_uuid' => $session->session_uuid,
                'merchant_reference' => $reference,
                'error' => $e->getMessage(),
            ]);
            throw new ChargeOutcomeUnknownException('amazon_payment_services', 'Apple Pay connection error', null, 0, $e);
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            throw new ChargeOutcomeUnknownException('amazon_payment_services', 'Apple Pay purchase failed with status '.$response->status(), null, $response->status());
        }

        $data = $response->json() ?? [];
        $responseCode = (string) ($data['response_code'] ?? '');
        $pspStatus = (string) ($data['status'] ?? '');
        $fortId = (string) ($data['fort_id'] ?? '');

        Log::info('APS Apple Pay purchase response', [
            'session_uuid' => $session->session_uuid,
            'merchant_reference' => $reference,
            'fort_id' => $fortId,
            'response_code' => $responseCode,
            'status' => $pspStatus,
        ]);

        $unclear = fn (string $why) => new ChargeOutcomeUnknownException('amazon_payment_services', "Apple Pay purchase: {$why}");

        // 14 purchase success, 02 authorized, 20064 3-D Secure needed, 15/19/20 uncertain or pending
        // (CHECK_STATUS settles it), 13 purchase failure (declined), 00 invalid request (our setup).
        // A temporary APS failure or an answer we can't read may still have charged the shopper.
        $status = match (true) {
            $responseCode === '' => throw $unclear('no answer'),
            strlen($responseCode) === 5 && in_array(substr($responseCode, 2), self::UNCLEAR_MESSAGES, true) => throw $unclear("system error {$responseCode}"),
            $responseCode === '14000' => 'captured',
            $pspStatus === '02' => 'authorized',
            $responseCode === '20064', in_array($pspStatus, ['15', '19', '20'], true) => 'pending',
            $pspStatus === '13' => 'failed',
            $pspStatus === '00' => throw new PspApiException('amazon_payment_services', 'Apple Pay purchase rejected'),
            default => throw $unclear("unexpected answer {$responseCode}"),
        };

        if ($status !== 'failed' && $fortId === '') {
            throw $unclear('no fort_id');
        }

        return [
            'psp_transaction_id' => $fortId !== '' ? $fortId : $reference,
            'status' => $status,
            'psp_status' => $responseCode,
            'redirect_url' => $status === 'pending' ? ($data['3ds_url'] ?? null) : null,
            'paid' => PspPaymentStatus::fromMinor($status, $data['amount'] ?? null, $data['currency'] ?? null, $session->currency),
        ];
    }

    /**
     * Look a wallet attempt up by our merchant reference when its purchase answer never came
     * (CHECK_STATUS by merchant_reference). Null when APS has no such order.
     *
     * @return array{psp_transaction_id: string, status: string, psp_status: string, redirect_url: ?string, paid: PspPaymentStatus}|null
     *
     * @throws PspApiException when APS can't be asked or its answer is not conclusive
     */
    public function findWalletCharge(string $reference, PaymentGateway $gateway, ?string $currency = null): ?array
    {
        [$config, $accessCode, $shaRequestPhrase] = $this->applePayCredentials($gateway);

        $payload = [
            'query_command' => 'CHECK_STATUS',
            'merchant_identifier' => $config['merchant_identifier'],
            'access_code' => $accessCode,
            'merchant_reference' => $reference,
            'language' => 'en',
        ];
        $payload['signature'] = $this->generateSignature($payload, $shaRequestPhrase, $config['sha_type'] ?? 'SHA-256');

        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);

        try {
            $response = Http::withHeaders(['Content-Type' => 'application/json'])
                ->timeout(30)
                ->post("{$baseUrl}/FortAPI/paymentApi", $payload);
        } catch (\Throwable $e) {
            Log::error('APS wallet lookup connection error', ['merchant_reference' => $reference, 'error' => $e->getMessage()]);
            throw new PspApiException('amazon_payment_services', 'Wallet lookup connection error', null, 0, $e);
        }

        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            throw new PspApiException('amazon_payment_services', 'Wallet lookup failed with status '.$response->status(), null, $response->status());
        }

        $data = $response->json() ?? [];
        $responseCode = (string) ($data['response_code'] ?? '');
        $transactionStatus = (string) ($data['transaction_status'] ?? '');
        $fortId = (string) ($data['fort_id'] ?? '');

        Log::info('APS wallet lookup', ['merchant_reference' => $reference, 'response_code' => $responseCode, 'transaction_status' => $transactionStatus, 'fort_id' => $fortId]);

        if (strlen($responseCode) === 5 && substr($responseCode, 2) === '036') {
            return null;
        }

        if ($responseCode !== '12000') {
            throw new PspApiException('amazon_payment_services', "Wallet lookup not conclusive ({$responseCode})", null, 503);
        }

        $status = match ($transactionStatus) {
            '02' => 'authorized',
            '04', '14' => 'captured',
            '03', '05', '06', '08', '10', '11', '13', '17' => 'failed',
            '15', '19', '20' => 'pending',
            default => throw new PspApiException('amazon_payment_services', "Wallet lookup status unclear ({$transactionStatus})", null, 503),
        };

        if ($status !== 'failed' && $fortId === '') {
            throw new PspApiException('amazon_payment_services', 'Wallet lookup without fort_id', null, 503);
        }

        return [
            'psp_transaction_id' => $fortId !== '' ? $fortId : $reference,
            'status' => $status,
            'psp_status' => $transactionStatus,
            'redirect_url' => null,
            'paid' => self::checkStatusResult($status, $data, $currency),
        ];
    }

    /**
     * Merchant config plus the Apple Pay access code and SHA request phrase: APS can give Apple
     * Pay its own, else the main ones.
     *
     * @return array{0: array, 1: string, 2: string}
     */
    private function applePayCredentials(PaymentGateway $gateway): array
    {
        $config = $gateway->getServerConfig();
        $walletConfig = $gateway->wallet_config ?? [];

        $accessCode = ($walletConfig['apple_pay_access_code'] ?? null) ?: ($config['access_code'] ?? null);
        $shaRequestPhrase = ($walletConfig['apple_pay_sha_request_phrase'] ?? null) ?: ($config['sha_request_phrase'] ?? null);

        if (empty($config['merchant_identifier']) || ! $accessCode || ! $shaRequestPhrase) {
            throw new PspApiException('amazon_payment_services', 'Missing required credentials in gateway config');
        }

        return [$config, $accessCode, $shaRequestPhrase];
    }

    /**
     * Verify the response signature from APS.
     */
    public function verifyResponseSignature(array $response, PaymentGateway $gateway): bool
    {
        $config = $gateway->getServerConfig();
        $shaResponsePhrase = $config['sha_response_phrase'] ?? '';
        $shaType = $config['sha_type'] ?? 'SHA-256';

        $receivedSignature = $response['signature'] ?? '';
        unset($response['signature']);

        if ($shaResponsePhrase === '' || ! is_string($receivedSignature) || $receivedSignature === '') {
            return false;
        }

        foreach ($response as $value) {
            if (! is_scalar($value) && $value !== null) {
                return false;
            }
        }

        $calculatedSignature = $this->generateSignature($response, $shaResponsePhrase, $shaType);

        return hash_equals($calculatedSignature, $receivedSignature);
    }

    private function buildTokenizationPayload(CheckoutSession $session, array $config, bool $isTestMode): array
    {
        $merchantReference = 'ORD-'.$session->session_uuid;
        $amount = CurrencyExponent::toMinor($session->amount, $session->currency); // APS expects amount in minor units

        $payload = [
            'service_command' => 'TOKENIZATION',
            'merchant_identifier' => $config['merchant_identifier'],
            'access_code' => $config['access_code'],
            'merchant_reference' => $merchantReference,
            'language' => 'en',
            'return_url' => config('app.url').'/api/v1/payments/aps/callback?session='.$session->session_uuid,
        ];

        $payload['signature'] = $this->generateSignature($payload, $config['sha_request_phrase'], $config['sha_type'] ?? 'SHA-256');

        return $payload;
    }

    private function buildPurchasePayload(CheckoutSession $session, array $config, string $tokenName): array
    {
        $merchantReference = 'ORD-'.$session->session_uuid;
        $amount = CurrencyExponent::toMinor($session->amount, $session->currency);

        $payload = [
            'command' => 'PURCHASE',
            'merchant_identifier' => $config['merchant_identifier'],
            'access_code' => $config['access_code'],
            'merchant_reference' => $merchantReference,
            'amount' => (string) $amount,
            'currency' => $session->currency,
            'language' => 'en',
            'customer_email' => $session->customer_email,
            'token_name' => $tokenName,
            'return_url' => config('app.url').'/api/v1/payments/aps/callback?session='.$session->session_uuid,
        ];

        if (! empty($session->customer_phone)) {
            $payload['phone_number'] = $session->customer_phone;
        }

        $payload['signature'] = $this->generateSignature($payload, $config['sha_request_phrase'], $config['sha_type'] ?? 'SHA-256');

        return $payload;
    }

    /**
     * Generate SHA signature for APS request/response.
     */
    private function generateSignature(array $params, string $shaPhrase, string $shaType = 'SHA-256'): string
    {
        ksort($params);

        $signatureString = $shaPhrase;
        foreach ($params as $key => $value) {
            if ($key === 'signature' || $value === '' || $value === null) {
                continue;
            }
            // Nested objects (apple_header, apple_paymentMethod) sign as key={k=v, k=v}.
            if (is_array($value)) {
                $value = '{'.implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($value), $value)).'}';
            }
            $signatureString .= $key.'='.$value;
        }
        $signatureString .= $shaPhrase;

        $algorithm = match (strtoupper($shaType)) {
            'SHA-512' => 'sha512',
            default => 'sha256',
        };

        return hash($algorithm, $signatureString);
    }

    /**
     * Initialize an Apple Pay payment with APS.
     *
     * @return array{fort_id: string, status: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function initializeApplePayPayment(CheckoutSession $session, PaymentGateway $gateway, array $applePayData): array
    {
        $config = $gateway->getServerConfig();
        $walletConfig = $gateway->wallet_config ?? [];

        $merchantIdentifier = $config['merchant_identifier'] ?? null;
        $accessCode = $config['access_code'] ?? null;

        if (! $merchantIdentifier || ! $accessCode) {
            throw new PspApiException('amazon_payment_services', 'Missing required credentials in gateway config');
        }

        $baseUrl = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl($gateway->is_test_mode);
        $payload = $this->buildApplePayPayload($session, $config, $walletConfig, $applePayData);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/FortAPI/paymentApi", $payload);
        } catch (\Throwable $e) {
            Log::error('APS Apple Pay API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('amazon_payment_services', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        $data = $response->json();
        $responseCode = $data['response_code'] ?? '';
        $status = $data['status'] ?? '';

        if ($responseCode !== '14000') {
            Log::error('APS Apple Pay API error response', [
                'session_uuid' => $session->session_uuid,
                'response_code' => $responseCode,
                'response_message' => $data['response_message'] ?? '',
                'body' => $data,
            ]);
            throw new PspApiException('amazon_payment_services', $data['response_message'] ?? 'Apple Pay payment failed', $data);
        }

        return [
            'fort_id' => $data['fort_id'] ?? '',
            'status' => $status,
            'response_code' => $responseCode,
            'psp_session_data' => $data,
        ];
    }

    /**
     * Create Apple Pay merchant session for domain validation.
     */
    public function createApplePaySession(PaymentGateway $gateway, string $validationUrl): array
    {
        $walletConfig = $gateway->wallet_config ?? [];

        $merchantId = $walletConfig['apple_pay_merchant_id'] ?? null;
        $certificate = $walletConfig['apple_pay_certificate'] ?? null;
        $privateKey = $walletConfig['apple_pay_key'] ?? null;
        $domain = $walletConfig['apple_pay_domain'] ?? null;

        if (! $merchantId || ! $certificate || ! $privateKey || ! $domain) {
            throw new PspApiException('amazon_payment_services', 'Missing Apple Pay configuration');
        }

        // Create temporary certificate files
        $certFile = tempnam(sys_get_temp_dir(), 'apple_cert_');
        $keyFile = tempnam(sys_get_temp_dir(), 'apple_key_');

        file_put_contents($certFile, $certificate);
        file_put_contents($keyFile, $privateKey);

        try {
            $response = Http::withOptions([
                'cert' => $certFile,
                'ssl_key' => $keyFile,
            ])
                ->timeout(30)
                ->post($validationUrl, [
                    'merchantIdentifier' => $merchantId,
                    'displayName' => 'YottoCode',
                    'initiative' => 'web',
                    'initiativeContext' => $domain,
                ]);

            return $response->json();
        } catch (\Throwable $e) {
            Log::error('Apple Pay session creation failed', ['error' => $e->getMessage()]);
            throw new PspApiException('amazon_payment_services', 'Apple Pay session creation failed: '.$e->getMessage());
        } finally {
            @unlink($certFile);
            @unlink($keyFile);
        }
    }

    private function buildApplePayPayload(CheckoutSession $session, array $config, array $walletConfig, array $applePayData): array
    {
        $merchantReference = 'ORD-'.$session->session_uuid;
        $amount = CurrencyExponent::toMinor($session->amount, $session->currency);

        $payload = [
            'command' => 'PURCHASE',
            'merchant_identifier' => $config['merchant_identifier'],
            'access_code' => $config['access_code'],
            'merchant_reference' => $merchantReference,
            'amount' => (string) $amount,
            'currency' => $session->currency,
            'language' => 'en',
            'customer_email' => $session->customer_email,
            'digital_wallet' => 'APPLE_PAY',
            'apple_data' => $applePayData['paymentData']['data'] ?? '',
            'apple_signature' => $applePayData['paymentData']['signature'] ?? '',
            'apple_header' => json_encode($applePayData['paymentData']['header'] ?? []),
            'apple_paymentMethod' => json_encode($applePayData['paymentMethod'] ?? []),
            'return_url' => config('app.url').'/api/v1/payments/aps/apple-pay/callback?session='.$session->session_uuid,
        ];

        $payload['signature'] = $this->generateSignature($payload, $config['sha_request_phrase'], $config['sha_type'] ?? 'SHA-256');

        return $payload;
    }
}
