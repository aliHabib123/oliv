<?php

namespace App\Services\Checkout;

use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\MinimumOrderNotMetException;
use App\Exceptions\OrderPlacementInProgressException;
use App\Models\AppConfiguration;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Order;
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
     * re-read under the lock: a session handed to staff meanwhile gets no store order.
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
                $status = CheckoutSession::whereKey($session->id)->value('status');

                if (! in_array($status, [CheckoutSession::STATUS_AUTHORIZED, CheckoutSession::STATUS_CAPTURED], true)) {
                    throw new InvalidStateTransitionException(
                        currentState: (string) $status,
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
     * @throws InvalidStateTransitionException when the session was closed or moved on meanwhile
     */
    public function recordPaid(CheckoutSession $session, PaymentTransaction $transaction, string $pspStatus, string $source): CheckoutSession
    {
        if ($pspStatus === 'authorized') {
            $transaction->update(['status' => PaymentTransaction::STATUS_AUTHORIZED, 'authorized_at' => now()]);
            $session = $this->transition($session, CheckoutSession::STATUS_AUTHORIZED);
        } else {
            $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED, 'captured_at' => now()]);
            $session = $this->markCaptured($session);
        }

        $this->releaseReviewFlag($session, $source);

        return $session;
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
                .'YottoCode places the order automatically (retried every 5 minutes if the store is down): do not create it by hand.',
            ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'was_flagged_for' => $reason],
        );

        return true;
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

        $this->finishFlaggedOrder($session, $transaction, $source);
    }

    /**
     * A PSP webhook, callback or verify call reports the payment captured. Confirm or
     * checkout:expire-sessions places the order.
     */
    public function captureFromPsp(CheckoutSession $session, PaymentTransaction $transaction, string $source): void
    {
        try {
            $session = $this->markCaptured($session);
        } catch (InvalidStateTransitionException $e) {
            Log::warning("{$source}: state transition failed", ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);
            $this->paidOnClosedSession($session, $transaction, $source);

            return;
        }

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
                    ? "Order {$mapping->shopify_order_name} was placed. Check the shopper did not also pay in another checkout."
                    : 'The order could not be placed yet; it is retried every 5 minutes.'),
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

        return $mapping;
    }

    /**
     * Create a new checkout session with idempotency support.
     *
     * @param  string|null  $subtotal  Basket subtotal after discounts, before delivery (session currency).
     *                                 Falls back to $amount when the app does not send it.
     *
     * @throws MinimumOrderNotMetException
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
    ): CheckoutSession {
        // Check for existing session with same idempotency key
        $existing = CheckoutSession::where('tenant_id', $tenant->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            return $existing;
        }

        $this->ensureMinimumOrder($tenant, $subtotal ?? $amount, strtoupper($currency));

        return DB::transaction(function () use (
            $tenant, $lineItems, $customer, $shippingAddress,
            $idempotencyKey, $currency, $amount, $shopifyCartId, $fallbackUrl, $customerId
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
