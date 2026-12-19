<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Exceptions\WalletPaymentException;
use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Checkout\WalletPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class WalletPaymentController extends Controller
{
    /** Apple Pay and Google Pay tokens are a few KB; anything far larger is not a token. */
    private const MAX_TOKEN_LENGTH = 20000;

    public function __construct(
        private CheckoutSessionService $sessionService,
        private WalletPaymentService $walletPayments,
    ) {}

    #[OA\Post(
        path: '/v1/checkout/wallet-pay',
        tags: ['Checkout'],
        summary: 'Pay a checkout session with Apple Pay or Google Pay',
        description: 'Charges the session amount (never an amount from the app) with the wallet token through the client\'s PSP and records the payment, like record-payment does for a card. Then call /v1/checkout/confirm. One payment per session: calling again returns the payment already on the session instead of charging twice. Which PSP takes which wallet, with the merchant ids for the wallet sheets, is in /v1/payment-settings payment_methods[].wallets. Contract: contracts/checkout/v1 (requests/wallet_pay, wallet_pay, error).',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['session_id', 'psp_type', 'wallet', 'token'],
            properties: [
                new OA\Property(property: 'session_id', type: 'string', format: 'uuid'),
                new OA\Property(property: 'psp_type', type: 'string', enum: ['tap', 'aps'], description: 'payment_methods[].wallets.<wallet>.psp_type from /v1/payment-settings. Other PSPs answer 422 wallet_not_supported.'),
                new OA\Property(property: 'wallet', type: 'string', enum: ['apple_pay', 'google_pay']),
                new OA\Property(property: 'token', description: 'apple_pay: the PKPaymentToken as an object {paymentData: {version, data, signature, header: {ephemeralPublicKey, publicKeyHash, transactionId}}, paymentMethod?: {displayName, network, type}, transactionIdentifier?}. google_pay: paymentMethodData.tokenizationData.token, the JSON string as Google Pay returns it.', oneOf: [new OA\Schema(type: 'object'), new OA\Schema(type: 'string')]),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Payment recorded: {ok, transaction_id, status (captured|authorized|pending), psp_type, wallet, redirect_url}. captured or authorized: call confirm. pending: open redirect_url (3-D Secure) when set, then call confirm. Calling wallet-pay again while it is pending asks the PSP: still pending returns it, failed or abandoned charges the new token.')]
    #[OA\Response(response: 402, description: 'Error "payment_declined": the PSP declined the card or refused the token. The session stays open: the shopper can try again or pick another method.')]
    #[OA\Response(response: 404, description: 'Error "session_not_found"')]
    #[OA\Response(response: 409, description: 'Error "session_not_payable" (failed or expired session; current_status), "session_expiring" (under 2 minutes left, no new charge; start a new checkout), or "payment_in_progress": another call for this session is charging (retry_after), or another method\'s payment is already on the session.')]
    #[OA\Response(response: 422, description: 'Error "validation_failed" (errors per field), or "wallet_not_supported": this PSP cannot take this wallet or the client has not switched it on, or "provider_not_available_in_country" with country (card 9.5): the client does not show this PSP in the session\'s country; offer another method. "currency_not_supported" is no longer answered (card 9.5).')]
    #[OA\Response(response: 502, description: 'Error "psp_error": the client\'s payment setup is broken or the PSP refused our request. Not a shopper decline.')]
    #[OA\Response(response: 503, description: 'Error "psp_unavailable": the PSP could not be reached or its answer to the charge was unclear. The shopper may have been charged: call wallet-pay again after retry_after seconds (also in Retry-After) with the same session and a fresh token; the server first settles the earlier attempt with the PSP and answers it if it went through, and only charges again once the PSP shows it did not.')]
    public function pay(Request $request): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return $this->error('client_not_found', 'Unknown or missing app key.', 404);
        }

        $pspTypes = array_map(fn (PaymentGatewayType $type) => $type->checkoutPspType(), PaymentGatewayType::cases());

        $validator = Validator::make($request->all(), [
            'session_id' => 'required|string|max:64',
            'psp_type' => 'required|string|in:'.implode(',', $pspTypes),
            'wallet' => 'required|string|in:'.PaymentGatewayType::APPLE_PAY.','.PaymentGatewayType::GOOGLE_PAY,
            'token' => 'required',
        ]);

        $token = $validator->passes() ? $this->walletToken($request->input('wallet'), $request->input('token')) : null;

        if ($validator->passes() && $token === null) {
            $validator->errors()->add('token', 'The token is not a valid '.str_replace('_', ' ', $request->input('wallet')).' token.');
        }

        if ($validator->errors()->isNotEmpty()) {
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

        $wallet = $request->input('wallet');
        $gatewayType = PaymentGatewayType::fromCheckoutPspType($request->input('psp_type'));
        $gateway = $tenant->paymentGateways()
            ->where('gateway_type', $gatewayType->value)
            ->where('is_enabled', true)
            ->first();

        if (! $gateway?->offersWallet($wallet)) {
            Log::info('wallet-pay: wallet not offered', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $tenant->id,
                'psp_type' => $request->input('psp_type'),
                'wallet' => $wallet,
                'gateway_found' => (bool) $gateway,
            ]);

            return $this->error('wallet_not_supported', 'This payment method cannot be used with this wallet.', 422);
        }

        // Card 9.5: the client must show the provider in the session's country.
        if (! $gateway->isShownIn($session->country)) {
            return response()->json((new ProviderNotAvailableInCountryException($session->country, $gatewayType->getLabel()))->toResponse(), 422);
        }

        try {
            $result = $this->walletPayments->pay($session, $gateway, $wallet, $token, $request->ip());
        } catch (WalletPaymentException $e) {
            return response()->json(
                $e->toResponse(),
                $e->status,
                $e->retryAfter ? ['Retry-After' => $e->retryAfter] : [],
            );
        }

        $transaction = $result['transaction'];

        return response()->json([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'status' => $transaction->status,
            'psp_type' => $transaction->psp_type,
            'wallet' => $transaction->psp_session_data['wallet'] ?? null,
            'redirect_url' => $transaction->status === PaymentTransaction::STATUS_PENDING ? $result['redirect_url'] : null,
        ]);
    }

    /**
     * The token as the PSP services take it: Apple Pay's PKPaymentToken, or Google Pay's token
     * decoded. Null when it is not a well-formed token of that wallet. Never logged.
     */
    private function walletToken(string $wallet, mixed $token): ?array
    {
        if ($wallet === PaymentGatewayType::APPLE_PAY) {
            $paymentData = is_array($token) ? ($token['paymentData'] ?? null) : null;
            $header = is_array($paymentData) ? ($paymentData['header'] ?? null) : null;

            if (! is_array($header) || strlen((string) json_encode($token)) > self::MAX_TOKEN_LENGTH) {
                return null;
            }

            foreach ([$paymentData['data'] ?? null, $paymentData['signature'] ?? null, $paymentData['version'] ?? null,
                $header['ephemeralPublicKey'] ?? null, $header['publicKeyHash'] ?? null, $header['transactionId'] ?? null] as $value) {
                if (! is_string($value) || $value === '') {
                    return null;
                }
            }

            if (isset($token['paymentMethod']) && ! is_array($token['paymentMethod'])) {
                return null;
            }

            return $token;
        }

        if (! is_string($token) || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return null;
        }

        $decoded = json_decode($token, true);

        foreach (['signature', 'protocolVersion', 'signedMessage'] as $key) {
            if (! is_array($decoded) || ! is_string($decoded[$key] ?? null) || $decoded[$key] === '') {
                return null;
            }
        }

        return $decoded;
    }

    private function error(string $error, string $message, int $status): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => $error, 'message' => $message], $status);
    }
}
