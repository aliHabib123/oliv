<?php

namespace App\Services\Checkout;

use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\OrderPlacementInProgressException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Cart\CartService;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\PspPaymentStatus;
use App\Services\StaffAlerts;
use Illuminate\Support\Facades\Log;

/**
 * Card 3.6: before checkout:expire-sessions expires a stale session it asks the PSP whether the
 * shopper paid, so no shopper is charged without an order. Paid → the order is placed as confirm
 * would; declined → expired; unreachable or unclear → kept open and asked again on later runs,
 * then flagged for staff. Paid sessions nobody confirmed get their order too.
 */
class CheckoutReconciler
{
    /** Runs every 5 minutes, so about an hour past expiry before a session goes to staff. */
    public const MAX_ATTEMPTS = 12;

    public const ORDER_CREATED = 'order_created';

    public const EXPIRED = 'expired';

    public const PENDING = 'pending';

    public const RETRYING = 'retrying';

    public const FLAGGED = 'flagged';

    public const IN_PROGRESS = 'in_progress';

    /** A closed session the PSP reports paid was reopened; its order is retried on the next runs. */
    public const REOPENED = 'reopened';

    private const REVIEW_REASONS = [
        CheckoutSession::REVIEW_PSP_UNREACHABLE => 'the payment provider could not be reached',
        CheckoutSession::REVIEW_PSP_UNCLEAR => 'the payment provider\'s answer needs checking (credentials rejected or unknown status)',
        CheckoutSession::REVIEW_PSP_STILL_PENDING => 'the payment provider still reports the payment as pending',
        CheckoutSession::REVIEW_ORDER_FAILED => 'the store order could not be created',
        CheckoutSession::REVIEW_MARK_PAID_FAILED => 'the store order was created but could not be marked paid',
        CheckoutSession::REVIEW_NO_PAYMENT_RECORD => 'the session is paid but has no payment record',
        CheckoutSession::REVIEW_RECONCILE_ERROR => 'reconciliation failed with an error',
        CheckoutSession::REVIEW_AMOUNT_MISMATCH => 'the payment provider reports another paid amount or currency than the checkout total',
    ];

    public function __construct(
        private CheckoutSessionService $sessions,
        private PaymentVerifier $verifier,
        private WalletPaymentService $wallets,
        private CommerceManager $commerce,
        private CartService $carts,
        private StaffAlerts $alerts,
    ) {}

    /**
     * @return array<string, int> sessions per outcome
     */
    public function run(): array
    {
        $counts = [];

        CheckoutSession::whereIn('status', [
            CheckoutSession::STATUS_PAYMENT_INITIATED,
            CheckoutSession::STATUS_AUTHORIZED,
            CheckoutSession::STATUS_CAPTURED,
        ])
            ->where('expires_at', '<', now())
            // Flagged sessions wait for staff, unless a payment flagged as open has been paid since.
            ->where(fn ($query) => $query->whereNull('needs_review_at')->orWhere(fn ($query) => $query
                ->whereIn('status', [CheckoutSession::STATUS_AUTHORIZED, CheckoutSession::STATUS_CAPTURED])
                ->whereIn('review_reason', CheckoutSession::PAYMENT_REVIEW_REASONS)))
            ->with('tenant')
            ->chunkById(100, function ($sessions) use (&$counts) {
                foreach ($sessions as $session) {
                    $outcome = $this->reconcile($session);
                    $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
                }
            });

        return $counts;
    }

