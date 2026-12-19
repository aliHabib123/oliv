<?php

namespace App\Services\Countries;

use App\Models\Tenant;

/**
 * Card 9.3: content limited to some of the client's countries. Home and landing page sections,
 * landing pages, welcome screens and in-app messages store `countries`: ISO 3166-1 alpha-2 codes
 * from the countries the client offers (ClientCountries); empty or missing means all countries.
 *
 * Only offered countries are accepted when saving. A country the client stops offering later is
 * ignored when serving (and dropped on the next publish), so the item keeps its other countries;
 * when none are left the item is for all countries again, as it would be with none picked.
 *
 * The list stays on the server: the API serves each shopper only what is for their country
 * (X-Country, resolved by ResolveCommerceContext) and never sends `countries` to the app.
 */
class CountryTargeting
{
    public const KEY = 'countries';

    /**
     * The stored list: upper-case codes, each once. Anything that isn't a list of strings is kept as
     * it is, for errors() to refuse.
     */
    public static function normalize(mixed $countries): mixed
    {
        if ($countries === null) {
            return [];
        }

        if (! self::isList($countries)) {
            return $countries;
        }

        return array_values(array_unique(array_map(fn (string $code) => strtoupper(trim($code)), $countries)));
    }

    /**
     * Why the list can't be saved, or null: every code must be one of the countries the client offers.
     */
    public static function error(Tenant $tenant, mixed $countries): ?string
    {
        if ($countries === null || $countries === []) {
            return null;
        }

        if (! self::isList($countries)) {
            return 'Pick countries from the list.';
        }

        $offered = ClientCountries::codesOf($tenant);
        $unknown = array_values(array_diff($countries, $offered));

        if ($unknown === []) {
            return null;
        }

        return $offered === []
            ? 'Your app has no countries yet. Check Store details > Countries.'
            : 'Your app doesn’t offer '.implode(', ', $unknown).'. Pick from your app’s countries.';
    }

    /**
     * The picked countries the client still offers; empty means all countries.
     *
     * @return list<string>
     */
    public static function effective(Tenant $tenant, mixed $countries): array
    {
        if (! is_array($countries) || $countries === []) {
            return [];
        }

        return self::effectiveIn(ClientCountries::codesOf($tenant), $countries);
    }

    /**
     * Whether an item is shown in a country. Without a country (the client has none yet) everything is.
     */
    public static function allows(Tenant $tenant, mixed $countries, ?string $country): bool
    {
        return $country === null || ! is_array($countries) || $countries === []
            || self::allowsIn(ClientCountries::codesOf($tenant), $countries, $country);
    }

    /**
     * Items (arrays with an optional `countries` key) shown in a country, without the key; order kept.
     *
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    public static function filter(Tenant $tenant, array $items, ?string $country): array
    {
        $shown = [];
        // The client's countries once for the whole list (card 9.3 QA).
        $offered = null;

        foreach ($items as $item) {
            if (is_array($item)) {
                $countries = $item[self::KEY] ?? null;

                if ($country !== null && is_array($countries) && $countries !== []
                    && ! self::allowsIn($offered ??= ClientCountries::codesOf($tenant), $countries, $country)) {
                    continue;
                }

                unset($item[self::KEY]);
            }

            $shown[] = $item;
        }

        return $shown;
    }

    /**
     * @param  list<string>  $offered
     * @return list<string>
     */
    private static function effectiveIn(array $offered, array $countries): array
    {
        return array_values(array_intersect($offered, $countries));
    }

    /**
     * @param  list<string>  $offered
     */
    private static function allowsIn(array $offered, array $countries, string $country): bool
    {
        $effective = self::effectiveIn($offered, $countries);

        return $effective === [] || in_array($country, $effective, true);
    }

    /**
     * Items with their list normalized; an empty list is left out (all countries).
     *
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    public static function normalizeAll(array $items): array
    {
        return self::mapLists($items, fn (mixed $countries) => self::normalize($countries));
    }

    /**
     * Items with their list cut to the countries the client still offers (before a publish).
     *
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    public static function pruneAll(Tenant $tenant, array $items): array
    {
        return self::mapLists($items, fn (mixed $countries) => self::prune($tenant, $countries));
    }

    /**
     * A list cut to the countries the client still offers; a malformed list is kept for error().
     */
    public static function prune(Tenant $tenant, mixed $countries): mixed
    {
        $countries = self::normalize($countries);

        return self::isList($countries) ? array_values(array_intersect($countries, ClientCountries::codesOf($tenant))) : $countries;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<mixed>
     */
    private static function mapLists(array $items, \Closure $map): array
    {
        return array_map(function ($item) use ($map) {
            if (! is_array($item) || ! array_key_exists(self::KEY, $item)) {
                return $item;
            }

            $item[self::KEY] = $map($item[self::KEY]);

            if ($item[self::KEY] === []) {
                unset($item[self::KEY]);
            }

            return $item;
        }, $items);
    }

    private static function isList(mixed $countries): bool
    {
        return is_array($countries) && array_is_list($countries) && array_filter($countries, fn ($code) => ! is_string($code)) === [];
    }
}
