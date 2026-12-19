<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Widgets\PopularProductsChart;
use App\Models\CartEvent;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Services\CategorySyncService;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Home\HomeStoreHealth;
use App\Support\StoreTimeout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.7: Store details, the Home screen tabs, the popular products chart and category sync
 * read the store through CommerceProvider, not the Shopify Storefront client.
 */
class PortalStoreReadsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        $this->store->categories = [
            new Category('menu-women', 'Women', 'fake-collection-women', 'women', children: [
                new Category('menu-women-all', 'All', 'fake-collection-women', 'women-all'),
            ]),
            new Category('menu-men', 'Men', 'fake-collection-men', 'men'),
            new Category('menu-sale', 'Sale', type: CategoryType::Url, url: 'https://acme.example.com/sale'),
        ];
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->actingAs($this->makeClient($this->tenant));
    }

    private function storeDown(): void
    {
        $products = $this->store->products;

        $this->store = new class extends FakeCommerceProvider
        {
            public bool $down = true;

            /** @var list<int> */
            public array $timeouts = [];

            public function categories(): array
            {
                throw new UnavailableException('down');
            }

            public function product(string $id): ?Product
            {
                $this->timeouts[] = StoreTimeout::seconds(30);

                if ($this->down) {
                    $this->calls[] = 'product';

                    throw new UnavailableException('down');
                }

                return parent::product($id);
            }
        };
        $this->store->products = $products;
    }

    // ---------- Category menu ----------

    public function test_menu_categories_are_the_top_level_collections(): void
    {
        $this->assertSame([
            ['handle' => 'women', 'title' => 'Women', 'gid' => 'fake-collection-women'],
            ['handle' => 'men', 'title' => 'Men', 'gid' => 'fake-collection-men'],
        ], app(CategorySyncService::class)->menuCategories($this->tenant));
    }

    public function test_sync_reads_the_menu_fresh_and_updates_tabs(): void
    {
        $sync = app(CategorySyncService::class);
        $sync->menuCategories($this->tenant);
        $this->store->categories[1] = new Category('menu-men', 'Menswear', 'fake-collection-men-2', 'men');
        HomeTab::create(['tenant_id' => $this->tenant->id, 'category_handle' => 'men', 'category_title' => 'Men', 'name' => 'Men', 'status' => 'active']);

        $this->assertSame('Men', $sync->menuCategories($this->tenant)[1]['title'], 'portal reads are cached');

        $result = $sync->syncCategories($this->tenant);

        $this->assertTrue($result['success']);
        $this->assertSame('Successfully synced 2 categories from the store\'s category menu', $result['message']);
        $tab = HomeTab::where('category_handle', 'men')->sole();
        $this->assertSame(['Menswear', 'fake-collection-men-2'], [$tab->category_title, $tab->category_gid]);
        $this->assertIsArray(HomeTab::where('tenant_id', $this->tenant->id)->where('is_default', true)->sole()->sections, 'the default tab is created with sections');
        $this->assertSame('Menswear', $sync->menuCategories($this->tenant)[1]['title'], 'the sync refreshed the cache');
    }

    /** Card 6.4: the default tab comes from the client's own home_layout only, never a JSON file. */
    public function test_sync_builds_the_default_tab_from_the_clients_home_layout_only(): void
    {
        $sync = app(CategorySyncService::class);

        $sync->syncCategories($this->tenant);
        $this->assertSame([], HomeTab::where('tenant_id', $this->tenant->id)->where('is_default', true)->sole()->sections);

        $other = Tenant::create(['name' => 'Beta', 'status' => 'active', 'commerce_platform' => 'fake']);
        $other->forceFill(['home_layout' => [['type' => 'new_releases', 'data' => ['title' => 'New in', 'limit' => 4]]]])->save();

        $sync->syncCategories($other);
        $this->assertCount(1, HomeTab::where('tenant_id', $other->id)->where('is_default', true)->sole()->sections);
    }

    public function test_store_details_uses_the_same_category_words_as_the_sign_up_step(): void
    {
        Livewire::test(StoreDetails::class)
            ->assertSee('Top-level categories')
            ->assertSee('The first groups shoppers see and browse from')
            ->assertDontSee('flutter-menu')
            ->assertDontSee('Show category tabs')
            ->assertSee('Update categories from Shopify')
            ->assertDontSee('main categor', false);
    }

    public function test_store_details_sync_reports_each_outcome(): void
    {
        Livewire::test(StoreDetails::class)
            ->call('syncCategories')
            ->assertNotified('Categories updated')
            ->assertRedirect(HomeScreen::getUrl());

        $this->store->categories = [new Category('menu-sale', 'Sale', type: CategoryType::Url, url: 'https://acme.example.com/sale')];
        Livewire::test(StoreDetails::class)->call('syncCategories')->assertNotified('No categories found');

        $this->storeDown();
        Livewire::test(StoreDetails::class)->call('syncCategories')->assertNotified('Update failed');
    }

    public function test_home_screen_tabs_come_from_the_provider(): void
    {
        HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active']);

        Livewire::test(HomeScreen::class)
            ->assertSet('categoryMenuReady', true)
            ->assertSet('categories', [
                ['handle' => 'women', 'title' => 'Women', 'gid' => 'fake-collection-women'],
                ['handle' => 'men', 'title' => 'Men', 'gid' => 'fake-collection-men'],
            ]);
    }

    public function test_home_screen_tabs_leave_a_down_store_alone(): void
    {
        HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active']);
        HomeTab::create(['tenant_id' => $this->tenant->id, 'category_handle' => 'men', 'category_title' => 'Men', 'name' => 'Men', 'status' => 'active']);
        $this->storeDown();

        // No "set up your menu" hint for a store that didn't answer; set-up tabs stay reachable.
        Livewire::test(HomeScreen::class)
            ->assertSet('categoryMenuReady', true)
            ->assertSet('storeRead', false)
            ->assertSet('categories', [['handle' => 'men', 'title' => 'Men', 'gid' => null]]);

        $this->assertTrue(HomeStoreHealth::isDown($this->tenant->id));
    }

    // ---------- Popular products chart ----------

    private function chartLabels(): array
    {
        $method = new \ReflectionMethod(PopularProductsChart::class, 'getData');

        return $method->invoke(new PopularProductsChart)['labels'];
    }

    private function added(string $productId, int $quantity): void
    {
        CartEvent::create([
            'tenant_id' => $this->tenant->id,
            'device_id' => 'device-1',
            'event_type' => 'add_to_cart',
            'product_id' => $productId,
            'quantity' => $quantity,
        ]);
    }

    public function test_popular_products_are_named_from_the_store(): void
    {
        $this->added('fake-product-1', 3);
        $this->added('gid://shopify/Product/9876543210', 1);

        $this->assertSame(['Linen Shirt', 'Product #543210'], $this->chartLabels());
    }

    public function test_a_down_store_is_asked_once_and_the_fallback_label_is_kept_briefly(): void
    {
        $this->added('fake-product-1', 3);
        $this->added('fake-product-2', 2);
        $this->storeDown();

        $this->assertSame(['Product #duct-1', 'Product #duct-2'], $this->chartLabels());
        // One read with the short timeout; then the store is flagged down and not asked again.
        $this->assertSame(['product'], $this->store->calls);
        $this->assertSame([HomeStoreHealth::TIMEOUT_SECONDS], $this->store->timeouts);
        $this->assertTrue(HomeStoreHealth::isDown($this->tenant->id));

        // After the down window the fallback labels are still cached.
        $this->travel(HomeStoreHealth::DOWN_SECONDS + 1)->seconds();
        $this->assertSame(['Product #duct-1', 'Product #duct-2'], $this->chartLabels());
        $this->assertSame(['product'], $this->store->calls);

        // Once they expire, a store that is back names the products again.
        $this->store->down = false;
        $this->travel(PopularProductsChart::FALLBACK_TTL)->seconds();
        $this->assertSame(['Linen Shirt', $this->store->products['fake-product-2']->title], $this->chartLabels());
    }
}
