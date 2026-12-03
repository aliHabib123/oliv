<?php

namespace Tests\Feature;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\LandingPages\LandingPageCache;
use App\Services\LandingPages\LandingPagePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Commerce\LandingPageStore;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 3.21: GET /v1/landing-pages/{handle} and its products.
 */
class LandingPagesApiTest extends TestCase
{
    use LandingPageFixtures;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        Storage::fake('public', ['url' => 'https://cdn.test/storage']);

        $this->travelTo('2026-09-01 12:00:00');
        $this->tenant = $this->landingClient();
    }

    private function page(string $handle, ?Tenant $tenant = null, array $headers = [])
    {
        return $this->getJson("/api/v1/landing-pages/{$handle}", $headers + ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
    }

    private function products(string $handle, array $query = [], ?Tenant $tenant = null)
    {
        return $this->getJson("/api/v1/landing-pages/{$handle}/products?".http_build_query($query), ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
    }

    private function content(array $overrides = []): array
    {
        return array_replace(self::contentOf(self::landingFixture('landing_page.back-to-school')), $overrides);
    }

    /**
     * @return list<string>
     */
    private function ids($response): array
    {
        return array_column($response->json('data'), 'id');
    }

    private function assertGone($response): void
    {
        $response->assertNotFound()->assertExactJson([
            'ok' => false,
            'error' => 'not_found',
            'message' => 'This page is no longer available.',
        ]);
    }

    public function test_dates_bound_the_page_and_its_products(): void
    {
        $this->publishedPage($this->tenant, 'sale', $this->content(['starts_at' => '2026-09-10T00:00:00Z', 'ends_at' => '2026-09-20T00:00:00Z']));

        $this->assertGone($this->page('sale'));
        $this->assertGone($this->products('sale'));

        $this->travelTo('2026-09-10 00:00:00');
        $this->page('sale')->assertOk()->assertJsonPath('starts_at', '2026-09-10T00:00:00Z')->assertJsonPath('ends_at', '2026-09-20T00:00:00Z');
        $this->products('sale')->assertOk();

        $this->travelTo('2026-09-20 00:00:00');
        $this->assertGone($this->page('sale'));
        $this->assertGone($this->products('sale'));
    }

    public function test_dates_typed_in_the_portal_are_read_in_the_clients_time_zone(): void
    {
        $this->tenant->forceFill(['timezone' => 'Asia/Dubai'])->save();

        $page = $this->publishedPage($this->tenant->refresh(), 'sale', $this->content(['starts_at' => '2026-09-02 00:00', 'ends_at' => '2026-09-03 00:00']));

        // Midnight in Dubai is 20:00 UTC the day before.
        $this->assertSame('2026-09-01T20:00:00Z', $page->publishedContent()['starts_at']);
        $this->travelTo('2026-09-01 19:59:59');
        $this->assertGone($this->page('sale'));
        $this->travelTo('2026-09-01 20:00:00');
        $this->page('sale')->assertOk()->assertJsonPath('starts_at', '2026-09-01T20:00:00Z')->assertJsonPath('ends_at', '2026-09-02T20:00:00Z');
    }

    public function test_unpublished_and_never_published_pages_are_not_found(): void
    {
        $publisher = app(LandingPagePublisher::class);
        $publisher->create($this->tenant, 'draft-only', $this->content(['starts_at' => null, 'ends_at' => null]));
        $taken = $this->publishedPage($this->tenant, 'taken-down', $this->content(['starts_at' => null, 'ends_at' => null]));

        $this->page('taken-down')->assertOk();
        $publisher->unpublish($taken);

        $this->assertGone($this->page('draft-only'));
        $this->assertGone($this->page('taken-down'));
        $this->assertGone($this->products('taken-down'));

        $publisher->publish($taken->refresh());
        $this->page('taken-down')->assertOk();
    }

    public function test_another_clients_handle_and_unknown_handles_are_not_found(): void
    {
        $other = $this->landingClient('Other');
        $this->publishedFixture($other, 'landing_page.back-to-school');

        $this->page('back-to-school', $other)->assertOk();
        $this->assertGone($this->page('back-to-school'));
        $this->assertGone($this->products('back-to-school'));
        $this->assertGone($this->page('Not-A-Handle'));
        $this->assertGone($this->page(str_repeat('a', 65)));
        $this->getJson('/api/v1/landing-pages/back-to-school')->assertNotFound();
        $this->getJson('/api/v1/landing-pages/back-to-school', ['X-App-Key' => 'unknown'])->assertNotFound();
    }

    public function test_drafts_stay_off_the_api_until_published_and_publishing_drops_the_cache(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->page('back-to-school')->assertJsonPath('title.en', 'Back to school');

        $publisher = app(LandingPagePublisher::class);
        $publisher->saveDraft($page, $this->content(['title' => ['en' => 'Back to school 2026']]));

        DB::enableQueryLog();
        $this->page('back-to-school')->assertJsonPath('title.en', 'Back to school');
        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'landing_pages')), 'Served from the cache');

        $publisher->publish($page->refresh());
        $this->page('back-to-school')->assertJsonPath('title.en', 'Back to school 2026');
    }

    public function test_a_page_is_cached_per_client(): void
    {
        $other = $this->landingClient('Other');
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->publishedPage($other, 'back-to-school', $this->content(['title' => ['en' => 'Other school']]));

        $this->page('back-to-school')->assertJsonPath('title.en', 'Back to school');
        $this->page('back-to-school', $other)->assertJsonPath('title.en', 'Other school');

        LandingPageCache::forgetTenant($other->id);
        $this->assertNotNull(Cache::get(LandingPageCache::key($this->tenant->id, 'back-to-school')));
        $this->assertNull(Cache::get(LandingPageCache::key($other->id, 'back-to-school')));
    }

    public function test_widgets_follow_the_theme_and_the_landing_page_rules(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $sections = self::landingFixture('landing_page.back-to-school')['sections'];
        $sections[0]['visible'] = false;
        $sections[1]['schedule'] = ['starts_at' => '2026-10-01T00:00:00Z', 'ends_at' => null];
        // Stored before the rules existed or by hand: never served.
        $sections[] = ['id' => 'lp_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => []]];
        $page->forceFill(['sections' => $sections])->save();

        $this->assertSame(['lp_promo'], array_column($this->page('back-to-school')->json('sections'), 'id'));

        // Grocery allows no shop_by_brand; the theme change drops the cached page.
        $grocery = Theme::where('key', 'grocery')->first();
        $allowed = array_column($grocery->toContract()['allowed_sections'], 'type');
        $this->tenant->update(['theme_id' => $grocery->id]);

        $this->assertSame(in_array('promo_banner', $allowed, true) ? ['lp_promo'] : [], array_column($this->page('back-to-school')->json('sections'), 'id'));
    }

    public function test_uploaded_banner_is_served_with_its_address_and_left_out_when_the_file_is_gone(): void
    {
        Storage::disk('public')->put('landing-pages/1/banner.jpg', 'jpg');
        $banner = ['image' => ['url' => 'https://old-host.test/storage/landing-pages/1/banner.jpg', 'ratio' => 'banner'], 'title' => ['en' => 'Hi']];

        $page = $this->publishedPage($this->tenant, 'sale', $this->content(['banner' => $banner]));

        $this->assertSame(['url' => 'landing-pages/1/banner.jpg', 'ratio' => 'banner'], $page->banner['image'], 'Stored as a path, at the banner ratio');
        $this->page('sale')->assertJsonPath('banner.image', ['url' => 'https://cdn.test/storage/landing-pages/1/banner.jpg', 'ratio' => 'banner']);

        Storage::disk('public')->delete('landing-pages/1/banner.jpg');
        LandingPageCache::forgetTenant($this->tenant->id);
        $this->page('sale')->assertOk()->assertJsonPath('banner', null);
    }

    public function test_chips_come_from_the_store_in_the_clients_languages(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English']]])->save();

        $this->page('back-to-school')->assertJsonPath('products.filters.categories', [
            ['id' => LandingPageStore::BACKPACKS, 'title' => ['en' => 'Backpacks']],
            ['id' => LandingPageStore::SHOES, 'title' => ['en' => 'School shoes']],
            ['id' => LandingPageStore::UNIFORMS, 'title' => ['en' => 'Uniforms']],
        ])->assertJsonMissingPath('products.scope');
    }

    public function test_a_category_the_store_cant_name_is_left_out_of_the_chips(): void
    {
        $this->publishedPage($this->tenant, 'sale', $this->content([
            'product_scope' => ['categories' => [LandingPageStore::BACKPACKS, 'gid://shopify/Collection/404'], 'brands' => ['Unknown Brand']],
        ]));

        $response = $this->page('sale')->assertOk();

        $this->assertSame([LandingPageStore::BACKPACKS], array_column($response->json('products.filters.categories'), 'id'));
        $this->assertSame([['id' => 'Unknown Brand', 'name' => 'Unknown Brand']], $response->json('products.filters.brands'));
    }

    public function test_products_are_in_any_category_and_by_any_brand_of_the_page(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        // Categories AND brands: no uniform (Maison Lina), no scarf (no category).
        $this->assertEqualsCanonicalizing(['p-canvas', 'p-leather', 'p-mini', 'p-shoes', 'p-sneakers'], $this->ids($this->products('back-to-school')->assertOk()));

        $query = LandingPageStore::$queries[array_key_last(LandingPageStore::$queries)];
        $this->assertNull($query->collectionId);
        $this->assertSame([LandingPageStore::BACKPACKS, LandingPageStore::SHOES, LandingPageStore::UNIFORMS], $query->collectionIds);
        $this->assertSame(['Atelier Noor', 'Sahara Studio'], $query->brands);
    }

    public function test_products_of_a_page_with_categories_only(): void
    {
        $this->publishedPage($this->tenant, 'shoes', $this->content(['product_scope' => ['categories' => [LandingPageStore::SHOES, LandingPageStore::UNIFORMS], 'brands' => []]]));

        $this->assertEqualsCanonicalizing(['p-shoes', 'p-sneakers', 'p-shirt'], $this->ids($this->products('shoes')->assertOk()));
        $this->page('shoes')->assertJsonPath('products.filters.brands', []);
    }

    public function test_products_of_a_page_with_brands_only(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.brands-sale');

        $this->assertEqualsCanonicalizing(
            ['p-canvas', 'p-leather', 'p-mini', 'p-shoes', 'p-sneakers', 'p-shirt', 'p-scarf'],
            $this->ids($this->products('brands-sale')->assertOk()),
        );
        $this->assertEqualsCanonicalizing(['p-shirt'], $this->ids($this->products('brands-sale', ['brand' => 'Maison Lina'])));

        $query = LandingPageStore::$queries[array_key_last(LandingPageStore::$queries)];
        $this->assertSame([], $query->collectionIds);
        $this->assertSame(['Maison Lina'], $query->brands);
    }

    public function test_chips_narrow_within_the_page(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        $this->assertEqualsCanonicalizing(['p-canvas', 'p-leather', 'p-mini'], $this->ids($this->products('back-to-school', ['category' => LandingPageStore::BACKPACKS])));
        $this->assertEqualsCanonicalizing(['p-shoes', 'p-sneakers'], $this->ids($this->products('back-to-school', ['category' => LandingPageStore::SHOES])));
        $this->assertEqualsCanonicalizing(['p-canvas', 'p-mini', 'p-shoes'], $this->ids($this->products('back-to-school', ['brand' => 'Atelier Noor'])));
        $this->assertSame(['p-mini', 'p-canvas'], $this->ids($this->products('back-to-school', ['category' => LandingPageStore::BACKPACKS, 'brand' => 'Atelier Noor', 'sort' => 'price_asc'])));

        $query = LandingPageStore::$queries[array_key_last(LandingPageStore::$queries)];
        $this->assertSame(LandingPageStore::BACKPACKS, $query->collectionId);
        $this->assertSame([], $query->collectionIds);
        $this->assertSame(['Atelier Noor'], $query->brands);
        $this->assertSame(ProductSort::PriceAsc, $query->sort);
    }

    public function test_a_chip_not_on_the_page_is_rejected(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        $this->products('back-to-school', ['brand' => 'Maison Lina'])->assertUnprocessable()
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonPath('errors.brand', ['The selected brand is invalid.']);
        $this->products('back-to-school', ['category' => 'gid://shopify/Collection/999'])->assertUnprocessable()
            ->assertJsonPath('errors.category', ['The selected category is invalid.']);
        $this->products('back-to-school', ['sort' => 'popular', 'first' => 101])->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['sort', 'first']]);
        $this->getJson('/api/v1/landing-pages/back-to-school/products?country=XX', ['X-App-Key' => $this->tenant->app_key])->assertUnprocessable()
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonStructure(['errors' => ['country']]);
        $this->page('back-to-school', headers: ['X-Country' => 'XX'])->assertOk();
    }

    public function test_products_page_with_after_and_first(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        $first = $this->products('back-to-school', ['sort' => 'price_asc', 'first' => 2])->assertOk();
        $this->assertSame(['p-mini', 'p-shoes'], $this->ids($first));
        $first->assertJsonPath('page.has_next_page', true)->assertJsonPath('facets', []);

        $second = $this->products('back-to-school', ['sort' => 'price_asc', 'first' => 2, 'after' => $first->json('page.end_cursor')]);
        $this->assertSame(['p-canvas', 'p-sneakers'], $this->ids($second));

        $last = $this->products('back-to-school', ['sort' => 'price_asc', 'first' => 2, 'after' => $second->json('page.end_cursor')]);
        $this->assertSame(['p-leather'], $this->ids($last));
        $last->assertJsonPath('page.has_next_page', false);
    }

    public function test_a_category_gone_from_the_store_gives_an_empty_list(): void
    {
        $this->publishedPage($this->tenant, 'sale', $this->content(['product_scope' => ['categories' => ['gid://shopify/Collection/404'], 'brands' => []]]));

        $this->products('sale')->assertOk()->assertJsonPath('data', [])->assertJsonPath('page.has_next_page', false);
    }

    public function test_store_unavailable_is_503_for_products_and_the_page_still_loads(): void
    {
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->store = new class([], []) extends LandingPageStore
        {
            public function products(ProductQuery $query = new ProductQuery): ProductPage
            {
                throw new UnavailableException('Store is down.');
            }

            public function categories(): array
            {
                throw new UnavailableException('Store is down.');
            }

            public function brands(?string $search = null, int $limit = 100): array
            {
                throw new UnavailableException('Store is down.');
            }
        };

        $this->products('back-to-school')->assertStatus(503)->assertJsonPath('error', 'store_unavailable')->assertJsonMissingPath('errors');

        $page = $this->page('back-to-school')->assertOk();
        $page->assertJsonPath('products.filters.categories', []);
        $this->assertSame(['Atelier Noor', 'Sahara Studio'], array_column($page->json('products.filters.brands'), 'name'));
    }

    public function test_landing_pages_are_rate_limited_in_the_customer_shape(): void
    {
        config(['commerce.rate_limits.catalog' => 1]);
        $this->publishedFixture($this->tenant, 'landing_page.back-to-school');

        $this->page('back-to-school')->assertOk();
        $this->page('back-to-school')->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertJsonStructure(['retry_after']);
    }

    public function test_deleting_a_page_takes_it_off_the_api(): void
    {
        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->page('back-to-school')->assertOk();

        $page->delete();

        $this->assertGone($this->page('back-to-school'));
        $this->assertSame(0, LandingPage::count());
    }
}
