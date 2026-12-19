<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Exceptions\PspApiException;
use App\Http\Controllers\Controller;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Checkout\OpenPayments;
use App\Services\Payment\AmazonPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class AmazonPaymentController extends Controller
{
    public function __construct(
        private AmazonPaymentService $apsService,
        private CheckoutSessionService $sessionService,
        private OpenPayments $openPayments,
    ) {}

    #[OA\Post(
        path: '/v1/payments/aps/sdk-token',
        tags: ['Payment'],
        summary: 'Generate SDK token for APS mobile SDK integration',
        description: 'Generates a signed SDK token that the mobile app uses to initialize the APS payment SDK. The SDK handles card input UI natively and returns a token for completing the payment. Pass the returned merchant_reference to the SDK as the payment\'s merchant reference: the server uses it to ask APS about the payment if the app never confirms. A new reference is returned on every call (APS refuses a reused one). The APS access code stays on the server: the SDK needs only the token.',
        security: [['XAppKey' => []]]
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id', 'device_id'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid', description: 'Checkout session UUID'),
                new OA\Property(property: 'device_id', type: 'string', description: 'Unique device identifier from the mobile app'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'SDK token generated successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean', example: true),
                new OA\Property(property: 'sdk_token', type: 'string', description: 'Token to initialize APS mobile SDK'),
                new OA\Property(property: 'merchant_identifier', type: 'string'),
                new OA\Property(property: 'merchant_reference', type: 'string', example: 'yc_3f2b9c0e8a7d4e1f9b6c5a4d3e2f1a0b', description: 'Merchant reference for this payment attempt; pass it to the APS SDK'),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Session not found')]
    #[OA\Response(response: 409, description: 'Session not in valid state')]
    #[OA\Response(response: 422, description: 'Error "provider_not_available_in_country" with country (card 9.5): the client does not show Amazon Payment Services in the session\'s country; hide it.')]
    #[OA\Response(response: 502, description: 'APS API error')]
    public function sdkToken(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'session_id' => 'required|string',
            'device_id' => 'required|string',
        ]);

        $session = $this->sessionService->findByUuid($tenant, $validated['session_id']);
        if (! $session) {
            return response()->json(['ok' => false, 'error' => 'Session not found'], 404);
        }

        if (! $session->isInState(CheckoutSession::STATUS_PENDING) && ! $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            return response()->json([
                'ok' => false,
                'error' => 'Session is not in valid state for SDK token generation',
                'current_status' => $session->status,
            ], 409);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'amazon_payment_services')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return response()->json([
                'ok' => false,
                'error' => 'Amazon Payment Services not configured for this tenant',
                'fallback_checkout_url' => $session->fallback_url,
            ], 400);
        }

        // Card 9.5: the client must show APS in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getLabel()))->toResponse(), 422);
        }

        // Card 10.8: just before the APS SDK charges, an abandoned PayPal order is given up; an approved one is settled.
        $this->openPayments->releaseAbandoned($session, 'aps');

        if (! $session->isInState(CheckoutSession::STATUS_PENDING) && ! $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
            return response()->json([
                'ok' => false,
                'error' => 'Session is not in valid state for SDK token generation',
                'current_status' => $session->status,
            ], 409);
        }

        // A PayPal order still open (PayPal unreachable or busy, or approved but not captured yet) could still be
        // paid. APS's own earlier sdk-token rows don't block: each attempt gets its own.
        if ($this->openPayments->payPalStillOpen($session)) {
            return response()->json([
                'ok' => false,
                'error' => 'Another payment is already on this session',
                'current_status' => $session->status,
            ], 409);
        }

        try {
            $result = $this->apsService->generateSdkToken($session, $gateway, $validated['device_id']);

            // Recorded now, so checkout:expire-sessions can ask APS about it even if the app never calls record-payment.
            $merchantReference = AmazonPaymentService::newMerchantReference();

            PaymentTransaction::create([
                'tenant_id' => $tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => 'amazon_payment_services',
                'psp_transaction_id' => $merchantReference,
                'psp_session_data' => [AmazonPaymentService::SERVER_REFERENCE => $merchantReference, 'flow' => 'sdk'],
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => $session->amount,
                'currency' => $session->currency,
                'idempotency_key' => Str::uuid()->toString(),
            ]);

            // Transition to payment_initiated if still pending
            if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
                $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
                $session->update(['psp_type' => 'amazon_payment_services']);
            }

            return response()->json([
                'ok' => true,
                'sdk_token' => $result['sdk_token'],
                'merchant_identifier' => $result['merchant_identifier'],
                'merchant_reference' => $merchantReference,
            ]);
        } catch (PspApiException $e) {
            Log::error('APS SDK token generation failed', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Failed to generate SDK token',
                'fallback_checkout_url' => $session->fallback_url,
            ], 502);
        }
    }

    #[OA\Post(
        path: '/v1/payments/aps/verify/{fort_id}',
        tags: ['Payment'],
        summary: 'Verify Amazon Payment Services payment status',
        security: [['XAppKey' => []]]
    )]
    #[OA\Response(response: 200, description: 'Payment status verified')]
    #[OA\Response(response: 404, description: 'Transaction not found')]
    public function verify(Request $request, string $fortId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $transaction = PaymentTransaction::where('tenant_id', $tenant->id)
            ->whereIn('psp_type', ['amazon_payment_services', 'aps'])
            ->where('psp_transaction_id', $fortId)
            ->first();

        if (! $transaction) {
            return response()->json(['ok' => false, 'error' => 'Transaction not found'], 404);
        }

        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', 'amazon_payment_services')
            ->where('is_enabled', true)
            ->first();

        if (! $gateway) {
            return response()->json(['ok' => false, 'error' => 'Gateway not configured'], 400);
        }

        try {
            $paid = $this->apsService->verifyPayment($fortId, $gateway, $transaction->checkoutSession, isset($transaction->psp_session_data['wallet']));

            return response()->json([
                'ok' => true,
                'status' => $paid->status,
                'fort_id' => $fortId,
            ]);
        } catch (PspApiException $e) {
            Log::error('APS verification failed', [
                'fort_id' => $fortId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Verification failed',
            ], 502);
        }
    }
}
