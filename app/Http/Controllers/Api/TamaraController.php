<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Exceptions\PspApiException;
use App\Http\Controllers\Controller;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Checkout\OpenPayments;
use App\Services\Payment\PaymentTestRunner;
use App\Services\Payment\PspPaymentStatus;
use App\Services\Payment\TamaraService;
use App\Services\Payment\WebhookVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class TamaraController extends Controller
{
    /** Longer than the store's line pricing plus Tamara's 30 s timeout, so the lock can't expire mid-call. */
    private const LOCK_SECONDS = 90;

    private const RETRY_AFTER_SECONDS = 5;

    public function __construct(
        private TamaraService $tamaraService,
        private CheckoutSessionService $sessionService,
        private WebhookVerificationService $webhookVerifier,
        private OpenPayments $openPayments,
    ) {}

    #[OA\Post(
        path: '/v1/payments/tamara/initialize',
        tags: ['Payment'],
        summary: 'Create the Tamara checkout for a checkout session',
        description: 'The server creates the Tamara checkout with the client\'s Tamara token (never sent to the app): the amount, lines, consumer and addresses come from the session, the return and notification URLs from checkout.return_urls.tamara. Records a pending payment and answers the Tamara checkout_url for the web view. Calling again for the session answers the same open checkout. When the web view reaches a return URL, call /v1/checkout/confirm. Contract: contracts/payments/v1 (tamara_checkout, error).',
        security: [['AppKey' => []]]
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'language', type: 'string', enum: ['en', 'ar'], nullable: true, description: 'Language of the Tamara checkout page; English when absent. Only the first call for a session sets it.'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The Tamara checkout of the session',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean', example: true),
                new OA\Property(property: 'transaction_id', type: 'integer'),
                new OA\Property(property: 'order_id', type: 'string', description: 'Tamara order id'),
                new OA\Property(property: 'checkout_url', type: 'string', format: 'uri'),
                new OA\Property(property: 'psp_type', type: 'string', example: 'tamara'),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Error "session_not_found", or "client_not_found" (bad X-App-Key)')]
    #[OA\Response(response: 409, description: 'Error "session_not_payable" (current_status: expired, failed, or already paid: authorized, captured, order_created, then call confirm), or "payment_in_progress": another call for this session is creating the checkout (retry_after), or another method\'s payment is on the session.')]
    #[OA\Response(response: 422, description: 'Error "validation_failed" (errors per field), or "psp_not_configured": the client has no Tamara set up; hide Tamara, or "provider_not_available_in_country" with country (card 9.5): the client does not show Tamara in the session\'s country; hide Tamara. "currency_not_supported" is no longer answered (card 9.5).')]
    #[OA\Response(response: 502, description: 'Error "psp_error": Tamara refused the checkout (e.g. the client\'s Tamara setup is broken or the shopper is not eligible). Nothing was charged.')]
    #[OA\Response(response: 503, description: 'Error "psp_unavailable": Tamara could not be reached. Retry after retry_after seconds (also in Retry-After).')]
    public function initialize(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return $this->error('client_not_found', 'Unknown or missing app key.', 404);
        }

        $validator = Validator::make($request->all(), [
            'session_id' => 'required|string|max:64',
            'language' => 'nullable|string|in:en,ar',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok' => false,
                'error' => 'validation_failed',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        $session = $this->sessionService->findByUuid($tenant, $request->input('session_id'));
        if (! $session) {
            return $this->error('session_not_found', 'Checkout session not found.', 404);
        }

        // Card 10.8: PayPal's order lock can take a while, so an abandoned PayPal order is given up
        // before this method's lock, once Tamara's own checks would pass.
        $gateway = $tenant->paymentGateways()->where('gateway_type', 'tamara')->where('is_enabled', true)->first();

        if (in_array($session->status, [CheckoutSession::STATUS_PENDING, CheckoutSession::STATUS_PAYMENT_INITIATED], true)
            && ! $session->expires_at?->isPast() && $gateway?->isShownIn($session->country)) {
            $this->openPayments->releaseAbandoned($session, 'tamara');
        }

        $lock = Cache::lock("checkout:tamara:{$tenant->id}:{$session->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->error('payment_in_progress', 'The Tamara checkout for this session is being created.', 409, ['retry_after' => self::RETRY_AFTER_SECONDS]);
        }

        try {
            return $this->checkoutFor($session->fresh(), $tenant, $request->input('language'));
        } finally {
            $lock->release();
        }
    }

    private function checkoutFor(CheckoutSession $session, Tenant $tenant, ?string $language): JsonResponse
    {
        $expired = $session->expires_at?->isPast();

        if ($session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            $open = $session->paymentTransactions()
                ->where('psp_type', 'tamara')
                ->where('status', PaymentTransaction::STATUS_PENDING)
                ->latest('id')
                ->first();

            if ($open && isset($open->psp_session_data['checkout_url'])) {
                return $this->checkoutResponse($open);
            }

            if ($open) {
                return $this->error('payment_in_progress', 'Another payment is already on this session.', 409);
            }
        }

        $payable = $session->isInState(CheckoutSession::STATUS_PENDING) || $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED);

        if (! $payable || $expired) {
            return $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, [
                'current_status' => $expired && $payable ? CheckoutSession::STATUS_EXPIRED : $session->status,
            ]);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'tamara')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return $this->error('psp_not_configured', 'Tamara is not set up for this store.', 422, ['fallback_checkout_url' => $session->fallback_url]);
        }

        // Card 9.5: the client must show Tamara in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, PaymentGatewayType::TAMARA->getLabel()))->toResponse(), 422);
        }

        // Card 10.8: just before the PSP call (OpenPayments::blocker()).
        $blocker = $this->openPayments->blocker($session, 'tamara', release: false);

        if ($blocker === OpenPayments::NOT_PAYABLE) {
            return $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, ['current_status' => $session->status]);
        }

        if ($blocker === OpenPayments::IN_PROGRESS) {
            return $this->error('payment_in_progress', 'Another payment is already on this session.', 409);
        }

        try {
            $result = $this->tamaraService->initializePayment($session, $gateway, $language);
        } catch (PspApiException $e) {
            Log::error('Tamara initialization failed', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);

            return $e->isTransient()
                ? $this->error('psp_unavailable', 'Tamara could not be reached. Try again shortly.', 503, ['retry_after' => self::RETRY_AFTER_SECONDS, 'fallback_checkout_url' => $session->fallback_url])
                : $this->error('psp_error', 'Tamara could not start the payment.', 502, ['fallback_checkout_url' => $session->fallback_url]);
        }

        $transaction = DB::transaction(function () use ($session, $tenant, $result) {
            $transaction = PaymentTransaction::create([
                'tenant_id' => $tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => 'tamara',
                'psp_transaction_id' => $result['order_id'],
                'psp_session_data' => $result['psp_session_data'],
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => $session->amount,
                'currency' => $session->currency,
                'idempotency_key' => Str::uuid()->toString(),
            ]);

            if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
                $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
            }
            $session->update(['psp_type' => 'tamara']);

            return $transaction;
        });

        return $this->checkoutResponse($transaction);
    }

    private function checkoutResponse(PaymentTransaction $transaction): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'order_id' => $transaction->psp_transaction_id,
            'checkout_url' => $transaction->psp_session_data['checkout_url'],
            'psp_type' => 'tamara',
        ]);
    }

    private function error(string $error, string $message, int $status, array $extra = []): JsonResponse
    {
        $headers = isset($extra['retry_after']) ? ['Retry-After' => $extra['retry_after']] : [];

        return response()->json(['ok' => false, 'error' => $error, 'message' => $message, ...$extra], $status, $headers);
    }

    #[OA\Post(
        path: '/webhooks/tamara',
        tags: ['Webhooks'],
        summary: 'Tamara payment webhook'
    )]
    #[OA\Response(response: 200, description: 'Webhook processed. An approval for a checkout that already has an order, is paid another way or has closed is not authorised: the payment is not taken, staff are alerted (card 3.16).')]
    #[OA\Response(response: 401, description: 'Missing or invalid signature, or no notification secret configured for the client')]
    #[OA\Response(response: 503, description: 'An approval the server could not authorise with Tamara (POST /orders/{id}/authorise), or whose order amount could not be read: nothing changed, Tamara retries')]
    public function webhook(Request $request): JsonResponse
    {
        $payload = $request->all();
        $orderId = $payload['order_id'] ?? null;

        if (! $orderId) {
            return response()->json(['ok' => false, 'error' => 'Missing order ID'], 400);
        }

        $transaction = PaymentTransaction::where('psp_type', 'tamara')
            ->where('psp_transaction_id', $orderId)
            ->first();

        // A staff test payment (card 5.2): recorded on its PaymentTestRun only, never a checkout.
        if (! $transaction && app(PaymentTestRunner::class)->webhook('tamara', (string) $orderId, $request)) {
            return response()->json(['ok' => true]);
        }

        if (! $transaction) {
            Log::warning('Tamara webhook: transaction not found', ['order_id' => $orderId]);

            return response()->json(['ok' => true]);
        }

        // Verify HMAC. Fails closed: no gateway or no secret means nothing can be verified.
        $gateway = $transaction->tenant->paymentGateways()
            ->where('gateway_type', 'tamara')
            ->where('is_enabled', true)
            ->first();

        $secret = (string) ($gateway?->getServerConfig()['notification_webhook_id'] ?? '');

        if ($secret === '') {
            Log::warning('Tamara webhook: no notification secret configured, rejected', ['order_id' => $orderId, 'tenant_id' => $transaction->tenant_id]);

            return response()->json(['ok' => false, 'error' => 'Webhook not configured'], 401);
        }

        if (! $this->webhookVerifier->verifyTamaraSignature($request, $secret)) {
            Log::warning('Tamara webhook: invalid signature', ['order_id' => $orderId]);

            return response()->json(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        // Idempotent: skip if already terminal
        if ($transaction->isTerminal()) {
            return response()->json(['ok' => true]);
        }

        $eventType = strtolower($payload['event_type'] ?? $payload['status'] ?? '');
        $session = $transaction->checkoutSession;

        if (in_array($eventType, ['approved', 'authorised', 'authorized', 'order_approved'])) {
            $paid = $this->approvedAmount($orderId, $gateway, $session);

            if (! $paid) {
                // Nothing changes until the amount is known: Tamara retries the notification.
                return response()->json(['ok' => false, 'error' => 'Order amount unavailable, retry later'], 503);
            }

            if ($paid->status === 'failed') {
                // Not taken on a closed or already paid checkout (card 3.16; transaction failed, staff alerted), or no longer approved.
                if ($transaction->fresh()->status !== PaymentTransaction::STATUS_FAILED) {
                    $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Tamara order no longer approved']);
                    $this->sessionService->failFromPsp($session, $transaction, 'Tamara payment not approved');
                }

                return response()->json(['ok' => true]);
            }

            if (! $this->sessionService->paidAmountMatches($session, $transaction, $paid, 'Tamara webhook')) {
                return response()->json(['ok' => true]);
            }

            if ($paid->status === 'captured') {
                $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
                $this->sessionService->captureFromPsp($session, $transaction, 'Tamara webhook');
            } else {
                $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
                $this->sessionService->authorizeFromPsp($session, $transaction, 'Tamara webhook');
            }
        } elseif (in_array($eventType, ['declined', 'expired', 'canceled', 'order_declined'])) {
            $transaction->update([
                'status' => PaymentTransaction::STATUS_FAILED,
                'failure_reason' => "Tamara event: {$eventType}",
            ]);
            $this->sessionService->failFromPsp($session, $transaction, "Tamara payment {$eventType}");
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Tamara's notification has no amount: the order's total_amount, from Tamara, once the order is
     * authorised (card 3.13). Failed when it is declined, expired or not taken (card 3.16). Null when
     * Tamara can't be asked, won't authorise it or gives no amount.
     */
    private function approvedAmount(string $orderId, PaymentGateway $gateway, CheckoutSession $session): ?PspPaymentStatus
    {
        try {
            $order = $this->tamaraService->verifyPayment($orderId, $gateway, $session);
        } catch (\Throwable $e) {
            Log::warning('Tamara webhook: order amount not read, Tamara will retry', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return null;
        }

        // Authorised by verifyPayment() when Tamara reports it approved; never recorded on "approved" alone.
        if ($order->status === 'failed') {
            return $order;
        }

        if (! $order->isPaid()) {
            Log::warning('Tamara webhook: order not authorised yet, Tamara will retry', ['order_id' => $orderId, 'psp_status' => $order->status]);

            return null;
        }

        if ($order->amount === null) {
            Log::warning('Tamara webhook: order has no amount, Tamara will retry', ['order_id' => $orderId]);

            return null;
        }

        return $order;
    }
}
