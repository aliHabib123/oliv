<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CartLineUpdate;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\FacetType;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Shopify\ShopifyProvider;
use App\Services\Commerce\Shopify\StorefrontQueries;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReflectionClass;
use Tests\Support\Commerce\ShopifyFixtures;

class ShopifyProviderTest extends AdapterTestKit
{
    protected function setUp(): void
    {
        parent::setUp();

        ShopifyFixtures::fake();
    }

    protected function tenantAttributes(): array
    {
        return [
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'storefront-token',
            'shopify_admin_token' => 'admin-token',
        ];
    }

    protected function provider(): CommerceProvider
    {
        return app(CommerceManager::class)->forTenant($this->tenant);
    }

    protected function knownIds(): array
    {
        return [
            'product' => ShopifyFixtures::PRODUCT_ID,
            'product_slug' => 'linen-shirt',
            'other_product' => ShopifyFixtures::OTHER_PRODUCT_ID,
            'missing_product' => 'gid://shopify/Product/404',
            'variant' => ShopifyFixtures::VARIANT_ID,
            'collection' => ShopifyFixtures::COLLECTION_ID,
            'missing_collection' => 'gid://shopify/Collection/404',
            'search_term' => 'shirt',
            'order' => ShopifyFixtures::ORDER_ID,
            'order_number' => '#1142',
            'missing_order' => 'gid://shopify/Order/404',
            'missing_cart' => 'gid://shopify/Cart/missing',
            'customer_email' => 'sara.ali@example.com',
            'customer_password' => 'secret-pass',
        ];
    }

    public function test_product_maps_every_field(): void
    {
        $product = $this->provider()->product(ShopifyFixtures::PRODUCT_ID);

        $this->assertSame([
            'id' => 'gid://shopify/Product/1001',
            'title' => 'Linen Shirt',
            'slug' => 'linen-shirt',
            'description' => 'Breathable linen shirt.',
            'description_html' => '<p>Breathable linen shirt.</p>',
            'brand' => 'Maison Nour',
            'product_type' => 'Shirts',
            'tags' => ['linen', 'summer'],
            'available' => true,
            'min_price' => ['amount' => 14900, 'currency' => 'AED'],
            'max_price' => ['amount' => 15950, 'currency' => 'AED'],
            'compare_at_price' => ['amount' => 19900, 'currency' => 'AED'],
            'featured_image' => ['url' => 'https://cdn.shopify.com/s/files/1/0001/products/linen-shirt.jpg', 'alt' => 'Linen Shirt front', 'width' => 1200, 'height' => 1600],
            'images' => [
                ['url' => 'https://cdn.shopify.com/s/files/1/0001/products/linen-shirt.jpg', 'alt' => 'Linen Shirt front', 'width' => 1200, 'height' => 1600],
                ['url' => 'https://cdn.shopify.com/s/files/1/0001/products/linen-shirt-back.jpg', 'alt' => null, 'width' => 1200, 'height' => 1600],
            ],
            'options' => [['name' => 'Size', 'values' => ['S', 'M']]],
            'variants' => [
                [
                    'id' => 'gid://shopify/ProductVariant/2001',
                    'title' => 'S',
                    'price' => ['amount' => 14900, 'currency' => 'AED'],
                    'available' => true,
                    'compare_at_price' => ['amount' => 19900, 'currency' => 'AED'],
                    'sku' => 'LS-S',
                    'options' => ['Size' => 'S'],
                    'image' => ['url' => 'https://cdn.shopify.com/s/files/1/0001/products/linen-shirt.jpg', 'alt' => 'Linen Shirt front', 'width' => 1200, 'height' => 1600],
                    'quantity_available' => null,
                    'pack_size' => null,
                ],
                [
                    'id' => 'gid://shopify/ProductVariant/2002',
                    'title' => 'M',
                    'price' => ['amount' => 15950, 'currency' => 'AED'],
                    'available' => false,
                    'compare_at_price' => null,
                    'sku' => null,
                    'options' => ['Size' => 'M'],
                    'image' => null,
                    'quantity_available' => null,
                    'pack_size' => null,
                ],
            ],
            'collection_ids' => ['gid://shopify/Collection/3001'],
            'attributes' => ['material' => '100% linen', 'origin' => 'Portugal'],
            'brand_id' => 'Maison Nour',
            'url' => 'https://acme.example/products/linen-shirt',
        ], $product->toArray());
    }

