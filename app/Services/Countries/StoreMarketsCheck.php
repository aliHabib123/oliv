<?php

namespace App\Services\Countries;

use App\Models\CountrySettings;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Support\Facades\Log;

/**
 * Card 9.1: reads the countries the client's store sells to and stores them on the client
 * (CountrySettings), on connect (CheckStoreMarkets) and nightly (commerce:check-markets). Country
 * names are read in each of the client's languages. A store that can't be read, or that names no
 * country, keeps the last answer: check() answers null for the first and an empty StoreMarkets for
 * the second.
 */
class StoreMarketsCheck
{
    public function __construct(
        private CommerceManager $commerce,
    ) {}

    /**
     * The store's answer in the client's default language (stored unless it names no country), or null
     * when the store isn't connected or couldn't be read.
     */
    public function check(Tenant $tenant): ?StoreMarkets
    {
        if (blank($tenant->shopify_shop_domain) || blank($tenant->shopify_admin_token)) {
            return null;
        }

        $store = $this->commerce->forTenant($tenant);
        $answers = [];

        try {
            foreach (self::languages($tenant) as $language) {
                $answers[$language] = $store->withContext(new CommerceContext($language))->storeMarkets();
            }
        } catch (CommerceException $exception) {
            Log::warning('Store countries not checked', ['tenant_id' => $tenant->id, 'error' => $exception->getMessage()]);

            return null;
        }

        $markets = reset($answers);

        if ($markets->countries === []) {
            Log::warning('Store countries not stored: the store named none', ['tenant_id' => $tenant->id]);

            return $markets;
        }

        $countries = array_map(fn (StoreCountry $country) => [
            'code' => $country->code,
            'name' => array_map(
                fn (StoreMarkets $answer) => collect($answer->countries)->firstWhere('code', $country->code)?->name ?? $country->name,
                $answers,
            ),
            'currency' => $country->currency,
            'currency_symbol' => $country->currencySymbol,
        ], $markets->countries);

        $codes = array_column($countries, 'code');
        CountrySettings::saveFor($tenant, [
            'store_countries' => $countries,
            'store_default_country' => in_array($markets->defaultCountry, $codes, true) ? $markets->defaultCountry : null,
            'store_checked_at' => now(),
        ]);

        return $markets;
    }

    /**
     * The client's languages the app can ask the store in, default first.
     *
     * @return list<string>
     */
    private static function languages(Tenant $tenant): array
    {
        $languages = array_map(fn (string $code) => strtolower(explode('-', $code)[0]), ClientLanguages::codesOf($tenant));
        $languages = array_values(array_unique(array_intersect($languages, CommerceContext::languages())));

        return $languages === [] ? [ClientLanguages::fallback()] : $languages;
    }
}
