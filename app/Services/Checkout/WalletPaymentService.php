<?php

namespace App\Services\Checkout;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ChargeOutcomeUnknownException;
use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\PaymentUnverifiedException;
use App\Exceptions\PspApiException;
use App\Exceptions\WalletPaymentException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\TapService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Apple Pay / Google Pay (card 3.9): the app sends the wallet token, the server charges the
 * session amount with the PSP and records the PaymentTransaction that record-payment would.
 * The app then calls confirm as for a card payment. One payment per session: a repeat call
 * returns the payment already on the session instead of charging again.
 */
class WalletPaymentService
{
    /** Longer than the PSP calls (two 30 s requests for Tap). */
    public const LOCK_SECONDS = 120;

    public const UNKNOWN_OUTCOME_GRACE_SECONDS = ChargeOutcomeUnknownException::IN_FLIGHT_SECONDS;

    /** No new charge this close to the session's expiry: an unclear one could not be settled before the expiry job runs. */
    public const EXPIRY_MARGIN_SECONDS = 120;

    private const PAID_STATES = [
        CheckoutSession::STATUS_AWAITING_CONFIRMATION,
        CheckoutSession::STATUS_AUTHORIZED,
        CheckoutSession::STATUS_CAPTURED,
        CheckoutSession::STATUS_ORDER_CREATED,
    ];

    public function __construct(
        private CheckoutSessionService $sessionService,
        private TapService $tapService,
        private AmazonPaymentService $apsService,
    ) {}

    /**
     * @param  array  $token  Apple Pay {paymentData, paymentMethod?, transactionIdentifier?} or the decoded Google Pay token
     * @return array{transaction: PaymentTransaction, redirect_url: ?string}
     *
     * @throws WalletPaymentException
     */
    public function pay(CheckoutSession $session, PaymentGateway $gateway, string $wallet, array $token, ?string $customerIp = null): array
    {
        $lock = Cache::lock("checkout:wallet-pay:{$session->tenant_id}:{$session->id}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw WalletPaymentException::inProgress();
        }

        try {
            $session->refresh();

            $existing = $this->existingPayment($session);
            if ($existing) {
                return ['transaction' => $existing, 'redirect_url' => $existing->psp_session_data['redirect_url'] ?? null];
            }

            if ($session->expires_at?->lt(now()->addSeconds(self::EXPIRY_MARGIN_SECONDS))) {
                throw WalletPaymentException::sessionExpiring();
            }

            return $this->charge($session, $gateway, $wallet, $token, $customerIp);
        } finally {
            $lock->release();
        }
    }

    /**
     * The payment already on the session, if it is paid or a wallet payment still in progress.
     *
     * @throws WalletPaymentException when the session can't take a payment
     */
    private function existingPayment(CheckoutSession $session): ?PaymentTransaction
    {
        $latest = $session->paymentTransactions()->latest('id')->first();

        if (in_array($session->status, self::PAID_STATES, true)) {
            return $session->paymentTransactions()
                ->whereIn('status', [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_CAPTURED])
                ->latest('id')
                ->first() ?? $latest ?? throw WalletPaymentException::notPayable($session->status);
        }

        if (! in_array($session->status, [CheckoutSession::STATUS_PENDING, CheckoutSession::STATUS_PAYMENT_INITIATED], true)) {
            throw WalletPaymentException::notPayable($session->status);
        }

        // An earlier attempt may have charged the shopper: settle it with the PSP first.
        foreach ($session->paymentTransactions()->where('status', PaymentTransaction::STATUS_PENDING)->get() as $attempt) {
            if (! empty($attempt->psp_session_data['outcome_unknown'])) {
                $settled = $this->settleUnknownAttempt($session, $attempt);

                if ($settled) {
                    return $settled;
                }
            }
        }

        $latest = $session->paymentTransactions()->latest('id')->first();

        if ($session->expires_at?->isPast()) {
            throw WalletPaymentException::notPayable(CheckoutSession::STATUS_EXPIRED);
        }

        if (! $latest || $latest->status === PaymentTransaction::STATUS_FAILED) {
            return null;
        }

        // A wallet payment waiting for 3-D Secure: asked again, so an abandoned or failed one can
        // be retried. Another method's payment in flight (e.g. a recorded card payment): never
        // charge the shopper twice.
        if (isset($latest->psp_session_data['wallet'])) {
            return $this->recheckPendingAttempt($session, $latest);
        }

        throw WalletPaymentException::otherPaymentPending();
    }

