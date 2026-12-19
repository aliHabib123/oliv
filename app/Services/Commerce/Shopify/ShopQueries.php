<?php

namespace App\Services\Commerce\Shopify;

/**
 * Store-level Storefront queries, outside the shopper's language: the store's default
 * language must come back as the store's, so only the country goes in context.
 */
final class ShopQueries
{
    public const STORE_SETTINGS = <<<'GRAPHQL'
        query StoreSettings{CONTEXT} {
            localization {
                language { isoCode endonymName }
                availableLanguages { isoCode endonymName }
            }
            shop {
                paymentSettings { acceptedCardBrands countryCode currencyCode supportedDigitalWallets }
            }
        }
    GRAPHQL;

    /** Card 9.1: without a country in context, `country` is the store's default country. */
    public const STORE_MARKETS = <<<'GRAPHQL'
        query StoreMarkets{CONTEXT} {
            localization {
                country { isoCode }
                availableCountries { isoCode name currency { isoCode symbol } }
            }
        }
    GRAPHQL;

    public const STORE_BRANDING = <<<'GRAPHQL'
        query StoreBranding {
            shop {
                name
                brand {
                    logo { image { url } }
                    colors {
                        primary { background }
                        secondary { background }
                    }
                }
            }
        }
    GRAPHQL;

    public static function storeSettings(?string $country): string
    {
        return str_replace('{CONTEXT}', $country ? '($country: CountryCode) @inContext(country: $country)' : '', self::STORE_SETTINGS);
    }

    public static function storeMarkets(?string $language): string
    {
        return str_replace('{CONTEXT}', $language ? '($language: LanguageCode) @inContext(language: $language)' : '', self::STORE_MARKETS);
    }
}
