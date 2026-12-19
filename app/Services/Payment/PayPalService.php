<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Services\Checkout\CheckoutSessionService;
use App\Support\CurrencyExponent;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * PayPal for shoppers (card 10.8), with the client's own PayPal REST app (Orders v2). The server
 * creates the order (intent CAPTURE); the shopper approves it on PayPal's page; the server captures
 * it, so no money moves without our capture call, and only while the checkout still takes payment.
 */
class PayPalService
{
    /** Webhook events the client subscribes to (Guide::PayPal, the Webhook ID hint). */
    public const WEBHOOK_EVENTS = ['CHECKOUT.ORDER.APPROVED', 'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED'];

    /**
     * Longer than the worst case under the lock: token (15 s) and order read (30 s), each retried once
     * after a 401, then the capture (30 s) with its own 401 retry, or a re-read after "already captured".
     */
    private const ORDER_LOCK_SECONDS = 300;

    private const ORDER_LOCK_WAIT_SECONDS = 20;

    /** PayPal takes these without decimals. */
    private const NO_DECIMALS = ['HUF', 'JPY', 'TWD'];

    /** Orders the shopper has not approved yet. */
    private const UNAPPROVED = ['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED'];

    public function __construct(private CheckoutSessionService $sessions) {}

    /**
     * "Test connection" (card 4.2): an OAuth token with the saved client id and secret (sandbox or
     * live per Test Mode), then the saved webhook, which must point at our URL with the three events.
     *
     * @throws ConnectionException
     */
    public function testConnection(PaymentGateway $gateway): ConnectionTestResult
    {
        $config = $gateway->getServerConfig();
        $webhookId = trim((string) ($config['webhook_id'] ?? ''));

        if ($webhookId === '') {
            return ConnectionTestResult::failed('Add the Webhook ID first: add a webhook to your PayPal app, then copy its ID. Without it, payments the app could not confirm are not settled.');
        }

        $token = $this->tokenResponse($gateway);

        if (! $token->successful()) {
            return in_array($token->status(), [400, 401, 403], true) && in_array($token->json('error'), ['invalid_client', 'unauthorized_client', null], true)
                ? ConnectionTestResult::rejected('PayPal', 'client ID and secret', $gateway->is_test_mode)
                : ConnectionTestResult::unexpected('PayPal', $token, $token->json('error_description'));
        }

        $webhook = Http::withToken((string) $token->json('access_token'))
            ->acceptJson()
            ->timeout(15)
            ->get($this->baseUrl($gateway).'/v1/notifications/webhooks/'.rawurlencode($webhookId));

        if ($webhook->status() === 404 || $webhook->json('name') === 'INVALID_RESOURCE_ID') {
            return ConnectionTestResult::failed('PayPal has no webhook with the saved Webhook ID in this '.ConnectionTestResult::environment($gateway->is_test_mode).' app. Copy the ID from the webhook of the same PayPal app as the client ID.');
        }

        if (! $webhook->successful()) {
            return ConnectionTestResult::unexpected('PayPal', $webhook, $webhook->json('message'));
        }

        $expectedUrl = PaymentReturnUrls::webhook('paypal');

        if (rtrim((string) $webhook->json('url'), '/') !== $expectedUrl) {
            return ConnectionTestResult::failed("The PayPal webhook sends to another address. Set its URL to {$expectedUrl}.");
        }

        $events = collect($webhook->json('event_types') ?? [])->pluck('name')->all();
        $missing = in_array('*', $events, true) ? [] : array_values(array_diff(self::WEBHOOK_EVENTS, $events));

        if ($missing) {
            return ConnectionTestResult::failed('The PayPal webhook is missing the events '.implode(', ', $missing).'. Add them to the webhook in your PayPal app.');
        }

        return ConnectionTestResult::ok('PayPal', $gateway->is_test_mode);
    }