    /**
     * Ask the PSP what became of an attempt whose charge answer never came. Paid or still in
     * progress there: that is the session's payment. Unknown to the PSP (once the charge request
     * can no longer be in flight) or declined: failed, so a new charge may go ahead.
     *
     * @throws WalletPaymentException when the PSP can't tell yet
     */
    private function settleUnknownAttempt(CheckoutSession $session, PaymentTransaction $attempt): ?PaymentTransaction
    {
        $reference = $attempt->psp_session_data['wallet_reference'];
        [$gatewayType, $gateway] = $this->attemptGateway($session, $attempt);

        try {
            $found = match ($gatewayType) {
                PaymentGatewayType::TAP => $this->tapService->findWalletCharge($reference, $gateway, $attempt->created_at),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => $this->apsService->findWalletCharge($reference, $gateway, $session->currency),
                default => throw new PspApiException((string) $attempt->psp_type, 'No wallet lookup for this PSP'),
            };
        } catch (PspApiException $e) {
            Log::warning('wallet-pay: earlier attempt could not be settled', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'reference' => $reference,
                'transient' => $e->isTransient(),
                'error' => $e->getMessage(),
            ]);

            throw $e->isTransient() ? WalletPaymentException::unavailable() : WalletPaymentException::pspError();
        }

        if ($found === null) {
            $waited = (int) $attempt->created_at->diffInSeconds(now(), true);

            // The charge request may still be in flight at the PSP: never charge again until it can't be.
            if ($waited < self::UNKNOWN_OUTCOME_GRACE_SECONDS) {
                throw WalletPaymentException::unavailable(self::UNKNOWN_OUTCOME_GRACE_SECONDS - $waited);
            }

            Log::info('wallet-pay: earlier attempt unknown to the PSP, charging again', ['session_uuid' => $session->session_uuid, 'reference' => $reference]);
            $attempt->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Wallet charge: not found at the PSP after an unclear answer']);

            return null;
        }

        $data = $attempt->psp_session_data;
        unset($data['outcome_unknown']);

        $attempt->update([
            'psp_transaction_id' => $found['psp_transaction_id'],
            'psp_session_data' => [...$data, 'psp_status' => $found['psp_status'], 'redirect_url' => $found['redirect_url']],
        ]);

        Log::info('wallet-pay: earlier attempt settled', ['session_uuid' => $session->session_uuid, 'reference' => $reference, 'status' => $found['status']]);

        if ($found['status'] === 'failed') {
            $attempt->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Declined by PSP ({$found['psp_status']})"]);

            return null;
        }

        if ($this->sessionService->paidAmountMatches($session, $attempt, $found['paid'], 'wallet-pay')) {
            $this->recordPaid($session, $attempt, $found['status']);
        }

