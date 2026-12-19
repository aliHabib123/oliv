<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Exceptions\PspApiException;
use App\Http\Controllers\Controller;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Checkout\PaymentVerifier;
use App\Services\Payment\PaymentReturnUrls;
use App\Services\Payment\PayPalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

/**
 * Card 10.8: PayPal for shoppers with the client's own PayPal REST app. The server creates the
 * session's order; the app opens its approval link in a secure in-app browser session; confirm
 * captures it. PayPal's webhook captures and settles orders the app never confirmed.
 */
class PayPalController extends Controller
{
    /** Longer than PayPal's token plus order calls (30 s timeouts), so the lock can't expire mid-call. */
    private const LOCK_SECONDS = 90;

    private const RETRY_AFTER_SECONDS = 5;

    public function __construct(
        private PayPalService $payPalService,
        private CheckoutSessionService $sessionService,
        private PaymentVerifier $verifier,
    ) {}

    #[OA\Post(
        path: '/v1/payments/paypal/initialize',
        tags: ['Payment'],
        summary: 'Create the PayPal order for a checkout session',
        description: 'The server creates the PayPal order (Orders v2, intent CAPTURE) with the client\'s PayPal app (its credentials never reach the app): the amount and currency come from the session, one order per session. Records a pending payment and answers approval_url. Open it in a secure in-app browser session (as store sign-in). PayPal returns to return_url (approved) or cancel_url; with return_scheme those pages go on to "<return_scheme>://payments/paypal/success" or ".../cancel", which closes the session. Then call /v1/checkout/confirm: the server captures the order and checks the amount and currency (the return itself proves nothing). Calling again for the session answers the same order. Contract: contracts/payments/v1 (paypal_order, error).',
        security: [['AppKey' => []]]
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'return_scheme', type: 'string', nullable: true, example: 'com.maisonnour.app', description: 'The app\'s own URL scheme (lowercase, not http/https). Only the first call for a session sets it.'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'The PayPal order of the session',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean', example: true),
                new OA\Property(property: 'transaction_id', type: 'integer'),
                new OA\Property(property: 'psp_type', type: 'string', example: 'paypal'),
                new OA\Property(property: 'order_id', type: 'string', description: 'PayPal order id'),
                new OA\Property(property: 'approval_url', type: 'string', format: 'uri'),
                new OA\Property(property: 'return_url', type: 'string', format: 'uri'),
                new OA\Property(property: 'cancel_url', type: 'string', format: 'uri'),
                new OA\Property(property: 'is_test_mode', type: 'boolean'),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Error "session_not_found", or "client_not_found" (bad X-App-Key)')]
    #[OA\Response(response: 409, description: 'Error "session_not_payable" (current_status: expired, failed, or already paid: authorized, captured, order_created, then call confirm), or "payment_in_progress": another call for this session is creating the order (retry_after), or another method\'s payment is on the session.')]
    #[OA\Response(response: 422, description: 'Error "validation_failed" (errors per field), "psp_not_configured": the client has no PayPal set up; hide PayPal, or "provider_not_available_in_country" with country (card 9.5).')]
    #[OA\Response(response: 502, description: 'Error "psp_error": PayPal refused to create the order (the client\'s PayPal setup, a currency PayPal does not take, or HUF/JPY/TWD with decimals). Nothing was charged.')]
    #[OA\Response(response: 503, description: 'Error "psp_unavailable": PayPal could not be reached. Retry after retry_after seconds (also in Retry-After).')]
    public function initialize(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return $this->error('client_not_found', 'Unknown or missing app key.', 404);
        }

        $validator = Validator::make($request->all(), [
            'session_id' => 'required|string|max:64',
            'return_scheme' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (! PaymentReturnUrls::isAppScheme($value)) {
                    $fail('The return scheme must be the app\'s own URL scheme (lowercase, not http or https).');
                }
            }],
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

        $lock = Cache::lock("checkout:paypal:{$tenant->id}:{$session->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->error('payment_in_progress', 'The PayPal order for this session is being created.', 409, ['retry_after' => self::RETRY_AFTER_SECONDS]);
        }

