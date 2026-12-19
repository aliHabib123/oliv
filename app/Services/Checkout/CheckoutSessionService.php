<?php

namespace App\Services\Checkout;

use App\Exceptions\CurrencyNotSupportedException;
use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\MinimumOrderNotMetException;
use App\Exceptions\OrderPlacementInProgressException;
use App\Exceptions\PaymentAmountMismatchException;
use App\Exceptions\ProviderNotAvailableInCountryException;
use App\Models\AppConfiguration;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Order;
use App\Services\Countries\ClientCountries;
use App\Services\Payment\PspPaymentStatus;
use App\Services\StaffAlerts;
use App\Support\CurrencyExponent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CheckoutSessionService
{
    /**
     * Longer than a slow createOrder() plus markOrderPaid(), so the lock can't expire mid-call.
     */
    public const PLACE_ORDER_LOCK_SECONDS = 300;

    public function __construct(
        private CommerceManager $commerce,
        private StaffAlerts $alerts,
    ) {}

    /**
     * Create the store order for a paid session and mark it paid. The mapping is saved
     * as soon as the order exists, so a retry only repeats the mark-paid step. One
     * caller at a time per session; others get OrderPlacementInProgressException. The status is
     * re-read under the lock: a session handed to staff or flagged amount_mismatch meanwhile gets no store order.
     *
     * @throws OrderPlacementInProgressException
     * @throws InvalidStateTransitionException when the session is no longer authorized or captured
     */
    public function placeOrder(CheckoutSession $session, PaymentTransaction $transaction): ShopifyOrderMapping
    {
        $lock = Cache::lock("checkout:place-order:{$session->id}", self::PLACE_ORDER_LOCK_SECONDS);

        if (! $lock->get()) {
            throw new OrderPlacementInProgressException($session->session_uuid);
        }

        try {
            $provider = $this->commerce->forTenant($session->tenant);

            $mapping = ShopifyOrderMapping::where('checkout_session_id', $session->id)->first();

            if (! $mapping) {
                $current = CheckoutSession::whereKey($session->id)->first(['status', 'review_reason']);
                $status = $current?->status;

                if (! in_array($status, [CheckoutSession::STATUS_AUTHORIZED, CheckoutSession::STATUS_CAPTURED], true) || $current->hasAmountMismatch()) {
                    throw new InvalidStateTransitionException(
                        currentState: $current?->hasAmountMismatch() ? CheckoutSession::REVIEW_AMOUNT_MISMATCH : (string) $status,
                        targetState: CheckoutSession::STATUS_ORDER_CREATED,
                        sessionUuid: $session->session_uuid,
                    );
                }

                $mapping = $this->recordOrder($session, $transaction, $provider->createOrder($session));
            }

            if (! $mapping->isMarkedPaid()) {
                $provider->markOrderPaid($mapping->shopify_order_id, $mapping->paymentTransaction ?? $transaction);
                $mapping->update(['marked_paid_at' => now()]);
            }

            return $mapping;
        } finally {
            $lock->release();
        }
    }

    /**
     * If a mapping appeared anyway (e.g. the lock expired mid-call), keep it and log the extra order.
     */
    private function recordOrder(CheckoutSession $session, PaymentTransaction $transaction, Order $order): ShopifyOrderMapping
    {
        try {
            return ShopifyOrderMapping::create([
                'tenant_id' => $session->tenant_id,
                'checkout_session_id' => $session->id,
                'payment_transaction_id' => $transaction->id,
                'shopify_order_id' => $order->id,
                'shopify_order_name' => $order->number,
                'shopify_order_data' => $order->toArray(),
            ]);
        } catch (UniqueConstraintViolationException) {
            Log::error('placeOrder: session already has an order; extra store order needs cancelling', [
                'session_uuid' => $session->session_uuid,
                'tenant_id' => $session->tenant_id,
                'extra_order_id' => $order->id,
            ]);

            return ShopifyOrderMapping::where('checkout_session_id', $session->id)->firstOrFail();
        }
    }

    /**
     * Transition a checkout session to a new state. A session already in that state is left as is.
     *
     * @throws InvalidStateTransitionException
     */
    public function transition(CheckoutSession $session, string $toState): CheckoutSession
    {
        if ($session->isInState($toState)) {
            return $session;
        }

        if (! $session->canTransitionTo($toState)) {
            Log::warning('Invalid state transition attempted', [
                'session_uuid' => $session->session_uuid,
                'from' => $session->status,
                'to' => $toState,
            ]);

            throw new InvalidStateTransitionException(
                currentState: $session->status,
                targetState: $toState,
                sessionUuid: $session->session_uuid,
            );
        }

        // Only from the state we read: a concurrent request (confirm, a callback, the reconciler) may have moved it on.
        $moved = CheckoutSession::whereKey($session->id)
            ->where('status', $session->status)
            ->update(['status' => $toState, 'updated_at' => now()]);

        $this->reload($session);

        if ($moved === 0 && ! $session->isInState($toState)) {
            Log::warning('State transition lost a race', [
                'session_uuid' => $session->session_uuid,
                'now' => $session->status,
                'to' => $toState,
            ]);

            throw new InvalidStateTransitionException(
                currentState: $session->status,
                targetState: $toState,
                sessionUuid: $session->session_uuid,
            );
        }

        return $session;
    }

    /**
     * Re-read the row without reloading relations (the reconciler eager-loads the client).
     */
    private function reload(CheckoutSession $session): void
    {
        $session->setRawAttributes(CheckoutSession::whereKey($session->id)->firstOrFail()->getAttributes(), true);
    }

    /**
     * Record a PSP "authorized" or "captured" answer on the transaction and the session.
     *
     * @throws PaymentAmountMismatchException when the PSP's amount or currency is not the session's (flagged)
     * @throws InvalidStateTransitionException when the session was closed or moved on meanwhile
     */
    public function recordPaid(CheckoutSession $session, PaymentTransaction $transaction, PspPaymentStatus $paid, string $source): CheckoutSession
    {
        if (! $this->paidAmountMatches($session, $transaction, $paid, $source)) {
            throw new PaymentAmountMismatchException($session->session_uuid);
        }

        if ($paid->status === 'authorized') {
            $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
            $this->checkPaidTwice($session, $transaction->psp_type, (string) $transaction->psp_transaction_id, $source);
            $session = $this->transition($session, CheckoutSession::STATUS_AUTHORIZED);
        } else {
            $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
            $this->checkPaidTwice($session, $transaction->psp_type, (string) $transaction->psp_transaction_id, $source);
            $session = $this->markCaptured($session);
        }

        $this->releaseReviewFlag($session, $source);
        $this->alertPaidAfterExpiry($session, $transaction, $source);

        return $session;
    }

    /**
     * Card 10.8: a payment reported paid only after its session expired (confirm answered pending or
     * unclear, the reconciler kept asking): the app may already have let the shopper pay again on a new
     * checkout. The order is placed as usual; staff are told to look for a second one, with the
     * shopper's other paid checkouts since this one began.
     */
    public function alertPaidAfterExpiry(CheckoutSession $session, PaymentTransaction $transaction, string $source): void
    {
        // A flagged session gets this in its "Flagged checkout is now paid" alert (releaseReviewFlag()).
        $flag = CheckoutSession::whereKey($session->id)->first(['needs_review_at', 'review_reason']);
        $flagged = $flag?->review_reason === CheckoutSession::REVIEW_PAID_AFTER_FLAG
            || ($flag?->needs_review_at !== null && in_array($flag?->review_reason, CheckoutSession::PAYMENT_REVIEW_REASONS, true));

        if (! $session->expires_at?->isPast() || $flagged) {
            return;
        }

        $others = $this->otherPaidCheckouts($session);

        Log::warning('Paid after the checkout expired', ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'source' => $source, 'psp_type' => $transaction->psp_type, 'other_paid_checkouts' => count($others)]);

        $this->alerts->send(
            "paid-after-expiry:{$session->tenant_id}:{$session->id}",
            'Paid after expiry — check for a second order from the same shopper',
            "{$source} reports checkout {$session->session_uuid} ({$session->amount} {$session->currency}, {$transaction->psp_type}) as paid after it expired at {$session->expires_at->toDateTimeString()} UTC. "
                .'YottoCode places its order as usual, but the app may already have let the shopper pay again on a new checkout. '
                .$this->otherPaidCheckoutsText($others),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'other_session_uuids' => array_column($others, 'session_uuid')],
        );
    }

    /**
     * The shopper's other paid checkouts (same cart, customer, phone or own email) started since an
     * hour before this one.
     *
     * @return list<array{session_uuid: string, amount: string, currency: string, status: string, order: ?string}>
     */
    public function otherPaidCheckouts(CheckoutSession $session): array
    {
        $matches = array_filter([
            'shopify_cart_id' => $session->shopify_cart_id,
            'customer_id' => $session->customer_id,
            'customer_phone' => $session->customer_phone,
            'customer_email' => $session->customer_email_is_guest_fallback ? null : $session->customer_email,
        ], fn ($value) => filled($value));

        if ($matches === []) {
            return [];
        }

        return CheckoutSession::where('tenant_id', $session->tenant_id)
            ->whereKeyNot($session->id)
            ->whereIn('status', [CheckoutSession::STATUS_AUTHORIZED, CheckoutSession::STATUS_CAPTURED, CheckoutSession::STATUS_ORDER_CREATED])
            ->where('created_at', '>=', $session->created_at->copy()->subHour())
            ->where(function ($query) use ($matches) {
                foreach ($matches as $column => $value) {
                    $query->orWhere($column, $value);
                }
            })
            ->with('shopifyOrderMapping')
            ->orderBy('id')
            ->get()
            ->map(fn (CheckoutSession $other) => [
                'session_uuid' => $other->session_uuid,
                'amount' => (string) $other->amount,
                'currency' => (string) $other->currency,
                'status' => $other->status,
                'order' => $other->shopifyOrderMapping?->shopify_order_name,
            ])
            ->all();
    }

    /** @param  list<array{session_uuid: string, amount: string, currency: string, status: string, order: ?string}>  $others */
    private function otherPaidCheckoutsText(array $others): string
    {
        if ($others === []) {
            return 'No other paid checkout from the same shopper was found since; check the store for one anyway.';
        }

        return 'Other paid checkouts from the same shopper: '.collect($others)
            ->map(fn (array $other) => "{$other['session_uuid']} ({$other['amount']} {$other['currency']}, ".($other['order'] !== null ? "order {$other['order']}" : $other['status']).')')
            ->implode('; ').'. If the shopper paid twice, refund one.';
    }

    /**
     * Card 3.12: whether the PSP's paid amount and currency are the session's, at the currency's
     * exponent. On a mismatch the session is flagged amount_mismatch (compare-and-set, once) and
     * staff are alerted; a session already flagged stays so. No amount from the PSP: let through
     * (as before 3.12) and logged. No currency: the amount is compared in the session currency.
     */
    public function paidAmountMatches(CheckoutSession $session, PaymentTransaction $transaction, PspPaymentStatus $paid, string $source): bool
    {
        if (CheckoutSession::whereKey($session->id)->value('review_reason') === CheckoutSession::REVIEW_AMOUNT_MISMATCH) {
            Log::warning('Paid report on a session flagged amount_mismatch: ignored', ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'source' => $source]);

            return false;
        }

        $context = [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $session->tenant_id,
            'transaction_id' => $transaction->id,
            'psp_type' => $transaction->psp_type,
            'source' => $source,
            'session_amount' => $session->amount,
            'session_currency' => $session->currency,
            'psp_amount' => $paid->amount,
            'psp_currency' => $paid->currency,
        ];

        if ($paid->amount === null) {
            Log::warning('Paid amount not checked: the payment provider reported no amount', $context);

            return true;
        }

        if ($paid->isFor((string) $session->amount, (string) $session->currency)) {
            return true;
        }

        $this->flagAmountMismatch($session, $paid, $source, $context);

        return false;
    }

    private function flagAmountMismatch(CheckoutSession $session, PspPaymentStatus $paid, string $source, array $context): void
    {
        // Not over a finished order; any open or closed state is flagged, whatever moved it meanwhile.
        $flagged = CheckoutSession::whereKey($session->id)
            ->where('status', '!=', CheckoutSession::STATUS_ORDER_CREATED)
            ->where(fn ($query) => $query->whereNull('review_reason')->orWhere('review_reason', '!=', CheckoutSession::REVIEW_AMOUNT_MISMATCH))
            ->update([
                'needs_review_at' => now(),
                'review_reason' => CheckoutSession::REVIEW_AMOUNT_MISMATCH,
                'updated_at' => now(),
            ]);

        $this->reload($session);
        Log::error('Paid amount does not match the checkout: flagged for staff, no order', [...$context, 'flagged' => $flagged > 0, 'status' => $session->status]);

        $this->alerts->send(
            "amount-mismatch:{$session->tenant_id}:{$session->id}",
            'Paid amount does not match the checkout',
            sprintf(
                '%s reports checkout %s (client "%s") paid %s %s, but the checkout total is %s %s. %s',
                $source,
                $session->session_uuid,
                $session->tenant?->name ?? "#{$session->tenant_id}",
                $paid->amount,
                $paid->currency ?? '(currency not reported)',
                $session->amount,
                $session->currency,
                ShopifyOrderMapping::where('checkout_session_id', $session->id)->exists()
                    ? 'A store order already exists for it: check the payment and the order.'
                    : 'YottoCode placed no store order: check the payment with the provider and whether a store order exists, then create the order by hand or refund.',
            ),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'psp_amount' => $paid->amount, 'psp_currency' => $paid->currency],
        );
    }

    /**
     * A session flagged for staff while its payment was open is now paid: lift the flag so the
     * order is placed (by the caller, or checkout:expire-sessions), and tell staff not to create
     * it by hand. Once per flag.
     */
    public function releaseReviewFlag(CheckoutSession $session, string $source): bool
    {
        $reason = CheckoutSession::whereKey($session->id)->value('review_reason');

        $released = CheckoutSession::whereKey($session->id)
            ->whereNotNull('needs_review_at')
            ->whereIn('review_reason', CheckoutSession::PAYMENT_REVIEW_REASONS)
            ->update([
                'needs_review_at' => null,
                'reconcile_attempts' => 0,
                'review_reason' => CheckoutSession::REVIEW_PAID_AFTER_FLAG,
                'updated_at' => now(),
            ]);

        if ($released === 0) {
            return false;
        }

        $this->reload($session);
        Log::warning('Paid after review flag: flag lifted to place the order', [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $session->tenant_id,
            'source' => $source,
            'was_flagged_for' => $reason,
        ]);

        $this->alerts->send(
            "paid-after-flag:{$session->tenant_id}:{$session->id}",
            'Flagged checkout is now paid',
            "{$source} reports checkout {$session->session_uuid} ({$session->amount} {$session->currency}) as paid after it was flagged for review ({$reason}). "
                .'YottoCode places the order automatically (retried every 5 minutes if the store is down): do not create it by hand. '
                // Card 10.8: flagged sessions are past expiry, so the app may have let the shopper pay again.
                .'Paid after expiry: the shopper may also have paid on a new checkout. '.$this->otherPaidCheckoutsText($this->otherPaidCheckouts($session)),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'was_flagged_for' => $reason],
        );

        return true;
    }

    /**
     * Card 3.16: a payment the PSP only takes once we accept it (Tamara authorise) is accepted only
     * while the session is open and unpaid, as read now. Otherwise it is left untaken: its pending
     * transaction fails, a closed session is flagged payment_not_taken (unless flagged already) and
     * staff are alerted. A session waiting for its order is never flagged, so the order still gets
     * placed; one flagged amount_mismatch keeps that flag. A payment of the session
     * already recorded taken is accepted again (the PSP's authorise is idempotent).
     */
    public function acceptsPayment(CheckoutSession $session, string $pspType, string $pspTransactionId, string $source): bool
    {
        $current = $session->fresh();
        $transaction = PaymentTransaction::where('checkout_session_id', $session->id)
            ->where('psp_type', $pspType)
            ->where('psp_transaction_id', $pspTransactionId);

        // Taken already (asked again before the PSP reports it so): authorising again is a no-op.
        if ($current->acceptsPayment() || (clone $transaction)->whereIn('status', [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_CAPTURED])->exists()) {
            return true;
        }

        $transaction->where('status', PaymentTransaction::STATUS_PENDING)
            ->update([
                'status' => PaymentTransaction::STATUS_FAILED,
                'failure_reason' => "Not taken: the checkout was {$current->status} when {$source} approved it",
                'updated_at' => now(),
            ]);

        $context = ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'psp_type' => $pspType, 'source' => $source, 'status' => $current->status, 'review_reason' => $current->review_reason];
        Log::warning('Payment approved on a checkout no longer payable: not taken', $context);

        CheckoutSession::whereKey($session->id)
            ->whereIn('status', [CheckoutSession::STATUS_ORDER_CREATED, CheckoutSession::STATUS_EXPIRED, CheckoutSession::STATUS_FAILED])
            ->whereNull('review_reason')
            ->update([
                'needs_review_at' => now(),
                'review_reason' => CheckoutSession::REVIEW_PAYMENT_NOT_TAKEN,
                'updated_at' => now(),
            ]);

        $order = ShopifyOrderMapping::where('checkout_session_id', $session->id)->value('shopify_order_name');

        $this->alerts->send(
            "payment-not-taken:{$session->tenant_id}:{$session->id}:{$pspType}:{$pspTransactionId}",
            'Payment approved on a closed checkout was not taken',
            sprintf(
                '%s approved payment %s for checkout %s (client "%s", %s %s) after the checkout was %s. YottoCode did not take it, so the shopper is not charged for it and the approval lapses. %s',
                $source,
                $pspTransactionId,
                $session->session_uuid,
                $current->tenant?->name ?? "#{$session->tenant_id}",
                $current->amount,
                $current->currency,
                $current->status,
                match (true) {
                    $current->hasAmountMismatch() => 'The checkout is already flagged because another payment for it reported an amount other than its total: check that payment with its provider.',
                    $order !== null => "The checkout already has store order {$order}, paid another way: nothing to do unless the shopper asks.",
                    in_array($current->status, [CheckoutSession::STATUS_AUTHORIZED, CheckoutSession::STATUS_CAPTURED], true) => 'It was already paid another way; its order is placed automatically.',
                    default => 'No store order was placed for this payment: tell the shopper to check out again if they still want the items.',
                },
            ),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'psp_type' => $pspType, 'status' => $current->status],
        );

        return false;
    }

    /**
     * A payment of the session was recorded paid (recordPaid, a PSP webhook) or taken (Tamara
     * authorise): another payment of it already recorded paid means the shopper paid twice, so
     * staff are alerted to release one. Once per set of paid payments.
     */
    public function checkPaidTwice(CheckoutSession $session, string $pspType, string $pspTransactionId, string $source): void
    {
        $others = PaymentTransaction::where('checkout_session_id', $session->id)
            ->whereIn('status', [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_CAPTURED])
            ->where(fn ($query) => $query->where('psp_type', '!=', $pspType)->orWhere('psp_transaction_id', '!=', $pspTransactionId))
            ->get(['psp_type', 'psp_transaction_id']);

        if ($others->isEmpty()) {
            return;
        }

        $payments = $others->map(fn (PaymentTransaction $other) => "{$other->psp_type}:{$other->psp_transaction_id}")
            ->push("{$pspType}:{$pspTransactionId}")
            ->unique()
            ->sort()
            ->values();

        Log::error('Payment recorded paid while another payment of the checkout was recorded paid', ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'psp_type' => $pspType, 'source' => $source, 'paid_payments' => $payments->count()]);

        $this->alerts->send(
            "paid-twice:{$session->tenant_id}:{$session->id}:".sha1($payments->implode(',')),
            'Checkout paid twice',
            sprintf(
                '%s reports payment %s (%s) for checkout %s (client "%s", %s %s) as paid while another payment for it was recorded paid (%s). YottoCode places one store order: check which payment it is marked paid with, then cancel or refund the other with its provider.',
                $source,
                $pspTransactionId,
                $pspType,
                $session->session_uuid,
                $session->tenant?->name ?? "#{$session->tenant_id}",
                $session->amount,
                $session->currency,
                $others->map(fn (PaymentTransaction $other) => "{$other->psp_type} {$other->psp_transaction_id}")->implode(', '),
            ),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'psp_type' => $pspType],
        );
    }

    /**
     * Order placement gave up after retries: hand the session to staff. No store order yet → the
     * session fails as order_failed, so nothing places one automatically once staff step in. An order
     * that exists but could not be marked paid → flagged mark_paid_failed, status unchanged (a retry
     * only repeats mark-paid). Returns the review reason set, or null when the order is being placed
     * or is already finished.
     */
    public function handOrderToStaff(CheckoutSession $session, string $reason): ?string
    {
        $lock = Cache::lock("checkout:place-order:{$session->id}", self::PLACE_ORDER_LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            $mapping = ShopifyOrderMapping::where('checkout_session_id', $session->id)->first();

            if ($mapping?->isMarkedPaid()) {
                return null;
            }

            $moved = CheckoutSession::whereKey($session->id)
                ->whereIn('status', [CheckoutSession::STATUS_AUTHORIZED, CheckoutSession::STATUS_CAPTURED])
                ->where(fn ($query) => $query->whereNull('review_reason')->orWhere('review_reason', '!=', CheckoutSession::REVIEW_AMOUNT_MISMATCH))
                ->update($mapping
                    ? [
                        'needs_review_at' => now(),
                        'review_reason' => CheckoutSession::REVIEW_MARK_PAID_FAILED,
                        'updated_at' => now(),
                    ]
                    : [
                        'status' => CheckoutSession::STATUS_FAILED,
                        'failure_reason' => $reason,
                        'needs_review_at' => now(),
                        'review_reason' => CheckoutSession::REVIEW_ORDER_FAILED,
                        'updated_at' => now(),
                    ]);

            $this->reload($session);

            if ($moved === 0) {
                return null;
            }

            return $mapping ? CheckoutSession::REVIEW_MARK_PAID_FAILED : CheckoutSession::REVIEW_ORDER_FAILED;
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws InvalidStateTransitionException
     */
    public function markCaptured(CheckoutSession $session): CheckoutSession
    {
        if (! $session->isInState(CheckoutSession::STATUS_CAPTURED)) {
            $session = $this->transition($session, CheckoutSession::STATUS_AUTHORIZED);
        }

        return $this->transition($session, CheckoutSession::STATUS_CAPTURED);
    }

    /**
     * A PSP webhook, callback or verify call reports the payment authorized.
     */
    public function authorizeFromPsp(CheckoutSession $session, PaymentTransaction $transaction, string $source): void
    {
        $this->checkPaidTwice($session, $transaction->psp_type, (string) $transaction->psp_transaction_id, $source);

        try {
            if ($session->isInState(CheckoutSession::STATUS_PAYMENT_INITIATED)) {
                $session = $this->transition($session, CheckoutSession::STATUS_AWAITING_CONFIRMATION);
            }

            $this->transition($session, CheckoutSession::STATUS_AUTHORIZED);
        } catch (InvalidStateTransitionException $e) {
            Log::warning("{$source}: state transition failed", ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);
            $this->paidOnClosedSession($session, $transaction, $source);

            return;
        }

        $this->alertPaidAfterExpiry($session, $transaction, $source);
        $this->finishFlaggedOrder($session, $transaction, $source);
    }

    /**
     * A PSP webhook, callback or verify call reports the payment captured. Confirm or
     * checkout:expire-sessions places the order.
     */
    public function captureFromPsp(CheckoutSession $session, PaymentTransaction $transaction, string $source): void
    {
        $this->checkPaidTwice($session, $transaction->psp_type, (string) $transaction->psp_transaction_id, $source);

        try {
            $session = $this->markCaptured($session);
        } catch (InvalidStateTransitionException $e) {
            Log::warning("{$source}: state transition failed", ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);
            $this->paidOnClosedSession($session, $transaction, $source);

            return;
        }

        $this->alertPaidAfterExpiry($session, $transaction, $source);
        $this->finishFlaggedOrder($session, $transaction, $source);
    }

    /**
     * A flagged session is long past its checkout: no confirm will come, so the order is placed here.
     */
    private function finishFlaggedOrder(CheckoutSession $session, PaymentTransaction $transaction, string $source): void
    {
        if (! $this->releaseReviewFlag($session, $source)) {
            return;
        }

        try {
            $this->finishOrder($session, $transaction);
        } catch (OrderPlacementInProgressException) {
            // Another caller holds the order lock and finishes the session.
        } catch (\Throwable $e) {
            // Flag lifted: checkout:expire-sessions retries the order, then hands it to staff.
            Log::error('Paid after review flag: order not placed yet', ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The PSP reports a payment authorized or captured on a session already expired or failed: the
     * shopper paid without an order. The session is reopened (only from the closed state read, so
     * once) and the order placed as confirm would. Staff are alerted either way: the shopper may
     * also have paid again in a newer checkout. Open or finished sessions are left alone.
     */
    public function paidOnClosedSession(CheckoutSession $session, PaymentTransaction $transaction, string $source): ?ShopifyOrderMapping
    {
        $session->refresh();
        $closedAs = $session->status;

        if (! in_array($closedAs, [CheckoutSession::STATUS_EXPIRED, CheckoutSession::STATUS_FAILED], true)) {
            return null;
        }

        if ($session->review_reason === CheckoutSession::REVIEW_ORDER_FAILED) {
            // Staff were told to create the order by hand: placing it here could make a second one.
            Log::warning('Paid on a session handed to staff: not reopened', ['session_uuid' => $session->session_uuid, 'tenant_id' => $session->tenant_id, 'source' => $source]);

            $this->alerts->send(
                "paid-after-handover:{$session->tenant_id}:{$session->id}",
                'Payment reported on a checkout handed to staff',
                "{$source} reports checkout {$session->session_uuid} ({$session->amount} {$session->currency}) as paid. Its store order could not be created and it was handed to staff, "
                    .'so YottoCode will not place it: create the order by hand once (if not done yet) or refund.',
                ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid],
            );

            return null;
        }

        $reopened = CheckoutSession::whereKey($session->id)
            ->where('status', $closedAs)
            ->where(fn ($query) => $query->whereNull('review_reason')->orWhere('review_reason', '!=', CheckoutSession::REVIEW_AMOUNT_MISMATCH))
            ->update([
                'status' => $transaction->status === PaymentTransaction::STATUS_CAPTURED ? CheckoutSession::STATUS_CAPTURED : CheckoutSession::STATUS_AUTHORIZED,
                'review_reason' => CheckoutSession::REVIEW_PAID_AFTER_CLOSE,
                'updated_at' => now(),
            ]);

        if ($reopened === 0) {
            return null;
        }

        $session->refresh();
        Log::warning('Paid on a closed session: reopened to place the order', [
            'session_uuid' => $session->session_uuid,
            'tenant_id' => $session->tenant_id,
            'source' => $source,
            'was' => $closedAs,
        ]);

        $mapping = null;

        try {
            $mapping = $this->finishOrder($session, $transaction);
            // Order placed: flagged for staff to look at; nothing left for the reconciler.
            $session->update(['needs_review_at' => now()]);
        } catch (OrderPlacementInProgressException) {
            // Another caller holds the order lock and finishes the session.
        } catch (\Throwable $e) {
            // Left reopened: checkout:expire-sessions retries the order, then flags it.
            Log::error('Paid on a closed session: order not placed yet', ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);
        }

        $this->alerts->send(
            "paid-after-close:{$session->tenant_id}:{$session->id}",
            'Payment completed on a closed checkout',
            "{$source} reports checkout {$session->session_uuid} ({$session->amount} {$session->currency}) as paid after it was {$closedAs}. "
                .($mapping
                    ? "Order {$mapping->shopify_order_name} was placed. Check the shopper did not also pay in another checkout. "
                    : 'The order could not be placed yet; it is retried every 5 minutes. ')
                .$this->otherPaidCheckoutsText($this->otherPaidCheckouts($session)),
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'was' => $closedAs],
        );

        return $mapping;
    }

    /**
     * A PSP reports this transaction failed. The session fails only if it is the session's latest
     * transaction and no other one is paid (e.g. a late Tabby rejection after a Tap payment).
     */
    public function failFromPsp(CheckoutSession $session, PaymentTransaction $transaction, string $reason): void
    {
        $latestId = $session->paymentTransactions()->max('id');
        $paidElsewhere = $session->paymentTransactions()
            ->whereKeyNot($transaction->id)
            ->whereIn('status', [PaymentTransaction::STATUS_AUTHORIZED, PaymentTransaction::STATUS_CAPTURED])
            ->exists();

        if ((int) $latestId !== (int) $transaction->id || $paidElsewhere) {
            Log::info('Failed payment left the session open: another payment on it is newer or paid', [
                'session_uuid' => $session->session_uuid,
                'transaction_id' => $transaction->id,
                'reason' => $reason,
            ]);

            return;
        }

        $this->fail($session, $reason);
    }

    /**
     * Place the order for a paid (authorized or captured) session and close it as order_created.
     *
     * @throws OrderPlacementInProgressException
     */
    public function finishOrder(CheckoutSession $session, PaymentTransaction $transaction): ShopifyOrderMapping
    {
        $mapping = $this->placeOrder($session, $transaction);

        $session = $session->fresh();
        if (! $session->isInState(CheckoutSession::STATUS_ORDER_CREATED)) {
            $this->transition($session, CheckoutSession::STATUS_CAPTURED);
            $this->transition($session->fresh(), CheckoutSession::STATUS_ORDER_CREATED);
        }

        // Marked paid on a retry: nothing left for staff.
        CheckoutSession::whereKey($session->id)
            ->where('status', CheckoutSession::STATUS_ORDER_CREATED)
            ->where('review_reason', CheckoutSession::REVIEW_MARK_PAID_FAILED)
            ->update(['needs_review_at' => null, 'review_reason' => null, 'updated_at' => now()]);

        return $mapping;
    }

    /**
     * Create a new checkout session with idempotency support.
     *
     * @param  string|null  $subtotal  Basket subtotal after discounts, before delivery (session currency).
     *                                 Falls back to $amount when the app does not send it.
     * @param  string|null  $country  The shopper's country (card 9.5), which payment providers are checked against.
     *
     * @throws CurrencyNotSupportedException
     * @throws MinimumOrderNotMetException
     * @throws ProviderNotAvailableInCountryException
     */
    public function createSession(
        Tenant $tenant,
        array $lineItems,
        array $customer,
        array $shippingAddress,
        string $idempotencyKey,
        string $currency,
        string $amount,
        ?string $shopifyCartId = null,
        ?string $fallbackUrl = null,
        ?string $subtotal = null,
        ?string $customerId = null,
        ?string $country = null,
    ): CheckoutSession {
        // Check for existing session with same idempotency key
        $existing = CheckoutSession::where('tenant_id', $tenant->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        $country = $country !== null ? strtoupper($country) : null;
        $this->ensureCurrencySupported($tenant, strtoupper($currency));
        $this->ensureProviderInCountry($tenant, $country, strtoupper($currency));
        $this->ensureMinimumOrder($tenant, $subtotal ?? $amount, strtoupper($currency));

        return DB::transaction(function () use (
            $tenant, $lineItems, $customer, $shippingAddress,
            $idempotencyKey, $currency, $amount, $shopifyCartId, $fallbackUrl, $customerId, $country
        ) {
            // Double-check inside transaction to prevent race conditions
            $existing = CheckoutSession::where('tenant_id', $tenant->id)
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return $existing;
            }

            return CheckoutSession::create([
                'tenant_id' => $tenant->id,
                'session_uuid' => Str::uuid()->toString(),
                'idempotency_key' => $idempotencyKey,
                'status' => CheckoutSession::STATUS_PENDING,
                'amount' => $amount,
                'currency' => strtoupper($currency),
                'country' => $country,
                'customer_email' => filled($customer['email'] ?? null) ? $customer['email'] : GuestEmail::forTenant($tenant),
                'customer_email_is_guest_fallback' => ! filled($customer['email'] ?? null),
                'customer_phone' => $customer['phone'],
                'customer_id' => $customerId,
                'shipping_address' => $shippingAddress,
                'line_items' => $lineItems,
                'shopify_cart_id' => $shopifyCartId,
                'fallback_url' => $fallbackUrl,
                'expires_at' => now()->addMinutes(30),
            ]);
        });
    }

    /**
     * Card 9.1: the currency must be one the client's countries pay in (once read from the store).
     * Card 9.5: which providers take it is advice for the portal only, never a refusal.
     *
     * @throws CurrencyNotSupportedException
     */
    private function ensureCurrencySupported(Tenant $tenant, string $currency): void
    {
        if (ClientCountries::hasStored($tenant) && ! in_array($currency, ClientCountries::currencies($tenant), true)) {
            throw new CurrencyNotSupportedException($currency);
        }
    }

    /**
     * Card 9.5: at least one of the client's switched-on providers is shown in the shopper's country.
     * A client without providers, or a session without a country, is not checked.
     *
     * @throws ProviderNotAvailableInCountryException
     */
    private function ensureProviderInCountry(Tenant $tenant, ?string $country, string $currency): void
    {
        $gateways = $tenant->paymentGateways()->where('is_enabled', true)->get();

        if ($country !== null && $gateways->isNotEmpty() && ! $gateways->contains(fn (PaymentGateway $gateway) => $gateway->isShownIn($country))) {
            throw new ProviderNotAvailableInCountryException($country, currency: $currency);
        }
    }

    /**
     * Card M3.1: the client's minimum order (portal > Checkout options). No setting, no check.
     * The setting is in minor units of checkout.currency; a session in another currency can't be
     * compared, so it is let through and logged rather than blocked on a guess.
     *
     * @throws MinimumOrderNotMetException
     */
    private function ensureMinimumOrder(Tenant $tenant, string $subtotal, string $currency): void
    {
        $checkout = AppConfiguration::where('tenant_id', $tenant->id)->value('config')['checkout'] ?? [];
        $minimum = $checkout['minimum_order_amount'] ?? null;

        if (! is_int($minimum) || $minimum <= 0) {
            return;
        }

        $minimumCurrency = strtoupper($checkout['currency'] ?? CurrencyExponent::DEFAULT_CURRENCY);

        if ($minimumCurrency !== $currency) {
            Log::warning('Minimum order not checked: session currency differs from the minimum order currency', [
                'tenant_id' => $tenant->id,
                'session_currency' => $currency,
                'minimum_order_currency' => $minimumCurrency,
            ]);

            return;
        }

        if (CurrencyExponent::compare($subtotal, $minimum, $currency) < 0) {
            $exponent = CurrencyExponent::for($currency);

            throw new MinimumOrderNotMetException(
                minimumAmount: $minimum,
                subtotalAmount: (int) bcmul($subtotal, bcpow('10', (string) $exponent), 0),
                currency: $currency,
            );
        }
    }

    /**
     * Find a session by UUID scoped to a tenant.
     */
    public function findByUuid(Tenant $tenant, string $sessionUuid): ?CheckoutSession
    {
        return CheckoutSession::where('tenant_id', $tenant->id)
            ->where('session_uuid', $sessionUuid)
            ->first();
    }

    /**
     * Transition to failed with a reason.
     */
    public function fail(CheckoutSession $session, string $reason): CheckoutSession
    {
        if (! $session->canTransitionTo(CheckoutSession::STATUS_FAILED)) {
            return $session;
        }

        // Only from the state we read, like transition().
        $moved = CheckoutSession::whereKey($session->id)
            ->where('status', $session->status)
            ->update([
                'status' => CheckoutSession::STATUS_FAILED,
                'failure_reason' => $reason,
                'updated_at' => now(),
            ]);

        if ($moved === 0) {
            Log::warning('Fail lost a race: session moved on', ['session_uuid' => $session->session_uuid, 'reason' => $reason]);
        }

        $this->reload($session);

        return $session;
    }
}
