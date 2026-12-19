<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PaymentUnverifiedException;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Exceptions\PspApiException;
use App\Http\Controllers\Controller;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Checkout\OpenPayments;
use App\Services\Payment\PspPaymentStatus;
use App\Services\Payment\TapService;
use App\Services\Payment\WebhookVerificationService;
use App\Support\CurrencyExponent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class TapController extends Controller
{
    public function __construct(
        private TapService $tapService,
        private CheckoutSessionService $sessionService,
        private WebhookVerificationService $webhookVerifier,
        private OpenPayments $openPayments,
    ) {}

    #[OA\Post(
        path: '/v1/payments/tap/hash',
        tags: ['Payment'],
        summary: 'Generate HMAC-SHA256 hash for Tap SDK authentication',
        description: 'For a checkout session (card 9.5): the session must belong to the client, be payable (pending or payment_initiated, not expired), and Tap must be shown in the session\'s country.',
        security: [['AppKey' => []]]
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id', 'amount', 'currency'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid', description: 'The checkout session the card payment is for'),
                new OA\Property(property: 'amount', type: 'string', example: '118.00', description: 'Payment amount (formatted to 2 decimal places)'),
                new OA\Property(property: 'currency', type: 'string', example: 'AED', description: 'ISO currency code (3 letters)'),
                new OA\Property(property: 'transaction_reference', type: 'string', example: 'yottocode_1776077904637', description: 'Unique transaction reference from the app'),
                new OA\Property(property: 'post_url', type: 'string', example: '', description: 'Webhook URL or empty string'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Hash generated successfully')]
    #[OA\Response(response: 400, description: 'Gateway not configured')]
    #[OA\Response(response: 404, description: 'Session not found')]
    #[OA\Response(response: 409, description: 'Session not in a payable state (current_status), or expired')]
    #[OA\Response(response: 422, description: 'Validation error, or error "provider_not_available_in_country" with country (card 9.5): the client does not show Tap in the session\'s country; hide Tap.')]
    public function hash(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'session_id' => 'required|string',
            'amount' => 'required|string',
            'currency' => 'required|string|size:3',
            'transaction_reference' => 'nullable|string',
            'post_url' => 'nullable|string',
        ]);

        $session = $this->sessionService->findByUuid($tenant, $validated['session_id']);
        if (! $session) {
            return response()->json(['ok' => false, 'error' => 'Session not found'], 404);
        }

        $payable = $session->isInState(CheckoutSession::STATUS_PENDING) || $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED);
        if (! $payable || $session->expires_at?->isPast()) {
            return response()->json([
                'ok' => false,
                'error' => 'Session is not in valid state for payment',
                'current_status' => $payable ? CheckoutSession::STATUS_EXPIRED : $session->status,
            ], 409);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'tap')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return response()->json([
                'ok' => false,
                'error' => 'Tap payment not configured for this tenant',
            ], 400);
        }

        // Card 9.5: the client must show Tap in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, PaymentGatewayType::TAP->getLabel()))->toResponse(), 422);
        }

        // Card 10.8: just before the Tap SDK charges, an abandoned PayPal order is given up; an approved one is settled.
        $this->openPayments->releaseAbandoned($session, 'tap');

        if (! $session->isInState(CheckoutSession::STATUS_PENDING) && ! $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            return response()->json([
                'ok' => false,
                'error' => 'Session is not in valid state for payment',
                'current_status' => $session->status,
            ], 409);
        }

        // A PayPal order still open (PayPal unreachable or busy, or approved but not captured yet) could still be paid.
        if ($this->openPayments->payPalStillOpen($session)) {
            return response()->json([
                'ok' => false,
                'error' => 'Another payment is already on this session',
                'current_status' => $session->status,
            ], 409);
        }

        try {
            $hash = $this->tapService->generateHash(
                amount: $validated['amount'],
                currency: $validated['currency'],
                transactionReference: $validated['transaction_reference'] ?? '',
                postUrl: $validated['post_url'] ?? '',
                gateway: $gateway
            );

            return response()->json([
                'ok' => true,
                'hash' => $hash,
            ]);
        } catch (\Exception $e) {
            Log::error('Tap hash generation failed', [
                'transaction_reference' => $validated['transaction_reference'] ?? '',
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Hash generation failed',
            ], 500);
        }
    }

    #[OA\Get(
        path: '/v1/payments/tap/status/{charge_id}',
        tags: ['Payment'],
        summary: '[DEBUG] Check Tap payment status by charge ID',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(name: 'charge_id', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'Payment status retrieved')]
    #[OA\Response(response: 400, description: 'Gateway not configured')]
    public function status(Request $request, string $chargeId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'tap')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return response()->json([
                'ok' => false,
                'error' => 'Tap payment not configured for this tenant',
            ], 400);
        }

        $config = $gateway->getServerConfig();
        $secretKey = $config['secret_key'] ?? null;
        $baseUrl = PaymentGatewayType::TAP->getApiUrl($gateway->is_test_mode);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$secretKey}",
            ])
                ->timeout(30)
                ->get("{$baseUrl}/v2/charges/{$chargeId}");

            return response()->json([
                'ok' => true,
                'charge_id' => $chargeId,
                'http_status' => $response->status(),
                'tap_response' => $response->json(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    #[OA\Post(
        path: '/v1/payments/tap/initialize',
        tags: ['Payment'],
        summary: 'Initialize Tap payment for a checkout session',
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
    #[OA\Response(response: 200, description: 'Tap charge created')]
    #[OA\Response(response: 409, description: 'Session not in pending state')]
    #[OA\Response(response: 422, description: 'Error "provider_not_available_in_country" with country (card 9.5): the client does not show Tap in the session\'s country; hide Tap.')]
    #[OA\Response(response: 502, description: 'Tap API error')]
    public function initialize(Request $request): JsonResponse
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
            return response()->json(['ok' => false, 'error' => 'Session not found'], 404);
        }

        // Card 10.8: also a session whose earlier payments are closed (failed, or an abandoned PayPal order).
        if (! $session->isInState(CheckoutSession::STATUS_PENDING) && ! $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            return response()->json([
                'ok' => false,
                'error' => 'Session is not in pending state',
                'current_status' => $session->status,
            ], 409);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'tap')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return response()->json([
                'ok' => false,
                'error' => 'Tap payment not configured for this tenant',
                'fallback_checkout_url' => $session->fallback_url,
            ], 400);
        }

        // Card 9.5: the client must show Tap in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, PaymentGatewayType::TAP->getLabel()))->toResponse(), 422);
        }

        // Card 10.8: just before the PSP call (OpenPayments::blocker()).
        $blocker = $this->openPayments->blocker($session, 'tap');

        if ($blocker !== null) {
            return response()->json([
                'ok' => false,
                'error' => $blocker === OpenPayments::IN_PROGRESS ? 'Another payment is already on this session' : 'Session is not in pending state',
                'current_status' => $session->status,
            ], 409);
        }

        try {
            $result = $this->tapService->initializePayment($session, $gateway);

            $transaction = PaymentTransaction::create([
                'tenant_id' => $tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => 'tap',
                'psp_transaction_id' => $result['charge_id'],
                'psp_session_data' => $result['psp_session_data'],
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => $session->amount,
                'currency' => $session->currency,
                'idempotency_key' => Str::uuid()->toString(),
            ]);

            if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
                $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
            }
            $session->update(['psp_type' => 'tap']);

            return response()->json([
                'ok' => true,
                'charge_id' => $result['charge_id'],
                'payment_url' => $result['payment_url'],
                'psp_type' => 'tap',
            ]);
        } catch (PspApiException $e) {
            Log::error('Tap initialization failed', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Tap payment initialization failed',
                'fallback_checkout_url' => $session->fallback_url,
            ], 502);
        }
    }

    #[OA\Post(
        path: '/v1/payments/tap/callback',
        tags: ['Payment'],
        summary: 'Tap payment callback/webhook'
    )]
    #[OA\Response(response: 200, description: 'Callback processed. A paid charge with another amount or currency than the session total flags the session for staff (review_reason amount_mismatch) and places no order. A declined or abandoned wallet (Apple Pay / Google Pay) charge fails only that attempt: the checkout stays open for another payment.')]
    #[OA\Response(response: 400, description: 'Missing session, or the charge id does not match the session\'s payment (a charge linked by our wallet reference must also have the session\'s amount and currency)')]
    #[OA\Response(response: 401, description: 'Missing or invalid hashstring header, or no secret key configured for the client')]
    public function callback(Request $request): JsonResponse
    {
        $payload = $request->all();
        $sessionUuid = $request->get('session');

        if (! is_string($sessionUuid) || $sessionUuid === '') {
            Log::warning('Tap callback: missing session UUID');

            return response()->json(['ok' => false, 'error' => 'Missing session UUID'], 400);
        }

        $session = CheckoutSession::where('session_uuid', $sessionUuid)->first();
        if (! $session) {
            Log::warning('Tap callback: session not found', ['session_uuid' => $sessionUuid]);

            return response()->json(['ok' => false, 'error' => 'Session not found'], 404);
        }

        // Verify Tap's hashstring. Fails closed: no gateway or no secret means nothing can be verified.
        $gateway = $session->tenant->paymentGateways()
            ->where('gateway_type', 'tap')
            ->where('is_enabled', true)
            ->first();

        $secret = (string) ($gateway?->getServerConfig()['secret_key'] ?? '');

        if ($secret === '') {
            Log::warning('Tap callback: no secret configured, rejected', ['session_uuid' => $sessionUuid, 'tenant_id' => $session->tenant_id]);

            return response()->json(['ok' => false, 'error' => 'Webhook not configured'], 401);
        }

        if (! $this->webhookVerifier->verifyTapSignature($request, $secret)) {
            Log::warning('Tap callback: invalid signature', ['session_uuid' => $sessionUuid]);

            return response()->json(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        // This charge's transaction: by charge id, or a wallet attempt whose charge answer never came,
        // still held under our reference (Tap echoes it as reference.transaction).
        $reference = $payload['reference']['transaction'] ?? null;
        $sessionTransactions = PaymentTransaction::where('checkout_session_id', $session->id)->where('psp_type', 'tap');

        $transaction = (clone $sessionTransactions)->where('psp_transaction_id', (string) ($payload['id'] ?? ''))->first();

        // reference.transaction is not in the hashstring: only link a charge no transaction holds yet.
        if (! $transaction && is_string($reference) && str_starts_with($reference, TapService::WALLET_REFERENCE_PREFIX)
            && ! PaymentTransaction::where('psp_type', 'tap')->where('psp_transaction_id', (string) ($payload['id'] ?? ''))->exists()) {
            $transaction = (clone $sessionTransactions)->where('psp_transaction_id', $reference)->first();
            $transaction?->forceFill(['psp_transaction_id' => (string) ($payload['id'] ?? '')]);
        }

        if (! $transaction) {
            Log::warning('Tap callback: transaction not found', ['session_uuid' => $sessionUuid]);

            return response()->json(['ok' => false, 'error' => 'Transaction not found'], 404);
        }

        // A genuine charge, but it must be this session's: same charge id. One linked by our reference
        // (not in the hashstring) must also have the session's amount and currency.
        if (! $this->chargeIdMatches($payload, $transaction) || ($transaction->isDirty('psp_transaction_id') && ! $this->chargeAmountMatches($payload, $session))) {
            Log::warning('Tap callback: charge does not match the session', ['session_uuid' => $sessionUuid, 'charge_id' => $payload['id']]);

            return response()->json(['ok' => false, 'error' => 'Charge does not match the session'], 400);
        }

        if ($transaction->isDirty('psp_transaction_id')) {
            $transaction->psp_session_data = array_diff_key($transaction->psp_session_data ?? [], ['outcome_unknown' => true]);
            $transaction->save();
        }

        // Idempotent: skip if already terminal
        if ($transaction->isTerminal()) {
            return response()->json(['ok' => true]);
        }

        $chargeId = $payload['id'];
        $status = strtolower($payload['status'] ?? '');

        $isWallet = isset($transaction->psp_session_data['wallet']);

        // Update transaction with callback data
        $transaction->update([
            'psp_session_data' => array_replace_recursive($transaction->psp_session_data ?? [], TapService::chargeData($payload)),
        ]);

        if (in_array($status, ['authorized', 'approved', 'captured', 'paid'])) {
            $paid = PspPaymentStatus::fromDecimal(in_array($status, ['authorized', 'approved']) ? 'authorized' : 'captured', $payload['amount'] ?? null, $payload['currency'] ?? null);

            if (! $this->sessionService->paidAmountMatches($session, $transaction, $paid, 'Tap callback')) {
                return response()->json(['ok' => true]);
            }

            if (in_array($status, ['authorized', 'approved'])) {
                $transaction->update([
                    'status' => PaymentTransaction::STATUS_AUTHORIZED,
                    'authorized_at' => now(),
                ]);
                $this->sessionService->authorizeFromPsp($session, $transaction, 'Tap callback');
            } else {
                $transaction->update([
                    'status' => PaymentTransaction::STATUS_CAPTURED,
                    'captured_at' => now(),
                ]);
                $this->sessionService->captureFromPsp($session, $transaction, 'Tap');
            }
        } elseif (in_array($status, ['failed', 'cancelled', 'declined', 'voided']) || ($isWallet && in_array($status, ['abandoned', 'timedout', 'restricted', 'void']))) {
            $transaction->update([
                'status' => PaymentTransaction::STATUS_FAILED,
                'failure_reason' => "Tap status: {$status}",
            ]);

            // A wallet attempt declined or abandoned at 3-D Secure: the shopper can pay again in this
            // checkout; checkout:expire-sessions expires it if nobody does.
            if ($isWallet) {
                Log::info('Tap callback: wallet attempt failed, session left open', ['session_uuid' => $sessionUuid, 'transaction_id' => $transaction->id, 'status' => $status]);
            } else {
                $this->sessionService->failFromPsp($session, $transaction, "Tap payment {$status}");
            }
        }

        return response()->json(['ok' => true]);
    }

    #[OA\Post(
        path: '/v1/payments/tap/verify/{charge_id}',
        tags: ['Payment'],
        summary: 'Verify Tap payment status',
        security: [['AppKey' => []]]
    )]
    #[OA\Response(response: 200, description: 'Payment status verified')]
    #[OA\Response(response: 404, description: 'Transaction not found')]
    #[OA\Response(response: 409, description: 'Error "payment_pending" (retry_after, waiting_for "provider"; contracts/checkout/v1/payment_pending): Tap reports the charge paid without an amount to check; try again later. Error "payment_review": Tap reports a paid amount or currency other than the session total; the session is flagged for staff and gets no order. Final: do not retry or charge again.')]
    public function verify(Request $request, string $chargeId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $transaction = PaymentTransaction::where('tenant_id', $tenant->id)
            ->where('psp_type', 'tap')
            ->where('psp_transaction_id', $chargeId)
            ->first();

        if (! $transaction) {
            return response()->json(['ok' => false, 'error' => 'Transaction not found'], 404);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'tap')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return response()->json(['ok' => false, 'error' => 'Gateway not configured'], 400);
        }

        try {
            $paid = $this->tapService->verifyPayment($chargeId, $gateway);
            $status = $paid->status;
            $session = $transaction->checkoutSession;

            if ($session && $paid->isPaid() && $transaction->status !== $status && ! $this->sessionService->paidAmountMatches($session, $transaction, $paid, 'Tap verify')) {
                return response()->json([
                    'ok' => false,
                    'error' => 'payment_review',
                    'message' => 'Your payment is being checked by the store. The store will contact you about your order.',
                ], 409);
            }

            // Update transaction status if changed
            if ($transaction->status !== $status) {
                $updateData = ['status' => $status];

                if ($status === PaymentTransaction::STATUS_AUTHORIZED) {
                    $updateData['authorized_at'] = now();
                } elseif ($status === PaymentTransaction::STATUS_CAPTURED) {
                    $updateData['captured_at'] = now();
                } elseif ($status === PaymentTransaction::STATUS_FAILED) {
                    $updateData['failure_reason'] = 'Verification: payment failed';
                }

                $transaction->update($updateData);

                // Update session status if needed
                if ($session) {
                    if ($status === PaymentTransaction::STATUS_AUTHORIZED) {
                        $this->sessionService->authorizeFromPsp($session, $transaction, 'Tap verify');
                    } elseif ($status === PaymentTransaction::STATUS_CAPTURED) {
                        $this->sessionService->captureFromPsp($session, $transaction, 'Tap');
                    } elseif ($status === PaymentTransaction::STATUS_FAILED) {
                        $this->sessionService->failFromPsp($session, $transaction, 'Verification: payment failed');
                    }
                }
            }

            return response()->json([
                'ok' => true,
                'status' => $status,
                'charge_id' => $chargeId,
            ]);
        } catch (PaymentUnverifiedException $e) {
            Log::warning('Tap verification: paid without an amount to check', ['charge_id' => $chargeId, 'error' => $e->getMessage()]);

            return response()->json([
                'ok' => false,
                'error' => 'payment_pending',
                'message' => 'The payment is still being confirmed. Try again shortly.',
                'retry_after' => 5,
                'waiting_for' => CheckoutSessionController::WAITING_FOR_PROVIDER,
            ], 409, ['Retry-After' => 5]);
        } catch (PspApiException $e) {
            Log::error('Tap verification failed', [
                'charge_id' => $chargeId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Verification failed',
            ], 502);
        }
    }

    private function chargeIdMatches(array $charge, PaymentTransaction $transaction): bool
    {
        return filled($transaction->psp_transaction_id)
            && hash_equals((string) $transaction->psp_transaction_id, (string) ($charge['id'] ?? ''));
    }

    private function chargeAmountMatches(array $charge, CheckoutSession $session): bool
    {
        $currency = strtoupper((string) ($charge['currency'] ?? ''));
        $decimals = CurrencyExponent::for($currency);

        return $currency === strtoupper((string) $session->currency)
            && number_format((float) ($charge['amount'] ?? 0), $decimals, '.', '') === number_format((float) $session->amount, $decimals, '.', '');
    }
}
