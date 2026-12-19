<?php

namespace App\Services\Checkout;

use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Payment\PayPalService;
use Illuminate\Support\Facades\Log;

/**
 * Card 10.8: an open payment on a session blocks starting another method, so the shopper is never
 * charged twice. A PayPal order the shopper left without approving (cancelled, or closed the
 * browser) charges nothing until we capture it, so it is given up when they start another method:
 * failed, and never captured afterwards. An approved one still blocks, and is captured and settled
 * here. PayPal unreachable: left open (still blocks).
 */
class OpenPayments
{
    public function __construct(
        private PayPalService $payPal,
        private PaymentVerifier $verifier,
        private CheckoutSessionService $sessions,
    ) {}

    /** Before $pspType starts a payment on the session. */
    public function releaseAbandoned(CheckoutSession $session, string $pspType): void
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

            try {
                if ($gateway && $this->payPal->isUnapproved((string) $transaction->psp_transaction_id, $gateway)) {
                    PaymentTransaction::whereKey($transaction->id)
                        ->where('status', PaymentTransaction::STATUS_PENDING)
                        ->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => "Abandoned: the shopper chose {$pspType} instead", 'updated_at' => now()]);
                    Log::info('PayPal order left unapproved: given up for another method', $context);

                    continue;
                }

                $paid = $this->verifier->verify($session, $transaction);
            } catch (\Throwable $e) {
                Log::warning('PayPal order could not be checked before another method: still open', [...$context, 'error' => $e->getMessage()]);

                continue;
            }

            if ($paid->isPaid()) {
                try {
                    $this->sessions->recordPaid($session->fresh(), $transaction, $paid, 'another method started');
                } catch (PaymentAmountMismatchException|InvalidStateTransitionException) {
                    // Flagged for staff, or moved on meanwhile: the new method is refused either way.
                }
            } elseif ($paid->status === 'failed') {
                PaymentTransaction::whereKey($transaction->id)
                    ->where('status', PaymentTransaction::STATUS_PENDING)
                    ->update(['status' => PaymentTransaction::STATUS_FAILED, 'failure_reason' => 'PayPal payment not completed', 'updated_at' => now()]);
            }
        }

        $session->refresh();
    }
}
