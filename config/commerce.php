<?php

return [

    /*
    | Requests per minute per app key + IP on the store-backed endpoints.
    | `scoped_search` is an extra limit on /v1/catalog/search within a
    | collection, which scans several pages of results per request.
    */
    'rate_limits' => [
        'catalog' => (int) env('COMMERCE_CATALOG_RATE_LIMIT', 300),
        'orders' => (int) env('COMMERCE_ORDERS_RATE_LIMIT', 60),
        'scoped_search' => (int) env('COMMERCE_SCOPED_SEARCH_RATE_LIMIT', 60),
    ],

    /*
    | Shopify metafields read into the neutral product `attributes` (origin,
    | pack_size) and variant `pack_size`. A variant's value overrides the
    | product's. The metafields need Storefront API access in the store admin.
    */
    'shopify' => [
        'metafields' => [
            'origin' => ['namespace' => 'custom', 'key' => 'origin'],
            'pack_size' => ['namespace' => 'custom', 'key' => 'pack_size'],
        ],
        'variant_metafields' => [
            'pack_size' => ['namespace' => 'custom', 'key' => 'pack_size'],
        ],
    ],

];
