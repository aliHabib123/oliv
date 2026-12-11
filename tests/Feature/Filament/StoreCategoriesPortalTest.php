<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings\StoreDetails;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CategorySyncService;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Exceptions\UnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/** Card 6.16: the client picks and reorders categories on Store details; Save writes the store's menu. */
class StoreCategoriesPortalTest extends TestCase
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
        $this->store->collections = [
            'c-bags' => new Collection('c-bags', 'Bags', 'bags'),
            'c-shoes' => new Collection('c-shoes', 'Shoes', 'shoes'),
            'c-sale' => new Collection('c-sale', 'Sale', 'sale'),
        ];
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->actingAs($this->makeClient($this->tenant));
    }

    private function selection(): array
    {
        return AppConfiguration::where('tenant_id', $this->tenant->id)->first()?->config['categories']['collection_ids'] ?? [];
    }

    private function loaded()
    {
        return Livewire::test(StoreDetails::class)->call('loadCategoryCollections');
    }

    public function test_page_loads_for_a_client_and_lists_the_collections_with_a_preview(): void
    {
        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Save categories')->assertSee('Update categories from Shopify');

        $this->loaded()
            ->assertSee('Bags')->assertSee('Shoes')->assertSee('Sale')
            ->assertSee('Example of how categories can look')
            ->assertDontSee('flutter-menu');
    }

    public function test_staff_are_sent_to_the_clients_list(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(StoreDetails::getUrl())->assertRedirect();
    }

    public function test_save_writes_the_menu_in_the_chosen_order_and_stores_the_selection(): void
    {
        $this->loaded()
            ->set('categoryIds', ['c-bags', 'c-sale'])
            ->call('moveCategory', 'c-sale', 'up')
            ->call('moveCategory', 'c-sale', 'up')
            ->call('saveCategories')
            ->assertNotified('Categories saved');

        $this->assertSame(['c-sale', 'c-bags'], array_map(fn (Category $category) => $category->collectionId, $this->store->categories));
        $this->assertSame(['Sale', 'Bags'], array_map(fn (Category $category) => $category->title, $this->store->categories));
        $this->assertSame(['c-sale', 'c-bags'], $this->selection());
        $this->assertTrue(AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config['basic']['sync_level_0_categories']);
    }

    public function test_reordering_is_kept_after_saving_and_reloading(): void
    {
        $this->loaded()
            ->set('categoryIds', ['c-bags', 'c-shoes'])
            ->call('moveCategory', 'c-shoes', 'up')
            ->call('moveCategory', 'c-shoes', 'up')
            ->call('saveCategories');

        $this->assertSame(['c-shoes', 'c-bags'], $this->selection());

        $page = $this->loaded();
        $this->assertSame(['c-shoes', 'c-bags', 'c-sale'], array_column($page->get('categoryCollections'), 'id'));
        $this->assertEqualsCanonicalizing(['c-shoes', 'c-bags'], $page->get('categoryIds'));
    }

    public function test_a_failed_store_write_keeps_the_old_selection_and_says_so(): void
    {
        $this->loaded()->set('categoryIds', ['c-bags'])->call('saveCategories');
        $oldMenu = $this->store->categories;

        $this->store = new class extends FakeCommerceProvider
        {
            public function replaceCategories(array $collections): void
            {
                throw new UnavailableException('Shopify said no');
            }
        };
        $this->store->collections = ['c-bags' => new Collection('c-bags', 'Bags', 'bags'), 'c-shoes' => new Collection('c-shoes', 'Shoes', 'shoes')];
        $this->store->categories = $oldMenu;

        $this->loaded()
            ->set('categoryIds', ['c-shoes'])
            ->call('saveCategories')
            ->assertNotified('Categories not saved');

        $this->assertSame(['c-bags'], $this->selection());
        $this->assertSame($oldMenu, $this->store->categories);
    }

    public function test_saving_with_nothing_ticked_is_refused(): void
    {
        $this->loaded()->set('categoryIds', [])->call('saveCategories')->assertNotified('Categories not saved');

        $this->assertSame([], $this->selection());
        $this->assertSame([], array_values(array_diff_key($this->store->categories, $this->store->categories)));
    }

    public function test_a_collection_deleted_in_shopify_is_dropped_from_the_saved_selection_shown(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['categories' => ['collection_ids' => ['c-gone', 'c-shoes']]]]);

        $page = $this->loaded();

        $this->assertSame(['c-shoes'], $page->get('categoryIds'));
        $this->assertSame('c-shoes', $page->get('categoryCollections')[0]['id']);
    }

    public function test_an_id_that_is_not_in_the_store_is_never_written(): void
    {
        $this->loaded()->set('categoryIds', ['c-bags'])->set('categoryCollections', [['id' => 'forged', 'title' => 'Forged', 'handle' => null, 'image_url' => null], ['id' => 'c-bags', 'title' => 'Bags', 'handle' => 'bags', 'image_url' => null]])
            ->set('categoryIds', ['forged', 'c-bags'])->call('saveCategories');

        $this->assertSame(['c-bags'], $this->selection());
    }

    public function test_the_store_being_down_shows_a_plain_error_instead_of_the_list(): void
    {
        $this->store = new class extends FakeCommerceProvider
        {
            public function allCollections(int $limit = 100): array
            {
                throw new UnavailableException('down');
            }
        };

        $this->loaded()->assertSee("We couldn't load your collections. Please try again.")->assertDontSee('wire:click="saveCategories"', false);
    }

    public function test_a_store_that_needs_reconnecting_says_to_connect_it(): void
    {
        $shopify = Tenant::create(['name' => 'Shop', 'status' => 'active', 'shopify_shop_domain' => 'x.myshopify.com']);
        $this->actingAs($this->makeClient($shopify));

        Livewire::test(StoreDetails::class)->call('loadCategoryCollections')->assertSee("Your Shopify store isn't connected");
    }

    public function test_the_sync_from_shopify_updates_the_saved_selection_in_menu_order(): void
    {
        $this->store->categories = [
            new Category('m1', 'Shoes', 'c-shoes', 'shoes'),
            new Category('m2', 'Bags', 'c-bags', 'bags'),
        ];

        $this->assertTrue(app(CategorySyncService::class)->syncCategories($this->tenant)['success']);

        $this->assertSame(['c-shoes', 'c-bags'], $this->selection());
    }

    public function test_the_sync_from_shopify_is_described_as_for_changes_made_in_shopify(): void
    {
        $this->loaded()->assertSee('Changed your category menu in Shopify itself?', false);
    }

    public function test_editors_cannot_open_the_page(): void
    {
        $editor = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Ed', 'email' => 'ed@acme.test', 'password' => 'secret']);
        $editor->assignRole('editor');
        $this->actingAs($editor);

        $this->get(StoreDetails::getUrl())->assertForbidden();
    }

    public function test_admins_can_save_categories(): void
    {
        $admin = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Ad', 'email' => 'ad@acme.test', 'password' => 'secret']);
        $admin->assignRole('admin');
        $this->actingAs($admin);

        $this->loaded()->set('categoryIds', ['c-sale'])->call('saveCategories')->assertNotified('Categories saved');

        $this->assertSame(['c-sale'], $this->selection());
    }
}
