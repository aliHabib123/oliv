<?php

namespace App\Services\Checkout;

use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Services\Payment\PayPalService;
use Illuminate\Support\Facades\Log;

/**
 * Card 10.8: an open payment on a session blocks starting another method, so the shopper is never
 * charged twice. A PayPal order the shopper left without approving (cancelled, or closed the
 * browser) charges nothing until we capture it, so it is given up when they start another method:
 * failed, and never captured afterwards (decided under PayPalService's order lock, which every
 * capture takes too). An approved one still blocks, and is captured and settled here, except from
 * record-payment ($capture false), where the other PSP has usually charged already: the webhook
 * captures it and staff are told it was paid twice. PayPal unreachable: left open (still blocks).
 */
class OpenPayments
{
    public function __construct(
        private PayPalService $payPal,
        private PaymentVerifier $verifier,
        private CheckoutSessionService $sessions,
    ) {}

    /** The session is paid or closed: the new method is refused as not payable. */
    public const NOT_PAYABLE = 'not_payable';

    /** Another payment is still open on the session. */
    public const IN_PROGRESS = 'in_progress';

    /**
     * Just before $pspType starts a payment (its own checks passed): releaseAbandoned() (unless the
     * caller did so already, before taking its own lock), then what still stops it, if anything. A
     * payment_initiated session whose payments are all closed may start any method.
     */
    public function blocker(CheckoutSession $session, string $pspType, bool $release = true): ?string
    {
        if ($release) {
            $this->releaseAbandoned($session, $pspType);
        }

        $session->refresh();

        return match (true) {
            ! in_array($session->status, [CheckoutSession::STATUS_PENDING, CheckoutSession::STATUS_PAYMENT_INITIATED], true) => self::NOT_PAYABLE,
            $session->paymentTransactions()->where('status', PaymentTransaction::STATUS_PENDING)->exists() => self::IN_PROGRESS,
            default => null,
        };
    }

    /** Whether a PayPal order is still open on the session (after releaseAbandoned(): PayPal unreachable, busy, or approved). */
    public function payPalStillOpen(CheckoutSession $session): bool
    {
        return $session->paymentTransactions()->where('psp_type', 'paypal')->where('status', PaymentTransaction::STATUS_PENDING)->exists();
    }

    /** Just before $pspType's PSP call on the session, once its own checks have passed. */
    public function releaseAbandoned(CheckoutSession $session, string $pspType, bool $capture = true): void
    {
        if ($pspType === 'paypal') {
            return;
        }

        $open = $session->paymentTransactions()
            ->where('psp_type', 'paypal')
            ->where('status', PaymentTransaction::STATUS_PENDING)
            ->get();

        foreach ($open as $transaction) {
            $gateway = $session->tenant->paymentGateways()->where('gateway_type', 'paypal')->first();
            $context = ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'order_id' => $transaction->psp_transaction_id, 'for' => $pspType];

            if (! $gateway) {
                continue;
            }

            try {
                $abandoned = $this->payPal->withOrderLock($session, fn () => $this->abandonIfUnapproved($transaction, $gateway, $pspType));
            } catch (\Throwable $e) {
                Log::warning('PayPal order could not be checked before another method: still open', [...$context, 'error' => $e->getMessage()]);

                continue;
            }

            if ($abandoned) {
                Log::info('PayPal order left unapproved: given up for another method', $context);

                continue;
            }

            if ($capture) {
                $this->settle($session, $transaction, $context);
            }
        }

        $session->refresh();
    }

    private function abandonIfUnapproved(PaymentTransaction $transaction, PaymentGateway $gateway, string $pspType): bool
    {
        if ($transaction->fresh()->status !== PaymentTransaction::STATUS_PENDING || ! $this->payPal->isUnapproved((string) $transaction->psp_transaction_id, $gateway)) {
            return false;
        }

        return PaymentTransaction::whereKey($transaction->id)
            ->where('status', PaymentTransaction::STATUS_PENDING)
            ->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Abandoned: the shopper chose {$pspType} instead", 'updated_at' => now()]) > 0;
    }

    /** An approved order: captured (PayPalService::verifyPayment) and recorded as confirm would. */
    private function settle(CheckoutSession $session, PaymentTransaction $transaction, array $context): void
    {
        try {
            $paid = $this->verifier->verify($session, $transaction->fresh());
        } catch (\Throwable $e) {
            Log::warning('Approved PayPal order could not be settled before another method: still open', [...$context, 'error' => $e->getMessage()]);

            return;
        }

        if ($paid->isPaid()) {
            try {
                $this->sessions->recordPaid($session->fresh(), $transaction, $paid, 'another method started');
            } catch (PaymentAmountMismatchException) {
                // Flagged for staff: the new method is refused.
            } catch (InvalidStateTransitionException) {
                $this->sessions->paidOnClosedSession($session, $transaction, 'another method started');
            }
        } elseif ($paid->status === 'failed') {
            PaymentTransaction::whereKey($transaction->id)
                ->where('status', PaymentTransaction::STATUS_PENDING)
                ->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'PayPal payment not completed', 'updated_at' => now()]);
        }
    }
}
