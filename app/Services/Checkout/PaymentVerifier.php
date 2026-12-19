<?php

namespace App\Services\Checkout;

use App\Exceptions\PaymentUnverifiedException;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\PayPalService;
use App\Services\Payment\PspPaymentStatus;
use App\Services\Payment\StripeService;
use App\Services\Payment\TabbyService;
use App\Services\Payment\TamaraService;
use App\Services\Payment\TapService;
use App\Services\StaffAlerts;
use Illuminate\Support\Facades\Log;

/**
 * Asks the session's PSP for the payment status (the per-PSP tables live in each service).
 * Shared by record-payment, confirm and checkout:expire-sessions.
 */
class PaymentVerifier
{
    /** The PSP could not be reached or failed on its side: ask again later. */
    public const UNAVAILABLE = 'unavailable';

    /** The PSP does not know the payment: not paid. */
    public const DECLINED = 'declined';

    /** Reported paid, but not provably this session's payment (no amount, another APS reference): ask again. */
    public const UNCLEAR = 'unclear';

    /** Our setup is broken or the PSP's answer needs staff: not a shopper decline. */
    public const PSP_ERROR = 'psp_error';

    /** Server config each PSP's verify call needs. */
    private const VERIFY_CONFIG_KEYS = [
        'tabby' => ['secret_key'],
        'tamara' => ['api_token'],
        'tap' => ['secret_key'],
        'aps' => ['merchant_identifier', 'access_code', 'sha_request_phrase'],
        'stripe' => ['secret_key'],
        'paypal' => ['client_id', 'client_secret'],
    ];

    public function __construct(
        private TabbyService $tabbyService,
        private TamaraService $tamaraService,
        private TapService $tapService,
        private AmazonPaymentService $apsService,
        private StripeService $stripeService,
        private PayPalService $payPalService,
        private StaffAlerts $alerts,
    ) {}

    /**
     * @return PspPaymentStatus status authorized|captured|failed|pending, with the amount the PSP reports
     *
     * @throws \Throwable classify it with outcome()
     */
    public function verify(CheckoutSession $session, PaymentTransaction $transaction): PspPaymentStatus
    {
        // The transaction's own PSP: record-payment can add another PSP and overwrite the session's.
        // The APS endpoints store the gateway type, record-payment the short name.
        $pspType = $transaction->psp_type ?? $session->psp_type;
        $psp = $pspType === 'amazon_payment_services' ? 'aps' : $pspType;
        $gatewayType = $psp === 'aps' ? 'amazon_payment_services' : $psp;

        $gateway = $session->tenant->paymentGateways()
            ->where('gateway_type', $gatewayType)
            ->where('is_enabled', true)
            ->first();

        Log::info('verifyWithPsp: gateway lookup', [
            'session_uuid' => $session->session_uuid,
            'psp_type' => $pspType,
            'gateway_type' => $gatewayType,
            'gateway_found' => (bool) $gateway,
        ]);

        if (! $gateway) {
            Log::error('verifyWithPsp: no enabled gateway', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $pspType,
                'gateway_type' => $gatewayType,
            ]);

            throw new PspApiException((string) $gatewayType, 'No enabled gateway');
        }

        $config = $gateway->getServerConfig();
        $missing = array_values(array_filter(self::VERIFY_CONFIG_KEYS[$psp] ?? [], fn (string $key) => blank($config[$key] ?? null)));
        if ($missing) {
            Log::error('verifyWithPsp: gateway config incomplete', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $pspType,
                'missing_fields' => $missing,
            ]);

            throw new PspApiException((string) $gatewayType, 'Gateway config incomplete');
        }

        Log::info('verifyWithPsp: calling PSP verify', [
            'session_uuid' => $session->session_uuid,
            'psp_type' => $pspType,
            'psp_transaction_id' => $transaction->psp_transaction_id,
            'gateway_id' => $gateway->id,
            'is_test_mode' => $gateway->is_test_mode,
        ]);

        try {
            return match ($psp) {
                'tabby' => $this->tabbyService->verifyPayment($transaction->psp_transaction_id, $gateway),
                'tamara' => $this->tamaraService->verifyPayment($transaction->psp_transaction_id, $gateway, $session),
                'tap' => $this->tapService->verifyPayment($transaction->psp_transaction_id, $gateway),
                'aps' => $this->apsService->verifyPayment($transaction->psp_transaction_id, $gateway, $session, isset($transaction->psp_session_data['wallet'])),
                'stripe' => $this->stripeService->verifyPayment($transaction->psp_transaction_id, $gateway, $session),
                'paypal' => $this->payPalService->verifyPayment($transaction->psp_transaction_id, $gateway, $session),
                default => new PspPaymentStatus('failed'),
            };
        } catch (PspApiException $e) {
            if ($e->credentialsRejected()) {
                $this->alerts->pspCredentialsRejected($session->tenant_id, $gateway->id, $gatewayType, $session->tenant->name);
            }

            throw $e;
        }
    }

    /**
     * What a verify() exception means for the payment: UNAVAILABLE, UNCLEAR, DECLINED or PSP_ERROR.
     */
    public function outcome(\Throwable $e): string
    {
        if ($e instanceof PaymentUnverifiedException) {
            return self::UNCLEAR;
        }

        if (! $e instanceof PspApiException || $e->isTransient()) {
            return self::UNAVAILABLE;
        }

        return $e->getCode() === 404 ? self::DECLINED : self::PSP_ERROR;
    }
}
