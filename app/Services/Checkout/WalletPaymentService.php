<?php

namespace App\Services\Checkout;

use App\Enums\PaymentGatewayType;
use App\Exceptions\ChargeOutcomeUnknownException;
use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Exceptions\PaymentUnverifiedException;
use App\Exceptions\PspApiException;
use App\Exceptions\WalletPaymentException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\PspPaymentStatus;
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
        private OpenPayments $openPayments,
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
            // Card 10.8: an abandoned PayPal order on the session is given up; an approved one is settled.
            $this->openPayments->releaseAbandoned($session, (string) PaymentGatewayType::tryFrom($gateway->gateway_type)?->checkoutPspType());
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
            $paid = $session->paymentTransactions()
                ->whereIn('status', [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_CAPTURED])
                ->latest('id')
                ->first() ?? $latest;

            // Card 10.8: paid another way (e.g. a PayPal order captured just now): not this wallet's answer.
            if (! $paid || ! isset($paid->psp_session_data['wallet'])) {
                throw WalletPaymentException::notPayable($session->status);
            }

            return $paid;
        }

        if (! in_array($session->status, [CheckoutSession::STATUS_PENDING, CheckoutSession::STATUS_PAYMENT_INITIATED], true)) {
            throw WalletPaymentException::notPayable($session->status);
        }

        // An earlier attempt may have charged the shopper: settle it with the PSP first.
        foreach ($session->paymentTransactions()->where('status', PaymentTransaction::STATUS_PENDING)->get() as $attempt) {
            if (! empty($attempt->psp_session_data['outcome_unknown'])) {
                $settled = $this->settleBeforeCharging($session, $attempt);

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
     * The next wallet-pay settles an attempt whose charge answer never came before charging again.
     *
     * @throws WalletPaymentException when the PSP can't tell yet
     */
    private function settleBeforeCharging(CheckoutSession $session, PaymentTransaction $attempt): ?PaymentTransaction
    {
        try {
            $paid = $this->settleUnknownAttempt($session, $attempt);
        } catch (PspApiException $e) {
            Log::warning('wallet-pay: earlier attempt could not be settled', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'reference' => $attempt->psp_session_data['wallet_reference'] ?? null,
                'transient' => $e->isTransient(),
                'error' => $e->getMessage(),
            ]);

            throw $e->isTransient() ? WalletPaymentException::unavailable() : WalletPaymentException::pspError();
        }

        // The charge request may still be in flight at the PSP: never charge again until it can't be.
        if ($paid === null) {
            throw WalletPaymentException::unavailable(self::UNKNOWN_OUTCOME_GRACE_SECONDS - (int) $attempt->created_at->diffInSeconds(now(), true));
        }

        if ($paid->status === 'failed') {
            return null;
        }

        $this->record($session, $attempt, $paid);

        return $attempt->fresh();
    }

    /**
     * Ask the PSP what became of an attempt whose charge answer never came, by our reference, and
     * keep the charge found on the attempt. Shared with checkout:expire-sessions. Declined, or
     * unknown to the PSP once the charge request can no longer be in flight: the attempt fails.
     *
     * @return PspPaymentStatus|null null while the PSP has no such charge but the request may still be in flight
     *
     * @throws PspApiException when the PSP can't be asked or its answer is not conclusive
     */
    public function settleUnknownAttempt(CheckoutSession $session, PaymentTransaction $attempt): ?PspPaymentStatus
    {
        $reference = $attempt->psp_session_data['wallet_reference'];
        [$gatewayType, $gateway] = $this->attemptGateway($session, $attempt);

        $found = match ($gatewayType) {
            PaymentGatewayType::TAP => $this->tapService->findWalletCharge($reference, $gateway, $attempt->created_at),
            PaymentGatewayType::AMAZON_PAYMENT_SERVICES => $this->apsService->findWalletCharge($reference, $gateway, $session->currency),
            default => throw new PspApiException((string) $attempt->psp_type, 'No wallet lookup for this PSP'),
        };

        if ($found === null) {
            if ((int) $attempt->created_at->diffInSeconds(now(), true) < self::UNKNOWN_OUTCOME_GRACE_SECONDS) {
                return null;
            }

            Log::info('wallet: earlier attempt unknown to the PSP, failed', ['session_uuid' => $session->session_uuid, 'reference' => $reference]);
            $attempt->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Wallet charge: not found at the PSP after an unclear answer']);

            return new PspPaymentStatus('failed');
        }

        $data = $attempt->psp_session_data;
        unset($data['outcome_unknown']);

        $attempt->update([
            'psp_transaction_id' => $found['psp_transaction_id'],
            'psp_session_data' => [...$data, 'psp_status' => $found['psp_status'], 'redirect_url' => $found['redirect_url']],
        ]);

        Log::info('wallet: earlier attempt settled', ['session_uuid' => $session->session_uuid, 'reference' => $reference, 'status' => $found['status']]);

        if ($found['status'] === 'failed') {
            $attempt->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Declined by PSP ({$found['psp_status']})"]);
        }

        return $found['paid'];
    }

    /**
     * A wallet attempt with a charge at the PSP that is still pending (3-D Secure): its status now.
     * Still pending: that attempt again. Failed or abandoned: failed, so a new charge may go ahead.
     *
     * @throws WalletPaymentException when the PSP can't tell
     */
    private function recheckPendingAttempt(CheckoutSession $session, PaymentTransaction $attempt): ?PaymentTransaction
    {
        try {
            [$gatewayType, $gateway] = $this->attemptGateway($session, $attempt);
            $paid = match ($gatewayType) {
                PaymentGatewayType::TAP => $this->tapService->verifyPayment($attempt->psp_transaction_id, $gateway),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => $this->apsService->verifyPayment($attempt->psp_transaction_id, $gateway, $session, applePay: true),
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

        $this->record($session, $attempt, $paid);

        return $attempt->fresh();
    }

    /**
     * The client's gateway an earlier attempt was charged through (even if switched off since).
     *
     * @return array{0: PaymentGatewayType, 1: PaymentGateway}
     *
     * @throws PspApiException
     */
    private function attemptGateway(CheckoutSession $session, PaymentTransaction $attempt): array
    {
        $gatewayType = PaymentGatewayType::fromCheckoutPspType($attempt->psp_type);
        $gateway = $gatewayType
            ? PaymentGateway::where('tenant_id', $session->tenant_id)->where('gateway_type', $gatewayType->value)->first()
            : null;

        if (! $gateway) {
            Log::error('wallet: earlier attempt\'s gateway is gone, cannot check it', ['session_uuid' => $session->session_uuid, 'transaction_id' => $attempt->id]);

            throw new PspApiException((string) $attempt->psp_type, 'Gateway gone');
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
            // Unknown until the PSP answers clearly: whatever happens meanwhile, the attempt is looked up before any new charge.
            'psp_session_data' => ['wallet' => $wallet, 'wallet_reference' => $reference, 'outcome_unknown' => true],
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

            $transaction->update([
                'status' => PaymentTransaction::STATUS_FAILED,
                'failure_reason' => "Wallet charge: {$error->error}",
                'psp_session_data' => $this->withoutUnknown($transaction),
            ]);

            throw $error;
        } catch (\Throwable $e) {
            // The charge may have gone through: kept pending, looked up like an unclear answer.
            report($e);
            Log::error('wallet-pay: unexpected error during the charge, attempt kept pending', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'psp_type' => $pspType,
                'reference' => $reference,
                'exception' => $e::class,
            ]);

            throw WalletPaymentException::unavailable();
        }

        $transaction->update([
            'psp_transaction_id' => $result['psp_transaction_id'],
            'psp_session_data' => [
                ...$this->withoutUnknown($transaction),
                'psp_status' => $result['psp_status'],
                'redirect_url' => $result['redirect_url'],
            ],
        ]);

        if ($result['status'] === 'failed') {
            // Declined: the session stays open so the shopper can pick another card or method.
            $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Declined by PSP ({$result['psp_status']})"]);

            throw WalletPaymentException::declined();
        }

        $this->record($session, $transaction, $result['paid']);

        return ['transaction' => $transaction->fresh(), 'redirect_url' => $result['redirect_url']];
    }

    private function withoutUnknown(PaymentTransaction $transaction): array
    {
        return array_diff_key($transaction->psp_session_data ?? [], ['outcome_unknown' => true]);
    }

    /**
     * Like record-payment. Another amount than the session's: flagged for staff (confirm answers
     * payment_review). Paid on a session closed meanwhile: its order is placed or staff alerted.
     */
    private function record(CheckoutSession $session, PaymentTransaction $transaction, PspPaymentStatus $paid): void
    {
        if (! $paid->isPaid()) {
            return;
        }

        try {
            $this->sessionService->recordPaid($session->fresh(), $transaction, $paid, 'wallet-pay');
        } catch (PaymentAmountMismatchException) {
            // Flagged and staff alerted by recordPaid().
        } catch (InvalidStateTransitionException $e) {
            Log::warning('wallet-pay: paid, but the session moved on', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);

            $this->sessionService->paidOnClosedSession($session, $transaction, 'wallet-pay');
        }
    }
}