    /**
     * Create the session's order: intent CAPTURE, the session total, one order per session
     * (PayPal-Request-Id; a new one per attempt after an order was given up), custom_id "yc:<tenant id>:<session uuid>" for the webhook.
     *
     * @return array{order_id: string, approval_url: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function createOrder(CheckoutSession $session, PaymentGateway $gateway, string $returnUrl, string $cancelUrl, string $brandName, int $attempt = 1): array
    {
        $order = $this->send($gateway, 'post', '/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $session->session_uuid,
                'custom_id' => self::customId($session),
                'invoice_id' => 'yc-'.$session->session_uuid,
                'description' => 'Checkout '.$session->session_uuid,
                'amount' => ['currency_code' => strtoupper($session->currency), 'value' => self::toPayPalValue((string) $session->amount, $session->currency)],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => mb_substr($brandName, 0, 127),
                'user_action' => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
            ]]],
        ], "yottocode-checkout-{$session->session_uuid}".($attempt > 1 ? "-{$attempt}" : ''));

        $approvalUrl = collect($order['links'] ?? [])->first(fn ($link) => in_array($link['rel'] ?? null, ['payer-action', 'approve'], true))['href'] ?? null;

        if (! is_string($order['id'] ?? null) || ! is_string($approvalUrl) || ! str_starts_with($approvalUrl, 'https://')) {
            throw new PspApiException('paypal', 'Missing order id or approval link in response');
        }

        Log::info('PayPal order created', ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'order_id' => $order['id'], 'psp_status' => $order['status'] ?? null]);

        return [
            'order_id' => $order['id'],
            'approval_url' => $approvalUrl,
            'psp_session_data' => ['id' => $order['id'], 'status' => $order['status'] ?? null, 'approval_url' => $approvalUrl, 'return_url' => $returnUrl, 'cancel_url' => $cancelUrl],
        ];
    }

    /**
     * Status and paid amount of the order. Approved: captured now, only while the checkout takes
     * payment (card 3.16, as Tamara's authorise) and its total is the checkout's; else not taken.
     * Not approved once the checkout has expired: failed (nothing can be charged without our capture).
     *
     * @throws PspApiException
     */
    public function verifyPayment(string $orderId, PaymentGateway $gateway, CheckoutSession $session): PspPaymentStatus
    {
        return $this->withOrderLock($session, fn () => $this->readOrCapture($orderId, $gateway, $session));
    }

    /**
     * Runs $callback holding the session's PayPal order lock: capturing an order and giving it up for
     * another method (OpenPayments) never interleave.
     *
     * @throws PspApiException when the lock can't be had in time (retry later)
     */
    public function withOrderLock(CheckoutSession $session, \Closure $callback): mixed
    {
        try {
            return Cache::lock("checkout:paypal-order:{$session->tenant_id}:{$session->id}", self::ORDER_LOCK_SECONDS)
                ->block(self::ORDER_LOCK_WAIT_SECONDS, $callback);
        } catch (LockTimeoutException $e) {
            throw new PspApiException('paypal', 'Order busy', null, 0, $e);
        }
    }

    private function readOrCapture(string $orderId, PaymentGateway $gateway, CheckoutSession $session): PspPaymentStatus
    {
        // Given up for another method meanwhile: never captured.
        $transaction = PaymentTransaction::where('checkout_session_id', $session->id)->where('psp_type', 'paypal')->where('psp_transaction_id', $orderId)->first();

        if ($transaction?->status === PaymentTransaction::STATUS_FAILED) {
            return new PspPaymentStatus('failed');
        }

        $order = $this->send($gateway, 'get', '/v2/checkout/orders/'.rawurlencode($orderId));
        $status = $order['status'] ?? null;

        Log::info('PayPal verify payment', ['session_uuid' => $session->session_uuid, 'order_id' => $orderId, 'psp_status' => $status]);

        if ($status === 'APPROVED') {
            $total = self::orderTotal($order, 'authorized');

            if (! $this->sessions->acceptsPayment($session, 'paypal', $orderId, 'PayPal')) {
                return new PspPaymentStatus('failed', $total->amount, $total->currency);
            }

            if ($total->amount !== null && ! $total->isFor((string) $session->amount, (string) $session->currency)) {
                Log::warning('PayPal order not captured: its total is not the checkout total', ['order_id' => $orderId, 'session_uuid' => $session->session_uuid]);

                return $total;
            }

            $order = $this->capture($orderId, $gateway);
            $status = $order['status'] ?? null;
        }

        if (in_array($status, self::UNAPPROVED, true)) {
            return $session->expires_at?->isPast() ? new PspPaymentStatus('failed') : (new PspPaymentStatus('pending'))->forShopper();
        }

        return self::orderStatus($order)->verified('paypal');
    }

