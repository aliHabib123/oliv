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
use App\Services\Payment\StripeService;
use App\Services\Payment\WebhookVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

/**
 * Card 10.7: Stripe for shoppers with the client's own Stripe account. The server creates the
 * session's PaymentIntent; the app pays it in Stripe's payment sheet (cards, Apple Pay, Google Pay),
 * then calls /v1/checkout/confirm. Stripe's webhook settles payments the app never confirmed.
 */
class StripeController extends Controller
{
    /** Longer than Stripe's 30 s timeout, so the lock can't expire mid-call. */
    private const LOCK_SECONDS = 60;

    private const RETRY_AFTER_SECONDS = 5;

    public const WEBHOOK_EVENTS = ['payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.canceled'];

    public function __construct(
        private StripeService $stripeService,
        private CheckoutSessionService $sessionService,
        private WebhookVerificationService $webhookVerifier,
        private OpenPayments $openPayments,
    ) {}

    #[OA\Post(
        path: '/v1/payments/stripe/initialize',
        tags: ['Payment'],
        summary: 'Create the Stripe PaymentIntent for a checkout session',
        description: 'The server creates the PaymentIntent with the client\'s Stripe secret key (never sent to the app): the amount (in Stripe\'s minor units) and currency come from the session, one PaymentIntent per session. Records a pending payment and answers the client_secret and publishable_key for Stripe\'s payment sheet, which also offers Apple Pay and Google Pay when "wallets" lists them. When the sheet completes, call /v1/checkout/confirm, which verifies with Stripe (status, amount and currency). Calling again for the session answers the same PaymentIntent. Contract: contracts/payments/v1 (stripe_payment_intent, error).',
        security: [['AppKey' => []]]
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The Stripe PaymentIntent of the session',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean', example: true),
                new OA\Property(property: 'transaction_id', type: 'integer'),
                new OA\Property(property: 'psp_type', type: 'string', example: 'stripe'),
                new OA\Property(property: 'payment_intent_id', type: 'string', example: 'pi_3QX...'),
                new OA\Property(property: 'client_secret', type: 'string', description: 'For the payment sheet only; never log or store it.'),
                new OA\Property(property: 'publishable_key', type: 'string', example: 'pk_test_...'),
                new OA\Property(property: 'is_test_mode', type: 'boolean'),
                new OA\Property(property: 'amount', type: 'string', example: '120.00', description: 'The session total, with the currency\'s decimals'),
                new OA\Property(property: 'currency', type: 'string', example: 'AED'),
                new OA\Property(property: 'merchant_display_name', type: 'string'),
                new OA\Property(property: 'wallets', type: 'object', description: 'apple_pay {merchant_id} and google_pay {environment: TEST|PRODUCTION} when the client offers them through Stripe; the payment sheet\'s merchant country is payment-settings country_code.'),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Error "session_not_found", or "client_not_found" (bad X-App-Key)')]
    #[OA\Response(response: 409, description: 'Error "session_not_payable" (current_status: expired, failed, or already paid: authorized, captured, order_created, then call confirm), or "payment_in_progress": another call for this session is creating the PaymentIntent (retry_after), or another method\'s payment is on the session.')]
    #[OA\Response(response: 422, description: 'Error "validation_failed" (errors per field), "psp_not_configured": the client has no Stripe set up; hide Stripe, or "provider_not_available_in_country" with country (card 9.5): the client does not show Stripe in the session\'s country; hide Stripe.')]
    #[OA\Response(response: 502, description: 'Error "psp_error": Stripe refused to create the PaymentIntent (the client\'s Stripe setup, or an amount Stripe can\'t take). Nothing was charged.')]
    #[OA\Response(response: 503, description: 'Error "psp_unavailable": Stripe could not be reached. Retry after retry_after seconds (also in Retry-After).')]
    public function initialize(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return $this->error('client_not_found', 'Unknown or missing app key.', 404);
        }

        $validator = Validator::make($request->all(), [
            'session_id' => 'required|string|max:64',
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
        // before this method's lock, once Stripe's own checks would pass.
        if ($this->mayStart($session, $tenant)) {
            $this->openPayments->releaseAbandoned($session, 'stripe');
        }

        $lock = Cache::lock("checkout:stripe:{$tenant->id}:{$session->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->error('payment_in_progress', 'The Stripe payment for this session is being created.', 409, ['retry_after' => self::RETRY_AFTER_SECONDS]);
        }

        try {
            return $this->paymentIntentFor($session->fresh(), $tenant);
        } finally {
            $lock->release();
        }
    }

    private function paymentIntentFor(CheckoutSession $session, Tenant $tenant): JsonResponse
    {
        $open = null;

        if ($session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            $open = $session->paymentTransactions()
                ->where('psp_type', 'stripe')
                ->where('status', PaymentTransaction::STATUS_PENDING)
                ->latest('id')
                ->first();

            if ($session->expires_at?->isPast()) {
                return $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, ['current_status' => CheckoutSession::STATUS_EXPIRED]);
            }
        } else {
            $expired = $session->expires_at?->isPast();

            if (! $session->isInState(CheckoutSession::STATUS_PENDING) || $expired) {
                return $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, [
                    'current_status' => $expired && $session->isInState(CheckoutSession::STATUS_PENDING) ? CheckoutSession::STATUS_EXPIRED : $session->status,
                ]);
            }
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'stripe')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway || blank($gateway->getPublicConfig()['publishable_key'] ?? null)) {
            return $this->error('psp_not_configured', 'Stripe is not set up for this store.', 422, ['fallback_checkout_url' => $session->fallback_url]);
        }

        // Card 9.5: the client must show Stripe in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, PaymentGatewayType::STRIPE->getLabel()))->toResponse(), 422);
        }

        if (! $open && ($blocked = $this->otherPaymentOpen($session, 'stripe'))) {
            return $blocked;
        }

        try {
            if ($open) {
                $intent = $this->stripeService->retrieve((string) $open->psp_transaction_id, $gateway);

                if (($intent['status'] ?? null) === 'canceled') {
                    return $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, ['current_status' => CheckoutSession::STATUS_EXPIRED]);
                }

                return $this->paymentIntentResponse($open, (string) ($intent['client_secret'] ?? ''), $gateway, $session, $tenant);
            }

            $result = $this->stripeService->createPaymentIntent($session, $gateway);
        } catch (PspApiException $e) {
            Log::error('Stripe initialization failed', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);

            return $e->isTransient()
                ? $this->error('psp_unavailable', 'Stripe could not be reached. Try again shortly.', 503, ['retry_after' => self::RETRY_AFTER_SECONDS, 'fallback_checkout_url' => $session->fallback_url])
                : $this->error('psp_error', 'Stripe could not start the payment.', 502, ['fallback_checkout_url' => $session->fallback_url]);
        }

        $transaction = DB::transaction(function () use ($session, $tenant, $result) {
            $transaction = PaymentTransaction::create([
                'tenant_id' => $tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => 'stripe',
                'psp_transaction_id' => $result['payment_intent_id'],
                'psp_session_data' => $result['psp_session_data'],
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => $session->amount,
                'currency' => $session->currency,
                'idempotency_key' => Str::uuid()->toString(),
            ]);

            if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
                $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
            }
            $session->update(['psp_type' => 'stripe']);

            return $transaction;
        });

        return $this->paymentIntentResponse($transaction, $result['client_secret'], $gateway, $session, $tenant);
    }

    /** Card 10.8: a new PaymentIntent would pass Stripe's own checks (payable, set up, shown in the country). */
    private function mayStart(CheckoutSession $session, Tenant $tenant): bool
    {
        $gateway = $tenant->paymentGateways()->where('gateway_type', 'stripe')->where('is_enabled', true)->first();

        return in_array($session->status, [CheckoutSession::STATUS_PENDING, CheckoutSession::STATUS_PAYMENT_INITIATED], true)
            && ! $session->expires_at?->isPast()
            && $gateway !== null
            && filled($gateway->getPublicConfig()['publishable_key'] ?? null)
            && $gateway->isShownIn($session->country);
    }

    /** Card 10.8: what stops a new payment just before the PSP call (OpenPayments::blocker()). */
    private function otherPaymentOpen(CheckoutSession $session, string $pspType): ?JsonResponse
    {
        return match ($this->openPayments->blocker($session, $pspType, release: false)) {
            OpenPayments::NOT_PAYABLE => $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, ['current_status' => $session->status]),
            OpenPayments::IN_PROGRESS => $this->error('payment_in_progress', 'Another payment is already on this session.', 409),
            default => null,
        };
    }

    private function paymentIntentResponse(PaymentTransaction $transaction, string $clientSecret, PaymentGateway $gateway, CheckoutSession $session, Tenant $tenant): JsonResponse
    {
        if ($clientSecret === '') {
            return $this->error('psp_error', 'Stripe could not start the payment.', 502, ['fallback_checkout_url' => $session->fallback_url]);
        }

        $wallets = [];
        $appleMerchantId = $gateway->getPublicWalletConfig()['apple_pay_merchant_id'] ?? null;

        if ($gateway->apple_pay_enabled && filled($appleMerchantId)) {
            $wallets[PaymentGatewayType::APPLE_PAY] = ['merchant_id' => $appleMerchantId];
        }

        if ($gateway->google_pay_enabled) {
            $wallets[PaymentGatewayType::GOOGLE_PAY] = ['environment' => $gateway->is_test_mode ? 'TEST' : 'PRODUCTION'];
        }

        return response()->json([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'psp_type' => 'stripe',
            'payment_intent_id' => $transaction->psp_transaction_id,
            'client_secret' => $clientSecret,
            'publishable_key' => $gateway->getPublicConfig()['publishable_key'],
            'is_test_mode' => (bool) $gateway->is_test_mode,
            'amount' => $session->amount,
            'currency' => $session->currency,
            'merchant_display_name' => $tenant->name,
            'wallets' => (object) $wallets,
        ]);
    }

    private function error(string $error, string $message, int $status, array $extra = []): JsonResponse
    {
        $headers = isset($extra['retry_after']) ? ['Retry-After' => $extra['retry_after']] : [];

        return response()->json(['ok' => false, 'error' => $error, 'message' => $message, ...$extra], $status, $headers);
    }

    #[OA\Post(
        path: '/webhooks/stripe',
        tags: ['Webhooks'],
        summary: 'Stripe payment webhook',
        description: 'Set up by the client in its Stripe Dashboard for payment_intent.succeeded, payment_intent.payment_failed and payment_intent.canceled, with the signing secret saved on its Stripe gateway. The client is the PaymentIntent\'s metadata tenant_id; the Stripe-Signature is checked with that client\'s signing secret. succeeded settles the payment as paid (amount and currency checked against the session; confirm or checkout:expire-sessions then places the order); payment_failed is kept as the last decline (the shopper may still pay in the sheet); canceled fails the payment.'
    )]
    #[OA\Response(response: 200, description: 'Webhook processed, or an event that is not for a YottoCode checkout (ignored)')]
    #[OA\Response(response: 401, description: 'Missing or invalid signature, or no signing secret configured for the client')]
    public function webhook(Request $request): JsonResponse
    {
        $event = json_decode($request->getContent(), true);
        $intent = is_array($event) ? ($event['data']['object'] ?? null) : null;

        if (! is_array($intent) || ! in_array($event['type'] ?? null, self::WEBHOOK_EVENTS, true) || ($intent['object'] ?? null) !== 'payment_intent') {
            return response()->json(['ok' => true]);
        }

        $metadata = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $tenantId = $metadata['tenant_id'] ?? null;
        $sessionUuid = $metadata['session_id'] ?? null;

        if (($metadata['platform'] ?? null) !== 'yottocode' || ! is_string($tenantId) || ! ctype_digit($tenantId) || ! is_string($sessionUuid)) {
            Log::info('Stripe webhook: not a YottoCode checkout, ignored', ['event_id' => $event['id'] ?? null, 'payment_intent_id' => $intent['id'] ?? null]);

            return response()->json(['ok' => true]);
        }

        // Fails closed: no gateway or no signing secret means nothing can be verified.
        $gateway = PaymentGateway::where('tenant_id', (int) $tenantId)->where('gateway_type', 'stripe')->first();
        $secret = trim((string) ($gateway?->getServerConfig()['webhook_secret'] ?? ''));

        if ($secret === '') {
            Log::warning('Stripe webhook: no signing secret configured, rejected', ['tenant_id' => $tenantId, 'payment_intent_id' => $intent['id'] ?? null]);

            return response()->json(['ok' => false, 'error' => 'Webhook not configured'], 401);
        }

        if (! $this->webhookVerifier->verifyStripeSignature($request, $secret)) {
            Log::warning('Stripe webhook: invalid signature', ['tenant_id' => $tenantId, 'payment_intent_id' => $intent['id'] ?? null]);

            return response()->json(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        $transaction = PaymentTransaction::where('tenant_id', (int) $tenantId)
            ->where('psp_type', 'stripe')
            ->where('psp_transaction_id', (string) ($intent['id'] ?? ''))
            ->first();
        $session = $transaction?->checkoutSession;

        if (! $transaction || ! $session || $session->session_uuid !== $sessionUuid) {
            Log::warning('Stripe webhook: transaction not found', ['tenant_id' => $tenantId, 'payment_intent_id' => $intent['id'] ?? null]);

            return response()->json(['ok' => true]);
        }

        if ($transaction->isTerminal()) {
            return response()->json(['ok' => true]);
        }

        try {
            $paid = StripeService::paymentStatus($intent);
        } catch (PspApiException) {
            return response()->json(['ok' => true]);
        }

        $context = ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'event' => $event['type'], 'psp_status' => $intent['status'] ?? null];

        if ($paid->isPaid()) {
            if ($paid->amount === null) {
                // Never paid on status alone: confirm or checkout:expire-sessions asks Stripe again.
                Log::warning('Stripe webhook: paid without an amount, left for verification', $context);

                return response()->json(['ok' => true]);
            }

            if (! $this->sessionService->paidAmountMatches($session, $transaction, $paid, 'Stripe webhook')) {
                return response()->json(['ok' => true]);
            }

            $transaction->update(['psp_session_data' => [...($transaction->psp_session_data ?? []), ...StripeService::paymentIntentData($intent)]]);

            if ($paid->status === 'captured') {
                $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
                $this->sessionService->captureFromPsp($session, $transaction, 'Stripe webhook');
            } else {
                $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
                $this->sessionService->authorizeFromPsp($session, $transaction, 'Stripe webhook');
            }

            Log::info('Stripe webhook: payment settled', $context);
        } elseif ($paid->status === 'failed') {
            $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Stripe PaymentIntent canceled']);
            $this->sessionService->failFromPsp($session, $transaction, 'Stripe payment canceled');
            Log::info('Stripe webhook: payment canceled', $context);
        } else {
            // A declined attempt: the PaymentIntent stays payable in the sheet, so the session stays open.
            $transaction->update(['psp_session_data' => [...($transaction->psp_session_data ?? []), ...StripeService::paymentIntentData($intent)]]);
            Log::info('Stripe webhook: payment attempt failed, still payable', [...$context, 'decline_code' => $intent['last_payment_error']['decline_code'] ?? $intent['last_payment_error']['code'] ?? null]);
        }

        return response()->json(['ok' => true]);
    }
}
