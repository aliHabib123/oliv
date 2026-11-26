<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\MinimumOrderNotMetException;
use App\Exceptions\OrderPlacementInProgressException;
use App\Exceptions\PspApiException;
use App\Http\Controllers\Controller;
use App\Jobs\CreateShopifyOrderJob;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Rules\AmountFitsCurrency;
use App\Services\Cart\CartService;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\IdCodec;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\TabbyService;
use App\Services\Payment\TamaraService;
use App\Services\Payment\TapService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class CheckoutSessionController extends Controller
{
    private const PSP_RETRY_AFTER_SECONDS = 5;

    /** Server config each PSP's verify call needs. */
    private const VERIFY_CONFIG_KEYS = [
        'tabby' => ['secret_key'],
        'tamara' => ['api_token'],
        'tap' => ['secret_key'],
        'aps' => ['merchant_identifier', 'access_code', 'sha_request_phrase'],
    ];

    public function __construct(
        private CheckoutSessionService $sessionService,
        private CommerceManager $commerce,
        private CartService $cartService,
        private IdCodec $ids,
        private TabbyService $tabbyService,
        private TamaraService $tamaraService,
        private TapService $tapService,
        private AmazonPaymentService $apsService,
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
        description: 'Validation error (including an amount with more decimals than the currency has), or error "minimum_order_not_met" with minimum_order_amount, subtotal_amount (minor units) and currency',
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
            );
        } catch (MinimumOrderNotMetException $e) {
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
                new OA\Property(property: 'psp_type', type: 'string', enum: ['tap', 'aps', 'tabby', 'tamara'], description: 'Payment service provider. tamara only repeats the order POST /v1/payments/tamara/initialize created (answers it); any other Tamara order id is a 409.'),
                new OA\Property(property: 'psp_transaction_id', type: 'string', description: 'Transaction ID from PSP (charge_id for Tap, fort_id for APS)'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Payment recorded successfully. psp_status is null when the payment provider could not be reached; confirm verifies again.')]
    #[OA\Response(response: 404, description: 'Session not found')]
    #[OA\Response(response: 409, description: 'Session not in valid state, or a Tamara order the server did not create')]
    #[OA\Response(response: 422, description: 'Validation error')]
    public function recordPayment(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'session_id' => 'required|string',
            'psp_type' => 'required|string|in:tap,aps,tabby,tamara',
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

        // Create payment transaction record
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

        // Update session state and psp_type
        if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
            $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
        }
        $session->update(['psp_type' => $validated['psp_type']]);
        $session->refresh();

        // Verify payment status with PSP immediately
        try {
            $pspStatus = $this->verifyWithPsp($session, $transaction);

            Log::info('record-payment: PSP verification result', [
                'session_uuid' => $session->session_uuid,
                'psp_type' => $validated['psp_type'],
                'psp_transaction_id' => $validated['psp_transaction_id'],
                'psp_status' => $pspStatus,
            ]);

            if ($pspStatus === 'authorized') {
                $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
                $this->sessionService->transition($session, CheckoutSession::STATUS_AUTHORIZED);
            } elseif ($pspStatus === 'captured') {
                $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
                $this->sessionService->transition($session, CheckoutSession::STATUS_AUTHORIZED);
                $this->sessionService->transition($session->fresh(), CheckoutSession::STATUS_CAPTURED);
            } elseif ($pspStatus === 'failed') {
                $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'PSP verification failed']);
                $this->sessionService->fail($session, 'PSP verification returned failed');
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
    #[OA\Response(response: 402, description: 'Payment not authorized: the payment provider declined, rejected, cancelled or expired the payment (psp_status "failed"), does not know the transaction, or the session has no payment to verify. Error "payment_expired": the payment was still pending when the session expired (30 minutes after creation). Final: stop retrying.')]
    #[OA\Response(response: 409, description: 'Error "payment_pending": the payment provider still reports the payment as pending. The session stays open; call confirm again after Retry-After seconds (also in "retry_after"), at most 10 times. Once the session expires this becomes 402 "payment_expired". Also returned with current_status when the session is in a state that cannot be confirmed (failed, expired).')]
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

        // Already confirmed — return existing order (idempotent)
        if ($session->isInState(CheckoutSession::STATUS_ORDER_CREATED)) {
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
                    $pspStatus = $this->verifyWithPsp($session, $transaction);
                } catch (\Throwable $e) {
                    $transient = ! $e instanceof PspApiException || $e->isTransient();
                    $declined = ! $transient && $e->getCode() === 404;

                    Log::error('confirm: PSP verification threw exception', [
                        'session_uuid' => $session->session_uuid,
                        'tenant_id' => $tenant->id,
                        'psp_type' => $session->psp_type,
                        'psp_transaction_id' => $transaction->psp_transaction_id,
                        'psp_http_status' => $e instanceof PspApiException ? $e->getCode() : null,
                        'transient' => $transient,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);

                    if ($transient) {
                        // The shopper may have been charged: keep the session open so a later confirm can finish it.
                        return $this->retryLater('psp_unavailable', 'The payment provider could not be reached. Try again shortly.', 503);
                    }

                    if ($declined) {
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

                if (in_array($pspStatus, ['authorized', 'captured'], true)) {
                    try {
                        if ($pspStatus === 'authorized') {
                            $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
                            $this->sessionService->transition($session, CheckoutSession::STATUS_AUTHORIZED);
                        } else {
                            $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
                            $this->sessionService->transition($session, CheckoutSession::STATUS_AUTHORIZED);
                            $this->sessionService->transition($session->fresh(), CheckoutSession::STATUS_CAPTURED);
                        }
                    } catch (InvalidStateTransitionException $e) {
                        // A concurrent confirm moved the session on: answer with where it is now.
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
                        return $this->retryLater('payment_pending', 'The payment is still being processed. Try again shortly.', 409);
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
            $transaction = $session->paymentTransactions()->latest()->first();

            $mapping = $this->sessionService->placeOrder($session, $transaction);

            $this->sessionService->transition($session->fresh(), CheckoutSession::STATUS_CAPTURED);
            $this->sessionService->transition($session->fresh(), CheckoutSession::STATUS_ORDER_CREATED);

            return response()->json([
                'ok' => true,
                ...$this->orderFields($tenant->commercePlatform(), $mapping->shopify_order_id, $mapping->shopify_order_name),
                'status' => 'order_created',
            ]);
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

    private function customerToken(Request $request): ?string
    {
        return $this->cartService->customerInfoFromRequest($request)['shopify_token'];
    }

    private function currentStateResponse(CheckoutSession $session, Tenant $tenant): JsonResponse
    {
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

        return response()->json([
            'ok' => false,
            'error' => 'Session is not in a valid state for confirmation',
            'current_status' => $session->status,
        ], 409);
    }

    private function retryLater(string $error, string $message, int $status): JsonResponse
    {
        return response()->json([
            'ok' => false,
            'error' => $error,
            'message' => $message,
            'retry_after' => self::PSP_RETRY_AFTER_SECONDS,
        ], $status, ['Retry-After' => self::PSP_RETRY_AFTER_SECONDS]);
    }

    private function verifyWithPsp(CheckoutSession $session, PaymentTransaction $transaction): string
    {
        // Map psp_type to gateway_type
        $gatewayType = match ($session->psp_type) {
            'aps' => 'amazon_payment_services',
            default => $session->psp_type,
        };

        $gateway = $session->tenant->paymentGateways()
            ->where('gateway_type', $gatewayType)
            ->where('is_enabled', true)
            ->first();

        Log::info('verifyWithPsp: gateway lookup', [
            'session_uuid' => $session->session_uuid,
            'psp_type' => $session->psp_type,
            'gateway_type' => $gatewayType,
            'gateway_found' => (bool) $gateway,
        ]);

        if (! $gateway) {
            Log::error('verifyWithPsp: no enabled gateway', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $session->psp_type,
                'gateway_type' => $gatewayType,
            ]);

            throw new PspApiException($gatewayType, 'No enabled gateway');
        }

        $config = $gateway->getServerConfig();
        $missing = array_values(array_filter(self::VERIFY_CONFIG_KEYS[$session->psp_type] ?? [], fn (string $key) => blank($config[$key] ?? null)));
        if ($missing) {
            Log::error('verifyWithPsp: gateway config incomplete', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $session->psp_type,
                'missing_fields' => $missing,
            ]);

            throw new PspApiException($gatewayType, 'Gateway config incomplete');
        }

        Log::info('verifyWithPsp: calling PSP verify', [
            'session_uuid' => $session->session_uuid,
            'psp_type' => $session->psp_type,
            'psp_transaction_id' => $transaction->psp_transaction_id,
            'gateway_id' => $gateway->id,
            'is_test_mode' => $gateway->is_test_mode,
        ]);

        return match ($session->psp_type) {
            'tabby' => $this->tabbyService->verifyPayment($transaction->psp_transaction_id, $gateway),
            'tamara' => $this->tamaraService->verifyPayment($transaction->psp_transaction_id, $gateway),
            'tap' => $this->tapService->verifyPayment($transaction->psp_transaction_id, $gateway),
            'aps' => $this->apsService->verifyPayment($transaction->psp_transaction_id, $gateway),
            default => 'failed',
        };
    }
}
