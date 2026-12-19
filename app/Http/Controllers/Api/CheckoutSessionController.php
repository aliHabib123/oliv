<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\CurrencyNotSupportedException;
use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\MinimumOrderNotMetException;
use App\Exceptions\OrderPlacementInProgressException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Exceptions\PspApiException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCommerceContext;
use App\Jobs\CreateShopifyOrderJob;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Rules\AmountFitsCurrency;
use App\Services\Cart\CartService;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Checkout\OpenPayments;
use App\Services\Checkout\PaymentVerifier;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\IdCodec;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class CheckoutSessionController extends Controller
{
    private const PSP_RETRY_AFTER_SECONDS = 5;

    /** Card 10.8, payment_pending: the shopper has not approved or completed the payment; nothing can have been taken. */
    public const WAITING_FOR_SHOPPER = 'shopper';

    /** Card 10.8, payment_pending: anything else (processing, capture pending, unclear, unknown); money may be taken. */
    public const WAITING_FOR_PROVIDER = 'provider';

    public function __construct(
        private CheckoutSessionService $sessionService,
        private CommerceManager $commerce,
        private CartService $cartService,
        private IdCodec $ids,
        private PaymentVerifier $verifier,
        private OpenPayments $openPayments,
    ) {}

    #[OA\Post(
        path: '/v1/checkout/session',
        tags: ['Checkout'],
        summary: 'Create a checkout session',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\HeaderParameter(name: 'Idempotency-Key', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['customer', 'shipping_address', 'amount', 'currency'],
            properties: [
                new OA\Property(property: 'line_items', type: 'array', items: new OA\Items(type: 'object'), nullable: true, description: 'Line items (optional if cart_id provided)'),
                new OA\Property(property: 'customer', type: 'object', description: '{email, phone}. phone is required; email may be left out or null for a guest, and the order then uses the guest email (/v1/app-config checkout.guest_email).'),
                new OA\Property(property: 'shipping_address', type: 'object', description: 'first_name, last_name, address1, address2?, city, province? (free-text area), province_code?, country_code, zip?, phone?: the same keys as a saved address from /v1/customer/addresses'),
                new OA\Property(property: 'amount', type: 'string', description: 'Plain decimal with at most the currency\'s ISO 4217 decimals (AED 2: "60.50", KWD 3: "10.505"). The session answers with exactly that many decimals.'),
                new OA\Property(property: 'subtotal', type: 'string', nullable: true, description: 'Basket subtotal after discounts, before delivery, in the session currency. Checked against the client\'s minimum order; amount is used when absent.'),
                new OA\Property(property: 'currency', type: 'string'),
                new OA\Property(property: 'cart_id', type: 'string', nullable: true, description: 'Cart id from /v1/cart - if provided without line_items, items are fetched from cart. Cart is cleared after successful payment.'),
            ]
        )
    )]
    #[OA\Response(response: 201, description: 'Session created')]
    #[OA\Response(response: 409, description: 'Duplicate idempotency key')]
    #[OA\Response(
        response: 422,
        description: 'Validation error (including an amount with more decimals than the currency has), or (contracts/checkout/v1/session_error) error "minimum_order_not_met" with minimum_order_amount, subtotal_amount (minor units) and currency, or error "currency_not_supported" with currency (card 9.1: none of the client\'s countries pays in it), or error "provider_not_available_in_country" with country and currency (card 9.5: none of the client\'s payment providers is shown in the shopper\'s country). The session keeps the shopper\'s country (X-Country or country, resolved as everywhere; else shipping_address.country_code) for wallet-pay and the PSP initializations.',
    )]
    public function create(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'line_items' => 'nullable|array|min:1',
            'line_items.*.variant_id' => 'required_with:line_items|string',
            'line_items.*.quantity' => 'required_with:line_items|integer|min:1',
            'customer.email' => 'nullable|email',
            'customer.phone' => 'required|string',
            'shipping_address.first_name' => 'required|string',
            'shipping_address.last_name' => 'required|string',
            'shipping_address.address1' => 'required|string',
            'shipping_address.address2' => 'nullable|string',
            'shipping_address.city' => 'required|string',
            'shipping_address.province' => 'nullable|string|max:255',
            'shipping_address.province_code' => 'nullable|string',
            'shipping_address.country_code' => 'required|string|size:2',
            'shipping_address.zip' => 'nullable|string',
            'shipping_address.phone' => 'nullable|string',
            // Plain decimals only: "1e1" is numeric but not an amount the bc math accepts.
            'amount' => ['required', 'numeric', 'regex:/^\d+(\.\d+)?$/', 'min:0.01', new AmountFitsCurrency($request->input('currency'))],
            'subtotal' => ['nullable', 'numeric', 'regex:/^\d+(\.\d+)?$/', 'min:0'],
            'currency' => 'required|string|size:3',
            'cart_id' => 'nullable|string',
        ]);

        // Either line_items or cart_id must be provided
        if (empty($validated['line_items']) && empty($validated['cart_id'])) {
            return response()->json(['ok' => false, 'error' => 'Either line_items or cart_id is required'], 422);
        }

        $idempotencyKey = $request->header('Idempotency-Key');
        if (! $idempotencyKey) {
            return response()->json(['ok' => false, 'error' => 'Idempotency-Key header is required'], 422);
        }

        $platform = $tenant->commercePlatform();
        $cartId = isset($validated['cart_id']) ? $this->ids->decode($platform, $validated['cart_id']) : null;
        $lineItems = array_map(fn (array $item) => [
            'variant_id' => $this->ids->decode($platform, $item['variant_id']),
            'quantity' => $item['quantity'],
        ], $validated['line_items'] ?? []);

        // If cart_id provided but no line_items, fetch from cart
        if (empty($lineItems) && $cartId) {
            $cart = $this->commerce->forTenant($tenant)->cart($cartId, $this->customerToken($request));
            if (! $cart || $cart->lines === []) {
                return response()->json(['ok' => false, 'error' => 'Cart is empty or not found'], 422);
            }

            $lineItems = array_map(fn ($line) => [
                'variant_id' => $line->variant->id,
                'quantity' => $line->quantity,
            ], $cart->lines);
        }

        try {
            $session = $this->sessionService->createSession(
                tenant: $tenant,
                lineItems: $lineItems,
                customer: $validated['customer'],
                shippingAddress: $validated['shipping_address'],
                idempotencyKey: $idempotencyKey,
                currency: $validated['currency'],
                amount: (string) $validated['amount'],
                shopifyCartId: $cartId,
                subtotal: isset($validated['subtotal']) ? (string) $validated['subtotal'] : null,
                customerId: $this->cartService->customerInfoFromRequest($request)['customer_id'],
                country: $request->attributes->get(ResolveCommerceContext::ATTRIBUTE)?->country ?? $validated['shipping_address']['country_code'],
            );
        } catch (MinimumOrderNotMetException|CurrencyNotSupportedException|ProviderNotAvailableInCountryException $e) {
            return response()->json($e->toResponse(), 422);
        }

        return response()->json([
            'ok' => true,
            'session_id' => $session->session_uuid,
            'amount' => $session->amount,
            'currency' => $session->currency,
            'expires_at' => $session->expires_at?->toIso8601String(),
        ], 201);
    }

    #[OA\Post(
        path: '/v1/checkout/record-payment',
        tags: ['Checkout'],
        summary: 'Record a payment transaction from mobile SDK',
        description: 'Records a payment transaction after the mobile SDK has processed the payment. This links the PSP transaction to the checkout session.',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id', 'psp_type', 'psp_transaction_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid', description: 'The checkout session ID'),
                new OA\Property(property: 'psp_type', type: 'string', enum: ['tap', 'aps', 'tabby', 'tamara', 'stripe', 'paypal'], description: 'Payment service provider. tamara only repeats the order POST /v1/payments/tamara/initialize created (answers it); any other Tamara order id is a 409. stripe likewise takes only the PaymentIntent POST /v1/payments/stripe/initialize created, and paypal only the order POST /v1/payments/paypal/initialize created; both are verified again while pending (a PayPal order is captured then), as confirm does.'),
                new OA\Property(property: 'psp_transaction_id', type: 'string', description: 'Transaction ID from PSP (charge_id for Tap, fort_id for APS, PaymentIntent id for Stripe, order id for PayPal)'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Payment recorded successfully. psp_status is null when the payment provider could not be reached; confirm verifies again. A paid amount or currency other than the session total leaves the transaction pending and flags the session; confirm then answers 409 payment_review.')]
    #[OA\Response(response: 404, description: 'Session not found')]
    #[OA\Response(response: 409, description: 'Session not in valid state, or a Tamara order the server did not create. Error "payment_already_used": the psp_transaction_id is already recorded on another checkout session of this client (one payment pays one checkout). Final: do not retry with that id.')]
    #[OA\Response(response: 422, description: 'Validation error')]
    public function recordPayment(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'session_id' => 'required|string',
            'psp_type' => 'required|string|in:tap,aps,tabby,tamara,stripe,paypal',
            'psp_transaction_id' => 'required|string',
        ]);

        $session = $this->sessionService->findByUuid($tenant, $validated['session_id']);
        if (! $session) {
            Log::warning('record-payment: session not found', [
                'session_id' => $validated['session_id'],
                'tenant_id' => $tenant->id,
            ]);

            return response()->json(['ok' => false, 'error' => 'Session not found'], 404);
        }

        // Card 10.8: the other PSP has usually charged already: an unapproved PayPal order is given up,
        // an approved one never captured from here (its webhook does; staff hear it was paid twice).
        $this->openPayments->releaseAbandoned($session, $validated['psp_type'], capture: false);

        Log::info('record-payment: incoming request', [
            'session_uuid' => $session->session_uuid,
            'session_status' => $session->status,
            'psp_type' => $validated['psp_type'],
            'psp_transaction_id' => $validated['psp_transaction_id'],
            'session_amount' => $session->amount,
            'session_currency' => $session->currency,
            'existing_transactions' => $session->paymentTransactions()->count(),
        ]);

        // Check if session is in a valid state (pending or payment_initiated)
        if (! $session->isInState(CheckoutSession::STATUS_PENDING) &&
            ! $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            Log::warning('record-payment: invalid session state', [
                'session_uuid' => $session->session_uuid,
                'current_status' => $session->status,
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Session is not in a valid state for recording payment',
                'current_status' => $session->status,
            ], 409);
        }

        // Check if transaction already exists (idempotent)
        $existingTransaction = $session->paymentTransactions()
            ->where('psp_transaction_id', $validated['psp_transaction_id'])
            ->first();

        // Cards 10.7/10.8: Stripe PaymentIntents and PayPal orders are created by their initialize, so recorded already: verified here while open.
        if ($existingTransaction && in_array($existingTransaction->psp_type, ['stripe', 'paypal'], true) && ! $existingTransaction->isTerminal()) {
            return $this->verifyRecorded($session, $existingTransaction, $validated);
        }

        if ($existingTransaction) {
            Log::info('record-payment: idempotent hit, transaction already exists', [
                'session_uuid' => $session->session_uuid,
                'transaction_id' => $existingTransaction->id,
                'transaction_status' => $existingTransaction->status,
            ]);

            return response()->json([
                'ok' => true,
                'transaction_id' => $existingTransaction->id,
                'status' => $existingTransaction->status,
                'message' => 'Transaction already recorded',
            ]);
        }

        // Tamara checkouts are created by the server (tamara/initialize); an order id from the app can't be trusted.
        if ($validated['psp_type'] === 'tamara') {
            return response()->json([
                'ok' => false,
                'error' => 'Tamara payments start with POST /v1/payments/tamara/initialize',
            ], 409);
        }

        // Card 10.7: likewise Stripe PaymentIntents (stripe/initialize).
        if ($validated['psp_type'] === 'stripe') {
            return response()->json([
                'ok' => false,
                'error' => 'Stripe payments start with POST /v1/payments/stripe/initialize',
            ], 409);
        }

        // Card 10.8: likewise PayPal orders (paypal/initialize).
        if ($validated['psp_type'] === 'paypal') {
            return response()->json([
                'ok' => false,
                'error' => 'PayPal payments start with POST /v1/payments/paypal/initialize',
            ], 409);
        }

        // One payment pays one checkout: never record one already on another session (the APS
        // endpoints store the gateway type, record-payment the short name).
        $pspTypes = $validated['psp_type'] === 'aps' ? ['aps', 'amazon_payment_services'] : [$validated['psp_type']];
        $paymentInUse = fn () => PaymentTransaction::where('tenant_id', $tenant->id)
            ->whereIn('psp_type', $pspTypes)
            ->where('psp_transaction_id', $validated['psp_transaction_id'])
            ->where('checkout_session_id', '!=', $session->id)
            ->exists();

        if ($paymentInUse()) {
            return $this->paymentAlreadyUsed($session, $validated);
        }

        try {
            $transaction = PaymentTransaction::create([
                'tenant_id' => $tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => $validated['psp_type'],
                'psp_transaction_id' => $validated['psp_transaction_id'],
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => $session->amount,
                'currency' => $session->currency,
                'idempotency_key' => Str::uuid()->toString(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Recorded meanwhile by a concurrent call: for another session, refused; for this one, answered.
            if ($paymentInUse()) {
                return $this->paymentAlreadyUsed($session, $validated);
            }

            $existing = $session->paymentTransactions()->where('psp_transaction_id', $validated['psp_transaction_id'])->firstOrFail();

            return response()->json(['ok' => true, 'transaction_id' => $existing->id, 'status' => $existing->status, 'message' => 'Transaction already recorded']);
        }

        // Update session state and psp_type
        if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
            $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
        }
        $session->update(['psp_type' => $validated['psp_type']]);
        $session->refresh();

        return $this->verifyRecorded($session, $transaction, $validated);
    }

    /**
     * Verify a recorded payment with its PSP straight away; confirm verifies again when this can't.
     */
    private function verifyRecorded(CheckoutSession $session, PaymentTransaction $transaction, array $validated): JsonResponse
    {
        try {
            $paid = $this->verifier->verify($session, $transaction);
            $pspStatus = $paid->status;

            Log::info('record-payment: PSP verification result', [
                'session_uuid' => $session->session_uuid,
                'psp_type' => $validated['psp_type'],
                'psp_transaction_id' => $validated['psp_transaction_id'],
                'psp_status' => $pspStatus,
                'psp_amount' => $paid->amount,
                'psp_currency' => $paid->currency,
            ]);

            if ($paid->isPaid()) {
                try {
                    $this->sessionService->recordPaid($session, $transaction, $paid, 'record-payment');
                } catch (PaymentAmountMismatchException) {
                    // Flagged for staff; confirm answers payment_review.
                } catch (InvalidStateTransitionException) {
                    $this->sessionService->paidOnClosedSession($session, $transaction, 'record-payment');
                }
            } elseif ($pspStatus === 'failed') {
                $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'PSP verification failed']);
                $this->sessionService->failFromPsp($session, $transaction, 'PSP verification returned failed');
            }
            // If 'pending', leave as-is — confirm will re-verify later
        } catch (\Throwable $e) {
            // PSP verification failed — log but don't block the response.
            // The confirm endpoint will re-verify as a fallback.
            Log::warning('record-payment: PSP verification error (non-blocking)', [
                'session_uuid' => $session->session_uuid,
                'psp_type' => $validated['psp_type'],
                'psp_transaction_id' => $validated['psp_transaction_id'],
                'error' => $e->getMessage(),
            ]);
        }

        $transaction->refresh();

        Log::info('record-payment: completed', [
            'session_uuid' => $session->session_uuid,
            'transaction_id' => $transaction->id,
            'transaction_status' => $transaction->status,
            'psp_status' => $pspStatus ?? null,
            'session_status' => $session->fresh()->status,
        ]);

        return response()->json([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'status' => $transaction->status,
            'psp_status' => $pspStatus ?? null,
        ]);
    }

    #[OA\Post(
        path: '/v1/checkout/confirm',
        tags: ['Checkout'],
        summary: 'Confirm checkout and create the store order',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Order created')]
    #[OA\Response(response: 202, description: 'Payment verified; order creation in progress or queued for retry, or another confirm for the same session is finishing it (status "processing"). Call confirm again to get the order.')]
    #[OA\Response(response: 402, description: 'Payment not authorized: the payment provider declined, rejected, cancelled or expired the payment (psp_status "failed"), does not know the transaction, or the session has no payment to verify. Error "payment_expired": the payment provider still reported the payment as pending after the session expired (30 minutes after creation). Final for the app: stop retrying. If the payment completes later, the server still places the order (checkout:expire-sessions keeps asking the provider and flags the session for staff if it stays pending), except Tamara: a Tamara order approved after the session closed or was paid another way is not taken, so the shopper is not charged and no order is placed (psp_status "failed"; staff are alerted).')]
    #[OA\Response(response: 409, description: 'Error "payment_pending" (contracts/checkout/v1/payment_pending): the payment provider still reports the payment as pending, or reports it paid without an amount the server can check (asked again; staff are alerted if it stays so). waiting_for (card 10.8): "shopper" when the provider says the shopper has not approved or completed the payment, so nothing can have been taken (the app may offer paying again or another method); "provider" in every other case (processing, capture pending, unclear), so money may have been taken. The session stays open; call confirm again after Retry-After seconds (also in "retry_after"), at most 10 times. After the session expires_at, a payment the provider still reports as pending is answered 402 "payment_expired" instead; one reported paid without a checkable amount stays 409 "payment_pending". Also returned with current_status when the session is in a state that cannot be confirmed (failed, expired). Error "order_with_store": the shopper paid but the store order could not be created; the store completes it by hand. Final: show the message, do not retry or charge again. Error "payment_review" (with current_status): the payment provider reports a paid amount or currency other than the session total, so no order is placed and staff check the payment. Final: show the message, do not retry or charge again.')]
    #[OA\Response(response: 502, description: 'Error "psp_error": the client\'s payment setup is broken (gateway disabled or incomplete, credentials or signature refused by the provider) or the provider returned a status staff must check (unknown, refund or void failed, partially refunded). Not a shopper decline. Show a contact-the-store message; staff see the details in the logs.')]
    #[OA\Response(response: 503, description: 'Error "psp_unavailable": the payment provider could not be reached (timeout, connection error or provider 5xx). Not a refusal: the session stays open; call confirm again after Retry-After seconds (also in "retry_after").')]
    public function confirm(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'session_id' => 'required|string',
        ]);

        $session = $this->sessionService->findByUuid($tenant, $validated['session_id']);
        if (! $session) {
            Log::warning('confirm: session not found', [
                'session_id' => $validated['session_id'],
                'tenant_id' => $tenant->id,
            ]);

            return response()->json(['ok' => false, 'error' => 'Session not found'], 404);
        }

        Log::info('confirm: incoming request', [
            'session_uuid' => $session->session_uuid,
            'session_status' => $session->status,
            'psp_type' => $session->psp_type,
            'transaction_count' => $session->paymentTransactions()->count(),
            'latest_transaction_status' => $session->paymentTransactions()->latest()->first()?->status,
            'latest_transaction_psp_id' => $session->paymentTransactions()->latest()->first()?->psp_transaction_id,
        ]);

        // Already confirmed — return existing order (idempotent), or paid and handed to staff
        if ($session->isInState(CheckoutSession::STATUS_ORDER_CREATED) || $this->handedToStaff($session) || $session->hasAmountMismatch()) {
            return $this->currentStateResponse($session, $tenant);
        }

        // Must be in authorized or captured state
        if (! $session->isInState(CheckoutSession::STATUS_AUTHORIZED) &&
            ! $session->isInState(CheckoutSession::STATUS_CAPTURED)) {

            // Try to verify with PSP first
            $transaction = $session->paymentTransactions()->latest()->first();

            Log::info('Confirm: checking transaction', [
                'session_uuid' => $session->session_uuid,
                'session_status' => $session->status,
                'psp_type' => $session->psp_type,
                'has_transaction' => (bool) $transaction,
                'transaction_id' => $transaction?->id,
                'transaction_status' => $transaction?->status,
                'is_terminal' => $transaction ? $transaction->isTerminal() : null,
            ]);

            if ($transaction && ! $transaction->isTerminal()) {
                Log::info('confirm: re-verifying with PSP', [
                    'session_uuid' => $session->session_uuid,
                    'psp_type' => $session->psp_type,
                    'transaction_id' => $transaction->id,
                    'psp_transaction_id' => $transaction->psp_transaction_id,
                ]);

                try {
                    $paid = $this->verifier->verify($session, $transaction);
                    $pspStatus = $paid->status;
                } catch (\Throwable $e) {
                    $outcome = $this->verifier->outcome($e);

                    Log::error('confirm: PSP verification threw exception', [
                        'session_uuid' => $session->session_uuid,
                        'tenant_id' => $tenant->id,
                        'psp_type' => $session->psp_type,
                        'psp_transaction_id' => $transaction->psp_transaction_id,
                        'psp_http_status' => $e instanceof PspApiException ? $e->getCode() : null,
                        'outcome' => $outcome,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);

                    if ($outcome === PaymentVerifier::UNAVAILABLE) {
                        // The shopper may have been charged: keep the session open so a later confirm can finish it.
                        return $this->retryLater('psp_unavailable', 'The payment provider could not be reached. Try again shortly.', 503);
                    }

                    if ($outcome === PaymentVerifier::UNCLEAR) {
                        // Reported paid without proof it is this payment (no amount): never an order on status alone.
                        return $this->retryLater('payment_pending', 'The payment is still being confirmed. Try again shortly.', 409, ['waiting_for' => self::WAITING_FOR_PROVIDER]);
                    }

                    if ($outcome === PaymentVerifier::DECLINED) {
                        return response()->json(['ok' => false, 'error' => 'Payment not authorized'], 402);
                    }

                    // The PSP refused our request (credentials or configuration), not the shopper's payment.
                    return response()->json([
                        'ok' => false,
                        'error' => 'psp_error',
                        'message' => 'The payment could not be verified. Please contact the store.',
                    ], 502);
                }

                Log::info('confirm: PSP verification result', [
                    'session_uuid' => $session->session_uuid,
                    'psp_status' => $pspStatus,
                ]);

                // Verification can take a while; a concurrent confirm may have moved the session meanwhile.
                $session->refresh();

                if ($paid->isPaid()) {
                    try {
                        $this->sessionService->recordPaid($session, $transaction, $paid, 'confirm');
                    } catch (PaymentAmountMismatchException) {
                        return $this->currentStateResponse($session->refresh(), $tenant);
                    } catch (InvalidStateTransitionException $e) {
                        // Closed meanwhile (e.g. expired by checkout:expire-sessions): paid anyway, so place the order.
                        $this->sessionService->paidOnClosedSession($session, $transaction, 'confirm');

                        // Or a concurrent confirm moved the session on: answer with where it is now.
                        return $this->currentStateResponse($session->refresh(), $tenant);
                    }
                    $session->refresh();
                } else {
                    Log::warning('confirm: PSP returned non-authorized status', [
                        'session_uuid' => $session->session_uuid,
                        'psp_status' => $pspStatus,
                        'psp_type' => $session->psp_type,
                        'psp_transaction_id' => $transaction->psp_transaction_id,
                    ]);

                    if ($pspStatus === 'pending' && $session->expires_at?->isPast()) {
                        return response()->json([
                            'ok' => false,
                            'error' => 'payment_expired',
                            'message' => 'The payment was not completed in time.',
                            'psp_status' => $pspStatus,
                        ], 402);
                    }

                    if ($pspStatus === 'pending') {
                        return $this->retryLater('payment_pending', 'The payment is still being processed. Try again shortly.', 409, [
                            'waiting_for' => $paid->waitingForShopper ? self::WAITING_FOR_SHOPPER : self::WAITING_FOR_PROVIDER,
                        ]);
                    }

                    return response()->json(['ok' => false, 'error' => 'Payment not authorized', 'psp_status' => $pspStatus], 402);
                }
            } else {
                Log::warning('confirm: no valid transaction to verify', [
                    'session_uuid' => $session->session_uuid,
                    'session_status' => $session->status,
                    'has_transaction' => (bool) $transaction,
                    'transaction_terminal' => $transaction?->isTerminal(),
                    'transaction_status' => $transaction?->status,
                ]);

                return response()->json(['ok' => false, 'error' => 'Payment not authorized'], 402);
            }
        }

        // Clear the cart after payment authorized (before order creation)
        Log::info('Cart clearing check', [
            'session_uuid' => $session->session_uuid,
            'shopify_cart_id' => $session->shopify_cart_id,
            'has_cart_id' => ! empty($session->shopify_cart_id),
        ]);

        if ($session->shopify_cart_id) {
            try {
                Log::info('Attempting to clear cart', [
                    'cart_id' => $session->shopify_cart_id,
                ]);
                $result = $this->cartService->clearStoreCart($this->commerce->forTenant($tenant), $session->shopify_cart_id, $this->customerToken($request));
                Log::info('Cart clear result', [
                    'cart_id' => $session->shopify_cart_id,
                    'success' => $result !== null,
                ]);
                $this->cartService->markCheckedOut($tenant, $session->shopify_cart_id, $result);
            } catch (\Throwable $e) {
                Log::warning('Failed to clear cart', [
                    'session_uuid' => $session->session_uuid,
                    'cart_id' => $session->shopify_cart_id,
                    'error' => $e->getMessage(),
                ]);
            }
        } else {
            Log::info('No cart ID to clear', [
                'session_uuid' => $session->session_uuid,
            ]);
        }

        // Create the store order
        try {
            $mapping = $this->sessionService->finishOrder($session, $session->paidTransaction());

            return response()->json([
                'ok' => true,
                ...$this->orderFields($tenant->commercePlatform(), $mapping->shopify_order_id, $mapping->shopify_order_name),
                'status' => 'order_created',
            ]);
        } catch (InvalidStateTransitionException) {
            // Handed to staff (or otherwise closed) while the cart was cleared: no store order from here.
            return $this->currentStateResponse($session->refresh(), $tenant);
        } catch (OrderPlacementInProgressException) {
            // Another request or the retry job holds the order; it finishes the session.
            return response()->json([
                'ok' => true,
                'status' => 'processing',
                'message' => 'Order creation in progress',
            ], 202);
        } catch (\Throwable $e) {
            Log::error('Store order creation failed', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);

            // Dispatch retry job
            CreateShopifyOrderJob::dispatch($session->id)->delay(now()->addSeconds(10));

            return response()->json([
                'ok' => true,
                'status' => 'processing',
                'message' => 'Order creation queued for retry',
            ], 202);
        }
    }

    private function orderFields(string $platform, ?string $orderId, ?string $orderNumber): array
    {
        return [
            'order_id' => $orderId ? $this->ids->encode($platform, $orderId) : null,
            'order_number' => $orderNumber,
        ];
    }

    private function paymentAlreadyUsed(CheckoutSession $session, array $validated): JsonResponse
    {
        Log::warning('record-payment: payment already recorded on another checkout, refused', [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $session->tenant_id,
            'psp_type' => $validated['psp_type'],
            'psp_transaction_id' => $validated['psp_transaction_id'],
        ]);

        return response()->json([
            'ok' => false,
            'error' => 'payment_already_used',
            'message' => 'This payment belongs to another checkout.',
        ], 409);
    }

    private function customerToken(Request $request): ?string
    {
        return $this->cartService->customerInfoFromRequest($request)['shopify_token'];
    }

    private function currentStateResponse(CheckoutSession $session, Tenant $tenant): JsonResponse
    {
        if ($session->hasAmountMismatch() && ! $session->isInState(CheckoutSession::STATUS_ORDER_CREATED)) {
            return response()->json([
                'ok' => false,
                'error' => 'payment_review',
                'message' => 'Your payment is being checked by the store. The store will contact you about your order.',
                'current_status' => $session->status,
            ], 409);
        }

        if ($session->isInState(CheckoutSession::STATUS_ORDER_CREATED)) {
            $mapping = $session->shopifyOrderMapping;

            return response()->json([
                'ok' => true,
                ...$this->orderFields($tenant->commercePlatform(), $mapping?->shopify_order_id, $mapping?->shopify_order_name),
                'status' => 'order_created',
            ]);
        }

        if ($session->isInState(CheckoutSession::STATUS_AUTHORIZED) || $session->isInState(CheckoutSession::STATUS_CAPTURED)) {
            return response()->json([
                'ok' => true,
                'status' => 'processing',
                'message' => 'Order creation in progress',
            ], 202);
        }

        if ($this->handedToStaff($session)) {
            return response()->json([
                'ok' => false,
                'error' => 'order_with_store',
                'message' => 'Your payment was received; the store is completing your order.',
                'current_status' => $session->status,
            ], 409);
        }

        return response()->json([
            'ok' => false,
            'error' => 'Session is not in a valid state for confirmation',
            'current_status' => $session->status,
        ], 409);
    }

    /**
     * Paid, but the store order could not be created and staff finish it by hand.
     */
    private function handedToStaff(CheckoutSession $session): bool
    {
        return $session->isInState(CheckoutSession::STATUS_FAILED) && $session->review_reason === CheckoutSession::REVIEW_ORDER_FAILED;
    }

    private function retryLater(string $error, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => $error,
            'message' => $message,
            'retry_after' => self::PSP_RETRY_AFTER_SECONDS,
            ...$extra,
        ], $status, ['Retry-After' => self::PSP_RETRY_AFTER_SECONDS]);
    }
}
