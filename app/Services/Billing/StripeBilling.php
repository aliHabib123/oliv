<?php

namespace App\Services\Billing;

use Stripe\Checkout\Session as StripeSession;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

/**
 * The Stripe calls of the platform subscription (sign-up and its webhook), in one place so tests
 * can swap them for a fake. Unrelated to the shoppers' checkout payment providers.
 */
class StripeBilling
{
    public function createCheckoutSession(array $params): StripeSession
    {
        $this->authenticate();

        return StripeSession::create($params);
    }

    public function checkoutSession(string $id): StripeSession
    {
        $this->authenticate();

        return StripeSession::retrieve($id);
    }

    /** With each item's product, whose metadata names our add-on (addon_id). */
    public function subscription(string $id): StripeSubscription
    {
        $this->authenticate();

        return StripeSubscription::retrieve(['id' => $id, 'expand' => ['items.data.price.product']]);
    }

    /**
     * A Checkout session's line items, each with its product (metadata addon_id for add-ons).
     *
     * @return list<object>
     */
    public function checkoutLineItems(string $sessionId): array
    {
        $this->authenticate();

        return StripeSession::allLineItems($sessionId, ['limit' => 100, 'expand' => ['data.price.product']])->data;
    }

    /** Paid per Stripe: completed and paid (or nothing to pay, e.g. a 100% coupon). */
    public static function isPaid(object $session): bool
    {
        return ($session->status ?? null) === 'complete'
            && in_array($session->payment_status ?? null, ['paid', 'no_payment_required'], true);
    }

    private function authenticate(): void
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }
}
