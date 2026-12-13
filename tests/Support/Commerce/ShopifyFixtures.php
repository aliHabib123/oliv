<?php

namespace Tests\Support\Commerce;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

/**
 * Answers faked Shopify Storefront/Admin GraphQL calls from the recorded samples in
 * tests/Fixtures/Commerce/Shopify, routed by operation name and variables.
 */
class ShopifyFixtures
{
    public const PRODUCT_ID = 'gid://shopify/Product/1001';

    public const OTHER_PRODUCT_ID = 'gid://shopify/Product/1002';

    public const VARIANT_ID = 'gid://shopify/ProductVariant/2001';

    public const COLLECTION_ID = 'gid://shopify/Collection/3001';

    public const CART_ID = 'gid://shopify/Cart/Z2NwLXVzLWVhc3QxOjAxSjk?key=abc123';

    public const ORDER_ID = 'gid://shopify/Order/6001';

    public const PAGE_ONE_CURSOR = 'eyJsYXN0X2lkIjoxMDAxfQ==';

    /** Called with (operation, variables) before each faked answer, e.g. to move the clock. */
    public static ?Closure $listener = null;

    public static function load(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/Commerce/Shopify/{$name}.json")), true);
    }

    /**
     * @param  array<string, string>  $overrides  operation name => fixture name
     */
    public static function fake(array $overrides = []): void
    {
        self::$listener = null;

        Http::fake(function (Request $request) use ($overrides) {
            preg_match('/(?:query|mutation)\s+(\w+)/', $request['query'] ?? '', $matches);
            $operation = $matches[1] ?? '';
            $variables = $request['variables'] ?? [];

            if (self::$listener) {
                (self::$listener)($operation, $variables);
            }

            if (isset($overrides[$operation])) {
                return Http::response(self::load($overrides[$operation]));
            }

            // Shopify counts a variable sent as null as given: product/collection take id or handle, never both.
            if (in_array($operation, ['Product', 'Collection', 'CollectionProducts'], true)
                && array_key_exists('id', $variables) === array_key_exists('handle', $variables)) {
                return Http::response(['errors' => [[
                    'message' => 'collection must include exactly one of the following arguments: id, handle.',
                    'extensions' => ['code' => 'INVALID_FIELD_ARGUMENTS'],
                ]]]);
            }

            if ($operation === 'ProductsByIds') {
                return Http::response(self::productsByIds($variables['ids'] ?? []));
            }

            return Http::response(self::load(self::route($operation, $variables)));
        });
    }

    private static function route(string $operation, array $variables): string
    {
        return match ($operation) {
            'Product' => in_array($variables['id'] ?? $variables['handle'] ?? null, [self::PRODUCT_ID, 'linen-shirt'], true) ? 'product' : 'product_not_found',
            'CollectionProducts' => match (true) {
                ! in_array($variables['id'] ?? $variables['handle'] ?? null, [self::COLLECTION_ID, 'women'], true) => 'collection_not_found',
                ($variables['after'] ?? null) === self::PAGE_ONE_CURSOR => 'collection_products_page_2',
                default => 'collection_products',
            },
            'Products' => 'products',
            'ProductScan' => ($variables['after'] ?? null) === 'scan-cursor-1004' ? 'product_scan_page_2' : 'product_scan',
            'SearchProducts' => 'search',
            'SearchProductScan' => ($variables['after'] ?? null) === 'cursor-1004' ? 'search_scan_page_2' : 'search_scan',
            'Collections' => 'collections',
            'Collection' => in_array($variables['id'] ?? $variables['handle'] ?? null, [self::COLLECTION_ID, 'women'], true) ? 'collection' : 'collection_not_found',
            'Menu' => 'menu',
            'Vendors' => 'vendors',
            'Cart' => ($variables['id'] ?? null) === self::CART_ID ? 'cart' : 'cart_not_found',
            'CartCreate' => 'cart_create',
            'CartLinesAdd' => ($variables['cartId'] ?? null) === self::CART_ID ? 'cart_lines_add' : 'cart_lines_add_missing_cart',
            'CartLinesUpdate' => 'cart_lines_update',
            'CartLinesRemove' => 'cart_lines_remove',
            'orderCreate' => 'admin_order_create',
            'orderMarkAsPaid' => 'admin_mark_paid',
            'getOrder' => ($variables['id'] ?? null) === self::ORDER_ID ? 'admin_order' : 'admin_order_not_found',
            'searchCustomers' => 'admin_search_customers',
            'findOrder' => ($variables['query'] ?? null) === 'name:"#1142"' ? 'admin_find_order' : 'admin_find_order_empty',
            'CustomerAccessTokenCreate' => ($variables['input']['password'] ?? null) === 'secret-pass' ? 'customer_access_token_create' : 'customer_access_token_invalid',
            'CustomerAccessTokenDelete' => 'customer_access_token_delete',
            'Customer' => 'customer',
            'CustomerAddresses' => 'customer_addresses',
            'CustomerOrders' => 'customer_orders',
            'orderDeliveries' => 'admin_order_deliveries',
            'StoreSettings' => 'store_settings',
            'StoreBranding' => 'store_branding',
            'GetCollections' => 'admin_collections',
            'GetMenus' => 'admin_menus',
            'menuUpdate' => 'admin_menu_update',
            default => throw new \RuntimeException("No Shopify fixture for operation [{$operation}]."),
        };
    }

    /**
     * Answers in request order from the recorded nodes, null for unknown ids, as Shopify does.
     */
    private static function productsByIds(array $ids): array
    {
        $known = collect(self::load('products_by_ids')['data']['nodes'])->filter()->keyBy('id');

        return ['data' => ['nodes' => array_map(fn (string $id) => $known->get($id), $ids)]];
    }

    /**
     * GraphQL documents of the recorded calls to one operation.
     *
     * @return list<string>
     */
    public static function documentsFor(string $operation): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0]['query'] ?? '')
            ->filter(fn (string $query) => preg_match('/(?:query|mutation)\s+'.$operation.'\b/', $query))
            ->values()
            ->all();
    }

    /**
     * Variables of the recorded calls to one operation.
     *
     * @return list<array<string, mixed>>
     */
    public static function variablesFor(string $operation): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => preg_match('/(?:query|mutation)\s+'.$operation.'\b/', $request['query'] ?? ''))
            ->map(fn (Request $request) => Arr::wrap($request['variables'] ?? []))
            ->values()
            ->all();
    }
}