    /**
     * Whether the shopper never approved the order (CREATED, SAVED, PAYER_ACTION_REQUIRED): nothing
     * can be charged on it without their approval and our capture.
     *
     * @throws PspApiException
     */
    public function isUnapproved(string $orderId, PaymentGateway $gateway): bool
    {
        $order = $this->send($gateway, 'get', '/v2/checkout/orders/'.rawurlencode($orderId));

        return in_array($order['status'] ?? null, self::UNAPPROVED, true);
    }

    /**
     * A captured (COMPLETED) or VOIDED order as a PspPaymentStatus, from its first capture.
     *
     * @throws PspApiException on a status we don't know, or a capture refunded since
     */
    public static function orderStatus(array $order): PspPaymentStatus
    {
        $status = $order['status'] ?? null;

        if ($status === 'VOIDED') {
            return new PspPaymentStatus('failed');
        }

        if (in_array($status, self::UNAPPROVED, true) || $status === 'APPROVED') {
            return new PspPaymentStatus('pending');
        }

        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;

        if ($status !== 'COMPLETED' || ! is_array($capture)) {
            throw self::unknownStatus($order['id'] ?? null, $status);
        }

        $captureStatus = match ($capture['status'] ?? null) {
            'COMPLETED' => 'captured',
            'PENDING' => 'pending',
            'DECLINED', 'FAILED' => 'failed',
            default => throw self::unknownStatus($order['id'] ?? null, 'capture '.($capture['status'] ?? 'none')),
        };

        return PspPaymentStatus::fromDecimal($captureStatus, $capture['amount']['value'] ?? null, $capture['amount']['currency_code'] ?? null);
    }