    public function reconcile(CheckoutSession $session): string
    {
        try {
            return $session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)
                ? $this->checkPayment($session)
                : $this->placeOrder($session);
        } catch (\Throwable $e) {
            return $this->retryOrFlag($session, CheckoutSession::REVIEW_RECONCILE_ERROR, ['exception' => $e::class, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Every open transaction is asked (sdk-token adds one per attempt, and an older one may be the
     * charged one): any paid → order; any unanswered → retry; any pending → wait; else expire.
     */
    private function checkPayment(CheckoutSession $session): string
    {
        $transactions = $session->paymentTransactions()->latest('id')->get();

        if ($transactions->isEmpty()) {
            return $this->expire($session, 'No payment recorded');
        }

        $open = $transactions->reject(fn (PaymentTransaction $transaction) => in_array($transaction->status, [PaymentTransaction::STATUS_FAILED, PaymentTransaction::STATUS_CANCELLED], true));

        if ($open->isEmpty()) {
            return $this->expire($session, 'Payment '.$transactions->first()->status);
        }

        $unanswered = null;
        $pending = false;
        $expireReason = null;

        foreach ($open as $transaction) {
            // A wallet attempt whose charge answer never came is held under our reference: looked up by it.
            $unknownWallet = ! empty($transaction->psp_session_data['outcome_unknown']);

            try {
                $paid = $unknownWallet
                    ? ($this->wallets->settleUnknownAttempt($session, $transaction) ?? new PspPaymentStatus('pending'))->verified((string) $transaction->psp_type)
                    : $this->verifier->verify($session, $transaction);
                $pspStatus = $paid->status;
            } catch (\Throwable $e) {
                $outcome = $this->verifier->outcome($e);

                // The lookup answers "no such charge" itself; a failed lookup proves nothing.
                if ($unknownWallet && $outcome === PaymentVerifier::DECLINED) {
                    $outcome = PaymentVerifier::PSP_ERROR;
                }

                if ($outcome === PaymentVerifier::DECLINED) {
                    $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Unknown to the payment provider']);
                    $expireReason ??= 'Payment unknown to the payment provider';

                    continue;
                }

                $unanswered ??= [
                    $outcome === PaymentVerifier::UNAVAILABLE ? CheckoutSession::REVIEW_PSP_UNREACHABLE : CheckoutSession::REVIEW_PSP_UNCLEAR,
                    ['psp_outcome' => $outcome, 'transaction_id' => $transaction->id, 'exception' => $e::class, 'error' => $e->getMessage()],
                ];

                continue;
            }

            if ($paid->isPaid()) {
                return $this->paid($session, $transaction, $paid);
            }

            if ($pspStatus === 'pending') {
                $pending = true;

                continue;
            }

            if ($transaction->status !== PaymentTransaction::STATUS_FAILED) {
                $transaction->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'Payment provider: '.$pspStatus]);
            }
            $expireReason ??= 'Payment '.$pspStatus.' at the payment provider';
        }

        if ($unanswered) {
            return $this->retryOrFlag($session, ...$unanswered);
        }

        if ($pending) {
            // The PSP hasn't decided: never expire on it, hand it to staff at the cap.
            if ($session->reconcile_attempts + 1 >= self::MAX_ATTEMPTS) {
                return $this->flag($session, CheckoutSession::REVIEW_PSP_STILL_PENDING, ['psp_status' => 'pending']);
            }

            $this->countAttempt($session);
            $this->log('info', $session, self::PENDING, ['psp_status' => 'pending', 'attempts' => $session->reconcile_attempts]);

            return self::PENDING;
        }

        return $this->expire($session, $expireReason);
    }

    private function paid(CheckoutSession $session, PaymentTransaction $transaction, PspPaymentStatus $paid): string
    {
        $pspStatus = $paid->status;

        try {
            $session = $this->sessions->recordPaid($session->fresh(), $transaction, $paid, 'checkout:expire-sessions');
        } catch (PaymentAmountMismatchException) {
            // Flagged and staff alerted by recordPaid().
            $this->log('error', $session->refresh(), self::FLAGGED, ['psp_status' => $pspStatus, 'reason' => CheckoutSession::REVIEW_AMOUNT_MISMATCH]);

            return self::FLAGGED;
        } catch (InvalidStateTransitionException) {
            $session->refresh();

            if ($session->isInState(CheckoutSession::STATUS_EXPIRED) || $session->isInState(CheckoutSession::STATUS_FAILED)) {
                $mapping = $this->sessions->paidOnClosedSession($session, $transaction, 'checkout:expire-sessions');
                $outcome = $mapping ? self::ORDER_CREATED : self::REOPENED;
                $this->log('warning', $session->refresh(), $outcome, ['psp_status' => $pspStatus, 'note' => 'Paid after the session closed']);

                return $outcome;
            }

            $this->log('info', $session, self::IN_PROGRESS, ['psp_status' => $pspStatus, 'note' => 'Another request moved the session on']);

            return self::IN_PROGRESS;
        }

        return $this->placeOrder($session);
    }

    private function placeOrder(CheckoutSession $session): string
    {
        $transaction = $session->paidTransaction();

        if (! $transaction) {
            return $this->flag($session, CheckoutSession::REVIEW_NO_PAYMENT_RECORD);
        }

        $this->sessions->releaseReviewFlag($session, 'checkout:expire-sessions');

        try {
            $mapping = $this->sessions->finishOrder($session, $transaction);
        } catch (OrderPlacementInProgressException) {
            $this->log('info', $session, self::IN_PROGRESS, ['note' => 'Another request is placing the order']);

            return self::IN_PROGRESS;
        } catch (InvalidStateTransitionException $e) {
            $this->log('info', $session, self::IN_PROGRESS, ['note' => 'Session moved on before the order was placed', 'error' => $e->getMessage()]);

            return self::IN_PROGRESS;
        } catch (\Throwable $e) {
            $context = ['exception' => $e::class, 'error' => $e->getMessage()];

            if ($session->reconcile_attempts + 1 < self::MAX_ATTEMPTS) {
                return $this->retryOrFlag($session, CheckoutSession::REVIEW_ORDER_FAILED, $context);
            }

            // At the cap: no order → failed as order_failed (the failure_reason prefix is counted in StaffOverview), so
            // nothing places a second one once staff step in; an order not marked paid → flagged mark_paid_failed.
            $handedOver = $this->sessions->handOrderToStaff($session, 'Shopify order creation failed after retries: '.$e->getMessage());

            if (! $handedOver) {
                $this->log('info', $session, self::IN_PROGRESS, ['note' => 'Order placed or being placed meanwhile', ...$context]);

                return self::IN_PROGRESS;
            }

            return $this->flag($session, $handedOver, $context);
        }

        $this->clearCart($session);
        $this->log('info', $session, self::ORDER_CREATED, ['order_id' => $mapping->shopify_order_id]);

        return self::ORDER_CREATED;
    }

    private function expire(CheckoutSession $session, string $reason): string
    {
        try {
            $this->sessions->transition($session, CheckoutSession::STATUS_EXPIRED);
        } catch (InvalidStateTransitionException) {
            $this->log('info', $session->refresh(), self::IN_PROGRESS, ['note' => 'Session moved on before it could expire', 'reason' => $reason]);

            return self::IN_PROGRESS;
        }

        $session->update(['failure_reason' => $reason, 'last_reconciled_at' => now()]);
        $this->log('info', $session, self::EXPIRED, ['reason' => $reason]);

        return self::EXPIRED;
    }

    private function retryOrFlag(CheckoutSession $session, string $reason, array $context = []): string
    {
        if ($session->reconcile_attempts + 1 >= self::MAX_ATTEMPTS) {
            return $this->flag($session, $reason, $context);
        }

        $this->countAttempt($session);
        $this->log('warning', $session, self::RETRYING, ['reason' => $reason, 'attempts' => $session->reconcile_attempts, ...$context]);

        return self::RETRYING;
    }

    /**
     * The shopper may have paid: keep the session open and hand it to staff instead of expiring it.
     */
    private function flag(CheckoutSession $session, string $reason, array $context = []): string
    {
        $changes = [
            'reconcile_attempts' => $session->reconcile_attempts + 1,
            'last_reconciled_at' => now(),
            'needs_review_at' => now(),
            'review_reason' => $reason,
        ];

        // Only from the state we read: a concurrent confirm or webhook may have finished the session.
        $moved = CheckoutSession::whereKey($session->id)->where('status', $session->status)->update($changes);

        if ($moved === 0) {
            $this->log('info', $session, self::IN_PROGRESS, ['note' => 'Session moved on before it could be flagged', 'reason' => $reason]);

            return self::IN_PROGRESS;
        }

        $session->forceFill($changes)->syncOriginal();
        $this->log('error', $session, self::FLAGGED, ['reason' => $reason, ...$context]);

        $this->alerts->send(
            "checkout-review:{$session->tenant_id}:{$session->id}",
            'Checkout payment needs checking',
            sprintf(
                'Checkout %s (client "%s", %s %s via %s): %s. %s',
                $session->session_uuid,
                $session->tenant?->name ?? "#{$session->tenant_id}",
                $session->amount,
                $session->currency,
                $session->psp_type ?? 'unknown provider',
                self::REVIEW_REASONS[$reason] ?? $reason,
                $reason === CheckoutSession::REVIEW_MARK_PAID_FAILED
                    ? 'The shopper has paid: mark the store order paid.'
                    : 'The shopper may have paid; check the payment provider and create the order or refund.',
            ),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid],
        );

        return self::FLAGGED;
    }

    private function countAttempt(CheckoutSession $session): void
    {
        $session->update([
            'reconcile_attempts' => $session->reconcile_attempts + 1,
            'last_reconciled_at' => now(),
        ]);
    }

    private function clearCart(CheckoutSession $session): void
    {
        if (! $session->shopify_cart_id) {
            return;
        }

        try {
            $cart = $this->carts->clearStoreCart($this->commerce->forTenant($session->tenant), $session->shopify_cart_id);
            $this->carts->markCheckedOut($session->tenant, $session->shopify_cart_id, $cart);
        } catch (\Throwable $e) {
            Log::warning('Reconcile: could not clear the cart', ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);
        }
    }

    private function log(string $level, CheckoutSession $session, string $outcome, array $context = []): void
    {
        Log::{$level}("Reconcile: {$outcome}", [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $session->tenant_id,
            'psp_type' => $session->psp_type,
            'status' => $session->status,
            'outcome' => $outcome,
            ...$context,
        ]);
    }
}