    public function test_sparse_product_maps_to_nulls(): void
    {
        [$product] = $this->provider()->productsByIds([ShopifyFixtures::OTHER_PRODUCT_ID]);

        $this->assertSame(8950, $product->minPrice->amount);
        $this->assertNull($product->compareAtPrice);
        $this->assertNull($product->productType);
        $this->assertNull($product->featuredImage);
        $this->assertSame([], $product->attributes);
        $this->assertSame([ShopifyFixtures::OTHER_PRODUCT_ID], ShopifyFixtures::variablesFor('ProductsByIds')[0]['ids']);
        $this->assertSame('https://acme.myshopify.com/products/oud-perfume', $product->url);
        $this->assertSame('Arabian Oud', $product->brandId);
    }

    public function test_brand_id_filters_by_vendor(): void
    {
        [$product] = $this->provider()->productsByIds([ShopifyFixtures::OTHER_PRODUCT_ID]);

        $this->provider()->products(new ProductQuery(collectionId: ShopifyFixtures::COLLECTION_ID, brands: [$product->brandId]));

        $this->assertSame([['productVendor' => 'Arabian Oud']], ShopifyFixtures::variablesFor('CollectionProducts')[0]['filters']);
    }

    public function test_every_storefront_operation_takes_the_context(): void
    {
        $queries = array_filter((new ReflectionClass(StorefrontQueries::class))->getConstants(), fn (string $query) => preg_match('/^\s*(query|mutation)\s/m', $query));

        $this->assertNotEmpty($queries);

        foreach ($queries as $name => $query) {
            $this->assertStringContainsString('$language: LanguageCode, $country: CountryCode) @inContext(language: $language, country: $country) {', $query, $name);
        }
    }

    public function test_context_is_sent_with_catalog_and_cart_calls(): void
    {
        $provider = $this->provider()->withContext(new CommerceContext('ar', 'AE'));

        $provider->product(ShopifyFixtures::PRODUCT_ID);
        $provider->products(new ProductQuery(collectionId: ShopifyFixtures::COLLECTION_ID));
        $provider->search('shirt');
        $provider->categories();
        $provider->cart(ShopifyFixtures::CART_ID);
        $provider->createCart([new CartLineInput(ShopifyFixtures::VARIANT_ID)]);

        foreach (['Product', 'CollectionProducts', 'SearchProducts', 'Menu', 'Cart', 'CartCreate'] as $operation) {
            $variables = ShopifyFixtures::variablesFor($operation)[0];
            $this->assertSame('AR', $variables['language'], $operation);
            $this->assertSame('AE', $variables['country'], $operation);
        }

        $this->assertSame(['countryCode' => 'AE'], ShopifyFixtures::variablesFor('CartCreate')[0]['input']['buyerIdentity']);
    }

    public function test_without_a_language_or_country_the_store_defaults_apply(): void
    {
        $provider = $this->provider()->withContext(new CommerceContext);

        $provider->product(ShopifyFixtures::PRODUCT_ID);
        $provider->products(new ProductQuery(collectionId: ShopifyFixtures::COLLECTION_ID));
        $provider->search('shirt');
        $provider->categories();
        $provider->createCart();
        $provider->cart(ShopifyFixtures::CART_ID);
        $provider->addCartLines(ShopifyFixtures::CART_ID, [new CartLineInput(ShopifyFixtures::VARIANT_ID)]);
        $provider->updateCartLines(ShopifyFixtures::CART_ID, [new CartLineUpdate('gid://shopify/CartLine/1', 2)]);
        $provider->removeCartLines(ShopifyFixtures::CART_ID, ['gid://shopify/CartLine/1']);

        foreach (['Product', 'CollectionProducts', 'SearchProducts', 'Menu', 'CartCreate', 'Cart', 'CartLinesAdd', 'CartLinesUpdate', 'CartLinesRemove'] as $operation) {
            $this->assertArrayNotHasKey('language', ShopifyFixtures::variablesFor($operation)[0], $operation);
            $this->assertArrayNotHasKey('country', ShopifyFixtures::variablesFor($operation)[0], $operation);
            $this->assertStringNotContainsString('@inContext', ShopifyFixtures::documentsFor($operation)[0], $operation);
            $this->assertStringNotContainsString('$language', ShopifyFixtures::documentsFor($operation)[0], $operation);
        }

        $this->assertNull(ShopifyFixtures::variablesFor('CartCreate')[0]['input']);
    }

