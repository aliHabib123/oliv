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
}
