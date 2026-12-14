<?php

namespace App\Services;

use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\Country;
use App\Models\Package;
use App\Models\PackagePricing;

class CountryPricingService
{
    /**
     * Get country from session or the default pricing country
     */
    public function getCurrentCountry(): string
    {
        return session('country', $this->defaultCountry());
    }

    public function defaultCountry(): string
    {
        return config('yottocode.pricing_country', 'AE');
    }

    /**
     * Set country in session
     */
    public function setCountry(string $countryCode): void
    {
        session(['country' => $countryCode]);
    }

    /**
     * Get all active countries
     */
    public function getActiveCountries()
    {
        return Country::active()->ordered()->get();
    }

    /**
     * Get a plan's pricing for specific country and billing period
     */
    public function getPackagePricing(Package|int $package, string $countryCode, string $billingPeriod): ?array
    {
        $pricing = PackagePricing::where('package_id', $package instanceof Package ? $package->id : $package)
            ->where('country_code', $countryCode)
            ->where('is_active', true)
            ->with('country')
            ->first();

        if (! $pricing) {
            return null;
        }

        $price = $billingPeriod === 'yearly' ? $pricing->yearly_price : $pricing->monthly_price;
        $stripePriceId = $pricing->getStripePriceId($billingPeriod);

        return [
            'price' => $price,
            'formatted_price' => $pricing->country->formatPrice($price),
            'setup_fee' => (float) $pricing->setup_fee,
            'currency' => $pricing->country->currency,
            'symbol' => $pricing->country->symbol,
            'label' => $pricing->country->priceLabel(),
            'stripe_price_id' => $stripePriceId,
            'billing_period' => $billingPeriod,
        ];
    }

    /**
     * Stripe Checkout line item for the one-time setup fee, or null when there is none.
     * In subscription mode a line item without `recurring` is charged on the first invoice only.
     */
    public function getSetupFeeLineItem(array $packagePricing): ?array
    {
        $setupFee = (float) ($packagePricing['setup_fee'] ?? 0);

        if ($setupFee <= 0) {
            return null;
        }

        return [
            'price_data' => [
                'currency' => strtolower($packagePricing['currency']),
                'product_data' => [
                    'name' => 'One-time set-up fee',
                ],
                'unit_amount' => $this->minorUnits($setupFee),
            ],
            'quantity' => 1,
        ];
    }

