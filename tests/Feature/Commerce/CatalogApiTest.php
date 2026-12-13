<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Commerce\Data\Variant;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

class CatalogApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Tenant $otherTenant;

    /** @var array<int, FakeCommerceProvider> */
    private array $stores = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->otherTenant = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);

        $this->stores[$this->tenant->id] = FakeCommerceProvider::withSampleCatalog();
        $this->stores[$this->otherTenant->id] = new FakeCommerceProvider(products: [
            'other-product' => new Product('other-product', 'Dates Box', 'dates-box', brand: 'Bateel',
                minPrice: new Money(5000, 'SAR'), variants: [new Variant('other-product-v1', 'Default', new Money(5000, 'SAR'))]),
        ]);

        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $this->stores[$tenant->id]);
    }

    private function catalog(string $uri, ?Tenant $tenant = null)
    {
        return $this->getJson("/api/v1/catalog/{$uri}", ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
    }

    public function test_requires_a_client(): void
    {
        $this->getJson('/api/v1/catalog/products')->assertNotFound()->assertJson(['ok' => false, 'error' => 'Tenant not found']);
    }

    public function test_lists_a_collection_with_filters_sort_and_paging(): void
    {
        $first = $this->catalog('products?collection_id=fake-collection-women&tag[]=linen&sort=price_desc&first=1')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.0.id', 'fake-product-3')
            ->assertJsonPath('data.0.min_price', ['amount' => 39900, 'currency' => 'AED'])
            ->assertJsonPath('page.has_next_page', true)
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('facets.0.label', 'Brand');

        $this->catalog('products?collection_id=fake-collection-women&tag[]=linen&sort=price_desc&first=1&after='.$first->json('page.end_cursor'))
            ->assertJsonPath('data.0.id', 'fake-product-1')
            ->assertJsonPath('page.has_next_page', false);
    }

    public function test_applies_brand_price_availability_and_facet_filters(): void
    {
        $this->catalog('products?brand[]=Maison%20Nour&available=1')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'fake-product-1');

        $this->catalog('products?min_price=9000&max_price=20000&currency=AED')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'fake-product-1');

        $value = $this->catalog('products')->json('facets.0.values.1');
        $this->catalog('products?facet[]='.urlencode($value['token']))
            ->assertJsonCount($value['count'], 'data')
            ->assertJsonPath('data.0.brand', $value['label']);
    }

    public function test_validates_list_parameters(): void
    {
        $this->catalog('products?sort=cheapest')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->catalog('products?min_price=100')->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->catalog('products?first=500')->assertUnprocessable()->assertJsonValidationErrors('first');
    }

    public function test_unknown_collection_is_not_found(): void
    {
        $this->catalog('products?collection_id=nope')->assertNotFound()->assertJson(['ok' => false, 'error' => 'Collection not found.']);
    }

    public function test_store_errors_map_to_http_statuses(): void
    {
        $this->stores[$this->tenant->id] = new class extends FakeCommerceProvider
        {
            public function products(ProductQuery $query = new ProductQuery): ProductPage
            {
                throw $query->options ? new UnsupportedFeatureException('Not here.') : new RateLimitedException('Slow down.');
            }
        };

        $this->catalog('products?option[Size][]=M')->assertUnprocessable()->assertJson(['ok' => false, 'error' => 'Not here.']);
        $this->catalog('products')->assertStatus(429);
    }

    public function test_search_returns_products_and_facets(): void
    {
        $this->catalog('search')->assertUnprocessable()->assertJsonValidationErrors('q');

        $this->catalog('search?q=linen')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Linen Shirt')
            ->assertJsonPath('facets.0.values.0.token', 'brand:Maison Nour');
    }

    public function test_search_can_be_limited_to_a_collection(): void
    {
        $store = $this->stores[$this->tenant->id];
        $store->collections['fake-collection-sale'] = new Collection('fake-collection-sale', 'Sale', 'sale');
        $store->collectionProducts['fake-collection-sale'] = ['fake-product-2'];

        $this->catalog('search?q=s&collection_id=fake-collection-sale')->assertOk()->assertJsonPath('data.*.id', ['fake-product-2']);
        $this->catalog('search?q=s&collection_slug=sale')->assertOk()->assertJsonPath('data.*.id', ['fake-product-2']);
        $this->catalog('search?q=s')->assertOk()->assertJsonCount(2, 'data');
        $this->catalog('search?q=s&collection_slug=missing')->assertNotFound();
    }

    public function test_products_carry_url_and_brand_id(): void
    {
        $this->catalog('product?id=fake-product-1')
            ->assertJsonPath('data.url', 'https://fake.store/products/linen-shirt')
            ->assertJsonPath('data.brand_id', 'Maison Nour');

        $brandId = $this->catalog('products?first=1')->json('data.0.brand_id');
        $this->catalog('products?brand[]='.urlencode($brandId))->assertJsonPath('data.*.brand_id', [$brandId, $brandId]);
    }

    public function test_categories_keep_link_items(): void
    {
        $this->stores[$this->tenant->id]->categories = [
            new Category('fake-category-women', 'Women', 'fake-collection-women', 'women', url: 'https://fake.store/collections/women'),
            new Category('fake-category-blog', 'Journal', type: CategoryType::Url, url: 'https://fake.store/blogs/journal'),
        ];

        $this->catalog('categories')
            ->assertJsonPath('data.*.type', ['collection', 'url'])
            ->assertJsonPath('data.1.collection_id', null)
            ->assertJsonPath('data.1.url', 'https://fake.store/blogs/journal');
    }

    public function test_product_detail_by_id_and_slug(): void
    {
        $this->catalog('product?id=fake-product-1')
            ->assertOk()
            ->assertJsonPath('data.slug', 'linen-shirt')
            ->assertJsonPath('data.variants.0.id', 'fake-product-1-v1')
            ->assertJsonPath('data.variants.0.price', ['amount' => 14900, 'currency' => 'AED']);

        $this->catalog('product?slug=silk-scarf')->assertJsonPath('data.id', 'fake-product-2');
        $this->catalog('product?id=missing')->assertNotFound()->assertJson(['ok' => false, 'error' => 'Product not found']);
        $this->catalog('product')->assertUnprocessable();
    }

    public function test_products_by_ids_keep_order(): void
    {
        $this->catalog('products/by-ids?ids[]=fake-product-2&ids[]=missing&ids[]=fake-product-1')
            ->assertOk()
            ->assertJsonPath('data.*.id', ['fake-product-2', 'fake-product-1']);

        $this->catalog('products/by-ids?ids=fake-product-3,fake-product-1')->assertJsonPath('data.*.id', ['fake-product-3', 'fake-product-1']);
        $this->catalog('products/by-ids')->assertUnprocessable()->assertJsonValidationErrors('ids');
    }

    public function test_collections_categories_and_brands(): void
    {
        $this->catalog('collections')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'fake-collection-women')
            ->assertJsonPath('page.has_next_page', false);

        $this->catalog('categories')
            ->assertJsonPath('data.0.title', 'Women')
            ->assertJsonPath('data.0.collection_id', 'fake-collection-women')
            ->assertJsonPath('data.0.children.0.title', 'All');

        $this->catalog('brands')->assertJsonPath('data.*.name', ['Arabian Oud', 'Maison Nour']);
        $this->catalog('brands?q=maison')->assertJsonPath('data.*.id', ['Maison Nour']);
    }

    public function test_clients_only_see_their_own_store(): void
    {
        $this->catalog('products')->assertJsonCount(3, 'data');

        $this->catalog('products', $this->otherTenant)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'other-product')
            ->assertJsonPath('data.0.min_price.currency', 'SAR');

        $this->catalog('brands', $this->otherTenant)->assertJsonPath('data.*.name', ['Bateel']);
        $this->catalog('product?id=fake-product-1', $this->otherTenant)->assertNotFound();
    }

    public function test_catalog_reads_are_cached_per_client_with_normalised_keys(): void
    {
        $store = $this->stores[$this->tenant->id];

        $this->catalog('products?brand[]=Maison%20Nour&brand[]=Arabian%20Oud&first=5');
        $this->catalog('products?first=5&brand[]=Arabian%20Oud&brand[]=Maison%20Nour');
        $this->assertSame(['products'], $store->calls);

        $this->catalog('products?brand[]=Maison%20Nour&brand[]=Arabian%20Oud&first=5', $this->otherTenant);
        $this->assertSame(['products'], $store->calls);
        $this->assertSame(['products'], $this->stores[$this->otherTenant->id]->calls);

        $this->catalog('brands');
        $this->catalog('brands?q=nour');
        $this->assertSame(['products', 'brands'], $store->calls);

        CachingCommerceProvider::forget($this->tenant);
        $this->catalog('products?brand[]=Maison%20Nour&brand[]=Arabian%20Oud&first=5');
        $this->assertSame(['products', 'brands', 'products'], $store->calls);
    }

    public function test_option_names_keep_their_case_in_the_cache_key(): void
    {
        $store = $this->stores[$this->tenant->id];

        $this->catalog('products?collection_id=fake-collection-women&option[Size][]=S&option[Size][]=M');
        $this->catalog('products?collection_id=fake-collection-women&option[Size][]=M&option[Size][]=S');
        $this->assertSame(['products'], $store->calls);

        $this->catalog('products?collection_id=fake-collection-women&option[size][]=S&option[size][]=M');
        $this->assertSame(['products', 'products'], $store->calls);
    }

    public function test_cached_pages_survive_serialization(): void
    {
        $page = FakeCommerceProvider::withSampleCatalog()->products();

        $this->assertEquals($page, unserialize(serialize($page)));
    }

    public function test_catalog_is_rate_limited_per_app_key(): void
    {
        config(['commerce.rate_limits.catalog' => 2]);

        $this->catalog('brands')->assertOk();
        $this->catalog('brands')->assertOk();
        $this->catalog('brands')->assertStatus(429);
        $this->catalog('brands', $this->otherTenant)->assertOk();
    }

    public function test_search_within_a_collection_has_its_own_rate_limit(): void
    {
        config(['commerce.rate_limits.scoped_search' => 2]);

        $this->catalog('search?q=s&collection_id=fake-collection-women')->assertOk();
        $this->catalog('search?q=s&collection_slug=women')->assertOk();
        $this->catalog('search?q=s&collection_id=fake-collection-women')->assertStatus(429);
        $this->catalog('search?q=s')->assertOk();
        $this->catalog('search?q=s&collection_id=fake-collection-women', $this->otherTenant)->assertNotFound();
    }

    public function test_list_inputs_are_capped(): void
    {
        $tooMany = implode('&', array_map(fn ($i) => "brand[]=b{$i}", range(1, 21)));

        $this->catalog("products?{$tooMany}")->assertUnprocessable();
        $this->catalog('products?after='.str_repeat('a', 256))->assertUnprocessable();
        $this->catalog('products?collection_id='.str_repeat('a', 256))->assertUnprocessable();
        $this->catalog('product?slug='.str_repeat('a', 256))->assertUnprocessable();
        $this->catalog('products/by-ids?ids[]='.str_repeat('a', 256))->assertUnprocessable();
    }

    public function test_languages_are_read_from_the_store_once_then_served_from_the_client(): void
    {
        $this->getJson('/api/v1/catalog/languages')->assertNotFound();

        $expected = ['ok' => true, 'data' => [
            'default_language' => 'en',
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']],
        ]];
        $this->catalog('languages')->assertOk()->assertExactJson($expected);
        $this->catalog('languages')->assertOk()->assertExactJson($expected);
        $this->getJson('/api/v1/catalog/languages?country=SA', ['X-App-Key' => $this->tenant->app_key])->assertOk()->assertExactJson($expected);
        $this->catalog('languages', $this->otherTenant)->assertOk();

        $this->assertSame(1, collect($this->stores[$this->tenant->id]->calls)->filter(fn ($call) => $call === 'storeSettings')->count());
        $this->assertSame([['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], $this->tenant->refresh()->languages);
        $this->assertSame('en', $this->tenant->default_language);
    }

    public function test_stored_languages_win_over_the_store(): void
    {
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'ar'])->save();

        $this->catalog('languages')->assertOk()->assertExactJson(['ok' => true, 'data' => [
            'default_language' => 'ar',
            'languages' => [['code' => 'ar', 'name' => 'العربية'], ['code' => 'en', 'name' => 'English']],
        ]]);
        $this->assertNotContains('storeSettings', $this->stores[$this->tenant->id]->calls);
    }

    public function test_a_store_without_supported_languages_serves_english_and_is_read_again_later(): void
    {
        $this->stores[$this->tenant->id]->settings = new StoreSettings('AED', 'AE', languages: [new StoreLanguage('de', 'Deutsch')]);

        $this->catalog('languages')->assertOk()->assertExactJson(['ok' => true, 'data' => [
            'default_language' => 'en',
            'languages' => [['code' => 'en', 'name' => 'English']],
        ]]);
        $this->assertNull($this->tenant->refresh()->languages);
    }

    public function test_languages_when_the_store_is_unreachable(): void
    {
        $this->stores[$this->tenant->id]->settings = null;

        $this->catalog('languages')->assertStatus(503)->assertJson(['ok' => false]);
    }
}