    public function test_language_and_country_are_declared_only_when_set(): void
    {
        $this->provider()->withContext(new CommerceContext('ar'))->cart(ShopifyFixtures::CART_ID);
        $this->provider()->withContext(new CommerceContext(country: 'AE'))->product(ShopifyFixtures::PRODUCT_ID);

        $this->assertSame(['id' => ShopifyFixtures::CART_ID, 'language' => 'AR'], ShopifyFixtures::variablesFor('Cart')[0]);
        $this->assertStringContainsString('query Cart($id: ID!, $language: LanguageCode) @inContext(language: $language) {', ShopifyFixtures::documentsFor('Cart')[0]);

        $this->assertArrayNotHasKey('language', ShopifyFixtures::variablesFor('Product')[0]);
        $this->assertSame('AE', ShopifyFixtures::variablesFor('Product')[0]['country']);
        $this->assertStringContainsString('$handle: String, $country: CountryCode) @inContext(country: $country) {', ShopifyFixtures::documentsFor('Product')[0]);
    }

    public function test_context_does_not_leak_into_the_original_provider(): void
    {
        $provider = $this->provider();
        $provider->withContext(new CommerceContext('ar', 'SA'));

        $provider->product(ShopifyFixtures::PRODUCT_ID);

        $this->assertArrayNotHasKey('language', ShopifyFixtures::variablesFor('Product')[0]);
        $this->assertStringNotContainsString('@inContext', ShopifyFixtures::documentsFor('Product')[0]);
    }

    public function test_bare_numeric_ids_are_accepted(): void
    {
        $this->assertSame(ShopifyFixtures::PRODUCT_ID, $this->provider()->product('1001')->id);
        $this->assertSame(ShopifyFixtures::PRODUCT_ID, ShopifyFixtures::variablesFor('Product')[0]['id']);

        $products = $this->provider()->productsByIds(['1002', ShopifyFixtures::PRODUCT_ID, '1001']);
        $this->assertSame([ShopifyFixtures::OTHER_PRODUCT_ID, ShopifyFixtures::PRODUCT_ID], ShopifyFixtures::variablesFor('ProductsByIds')[0]['ids']);
        $this->assertSame([ShopifyFixtures::OTHER_PRODUCT_ID, ShopifyFixtures::PRODUCT_ID], array_map(fn ($product) => $product->id, $products));

        $this->provider()->addCartLines(ShopifyFixtures::CART_ID, [new CartLineInput('2001', 2)]);
        $this->assertSame([['merchandiseId' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]], ShopifyFixtures::variablesFor('CartLinesAdd')[0]['lines']);

        $this->provider()->products(new ProductQuery(collectionId: '3001'));
        $this->assertSame(ShopifyFixtures::COLLECTION_ID, ShopifyFixtures::variablesFor('CollectionProducts')[0]['id']);
    }

