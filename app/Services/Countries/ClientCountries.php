<?php

namespace App\Services\Countries;

use App\Models\CountrySettings;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Card 9.1: the countries a client's app offers, served by GET /v1/catalog/countries and used by
 * ResolveCommerceContext and the payment options.
 *
 * They are the store's countries (CountrySettings, read by StoreMarketsCheck) that the client picked
 * on Store details > Countries, in the store's order; all of them until the client picks. The default
 * is the client's pick, else the store's default, else the first one offered. With nothing read from
 * the store yet the client has no countries and the store's own defaults apply, as before 9.1.
 * Cached per client and kept for the request (ClientCountriesMemo); CountrySettings forgets both on save.
 */
class ClientCountries
{
    private const CACHE_TTL = 3600;

    public static function cacheKey(int $tenantId): string
    {
        return "client_countries:{$tenantId}";
    }

    public static function forget(int $tenantId): void
    {
        Cache::forget(self::cacheKey($tenantId));
        app(ClientCountriesMemo::class)->forget($tenantId);
    }

    /**
     * The store's countries, store order.
     *
     * @return list<array{code: string, name: array<string, string>, currency: string, currency_symbol: ?string}>
     */
    public static function storeCountries(Tenant $tenant): array
    {
        return self::stored($tenant)['store'];
    }

    public static function hasStored(Tenant $tenant): bool
    {
        return self::storeCountries($tenant) !== [];
    }

    /**
     * The countries the app offers, store order.
     *
     * @return list<array{code: string, name: array<string, string>, currency: string, currency_symbol: ?string}>
     */
    public static function of(Tenant $tenant): array
    {
        $stored = self::stored($tenant);
        $picked = $stored['offered'];

        if ($picked === null) {
            return $stored['store'];
        }

        $offered = array_values(array_filter($stored['store'], fn (array $country) => in_array($country['code'], $picked, true)));

        return $offered === [] ? $stored['store'] : $offered;
    }

    /**
     * @return list<string>
     */
    public static function codesOf(Tenant $tenant): array
    {
        return array_column(self::of($tenant), 'code');
    }

    public static function defaultOf(Tenant $tenant): ?string
    {
        $codes = self::codesOf($tenant);
        $stored = self::stored($tenant);

        foreach ([$stored['default'], $stored['store_default']] as $code) {
            if ($code !== null && in_array($code, $codes, true)) {
                return $code;
            }
        }

        return $codes[0] ?? null;
    }

    /**
     * The shopper's country: the one asked for when the app offers it, else the default. Unchanged
     * while the client has no countries.
     */
    public static function resolve(Tenant $tenant, ?string $country): ?string
    {
        $codes = self::codesOf($tenant);

        if ($codes === []) {
            return $country;
        }

        return in_array($country, $codes, true) ? $country : self::defaultOf($tenant);
    }

    /** The currency shoppers in an offered country pay in, or null. */
    public static function currencyOf(Tenant $tenant, ?string $country): ?string
    {
        return collect(self::of($tenant))->firstWhere('code', $country)['currency'] ?? null;
    }

    /**
     * Currencies of the offered countries.
     *
     * @return list<string>
     */
    public static function currencies(Tenant $tenant): array
    {
        return array_values(array_unique(array_column(self::of($tenant), 'currency')));
    }

    /**
     * A country's name in a language: that language's, else the client's default language's, else any.
     *
     * @param  array{code: string, name: array<string, string>}  $country
     */
    public static function name(array $country, ?string $language, Tenant $tenant): string
    {
        $names = $country['name'];

        return $names[$language ?? ''] ?? $names[ClientLanguages::defaultOf($tenant)] ?? (reset($names) ?: $country['code']);
    }

    /**
     * The client's pick on Store details > Countries: which of the store's countries the app offers, in
     * the store's order, and the default, which is always offered. Countries the store adds later start off.
     *
     * @param  list<string>  $codes
     *
     * @throws InvalidArgumentException when no store country is picked or the default isn't one of them
     */
    public static function offer(Tenant $tenant, array $codes, string $default): void
    {
        $codes = array_values(array_intersect(array_column(self::storeCountries($tenant), 'code'), [...$codes, $default]));

        if ($codes === []) {
            throw new InvalidArgumentException('Turn on at least one country.');
        }

        if (! in_array($default, $codes, true)) {
            throw new InvalidArgumentException('Pick a default country from your store\'s countries.');
        }

        CountrySettings::saveFor($tenant, ['offered_countries' => $codes, 'default_country' => $default]);
    }

    /** The flag emoji of an ISO 3166-1 alpha-2 code ("AE" => "🇦🇪"). */
    public static function flag(string $code): string
    {
        return implode('', array_map(fn (string $letter) => mb_chr(0x1F1E6 + ord($letter) - ord('A')), str_split(strtoupper($code))));
    }

    /**
     * @return array{store: list<array{code: string, name: array<string, string>, currency: string, currency_symbol: ?string}>, store_default: ?string, offered: ?list<string>, default: ?string}
     */
    private static function stored(Tenant $tenant): array
    {
        // Card 9.3 QA: once per request (ClientCountriesMemo), however many items are targeted.
        return app(ClientCountriesMemo::class)->remember($tenant->id, fn (): array => self::fromCache($tenant));
    }

    /**
     * @return array{store: list<array{code: string, name: array<string, string>, currency: string, currency_symbol: ?string}>, store_default: ?string, offered: ?list<string>, default: ?string}
     */
    private static function fromCache(Tenant $tenant): array
    {
        return Cache::remember(self::cacheKey($tenant->id), self::CACHE_TTL, function () use ($tenant): array {
            $settings = CountrySettings::where('tenant_id', $tenant->id)->first();
            $store = array_values(array_filter(
                is_array($settings?->store_countries) ? $settings->store_countries : [],
                fn ($country) => is_array($country) && is_string($country['code'] ?? null) && is_string($country['currency'] ?? null) && is_array($country['name'] ?? null),
            ));

            return [
                'store' => array_map(fn (array $country) => [
                    'code' => $country['code'],
                    'name' => $country['name'],
                    'currency' => $country['currency'],
                    'currency_symbol' => $country['currency_symbol'] ?? null,
                ], $store),
                'store_default' => $settings?->store_default_country,
                'offered' => is_array($settings?->offered_countries) ? array_values(array_filter($settings->offered_countries, 'is_string')) : null,
                'default' => $settings?->default_country,
            ];
        });
    }
}