    /**
     * Whether a webhook really comes from PayPal for this client's webhook: PayPal checks the
     * transmission headers and the event body (POST /v1/notifications/verify-webhook-signature).
     *
     * @throws PspApiException when PayPal can't be asked
     */
    public function verifyWebhook(Request $request, PaymentGateway $gateway): bool
    {
        $webhookId = trim((string) ($gateway->getServerConfig()['webhook_id'] ?? ''));
        $headers = [
            'auth_algo' => $request->header('PAYPAL-AUTH-ALGO'),
            'cert_url' => $request->header('PAYPAL-CERT-URL'),
            'transmission_id' => $request->header('PAYPAL-TRANSMISSION-ID'),
            'transmission_sig' => $request->header('PAYPAL-TRANSMISSION-SIG'),
            'transmission_time' => $request->header('PAYPAL-TRANSMISSION-TIME'),
        ];
        $raw = trim($request->getContent());

        if ($webhookId === '' || in_array(null, $headers, true) || ! is_object(json_decode($raw))) {
            return false;
        }

        // PayPal checks the event byte for byte: the raw body goes in as received, never re-encoded.
        $fields = json_encode([...$headers, 'webhook_id' => $webhookId], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $answer = $this->send($gateway, 'post', '/v1/notifications/verify-webhook-signature', rawJson: substr($fields, 0, -1).',"webhook_event":'.$raw.'}');

        return ($answer['verification_status'] ?? null) === 'SUCCESS';
    }

    /** The custom_id our orders carry: "yc:<tenant id>:<session uuid>". */
    public static function customId(CheckoutSession $session): string
    {
        return "yc:{$session->tenant_id}:{$session->session_uuid}";
    }

    /**
     * @return array{tenant_id: int, session_uuid: string}|null
     */
    public static function parseCustomId(mixed $customId): ?array
    {
        if (! is_string($customId) || ! preg_match('/^yc:(\d+):([0-9a-f-]{36})$/i', $customId, $m)) {
            return null;
        }

        return ['tenant_id' => (int) $m[1], 'session_uuid' => $m[2]];
    }

    /**
     * A decimal amount as PayPal's value: the currency's decimals, none for HUF, JPY and TWD.
     *
     * @throws PspApiException when PayPal can't take the amount
     */
    public static function toPayPalValue(string $amount, string $currency): string
    {
        if (! CurrencyExponent::fits($amount, $currency)) {
            throw new PspApiException('paypal', "Amount not chargeable: {$amount} {$currency}");
        }

        $value = CurrencyExponent::format($amount, $currency);

        if (in_array(strtoupper($currency), self::NO_DECIMALS, true)) {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

            if (rtrim($fraction, '0') !== '') {
                throw new PspApiException('paypal', "PayPal takes {$currency} without decimals; got {$amount}");
            }

            return $whole;
        }

        return $value;
    }

    private static function orderTotal(array $order, string $status): PspPaymentStatus
    {
        $amount = $order['purchase_units'][0]['amount'] ?? [];

        return PspPaymentStatus::fromDecimal($status, $amount['value'] ?? null, $amount['currency_code'] ?? null);
    }

    /**
     * Capture an approved order (idempotent: one request id per order). Already captured: read again.
     * The shopper's funding declined: the order stays approved but is never paid, so failed.
     *
     * @throws PspApiException
     */
    private function capture(string $orderId, PaymentGateway $gateway): array
    {
        try {
            $order = $this->send($gateway, 'post', '/v2/checkout/orders/'.rawurlencode($orderId).'/capture', (object) [], "yottocode-capture-{$orderId}");
        } catch (PspApiException $e) {
            $issue = $e->responseData['details'][0]['issue'] ?? null;

            return match ($issue) {
                'ORDER_ALREADY_CAPTURED' => $this->send($gateway, 'get', '/v2/checkout/orders/'.rawurlencode($orderId)),
                'INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED', 'TRANSACTION_REFUSED' => ['id' => $orderId, 'status' => 'VOIDED'],
                default => throw $e,
            };
        }

        Log::info('PayPal order captured', ['order_id' => $orderId, 'psp_status' => $order['status'] ?? null, 'capture_status' => $order['purchase_units'][0]['payments']['captures'][0]['status'] ?? null]);

        return $order;
    }

    private static function unknownStatus(mixed $orderId, mixed $status): PspApiException
    {
        Log::error('PayPal unknown order status', ['order_id' => $orderId, 'psp_status' => $status]);

        return new PspApiException('paypal', 'Unknown payment status');
    }

    private function baseUrl(PaymentGateway $gateway): string
    {
        return PaymentGatewayType::PAYPAL->getApiUrl($gateway->is_test_mode);
    }

    /**
     * @throws ConnectionException
     */
    private function tokenResponse(PaymentGateway $gateway): Response
    {
        $config = $gateway->getServerConfig();

        return Http::withBasicAuth(trim((string) ($config['client_id'] ?? '')), trim((string) ($config['client_secret'] ?? '')))
            ->asForm()
            ->acceptJson()
            ->timeout(15)
            ->post($this->baseUrl($gateway).'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
    }

    /**
     * An OAuth access token for the gateway, cached per client, mode and client id until shortly
     * before it expires.
     *
     * @throws PspApiException
     */
    private function accessToken(PaymentGateway $gateway): string
    {
        $config = $gateway->getServerConfig();

        if (blank($config['client_id'] ?? null) || blank($config['client_secret'] ?? null)) {
            throw new PspApiException('paypal', 'Missing client_id or client_secret in gateway config');
        }

        $key = $this->tokenKey($gateway);

        if (is_string($token = Cache::get($key))) {
            return $token;
        }

        try {
            $response = $this->tokenResponse($gateway);
        } catch (\Throwable $e) {
            Log::error('PayPal token connection error', ['tenant_id' => $gateway->tenant_id, 'error' => $e->getMessage()]);

            throw new PspApiException('paypal', 'Token connection error', null, 0, $e);
        }

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token)) {
            Log::error('PayPal token refused', ['tenant_id' => $gateway->tenant_id, 'status' => $response->status(), 'error' => $response->json('error')]);

            $refused = in_array($response->status(), [400, 401, 403], true);

            throw new PspApiException('paypal', 'Token returned '.$response->status(), null, $response->successful() ? 0 : $response->status(), reason: $refused ? PspApiException::CREDENTIALS_REJECTED : null);
        }

        Cache::put($key, $token, max(60, (int) $response->json('expires_in', 0) - 300));

        return $token;
    }