        return $attempt->fresh();
    }

    /**
     * A wallet attempt with a charge at the PSP that is still pending (3-D Secure): its status now.
     * Still pending: that attempt again. Failed or abandoned: failed, so a new charge may go ahead.
     *
     * @throws WalletPaymentException when the PSP can't tell
     */
    private function recheckPendingAttempt(CheckoutSession $session, PaymentTransaction $attempt): ?PaymentTransaction
    {
        [$gatewayType, $gateway] = $this->attemptGateway($session, $attempt);

        try {
            $paid = match ($gatewayType) {
                PaymentGatewayType::TAP => $this->tapService->verifyPayment($attempt->psp_transaction_id, $gateway),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => $this->apsService->verifyPayment($attempt->psp_transaction_id, $gateway, $session),
                default => throw new PspApiException((string) $attempt->psp_type, 'No wallet lookup for this PSP'),
            };
        } catch (PspApiException $e) {
            Log::warning('wallet-pay: pending attempt could not be checked', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'transaction_id' => $attempt->id,
                'transient' => $e->isTransient(),
                'error' => $e->getMessage(),
            ]);

            // Paid without an amount to check: asked again, never charged again.
            throw $e->isTransient() || $e instanceof PaymentUnverifiedException ? WalletPaymentException::unavailable() : WalletPaymentException::pspError();
        }

        $status = $paid->status;

        if ($status === 'pending') {
            return $attempt;
        }

        Log::info('wallet-pay: pending attempt checked', ['session_uuid' => $session->session_uuid, 'transaction_id' => $attempt->id, 'status' => $status]);

        if ($status === 'failed') {
            $attempt->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Wallet charge: 3-D Secure failed or abandoned']);

            return null;
        }

        // Another amount than the session's: flagged for staff; confirm answers payment_review.
        if ($this->sessionService->paidAmountMatches($session, $attempt, $paid, 'wallet-pay')) {
            $this->recordPaid($session, $attempt, $status);
        }

        return $attempt->fresh();
    }

    /**
     * The client's gateway an earlier attempt was charged through (even if switched off since).
     *
     * @return array{0: PaymentGatewayType, 1: PaymentGateway}
     */
    private function attemptGateway(CheckoutSession $session, PaymentTransaction $attempt): array
    {
        $gatewayType = PaymentGatewayType::fromCheckoutPspType($attempt->psp_type);
        $gateway = $gatewayType
            ? PaymentGateway::where('tenant_id', $session->tenant_id)->where('gateway_type', $gatewayType->value)->first()
            : null;

        if (! $gateway) {
            Log::error('wallet-pay: earlier attempt\'s gateway is gone, cannot check it', ['session_uuid' => $session->session_uuid, 'transaction_id' => $attempt->id]);

            throw WalletPaymentException::pspError();
        }

        return [$gatewayType, $gateway];
    }

    /**
     * @return array{transaction: PaymentTransaction, redirect_url: ?string}
     */
    private function charge(CheckoutSession $session, PaymentGateway $gateway, string $wallet, array $token, ?string $customerIp): array
    {
        $gatewayType = PaymentGatewayType::from($gateway->gateway_type);
        $pspType = $gatewayType->checkoutPspType();
        // Unique per attempt: APS refuses a merchant reference it has seen before.
        $reference = TapService::WALLET_REFERENCE_PREFIX.str_replace('-', '', (string) Str::uuid());

        $transaction = PaymentTransaction::create([
            'tenant_id' => $session->tenant_id,
            'checkout_session_id' => $session->id,
            'psp_type' => $pspType,
            'psp_transaction_id' => $reference,
            'psp_session_data' => ['wallet' => $wallet, 'wallet_reference' => $reference],
            'status' => PaymentTransaction::STATUS_PENDING,
            'amount' => $session->amount,
            'currency' => $session->currency,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        if ($session->isInState(CheckoutSession::STATUS_PENDING)) {
            $this->sessionService->transition($session, CheckoutSession::STATUS_PAYMENT_INITIATED);
        }
        $session->update(['psp_type' => $pspType]);
        $session->refresh();

        try {
            $result = match ($gatewayType) {
                PaymentGatewayType::TAP => $this->tapService->chargeWallet($session, $gateway, $wallet, $token, $reference, $customerIp),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => $this->apsService->chargeApplePay($session, $gateway, $token, $reference, $customerIp),
            };
        } catch (ChargeOutcomeUnknownException $e) {
            // Sent, but no clear answer: the shopper may have been charged. Kept pending under the
            // reference; the next wallet-pay (or confirm) looks it up before anything is charged again.
            Log::warning('wallet-pay: charge outcome unknown', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $pspType,
                'wallet' => $wallet,
                'reference' => $reference,
                'psp_http_status' => $e->getCode(),
                'error' => $e->getMessage(),
            ]);

            $transaction->update(['psp_session_data' => [...$transaction->psp_session_data, 'outcome_unknown' => true]]);

            throw WalletPaymentException::unavailable();
        } catch (PspApiException $e) {
            $error = match (true) {
                $e->isTransient() => WalletPaymentException::unavailable(),
                in_array($e->getCode(), [400, 402, 404, 422], true) => WalletPaymentException::declined(),
                default => WalletPaymentException::pspError(),
            };

            // Nothing was charged (refused, or the PSP was unreachable before the charge request).
            Log::warning('wallet-pay: charge not completed', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $pspType,
                'wallet' => $wallet,
                'reference' => $reference,
                'psp_http_status' => $e->getCode(),
                'outcome' => $error->error,
                'error' => $e->getMessage(),
            ]);

            $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Wallet charge: {$error->error}"]);

            throw $error;
        } catch (\Throwable $e) {
            $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Wallet charge: unexpected error']);

            throw $e;
        }

        $transaction->update([
            'psp_transaction_id' => $result['psp_transaction_id'],
            'psp_session_data' => [
                ...$transaction->psp_session_data,
                'psp_status' => $result['psp_status'],
                'redirect_url' => $result['redirect_url'],
            ],
        ]);

        if ($result['status'] === 'failed') {
            // Declined: the session stays open so the shopper can pick another card or method.
            $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Declined by PSP ({$result['psp_status']})"]);

            throw WalletPaymentException::declined();
        }

        // Another amount than the session's: flagged for staff; confirm answers payment_review.
        if ($this->sessionService->paidAmountMatches($session, $transaction, $result['paid'], 'wallet-pay')) {
            $this->recordPaid($session, $transaction, $result['status']);
        }

        return ['transaction' => $transaction->fresh(), 'redirect_url' => $result['redirect_url']];
    }

    /**
     * Like record-payment. Card 3.6 has CheckoutSessionService::recordPaid() and
     * paidOnClosedSession() for this; use them once it is merged.
     */
    private function recordPaid(CheckoutSession $session, PaymentTransaction $transaction, string $status): void
    {
        if ($status === 'pending') {
            return;
        }

        try {
            if ($status === 'authorized') {
                $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
                $this->sessionService->transition($session, CheckoutSession::STATUS_AUTHORIZED);

                return;
            }

            $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
            $this->sessionService->transition($session, CheckoutSession::STATUS_AUTHORIZED);
            $this->sessionService->transition($session->fresh(), CheckoutSession::STATUS_CAPTURED);
        } catch (InvalidStateTransitionException $e) {
            Log::error('wallet-pay: paid, but the session moved on', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