    public function test_orders_accept_bare_numeric_variant_ids_without_changing_the_session(): void
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_CAPTURED,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Haddad', 'address1' => 'Marina Walk 12', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => '2001', 'quantity' => 2]],
        ]);

        $this->provider()->createOrder($session);

        $this->assertSame([['variantId' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]], ShopifyFixtures::variablesFor('orderCreate')[0]['order']['lineItems']);
        $this->assertSame([['variant_id' => '2001', 'quantity' => 2]], $session->line_items);
    }

    /**
     * Card 3.14: order creation logs ids, never the shopper's email, phone or address.
     */
    public function test_order_creation_logs_no_shopper_details(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = json_encode([$event->message, $event->context]);
        });

        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_CAPTURED,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Haddad', 'address1' => 'Marina Walk 12', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => '2001', 'quantity' => 2]],
        ]);

        $order = $this->provider()->createOrder($session);

        $lines = implode("\n", $logged);
        $this->assertStringContainsString('Shopify orderCreate response', $lines);
        $this->assertStringContainsString($session->session_uuid, $lines);
        $this->assertStringContainsString(json_encode($order->id), $lines);
        foreach (['sara@example.com', '971500000000', 'Haddad', 'Marina Walk'] as $personal) {
            $this->assertStringNotContainsString($personal, $lines);
        }
    }

    public function test_cart_ids_in_other_shapes_are_still_sent_to_shopify(): void
    {
        foreach (['gid://shopify/Cart/hWN4-abc_def.ghi:jk?key=Ab1~2', 'gid://shopify/Cart/c1-abc?locale=ar'] as $cartId) {
            $this->provider()->cart($cartId);
        }

        $this->assertCount(2, ShopifyFixtures::variablesFor('Cart'));
        $this->assertNull($this->provider()->cart('gid://shopify/Cart/abc def'));
        $this->assertNull($this->provider()->cart('gid://shopify/Cart/abc?key=1&x=2'));
        $this->assertCount(2, ShopifyFixtures::variablesFor('Cart'));

        $this->provider()->removeCartLines(ShopifyFixtures::CART_ID, ['gid://shopify/CartLine/a1b2.c3?cart=Z2Nw~LXVz']);
        $this->assertSame(['gid://shopify/CartLine/a1b2.c3?cart=Z2Nw~LXVz'], ShopifyFixtures::variablesFor('CartLinesRemove')[0]['lineIds']);
    }

    public function test_collection_listing_sends_filters_and_sort(): void
    {
        $this->provider()->products(new ProductQuery(
            collectionId: ShopifyFixtures::COLLECTION_ID,
            brands: ['Maison Nour'],
            productTypes: ['Shirts'],
            tags: ['linen'],
            options: ['Size' => ['S', 'M']],
            available: true,
            minPrice: new Money(1000, 'AED'),
            maxPrice: new Money(20050, 'AED'),
            facetTokens: ['{"productVendor":"Arabian Oud"}', 'not-a-token'],
            sort: ProductSort::PriceDesc,
            first: 10,
            after: 'cursor-1',
        ));

        $variables = ShopifyFixtures::variablesFor('CollectionProducts')[0];

        $this->assertSame(ShopifyFixtures::COLLECTION_ID, $variables['id']);
        $this->assertArrayNotHasKey('handle', $variables);
        $this->assertSame(10, $variables['first']);
        $this->assertSame('cursor-1', $variables['after']);
        $this->assertSame('PRICE', $variables['sortKey']);
        $this->assertTrue($variables['reverse']);
        $this->assertEquals([
            ['available' => true],
            ['price' => ['min' => 10.0, 'max' => 200.5]],
            ['productVendor' => 'Maison Nour'],
            ['productType' => 'Shirts'],
            ['tag' => 'linen'],
            ['variantOption' => ['name' => 'Size', 'value' => 'S']],
            ['variantOption' => ['name' => 'Size', 'value' => 'M']],
            ['productVendor' => 'Arabian Oud'],
        ], $variables['filters']);
    }

    public function test_collection_by_slug_and_facets(): void
    {
        $page = $this->provider()->products(new ProductQuery(collectionSlug: 'women'));

        $this->assertSame('women', ShopifyFixtures::variablesFor('CollectionProducts')[0]['handle']);
        $this->assertArrayNotHasKey('id', ShopifyFixtures::variablesFor('CollectionProducts')[0]);
        $this->assertSame('COLLECTION_DEFAULT', ShopifyFixtures::variablesFor('CollectionProducts')[0]['sortKey']);
        $this->assertSame(['filter.v.availability', 'filter.p.vendor', 'filter.v.price'], array_map(fn ($facet) => $facet->id, $page->facets));
        $this->assertSame(FacetType::PriceRange, $page->facets[2]->type);
        $this->assertSame([
            'id' => 'filter.p.vendor.maison-nour',
            'label' => 'Maison Nour',
            'token' => '{"productVendor":"Maison Nour"}',
            'count' => 1,
        ], $page->facets[1]->values[0]->toArray());
    }

    public function test_search_maps_total_and_falls_back_to_relevance(): void
    {
        $page = $this->provider()->search(' shirt ', new ProductQuery(sort: ProductSort::TitleAsc));

        $variables = ShopifyFixtures::variablesFor('SearchProducts')[0];
        $this->assertSame('shirt', $variables['query']);
        $this->assertSame('RELEVANCE', $variables['sortKey']);
        $this->assertSame(1, $page->totalCount);
        $this->assertCount(3, $page->facets);
    }

    public function test_listing_without_collection_uses_search_syntax(): void
    {
        $page = $this->provider()->products(new ProductQuery(
            brands: ['Maison Nour', 'Say "Hi"'],
            available: true,
            minPrice: new Money(5000, 'AED'),
            sort: ProductSort::Newest,
        ));

        $variables = ShopifyFixtures::variablesFor('Products')[0];
        $this->assertSame('(vendor:"Maison Nour" OR vendor:"Say \"Hi\"") AND available_for_sale:true AND variants.price:>=50.00', $variables['query']);
        $this->assertSame('CREATED_AT', $variables['sortKey']);
        $this->assertTrue($variables['reverse']);
        $this->assertCount(2, $page->items);
        $this->assertSame([], $page->facets);
    }

    public function test_listing_without_collection_runs_option_and_facet_filters_through_search(): void
    {
        $page = $this->provider()->products(new ProductQuery(
            brands: ['Maison Nour'],
            options: ['Size' => ['S']],
            facetTokens: ['{"available":true}'],
            sort: ProductSort::PriceAsc,
        ));

        $variables = ShopifyFixtures::variablesFor('SearchProducts')[0];
        $this->assertSame(ShopifyProvider::ALL_PRODUCTS_TERM, $variables['query']);
        $this->assertSame('PRICE', $variables['sortKey']);
        $this->assertEquals([
            ['productVendor' => 'Maison Nour'],
            ['variantOption' => ['name' => 'Size', 'value' => 'S']],
            ['available' => true],
        ], $variables['filters']);
        $this->assertSame([], ShopifyFixtures::variablesFor('Products'));
        $this->assertCount(1, $page->items);
        $this->assertCount(3, $page->facets);
    }

    public function test_listing_several_collections_scans_the_product_list_and_keeps_their_products(): void
    {
        $page = $this->provider()->products(new ProductQuery(
            brands: ['Maison Nour'],
            sort: ProductSort::Newest,
            collectionIds: [ShopifyFixtures::COLLECTION_ID, '3002'],
        ));

        $this->assertSame(['gid://shopify/Product/1001', 'gid://shopify/Product/1004', 'gid://shopify/Product/1005'], array_map(fn ($product) => $product->id, $page->items));
        $this->assertFalse($page->hasNextPage);
        $this->assertSame('scan-cursor-1005', $page->endCursor);
        $this->assertSame([], $page->facets);

        $calls = ShopifyFixtures::variablesFor('ProductScan');
        $this->assertCount(2, $calls);
        $this->assertSame('vendor:"Maison Nour"', $calls[0]['query']);
        $this->assertSame('CREATED_AT', $calls[0]['sortKey']);
        $this->assertTrue($calls[0]['reverse']);
        $this->assertSame(50, $calls[0]['first']);
        $this->assertSame('scan-cursor-1004', $calls[1]['after']);
        $this->assertStringNotContainsString('ProductFields', ShopifyFixtures::documentsFor('ProductScan')[0]);
        $this->assertSame([], ShopifyFixtures::variablesFor('CollectionProducts'));
    }

    public function test_listing_several_collections_stops_at_the_page_size(): void
    {
        $page = $this->provider()->products(new ProductQuery(first: 1, collectionIds: [ShopifyFixtures::COLLECTION_ID, 'gid://shopify/Collection/3002']));

        $this->assertSame(['gid://shopify/Product/1001'], array_map(fn ($product) => $product->id, $page->items));
        $this->assertTrue($page->hasNextPage);
        $this->assertSame('scan-cursor-1001', $page->endCursor);
        $this->assertNull(ShopifyFixtures::variablesFor('ProductScan')[0]['query']);
    }

    public function test_listing_one_collection_of_a_list_uses_the_collection(): void
    {
        $this->provider()->products(new ProductQuery(brands: ['Maison Nour'], collectionIds: [ShopifyFixtures::COLLECTION_ID]));

        $variables = ShopifyFixtures::variablesFor('CollectionProducts')[0];
        $this->assertSame(ShopifyFixtures::COLLECTION_ID, $variables['id']);
        $this->assertEquals([['productVendor' => 'Maison Nour']], $variables['filters']);
        $this->assertSame([], ShopifyFixtures::variablesFor('ProductScan'));
    }

    public function test_listing_collections_that_cant_exist_is_not_found(): void
    {
        $this->expectException(NotFoundException::class);

        $this->provider()->products(new ProductQuery(collectionIds: ['not-a-gid', 'gid://shopify/Product/1']));
    }

    public function test_search_within_a_collection_keeps_its_products_and_pages_by_result_cursor(): void
    {
        $page = $this->provider()->search('shirt', new ProductQuery(collectionId: ShopifyFixtures::COLLECTION_ID, options: ['Size' => ['S']]));

        $this->assertSame(['gid://shopify/Product/1001', 'gid://shopify/Product/1004', 'gid://shopify/Product/1005'], array_map(fn ($product) => $product->id, $page->items));
        $this->assertFalse($page->hasNextPage);
        $this->assertSame('cursor-1005', $page->endCursor);
        $this->assertNull($page->totalCount);
        $this->assertCount(3, $page->facets);

        $calls = ShopifyFixtures::variablesFor('SearchProductScan');
        $this->assertCount(2, $calls);
        $this->assertSame('shirt', $calls[0]['query']);
        $this->assertSame(50, $calls[0]['first']);
        $this->assertSame([['variantOption' => ['name' => 'Size', 'value' => 'S']]], $calls[0]['filters']);
        $this->assertSame('cursor-1004', $calls[1]['after']);
        $this->assertSame(ShopifyFixtures::COLLECTION_ID, ShopifyFixtures::variablesFor('Collection')[0]['id']);
        $this->assertSame(['gid://shopify/Product/1001', 'gid://shopify/Product/1004', 'gid://shopify/Product/1005'], ShopifyFixtures::variablesFor('ProductsByIds')[0]['ids']);
    }

    public function test_scoped_search_scans_ids_and_collections_only(): void
    {
        $this->provider()->search('shirt', new ProductQuery(collectionId: ShopifyFixtures::COLLECTION_ID, first: 100));

        $scan = ShopifyFixtures::documentsFor('SearchProductScan')[0];
        $this->assertStringContainsString('node { ... on Product { id collections(first: 250) { nodes { id } } } }', $scan);
        $this->assertStringNotContainsString('ProductFields', $scan);
        $this->assertStringNotContainsString('variants', $scan);
        $this->assertSame([50, 50], array_column(ShopifyFixtures::variablesFor('SearchProductScan'), 'first'));
        $this->assertStringContainsString('...ProductFields', ShopifyFixtures::documentsFor('ProductsByIds')[0]);
    }

    public function test_scoped_search_stops_when_the_time_budget_is_spent(): void
    {
        ShopifyFixtures::$listener = function (string $operation) {
            if ($operation === 'SearchProductScan') {
                $this->travel(ShopifyProvider::SCOPED_SEARCH_BUDGET_SECONDS + 1)->seconds();
            }
        };

        $page = $this->provider()->search('shirt', new ProductQuery(collectionId: ShopifyFixtures::COLLECTION_ID));

        $this->assertCount(1, ShopifyFixtures::variablesFor('SearchProductScan'));
        $this->assertSame(['gid://shopify/Product/1001', 'gid://shopify/Product/1004'], array_map(fn ($product) => $product->id, $page->items));
        $this->assertTrue($page->hasNextPage);
        $this->assertSame('cursor-1004', $page->endCursor);
    }

    public function test_search_within_a_collection_stops_at_the_last_product_returned(): void
    {
        $page = $this->provider()->search('shirt', new ProductQuery(collectionSlug: 'women', first: 1));

        $this->assertSame(['gid://shopify/Product/1001'], array_map(fn ($product) => $product->id, $page->items));
        $this->assertTrue($page->hasNextPage);
        $this->assertSame('cursor-1001', $page->endCursor);
        $this->assertSame('women', ShopifyFixtures::variablesFor('Collection')[0]['handle']);
        $this->assertCount(1, ShopifyFixtures::variablesFor('SearchProductScan'));
        $this->assertSame(['gid://shopify/Product/1001'], ShopifyFixtures::variablesFor('ProductsByIds')[0]['ids']);
    }

    public function test_search_within_an_unknown_collection_is_not_found(): void
    {
        $this->expectException(NotFoundException::class);

        $this->provider()->search('shirt', new ProductQuery(collectionSlug: 'missing'));
    }

    public function test_categories_follow_the_menu_tree(): void
    {
        $categories = array_map(fn ($category) => $category->toArray(), $this->provider()->categories());

        $this->assertSame(ShopifyProvider::MENU_HANDLE, ShopifyFixtures::variablesFor('Menu')[0]['handle']);
        $this->assertSame(['Women', 'Sale', 'About us', 'Gift card', 'Instagram'], array_column($categories, 'title'));
        $this->assertSame(['collection', 'url', 'page', 'product', 'url'], array_column($categories, 'type'));
        $this->assertSame('gid://shopify/Collection/3001', $categories[0]['collection_id']);
        $this->assertSame('women', $categories[0]['slug']);
        $this->assertSame('https://acme.example/collections/women', $categories[0]['url']);
        $this->assertNotNull($categories[0]['image']);
        $this->assertSame('Dresses', $categories[0]['children'][0]['title']);
    }

    public function test_link_menu_items_are_kept_with_their_url_and_children(): void
    {
        [, $sale, $about, $giftCard, $instagram] = $this->provider()->categories();

        $this->assertSame('gid://shopify/MenuItem/4003', $sale->id);
        $this->assertNull($sale->collectionId);
        $this->assertSame('https://acme.example/pages/sale-landing', $sale->url);
        $this->assertSame('Sale', $sale->children[0]->title);
        $this->assertSame('gid://shopify/Collection/3003', $sale->children[0]->collectionId);
        $this->assertSame(CategoryType::Collection, $sale->children[0]->type);

        $this->assertSame(CategoryType::Page, $about->type);
        $this->assertSame('about-us', $about->slug);
        $this->assertNull($about->collectionId);

        $this->assertSame(CategoryType::Product, $giftCard->type);
        $this->assertSame('gift-card', $giftCard->slug);
        $this->assertSame('https://cdn.shopify.com/s/files/1/0001/products/gift-card.jpg', $giftCard->image->url);

        $this->assertSame(['url', 'https://instagram.com/acme', null], [$instagram->type->value, $instagram->url, $instagram->slug]);
    }

    public function test_brands_are_deduplicated_sorted_and_searchable(): void
    {
        $this->assertSame(['arabian oud', 'Maison Nour', 'Zeta'], array_map(fn ($brand) => $brand->name, $this->provider()->brands()));
        $this->assertSame(['Zeta'], array_map(fn ($brand) => $brand->id, $this->provider()->brands('ze')));
    }

    public function test_cart_maps_lines_and_cost(): void
    {
        $cart = $this->provider()->addCartLines(ShopifyFixtures::CART_ID, [new CartLineInput(ShopifyFixtures::VARIANT_ID, 2)], 'customer-token');

        $this->assertSame([['merchandiseId' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]], ShopifyFixtures::variablesFor('CartLinesAdd')[0]['lines']);
        $this->assertSame(2, $cart->totalQuantity);
        $this->assertSame(29800, $cart->subtotal->amount);
        $this->assertSame(29800, $cart->lines[0]->total->amount);
        $this->assertSame(14900, $cart->lines[0]->variant->price->amount);
        $this->assertSame(ShopifyFixtures::PRODUCT_ID, $cart->lines[0]->productId);
        $this->assertSame('Linen Shirt', $cart->lines[0]->productTitle);
        $this->assertSame('linen-shirt', $cart->lines[0]->productSlug);
        $this->assertSame(7, $cart->lines[0]->variant->quantityAvailable);
        $this->assertStringContainsString('quantityAvailable', StorefrontQueries::CART_FRAGMENT);
        $this->assertSame('Linen Shirt front', $cart->lines[0]->productImage->alt);
        // Card 8.12: the shopper goes on the cart as buyerIdentity (createCart, identifyCartBuyer), never as a header.
        Http::assertNotSent(fn ($request) => $request->hasHeader('X-Shopify-Customer-Access-Token'));
    }

    public function test_order_maps_admin_payload(): void
    {
        $order = $this->provider()->order(ShopifyFixtures::ORDER_ID);

        $this->assertSame('#1142', $order->number);
        $this->assertSame(32350, $order->total->amount);
        $this->assertSame(29800, $order->subtotal->amount);
        $this->assertSame(1500, $order->shipping->amount);
        $this->assertSame(1050, $order->tax->amount);
        $this->assertSame(PaymentStatus::Paid, $order->paymentStatus);
        $this->assertSame(FulfillmentStatus::PartiallyFulfilled, $order->fulfillmentStatus);
        $this->assertSame('2026-11-20T10:15:00Z', $order->createdAt);
        $this->assertSame('00000', $order->shippingAddress->postalCode);
        $this->assertSame(
            ['title' => 'Linen Shirt', 'quantity' => 2, 'total' => ['amount' => 29800, 'currency' => 'AED'], 'variant_title' => 'S', 'sku' => 'LS-S', 'variant_id' => null, 'product_id' => null, 'image' => null, 'options' => [], 'unit_price' => null],
            json_decode(json_encode($order->lines[0]->toArray()), true),
        );
        $this->assertSame('success', $order->shipments[0]->status);
        $this->assertSame(['company' => 'Aramex', 'number' => 'AX123', 'url' => 'https://aramex.example/track/AX123'], $order->shipments[0]->tracking[0]->toArray());
        $this->assertSame(['title' => 'Linen Shirt', 'quantity' => 1], $order->shipments[0]->items[0]->toArray());
        $this->assertSame('2026-11-21T08:00:00Z', $order->shipments[0]->updatedAt);
        $this->assertSame('2026-11-23T18:00:00Z', $order->shipments[0]->estimatedDeliveryAt);
    }

    public function test_order_accepts_a_bare_numeric_id(): void
    {
        $this->assertSame(ShopifyFixtures::ORDER_ID, $this->provider()->order('6001')->id);
    }

    public function test_store_settings_map_payment_settings_and_languages(): void
    {
        $settings = $this->provider()->storeSettings();

        $this->assertSame([
            'currency' => 'AED',
            'country' => 'AE',
            'card_brands' => ['VISA', 'MASTERCARD', 'AMERICAN_EXPRESS'],
            'digital_wallets' => ['APPLE_PAY', 'GOOGLE_PAY'],
            'languages' => [
                ['code' => 'ar', 'name' => 'العربية'],
                ['code' => 'en', 'name' => 'English'],
                ['code' => 'pt-BR', 'name' => 'português (Brasil)'],
            ],
        ], $settings->toArray());
        $this->assertStringContainsString('query StoreSettings {', ShopifyFixtures::documentsFor('StoreSettings')[0]);
    }

    public function test_store_settings_follow_the_country_but_not_the_language(): void
    {
        $this->provider()->withContext(new CommerceContext('en', 'SA'))->storeSettings();

        $this->assertStringContainsString('query StoreSettings($country: CountryCode) @inContext(country: $country) {', ShopifyFixtures::documentsFor('StoreSettings')[0]);
        $this->assertSame(['country' => 'SA'], ShopifyFixtures::variablesFor('StoreSettings')[0]);
    }

    public function test_store_settings_are_cached_per_client(): void
    {
        $this->provider()->storeSettings();
        $this->provider()->storeSettings();

        $this->assertCount(1, ShopifyFixtures::documentsFor('StoreSettings'));
    }

    public function test_store_branding(): void
    {
        $this->assertSame([
            'name' => 'Acme',
            'logo_url' => 'https://cdn.shopify.com/s/files/1/0001/files/acme-logo.png',
            'primary_color' => '#112233',
            'secondary_color' => null,
        ], $this->provider()->storeBranding()->toArray());
    }

    public function test_all_collections_come_from_the_admin_api(): void
    {
        $collections = $this->provider()->allCollections(50);

        $this->assertSame(['gid://shopify/Collection/3002', 'gid://shopify/Collection/3001'], array_map(fn ($collection) => $collection->id, $collections));
        $this->assertSame('women', $collections[1]->slug);
        $this->assertSame('https://cdn.shopify.com/s/files/1/0001/collections/women.jpg', $collections[1]->image->url);
        $this->assertNull($collections[0]->image);
        $this->assertSame(['first' => 50], ShopifyFixtures::variablesFor('GetCollections')[0]);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/admin/api/'));
    }

    public function test_replacing_categories_updates_the_menu_and_drops_the_cached_catalog(): void
    {
        $provider = $this->provider();
        $provider->categories();
        $provider->categories();
        $this->assertCount(1, ShopifyFixtures::documentsFor('Menu'));

        $provider->replaceCategories(array_reverse($provider->allCollections()));

        $this->assertSame([
            'id' => 'gid://shopify/Menu/9',
            'title' => 'Flutter Menu',
            'handle' => ShopifyProvider::MENU_HANDLE,
            'items' => [
                ['title' => 'Women', 'type' => 'COLLECTION', 'resourceId' => 'gid://shopify/Collection/3001'],
                ['title' => 'Bags', 'type' => 'COLLECTION', 'resourceId' => 'gid://shopify/Collection/3002'],
            ],
        ], ShopifyFixtures::variablesFor('menuUpdate')[0]);

        $provider->categories();
        $this->assertCount(2, ShopifyFixtures::documentsFor('Menu'));
    }
}
