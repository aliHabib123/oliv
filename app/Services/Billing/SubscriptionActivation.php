<?php

namespace App\Services\Billing;

use App\Enums\AddonUnit;
use App\Mail\WelcomeEmail;
use App\Models\Addon;
use App\Models\AddonPurchase;
use App\Models\Subscription;
use App\Models\TenantAddon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Card 6.8: activates a sign-up once Stripe says its Checkout session is paid: the subscription
 * and the client become active, the chosen add-ons are recorded (recurring ones as client add-ons,
 * card 7.2's one-time extras as purchases) and the owner gets the welcome email. Both the Stripe
 * webhook (checkout.session.completed) and the success page call it, in whichever order they
 * arrive; only the first activates, so the welcome email goes out once.
 */
class SubscriptionActivation
{
    public function __construct(private StripeBilling $stripe) {}

    /** True when this call activated the subscription; false when unpaid or already active. */
    public function activate(object $session): bool
    {
        if (! StripeBilling::isPaid($session)) {
            return false;
        }

        $subscription = Subscription::query()
            ->whereKey($session->metadata->subscription_id ?? null)
            ->where('tenant_id', $session->metadata->tenant_id ?? null)
            ->first();

        if (! $subscription) {
            Log::error('Stripe checkout session has no matching sign-up', ['session_id' => $session->id ?? null]);

            return false;
        }

        if ($subscription->status !== 'pending_payment') {
            return false;
        }

        $extras = $this->paidExtras($subscription, $session);
        // An add-on charged once at Checkout is never subscribed to, even if staff made it recurring since.
        $addonItems = array_diff_key($this->addonItems($subscription, $session->subscription ?? null), array_flip(array_filter(array_column($extras, 'addon_id'))));

        $activated = DB::transaction(function () use ($subscription, $session, $addonItems, $extras): bool {
            $locked = Subscription::whereKey($subscription->id)->lockForUpdate()->first();

            if ($locked->status !== 'pending_payment') {
                return false;
            }

            $locked->update([
                'status' => 'active',
                'stripe_subscription_id' => $session->subscription ?? null,
                'activated_at' => now(),
            ]);
            $locked->tenant->update(['status' => 'active']);

            foreach ($addonItems as $addonId => $stripeItemId) {
                TenantAddon::create([
                    'tenant_id' => $locked->tenant_id,
                    'addon_id' => $addonId,
                    'stripe_subscription_item_id' => $stripeItemId,
                    'status' => 'active',
                    'subscribed_at' => now(),
                    'expires_at' => null,
                ]);
            }

            foreach ($extras as $extra) {
                AddonPurchase::firstOrCreate(
                    ['stripe_checkout_session_id' => $session->id, 'addon_id' => $extra['addon_id'], 'addon_name' => $extra['addon_name']],
                    $extra + ['tenant_id' => $locked->tenant_id, 'source' => AddonPurchase::SOURCE_SIGN_UP, 'paid_at' => now()],
                );
            }

            return true;
        });

        if (! $activated) {
            return false;
        }

        Log::info('Subscription activated', [
            'subscription_id' => $subscription->id,
            'stripe_subscription_id' => $session->subscription ?? null,
        ]);

        $this->sendWelcome($subscription->fresh('tenant'));

        return true;
    }

    /**
     * The chosen add-ons, each with its Stripe subscription item (matched by the addon_id on the
     * item's product). The caller leaves out those Checkout charged once (paidExtras).
     *
     * @return array<int, string|null> addon id => Stripe subscription item id
     */
    private function addonItems(Subscription $subscription, ?string $stripeSubscriptionId): array
    {
        $addonIds = Addon::whereIn('id', array_keys($subscription->selectedAddonQuantities()))->pluck('id');

        if ($addonIds->isEmpty()) {
            return [];
        }

        $itemsByAddon = [];

        foreach ($stripeSubscriptionId ? $this->stripe->subscription($stripeSubscriptionId)->items->data : [] as $item) {
            if ($addonId = self::addonIdOf($item)) {
                $itemsByAddon[$addonId] ??= $item->id;
            }
        }

        return $addonIds->mapWithKeys(fn (int $addonId) => [$addonId => $itemsByAddon[$addonId] ?? null])->all();
    }

    /**
     * The one-time extras charged on the sign-up's first invoice, as Stripe charged and named them:
     * every Checkout line without `recurring` that carries an add-on (product metadata), whatever
     * staff have done to that add-on since.
     *
     * @return list<array<string, mixed>>
     */
    private function paidExtras(Subscription $subscription, object $session): array
    {
        if ($subscription->selectedAddonQuantities() === []) {
            return [];
        }

        $paid = [];

        foreach ($this->stripe->checkoutLineItems($session->id) as $item) {
            $addonId = self::addonIdOf($item);

            if (! $addonId || ($item->price->recurring ?? null)) {
                continue;
            }

            $metadata = $item->price->product->metadata;

            $paid[] = [
                'addon_id' => Addon::whereKey($addonId)->value('id'),
                'addon_name' => (string) ($metadata->addon_name ?? $item->description ?? 'Extra'),
                'unit' => AddonUnit::tryFrom((string) ($metadata->unit ?? '')) ?? AddonUnit::Once,
                'quantity' => (int) $item->quantity,
                'amount' => $item->amount_total / 100,
                'currency' => strtoupper($item->currency),
            ];
        }

        return $paid;
    }

    /** Our add-on id on a Stripe subscription item or Checkout line item (its product's metadata). */
    private static function addonIdOf(object $item): ?int
    {
        $product = $item->price->product ?? null;
        $addonId = is_object($product) ? ($product->metadata->addon_id ?? null) : null;

        return filled($addonId) ? (int) $addonId : null;
    }

    private function sendWelcome(Subscription $subscription): void
    {
        $owners = $subscription->tenant->owners()->get();

        if ($owners->isEmpty()) {
            Log::warning('Subscription activated; the client has no owner to welcome', ['tenant_id' => $subscription->tenant_id]);
        }

        foreach ($owners as $owner) {
            Mail::to($owner)->queue(new WelcomeEmail($subscription->tenant, $owner->name));
        }
    }
}
