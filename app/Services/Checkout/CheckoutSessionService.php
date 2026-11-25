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
    ) {}

    /**
     * Create the store order for a paid session and mark it paid. The mapping is saved
     * as soon as the order exists, so a retry only repeats the mark-paid step. One
     * caller at a time per session; others get OrderPlacementInProgressException.
     *
     * @throws OrderPlacementInProgressException
     */
    public function placeOrder(CheckoutSession $session, PaymentTransaction $transaction): ShopifyOrderMapping
    {
        $lock = Cache::lock("checkout:place-order:{$session->id}", self::PLACE_ORDER_LOCK_SECONDS);

        if (! $lock->get()) {
            throw new OrderPlacementInProgressException($session->session_uuid);
        }

        try {
            $provider = $this->commerce->forTenant($session->tenant);

            $mapping = ShopifyOrderMapping::where('checkout_session_id', $session->id)->first()
                ?? $this->recordOrder($session, $transaction, $provider->createOrder($session));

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

        $updateData = ['status' => $toState];

        if ($toState === CheckoutSession::STATUS_FAILED) {
            $updateData['failure_reason'] = $updateData['failure_reason'] ?? null;
        }

        $session->update($updateData);

        return $session->fresh();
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

        $session->update([
            'status' => CheckoutSession::STATUS_FAILED,
            'failure_reason' => $reason,
        ]);

        return $session->fresh();
    }

    /**
     * Expire stale sessions that have been in payment_initiated for too long.
     */
    public function expireStale(): int
    {
        $sessions = CheckoutSession::where('status', CheckoutSession::STATUS_PAYMENT_INITIATED)
            ->where('expires_at', '<', now())
            ->get();

        $count = 0;
        foreach ($sessions as $session) {
            try {
                $this->transition($session, CheckoutSession::STATUS_EXPIRED);
                $count++;
            } catch (InvalidStateTransitionException $e) {
                Log::warning('Could not expire session', [
                    'session_uuid' => $session->session_uuid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $count;
    }
}
