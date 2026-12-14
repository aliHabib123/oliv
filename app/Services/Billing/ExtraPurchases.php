<?php

namespace App\Services\Billing;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use App\Mail\ExtraReceiptEmail;
use App\Models\Addon;
use App\Models\AddonPurchase;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CountryPricingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Card 7.2: a client buys a one-time extra from the Extras page, as often as needed, through
 * Stripe Checkout in payment mode. The purchase is recorded only once Stripe says the session is
 * paid, from the webhook (checkout.session.completed) or the return to the Extras page, whichever
 * comes first; it is recorded and receipted once.
 */
class ExtraPurchases
{
    public const PURPOSE = 'extra_purchase';

    public function __construct(
        private StripeBilling $stripe,
        private CountryPricingService $pricing,
    ) {}

    /** The client's pricing country: their sign-up's, else the default. */
    public function countryFor(Tenant $tenant): string
    {
        return $tenant->subscriptions()->latest('id')->value('country_code') ?? $this->pricing->defaultCountry();
    }

    /**
     * Active one-time extras with their price in the client's country; on-request extras have none.
     * Extras not priced there are left out.
     *
     * @return Collection<int, array{addon: Addon, pricing: array|null}>
     */
    public function offers(Tenant $tenant): Collection
    {
        $country = $this->countryFor($tenant);

        return Addon::where('is_active', true)
            ->where('billing_type', AddonBillingType::OneTime)
            ->with(['countryPricing' => fn ($query) => $query->where('country_code', $country)->active()->with('country')])
            ->orderBy('name')
            ->get()
            ->map(fn (Addon $addon) => ['addon' => $addon, 'pricing' => $this->pricing->getAddonPricing($addon, $country, 'monthly')])
            ->filter(fn (array $offer) => $offer['addon']->priced_on_request || $offer['pricing'])
            ->values();
    }

    /**
     * The Stripe Checkout page (payment mode) for $quantity of an extra, which returns to
     * $returnUrl with the session id (or with cancelled=1).
     *
     * @throws ExtraNotBuyable
     */
    public function checkoutUrl(Tenant $tenant, User $buyer, Addon $addon, mixed $quantity, string $returnUrl): string
    {
        $pricing = $addon->isOneTime() ? $this->pricing->getAddonPricing($addon, $this->countryFor($tenant), 'monthly') : null;

        if (! $pricing) {
            throw new ExtraNotBuyable($addon->priced_on_request ? "{$addon->name} is priced on request; ask us for a price." : "{$addon->name} can't be bought online.");
        }

        if ($error = $addon->quantityError($quantity)) {
            throw new ExtraNotBuyable($error);
        }

        $quantity = (int) $quantity;
        // Everything the purchase is recorded from, so staff changing or deleting the add-on
        // before Stripe confirms the payment can't lose it.
        $metadata = [
            'purpose' => self::PURPOSE,
            'tenant_id' => $tenant->id,
            'quantity' => $quantity,
            'user_id' => $buyer->id,
        ] + CountryPricingService::addonMetadata($addon);
        $separator = str_contains($returnUrl, '?') ? '&' : '?';

        return $this->stripe->createCheckoutSession([
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => [$this->pricing->getAddonLineItem($pricing, $quantity)],
            'success_url' => $returnUrl.$separator.'session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $returnUrl.$separator.'cancelled=1',
            'customer_email' => $buyer->email,
            'client_reference_id' => $tenant->id,
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
        ])->url;
    }

    /** True for a Checkout session of an extra bought from the Extras page. */
    public static function isExtraPurchase(object $session): bool
    {
        return ($session->mode ?? null) === 'payment' && ($session->metadata->purpose ?? null) === self::PURPOSE;
    }

    /**
     * Records a paid Extras-page session and emails the owners a receipt. Null when the session
     * isn't a paid extra purchase or was already recorded.
     */
    public function record(object $session): ?AddonPurchase
    {
        if (! self::isExtraPurchase($session) || ! StripeBilling::isPaid($session)) {
            return null;
        }

        $metadata = $session->metadata;
        $tenant = Tenant::find($metadata->tenant_id ?? null);

        if (! $tenant || blank($metadata->addon_id ?? null)) {
            Log::error('Stripe extra purchase: client or add-on missing', ['session_id' => $session->id ?? null]);

            return null;
        }

        if (AddonPurchase::where('stripe_checkout_session_id', $session->id)->exists()) {
            return null;
        }

        try {
            $purchase = AddonPurchase::create([
                'tenant_id' => $tenant->id,
                'addon_id' => Addon::whereKey($metadata->addon_id)->value('id'),
                // With the session id, unique: a webhook racing the return page records it once.
                'addon_key' => (string) $metadata->addon_id,
                'user_id' => User::whereKey($metadata->user_id ?? null)->value('id'),
                'addon_name' => (string) ($metadata->addon_name ?? 'Extra'),
                'unit' => AddonUnit::tryFrom((string) ($metadata->unit ?? '')) ?? AddonUnit::Once,
                'quantity' => (int) ($metadata->quantity ?? 1),
                'amount' => ($session->amount_total ?? 0) / 100,
                'currency' => strtoupper($session->currency ?? ''),
                'source' => AddonPurchase::SOURCE_EXTRAS,
                'stripe_checkout_session_id' => $session->id,
                'paid_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        Log::info('Extra purchased', ['tenant_id' => $tenant->id, 'addon_id' => $purchase->addon_id, 'purchase_id' => $purchase->id]);

        foreach ($tenant->owners()->get() as $owner) {
            Mail::to($owner)->queue(new ExtraReceiptEmail($tenant, $owner->name, [
                'extra' => $purchase->addon_name,
                'quantity' => $purchase->quantityLabel(),
                'amount' => $purchase->formattedAmount(),
                'paid_at' => $purchase->paid_at->toFormattedDateString(),
            ]));
        }

        return $purchase;
    }
}