    /**
     * An amount in Stripe's minor units (cents), rounded: 19.99 is 1999, not 1998.
     */
    public function minorUnits(float|string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /**
     * Whole percent a plan's yearly price saves on twelve monthly payments, or 0.
     */
    public function yearlySavingPercent(float|string $monthlyPrice, float|string $yearlyPrice): int
    {
        $twelveMonths = (float) $monthlyPrice * 12;

        if ($twelveMonths <= 0 || (float) $yearlyPrice >= $twelveMonths) {
            return 0;
        }

        return (int) round(($twelveMonths - (float) $yearlyPrice) / $twelveMonths * 100);
    }

    /**
     * Whole months a plan's yearly price gives free against twelve monthly payments (14,289 a year
     * against 1,299 a month is 1), or 0 when the saving isn't a whole number of months.
     */
    public function yearlyFreeMonths(float|string $monthlyPrice, float|string $yearlyPrice): int
    {
        $monthly = (float) $monthlyPrice;

        if ($monthly <= 0) {
            return 0;
        }

        $saved = $monthly * 12 - (float) $yearlyPrice;
        $months = (int) round($saved / $monthly);

        return $months >= 1 && abs($saved - $months * $monthly) < 1 ? $months : 0;
    }

    /**
     * What the sign-up page shows for one plan priced in a country: both periods, the setup fee,
     * the yearly price per month and its saving, and the first year in total for each period.
     *
     * @return array{monthly: float, yearly: float, setup_fee: float, yearly_per_month: float, yearly_saving_percent: int, yearly_free_months: int, first_year: array{monthly: float, yearly: float}}
     */
    public function planOffer(PackagePricing $pricing): array
    {
        $monthly = (float) $pricing->monthly_price;
        $yearly = (float) $pricing->yearly_price;
        $setupFee = (float) $pricing->setup_fee;

        return [
            'monthly' => $monthly,
            'yearly' => $yearly,
            'setup_fee' => $setupFee,
            'yearly_per_month' => round($yearly / 12, 2),
            'yearly_saving_percent' => $this->yearlySavingPercent($monthly, $yearly),
            'yearly_free_months' => $this->yearlyFreeMonths($monthly, $yearly),
            'first_year' => [
                'monthly' => $monthly * 12 + $setupFee,
                'yearly' => $yearly + $setupFee,
            ],
        ];
    }

    /**
     * An amount for the sign-up page: whole amounts without decimals (1,299), others with two (185.55).
     */
    public static function displayAmount(float|string $amount): string
    {
        $amount = (float) $amount;

        return number_format($amount, fmod($amount, 1.0) == 0.0 ? 0 : 2);
    }

    /**
     * An add-on's pricing for a country and billing period: the one-time price for an extra, else
     * the price for the period. Null when it can't be bought there (priced on request, inactive,
     * or not priced in the country).
     */
    public function getAddonPricing(Addon|int $addon, string $countryCode, string $billingPeriod): ?array
    {
        $addon = $addon instanceof Addon ? $addon : Addon::find($addon);

        if (! $addon || ! $addon->is_active || $addon->priced_on_request) {
            return null;
        }

        $pricing = $addon->relationLoaded('countryPricing')
            ? $addon->countryPricing->first(fn (AddonPricing $pricing) => $pricing->country_code === $countryCode && $pricing->is_active)
            : $addon->countryPricing()->where('country_code', $countryCode)->active()->with('country')->first();

        if (! $pricing) {
            return null;
        }

        $pricing->setRelation('addon', $addon);
        $price = $pricing->getPriceForPeriod($billingPeriod);

        if ($price === null) {
            return null;
        }

        return [
            'price' => $price,
            'formatted_price' => $pricing->country->formatPrice($price),
            'currency' => $pricing->country->currency,
            'symbol' => $pricing->country->symbol,
            'label' => $pricing->country->priceLabel(),
            'stripe_price_id' => $addon->isOneTime() ? null : $pricing->getStripePriceId($billingPeriod),
            'billing_period' => $billingPeriod,
            'one_time' => $addon->isOneTime(),
            'hourly' => $addon->isHourly(),
            'addon' => $addon,
        ];
    }

    /**
     * Stripe Checkout line item for $quantity of an add-on. A recurring add-on bills with the plan
     * every period; a one-time extra has no `recurring`, so it is charged on the first invoice only.
     */
    public function getAddonLineItem(array $addonPricing, int $quantity = 1): array
    {
        $addon = $addonPricing['addon'];
        $yearly = $addonPricing['billing_period'] === 'yearly';
        $name = $addon->name;
        $description = $addon->description;

        if ($addonPricing['hourly']) {
            $name .= ' (per hour)';
        } elseif (! $addonPricing['one_time'] && $yearly) {
            $name .= ' (Annual)';
            $description = 'Billed annually. '.$description;
        }

        $priceData = [
            'currency' => strtolower($addonPricing['currency']),
            // The add-on goes on the Stripe product, so its subscription item and its paid line are
            // matched back to it, and recorded as sold even if staff change it later (SubscriptionActivation).
            'product_data' => array_filter(['name' => $name, 'description' => $description]) + [
                'metadata' => self::addonMetadata($addon),
            ],
            'unit_amount' => $this->minorUnits($addonPricing['price']),
        ];

        if (! $addonPricing['one_time']) {
            $priceData['recurring'] = ['interval' => $yearly ? 'year' : 'month'];
        }

        return [
            'price_data' => $priceData,
            'quantity' => $quantity,
        ];
    }

    /**
     * The add-on as sold, for Stripe metadata: its id, name and (for a one-time extra) unit.
     *
     * @return array<string, string>
     */
    public static function addonMetadata(Addon $addon): array
    {
        return array_filter([
            'addon_id' => (string) $addon->id,
            'addon_name' => $addon->name,
            'unit' => $addon->isOneTime() ? $addon->unit?->value : null,
        ]);
    }

    /**
     * Pricing of every active add-on for a country, keyed by add-on id (null when it can't be
     * bought there), in a fixed number of queries.
     */
    public function getAddonsWithPricing(string $countryCode, string $billingPeriod = 'monthly'): array
    {
        return Addon::where('is_active', true)
            ->with(['countryPricing' => fn ($query) => $query->where('country_code', $countryCode)->active()->with('country')])
            ->get()
            ->mapWithKeys(fn (Addon $addon) => [$addon->id => $this->getAddonPricing($addon, $countryCode, $billingPeriod)])
            ->all();
    }

    /**
     * Validate country code
     */
    public function isValidCountry(string $countryCode): bool
    {
        return Country::where('code', $countryCode)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Get country by code
     */
    public function getCountry(string $countryCode): ?Country
    {
        return Country::where('code', $countryCode)
            ->where('is_active', true)
            ->first();
    }
}
