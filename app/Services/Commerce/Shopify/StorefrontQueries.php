<?php

namespace App\Services\Commerce\Shopify;

final class StorefrontQueries
{
    /**
     * Every operation ends its variable list with this. withContext() keeps only the
     * variables that are set, so an unset language or country falls back to the
     * store's default instead of being forced.
     */
    public const CONTEXT = ', $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country)';

    /**
     * @param  list<'language'|'country'>  $keys  context variables that have a value
     */
    public static function withContext(string $query, array $keys): string
    {
        $types = ['language' => 'LanguageCode', 'country' => 'CountryCode'];
        $declarations = implode('', array_map(fn (string $key) => ", \${$key}: {$types[$key]}", $keys));
        $directive = $keys === [] ? '' : ' @inContext('.implode(', ', array_map(fn (string $key) => "{$key}: \${$key}", $keys)).')';

        return str_replace(self::CONTEXT, $declarations.')'.$directive, $query);
    }

    public const PRODUCT_FRAGMENT = <<<'GRAPHQL'
        fragment ProductFields on Product {
            id
            handle
            title
            description
            descriptionHtml
            onlineStoreUrl
            vendor
            productType
            tags
            availableForSale
            featuredImage { url altText width height }
            images(first: 20) { nodes { url altText width height } }
            options { name optionValues { name } }
            priceRange {
                minVariantPrice { amount currencyCode }
                maxVariantPrice { amount currencyCode }
            }
            compareAtPriceRange {
                minVariantPrice { amount currencyCode }
            }
            variants(first: 100) {
                nodes {
                    id
                    title
                    sku
                    availableForSale
                    price { amount currencyCode }
                    compareAtPrice { amount currencyCode }
                    selectedOptions { name value }
                    image { url altText width height }
                    __VARIANT_METAFIELDS__
                }
            }
            collections(first: 10) { nodes { id } }
            metafields(identifiers: [
                {namespace: "custom", key: "care_instructions"},
                {namespace: "custom", key: "material"},
                {namespace: "custom", key: "size_guide"},
                {namespace: "custom", key: "shipping_info"}__PRODUCT_METAFIELDS__
            ]) { namespace key type value }
        }
    GRAPHQL;

    /**
     * PRODUCT_FRAGMENT with the configured metafields (`commerce.shopify.*metafields`)
     * added. Missing metafields come back as null.
     *
     * @param  array<string, array{namespace: string, key: string}>  $productMetafields
     * @param  array<string, array{namespace: string, key: string}>  $variantMetafields
     */
    public static function productFragment(array $productMetafields = [], array $variantMetafields = []): string
    {
        $product = implode('', array_map(fn (string $identifier) => ",\n            {$identifier}", self::identifiers($productMetafields)));
        $variant = self::identifiers($variantMetafields);

        return str_replace(
            ['__PRODUCT_METAFIELDS__', '__VARIANT_METAFIELDS__'],
            [$product, $variant === [] ? '' : 'metafields(identifiers: ['.implode(', ', $variant).']) { namespace key type value }'],
            self::PRODUCT_FRAGMENT,
        );
    }