        try {
            return $this->orderFor($session->fresh(), $tenant, $request->input('return_scheme'));
        } finally {
            $lock->release();
        }
    }

    private function orderFor(CheckoutSession $session, Tenant $tenant, ?string $returnScheme): JsonResponse
    {
        $expired = $session->expires_at?->isPast();

        if ($session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            $open = $session->paymentTransactions()
                ->where('psp_type', 'paypal')
                ->where('status', PaymentTransaction::STATUS_PENDING)
                ->latest('id')
                ->first();

            if ($open && $expired) {
                return $this->error('session_not_payable', 'This checkout session can no longer be paid.', 409, ['current_status' => CheckoutSession::STATUS_EXPIRED]);
            }

            if ($open && isset($open->psp_session_data['approval_url'])) {
                return $this->orderResponse($open);
            }

            // Card 10.8: no payment open any more (failed, or this PayPal order given up for another method): a new order.
            if ($open || $session->paymentTransactions()->where('status', PaymentTransaction::STATUS_PENDING)->exists()) {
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
            ->where('gateway_type', 'paypal')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return $this->error('psp_not_configured', 'PayPal is not set up for this store.', 422, ['fallback_checkout_url' => $session->fallback_url]);
        }

        // Card 9.5: the client must show PayPal in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, PaymentGatewayType::PAYPAL->getLabel()))->toResponse(), 422);
        }

        try {
            $result = $this->payPalService->createOrder(
                $session,
                $gateway,
                PaymentReturnUrls::payPal('success', $returnScheme),
                PaymentReturnUrls::payPal('cancel', $returnScheme),
                $tenant->name,
                $session->paymentTransactions()->where('psp_type', 'paypal')->count() + 1,
            );
        } catch (PspApiException $e) {
            Log::error('PayPal initialization failed', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $tenant->id,
                'error' => $e->getMessage(),
            ]);

            return $e->isTransient()
                ? $this->error('psp_unavailable', 'PayPal could not be reached. Try again shortly.', 503, ['retry_after' => self::RETRY_AFTER_SECONDS, 'fallback_checkout_url' => $session->fallback_url])
                : $this->error('psp_error', 'PayPal could not start the payment.', 502, ['fallback_checkout_url' => $session->fallback_url]);
        }

        $transaction = DB::transaction(function () use ($session, $tenant, $result, $gateway) {
            $transaction = PaymentTransaction::create([
                'tenant_id' => $tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => 'paypal',
                'psp_transaction_id' => $result['order_id'],
                'psp_session_data' => [...$result['psp_session_data'], 'is_test_mode' => (bool) $gateway->is_test_mode],
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => $session->amount,
                'currency' => $session->currency,
                'idempotency_key' => Str::uuid()->toString(),
            ]);

            if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
                $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
            }
            $session->update(['psp_type' => 'paypal']);

            return $transaction;
        });

        return $this->orderResponse($transaction);
    }

    private function orderResponse(PaymentTransaction $transaction): JsonResponse
    {
        $data = $transaction->psp_session_data;

        return response()->json([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'psp_type' => 'paypal',
            'order_id' => $transaction->psp_transaction_id,
            'approval_url' => $data['approval_url'],
            'return_url' => $data['return_url'],
            'cancel_url' => $data['cancel_url'],
            'is_test_mode' => (bool) ($data['is_test_mode'] ?? false),
        ]);
    }

    private function error(string $error, string $message, int $status, array $extra = []): JsonResponse
    {
        $headers = isset($extra['retry_after']) ? ['Retry-After' => $extra['retry_after']] : [];

        return response()->json(['ok' => false, 'error' => $error, 'message' => $message, ...$extra], $status, $headers);
    }

    #[OA\Post(
        path: '/webhooks/paypal',
        tags: ['Webhooks'],
        summary: 'PayPal payment webhook',
        description: 'Set up by the client on its PayPal app for CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.COMPLETED and PAYMENT.CAPTURE.DENIED, with the webhook id saved on its PayPal gateway. The client comes from the order\'s custom_id ("yc:<client id>:<session id>"); PayPal\'s verify-webhook-signature checks the event with that client\'s webhook id. Each event is settled by reading the order from PayPal: an approved order the app never came back for is captured while its checkout still takes payment (amount and currency checked); confirm or checkout:expire-sessions then places the order.'
    )]
    #[OA\Response(response: 200, description: 'Webhook processed, or an event that is not for a YottoCode checkout (ignored)')]
    #[OA\Response(response: 401, description: 'Signature not verified by PayPal, or no webhook id configured for the client')]
    #[OA\Response(response: 503, description: 'PayPal could not be reached to verify the event or read the order: nothing changed, PayPal retries')]
    public function webhook(Request $request): JsonResponse
    {
        $event = json_decode($request->getContent(), true);
        $resource = is_array($event) ? ($event['resource'] ?? null) : null;
        $type = is_array($event) ? ($event['event_type'] ?? null) : null;

        if (! is_array($resource) || ! in_array($type, PayPalService::WEBHOOK_EVENTS, true)) {
            return response()->json(['ok' => true]);
        }

        // An order carries custom_id on its purchase unit; a capture carries it itself.
        $ours = PayPalService::parseCustomId($resource['purchase_units'][0]['custom_id'] ?? $resource['custom_id'] ?? null);
        $orderId = $type === 'CHECKOUT.ORDER.APPROVED' ? ($resource['id'] ?? null) : ($resource['supplementary_data']['related_ids']['order_id'] ?? null);

        if (! $ours || ! is_string($orderId)) {
            Log::info('PayPal webhook: not a YottoCode checkout, ignored', ['event_id' => $event['id'] ?? null, 'event_type' => $type]);

            return response()->json(['ok' => true]);
        }

        // Fails closed: no gateway or no webhook id means nothing can be verified.
        $gateway = PaymentGateway::where('tenant_id', $ours['tenant_id'])->where('gateway_type', 'paypal')->first();

        if (! $gateway || blank($gateway->getServerConfig()['webhook_id'] ?? null)) {
            Log::warning('PayPal webhook: no webhook id configured, rejected', ['tenant_id' => $ours['tenant_id'], 'order_id' => $orderId]);

            return response()->json(['ok' => false, 'error' => 'Webhook not configured'], 401);
        }

        try {
            $verified = $this->payPalService->verifyWebhook($request, $gateway);
        } catch (PspApiException $e) {
            Log::warning('PayPal webhook: signature could not be checked, PayPal will retry', ['tenant_id' => $ours['tenant_id'], 'order_id' => $orderId, 'error' => $e->getMessage()]);

            return response()->json(['ok' => false, 'error' => 'Verification unavailable, retry later'], 503);
        }

        if (! $verified) {
            Log::warning('PayPal webhook: invalid signature', ['tenant_id' => $ours['tenant_id'], 'order_id' => $orderId]);

            return response()->json(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        $transaction = PaymentTransaction::where('tenant_id', $ours['tenant_id'])
            ->where('psp_type', 'paypal')
            ->where('psp_transaction_id', $orderId)
            ->first();
        $session = $transaction?->checkoutSession;

        if (! $transaction || ! $session || $session->session_uuid !== $ours['session_uuid']) {
            Log::warning('PayPal webhook: transaction not found', ['tenant_id' => $ours['tenant_id'], 'order_id' => $orderId]);

            return response()->json(['ok' => true]);
        }

        if ($transaction->isTerminal()) {
            return response()->json(['ok' => true]);
        }

        $context = ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'event_type' => $type];

        try {
            $paid = $this->verifier->verify($session, $transaction);
        } catch (\Throwable $e) {
            $outcome = $this->verifier->outcome($e);
            Log::warning('PayPal webhook: order not read', [...$context, 'outcome' => $outcome, 'error' => $e->getMessage()]);

            // Unreachable: PayPal retries. Otherwise confirm or checkout:expire-sessions asks again.
            return $outcome === PaymentVerifier::UNAVAILABLE
                ? response()->json(['ok' => false, 'error' => 'PayPal unavailable, retry later'], 503)
                : response()->json(['ok' => true]);
        }

        $session->refresh();

        if ($paid->isPaid()) {
            try {
                $this->sessionService->recordPaid($session, $transaction, $paid, 'PayPal webhook');
            } catch (PaymentAmountMismatchException) {
                // Flagged for staff.
            } catch (InvalidStateTransitionException) {
                $this->sessionService->paidOnClosedSession($session, $transaction, 'PayPal webhook');
            }
        } elseif ($paid->status === 'failed' && $transaction->fresh()->status !== PaymentTransaction::STATUS_FAILED) {
            $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'PayPal payment not completed']);
            $this->sessionService->failFromPsp($session, $transaction, 'PayPal payment not completed');
        }

        Log::info('PayPal webhook: processed', [...$context, 'psp_status' => $paid->status]);

        return response()->json(['ok' => true]);
    }
}