    private function tokenKey(PaymentGateway $gateway): string
    {
        $config = $gateway->getServerConfig();

        return sprintf('paypal:token:%d:%s:%s', $gateway->tenant_id, $gateway->is_test_mode ? 'sandbox' : 'live', sha1(trim((string) $config['client_id']).'|'.trim((string) $config['client_secret'])));
    }

    /**
     * One call to PayPal's REST API with the client's token; $rawJson is sent as the body as is.
     * A 401 drops the cached token and tries once more with a new one; a second 401 means the
     * credentials are refused. Errors keep PayPal's error name and issues (for the capture
     * outcomes), never the request.
     *
     * @throws PspApiException
     */
    private function send(PaymentGateway $gateway, string $method, string $path, array|object $data = [], ?string $requestId = null, ?string $rawJson = null): array
    {
        $url = $this->baseUrl($gateway).$path;

        foreach ([1, 2] as $attempt) {
            /** @var PendingRequest $request */
            $request = Http::withToken($this->accessToken($gateway))
                ->acceptJson()
                ->timeout(30)
                ->withHeaders(array_filter(['PayPal-Request-Id' => $requestId, 'Prefer' => $method === 'post' ? 'return=representation' : null]));

            try {
                $response = match (true) {
                    $method === 'get' => $request->get($url),
                    $rawJson !== null => $request->withBody($rawJson, 'application/json')->post($url),
                    default => $request->asJson()->post($url, $data),
                };
            } catch (\Throwable $e) {
                Log::error('PayPal API connection error', ['tenant_id' => $gateway->tenant_id, 'path' => $path, 'error' => $e->getMessage()]);

                throw new PspApiException('paypal', 'Connection error', null, 0, $e);
            }

            if ($response->status() !== 401 || $attempt === 2) {
                break;
            }

            Cache::forget($this->tokenKey($gateway));
            Log::info('PayPal token refused by the API, asking for a new one', ['tenant_id' => $gateway->tenant_id, 'path' => $path]);
        }

        if (! $response->successful()) {
            $error = ['name' => $response->json('name'), 'details' => array_map(fn ($detail) => ['issue' => $detail['issue'] ?? null], (array) ($response->json('details') ?? []))];

            Log::error('PayPal API error response', ['tenant_id' => $gateway->tenant_id, 'path' => $path, 'status' => $response->status(), ...$error]);

            throw new PspApiException('paypal', 'API returned '.$response->status(), $error, $response->status(), reason: $response->status() === 401 ? PspApiException::CREDENTIALS_REJECTED : null);
        }

        return $response->json() ?? [];
    }
}