    /**
     * @return list<string>
     */
    private static function identifiers(array $metafields): array
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        return array_values(array_unique(array_map(
            fn (array $field) => sprintf('{namespace: %s, key: %s}', json_encode((string) $field['namespace'], $flags), json_encode((string) $field['key'], $flags)),
            array_filter($metafields, fn ($field) => is_array($field) && ($field['namespace'] ?? '') !== '' && ($field['key'] ?? '') !== ''),
        )));
    }

    public const PRODUCT = <<<'GRAPHQL'
        query Product($id: ID, $handle: String, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            product(id: $id, handle: $handle) { ...ProductFields }
        }
    GRAPHQL;

    public const PRODUCTS_BY_IDS = <<<'GRAPHQL'
        query ProductsByIds($ids: [ID!]!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            nodes(ids: $ids) { ... on Product { ...ProductFields } }
        }
    GRAPHQL;

    public const COLLECTION_PRODUCTS = <<<'GRAPHQL'
        query CollectionProducts($id: ID, $handle: String, $first: Int!, $after: String, $sortKey: ProductCollectionSortKeys, $reverse: Boolean, $filters: [ProductFilter!], $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            collection(id: $id, handle: $handle) {
                products(first: $first, after: $after, sortKey: $sortKey, reverse: $reverse, filters: $filters) {
                    pageInfo { hasNextPage endCursor }
                    filters { id label type values { id label count input } }
                    nodes { ...ProductFields }
                }
            }
        }
    GRAPHQL;

    public const PRODUCTS = <<<'GRAPHQL'
        query Products($first: Int!, $after: String, $query: String, $sortKey: ProductSortKeys, $reverse: Boolean, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            products(first: $first, after: $after, query: $query, sortKey: $sortKey, reverse: $reverse) {
                pageInfo { hasNextPage endCursor }
                nodes { ...ProductFields }
            }
        }
    GRAPHQL;

    /**
     * Light product list: each product's id, cursor and collections only, so the list can be
     * narrowed to several collections and paged from the last one kept.
     */
    public const PRODUCT_SCAN = <<<'GRAPHQL'
        query ProductScan($first: Int!, $after: String, $query: String, $sortKey: ProductSortKeys, $reverse: Boolean, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            products(first: $first, after: $after, query: $query, sortKey: $sortKey, reverse: $reverse) {
                pageInfo { hasNextPage endCursor }
                edges {
                    cursor
                    node { id collections(first: 250) { nodes { id } } }
                }
            }
        }
    GRAPHQL;

    public const SEARCH = <<<'GRAPHQL'
        query SearchProducts($query: String!, $first: Int!, $after: String, $sortKey: SearchSortKeys, $reverse: Boolean, $filters: [ProductFilter!], $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            search(query: $query, first: $first, after: $after, sortKey: $sortKey, reverse: $reverse, types: [PRODUCT], productFilters: $filters, unavailableProducts: LAST) {
                totalCount
                pageInfo { hasNextPage endCursor }
                productFilters { id label type values { id label count input } }
                nodes { ... on Product { ...ProductFields } }
            }
        }
    GRAPHQL;

    /**
     * Light search: each result's id, cursor and collections only, so results can be
     * narrowed to one collection and paged from the last one kept. The kept products
     * are then read with PRODUCTS_BY_IDS.
     */
    public const SEARCH_SCAN = <<<'GRAPHQL'
        query SearchProductScan($query: String!, $first: Int!, $after: String, $sortKey: SearchSortKeys, $reverse: Boolean, $filters: [ProductFilter!], $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            search(query: $query, first: $first, after: $after, sortKey: $sortKey, reverse: $reverse, types: [PRODUCT], productFilters: $filters, unavailableProducts: LAST) {
                pageInfo { hasNextPage endCursor }
                productFilters { id label type values { id label count input } }
                edges {
                    cursor
                    node { ... on Product { id collections(first: 250) { nodes { id } } } }
                }
            }
        }
    GRAPHQL;

    public const COLLECTIONS = <<<'GRAPHQL'
        query Collections($first: Int!, $after: String, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            collections(first: $first, after: $after) {
                pageInfo { hasNextPage endCursor }
                nodes { id handle title description image { url altText width height } }
            }
        }
    GRAPHQL;

    public const COLLECTION = <<<'GRAPHQL'
        query Collection($id: ID, $handle: String, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            collection(id: $id, handle: $handle) { id handle title description image { url altText width height } }
        }
    GRAPHQL;

    public const MENU = <<<'GRAPHQL'
        fragment MenuItemFields on MenuItem {
            id
            title
            type
            url
            resource {
                ... on Collection { id handle title image { url altText width height } }
                ... on Product { id handle title featuredImage { url altText width height } }
                ... on Page { id handle title }
            }
        }

        query Menu($handle: String!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            menu(handle: $handle) {
                items {
                    ...MenuItemFields
                    items {
                        ...MenuItemFields
                        items { ...MenuItemFields }
                    }
                }
            }
        }
    GRAPHQL;

    public const VENDORS = <<<'GRAPHQL'
        query Vendors($first: Int!, $after: String, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            products(first: $first, after: $after) {
                pageInfo { hasNextPage endCursor }
                nodes { vendor }
            }
        }
    GRAPHQL;

    public const CART_FRAGMENT = <<<'GRAPHQL'
        fragment CartFields on Cart {
            id
            totalQuantity
            cost {
                subtotalAmount { amount currencyCode }
                totalAmount { amount currencyCode }
            }
            lines(first: 100) {
                nodes {
                    id
                    quantity
                    cost { totalAmount { amount currencyCode } }
                    merchandise {
                        ... on ProductVariant {
                            id
                            title
                            sku
                            availableForSale
                            quantityAvailable
                            price { amount currencyCode }
                            compareAtPrice { amount currencyCode }
                            selectedOptions { name value }
                            image { url altText width height }
                            product { id handle title featuredImage { url altText width height } }
                        }
                    }
                }
            }
        }
    GRAPHQL;

    public const CART = <<<'GRAPHQL'
        query Cart($id: ID!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            cart(id: $id) { ...CartFields }
        }
    GRAPHQL;

    public const CART_CREATE = <<<'GRAPHQL'
        mutation CartCreate($input: CartInput, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            cartCreate(input: $input) {
                cart { ...CartFields }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const CART_LINES_ADD = <<<'GRAPHQL'
        mutation CartLinesAdd($cartId: ID!, $lines: [CartLineInput!]!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            cartLinesAdd(cartId: $cartId, lines: $lines) {
                cart { ...CartFields }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const CART_LINES_UPDATE = <<<'GRAPHQL'
        mutation CartLinesUpdate($cartId: ID!, $lines: [CartLineUpdateInput!]!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            cartLinesUpdate(cartId: $cartId, lines: $lines) {
                cart { ...CartFields }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const CART_BUYER_IDENTITY_UPDATE = <<<'GRAPHQL'
        mutation CartBuyerIdentityUpdate($cartId: ID!, $buyerIdentity: CartBuyerIdentityInput!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            cartBuyerIdentityUpdate(cartId: $cartId, buyerIdentity: $buyerIdentity) {
                cart { ...CartFields }
                userErrors { field message }
            }
        }
    GRAPHQL;

    public const CART_LINES_REMOVE = <<<'GRAPHQL'
        mutation CartLinesRemove($cartId: ID!, $lineIds: [ID!]!, $language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {
            cartLinesRemove(cartId: $cartId, lineIds: $lineIds) {
                cart { ...CartFields }
                userErrors { field message }
            }
        }
    GRAPHQL;
}
