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
     * Get addon pricing for specific country and billing period
     */
    public function getAddonPricing(int $addonId, string $countryCode, string $billingPeriod): ?array
    {
        $pricing = AddonPricing::where('addon_id', $addonId)
            ->where('country_code', $countryCode)
            ->where('is_active', true)
            ->with('country', 'addon')
            ->first();

        if (! $pricing) {
            return null;
        }

        $price = $billingPeriod === 'yearly' ? $pricing->yearly_price : $pricing->monthly_price;
        $stripePriceId = $pricing->getStripePriceId($billingPeriod);

        return [
            'price' => $price,
            'formatted_price' => $pricing->country->formatPrice($price),
            'currency' => $pricing->country->currency,
            'symbol' => $pricing->country->symbol,
            'stripe_price_id' => $stripePriceId,
            'billing_period' => $billingPeriod,
            'addon' => $pricing->addon,
        ];
    }

    /**
     * Get all addons with pricing for specific country
     */
    public function getAddonsWithPricing(string $countryCode, string $billingPeriod = 'monthly')
    {
        $addons = Addon::where('is_active', true)->get();

        return $addons->mapWithKeys(function ($addon) use ($countryCode, $billingPeriod) {
            $pricing = $this->getAddonPricing($addon->id, $countryCode, $billingPeriod);

            return [$addon->id => $pricing];
        })->toArray();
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
