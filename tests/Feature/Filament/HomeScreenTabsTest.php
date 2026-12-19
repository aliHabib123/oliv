<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Resources\TenantResource\RelationManagers\HomeTabsRelationManager;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Home\LegacyBlockConverter;
use Database\Seeders\StarterPresetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 8.8 (was card 2.3): the Home screen page follows the client's Home layout. One Home screen shows no
 * tab bar; a Home screen per top-level category shows one tab per top-level category, in the client's
 * order, named as shoppers see the category, each with a badge. Tabs of categories that are no longer
 * top-level are hidden but kept (staff see them on the Client page).
 */
class HomeScreenTabsTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULT_BLOCKS = [['type' => 'new_releases', 'data' => ['title' => 'New in', 'limit' => 8]]];

    private const PRESET_BLOCKS = [['type' => 'product_list', 'data' => ['title' => 'Preset picks', 'products' => []]]];

    private Tenant $tenant;

    private HomeTab $defaultTab;

    /** @var list<array<string, mixed>> the store's category menu items (menu()) */
    private array $menuItems = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(StarterPresetSeeder::class);
        Http::preventStrayRequests();
        Http::fake(['*/graphql.json' => fn () => Http::response(['data' => ['menu' => ['items' => $this->menuItems]]])]);
        $this->menu([
            ['Women', 'women', 1],
            ['Men', 'men', 2],
        ]);

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);

        // Fashion: a Home screen for each top-level category unless the client chooses otherwise.
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();

        $this->defaultTab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'sections' => (new LegacyBlockConverter)->convert(self::DEFAULT_BLOCKS),
            'name' => 'Default tab',
            'status' => 'active',
        ]);

        $user = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret']);
        $user->assignRole('owner');
        $this->actingAs($user);
    }

    /**
     * The store's category menu: [title, handle, collection number].
     *
     * @param  list<array{0: string, 1: string, 2: int}>  $items
     */
    private function menu(array $items): void
    {
        // The store's answers are cached per client; a changed menu is read again.
        if (isset($this->tenant)) {
            CachingCommerceProvider::forget($this->tenant);
        }

        $this->menuItems = array_map(fn (array $item): array => [
            'id' => 'gid://shopify/MenuItem/'.$item[2],
            'title' => $item[0],
            'type' => 'COLLECTION',
            'url' => 'https://shop.example.com/collections/'.$item[1],
            'resource' => ['id' => 'gid://shopify/Collection/'.$item[2], 'handle' => $item[1], 'title' => $item[0]],
        ], $items);
    }

    /** The client's chosen top-level categories (card 8.7), as collection numbers in their order. */
    private function choose(int ...$collections): void
    {
        AppConfiguration::updateOrCreate(['tenant_id' => $this->tenant->id], ['config' => [
            'categories' => ['collection_ids' => array_map(fn (int $number): string => 'gid://shopify/Collection/'.$number, $collections)],
        ]]);
    }

    private function preset(string $name, string $themeKey, bool $active = true): Preset
    {
        return Preset::create([
            'name' => $name,
            'theme_id' => Theme::where('key', $themeKey)->value('id'),
            'layout_json' => json_encode(self::PRESET_BLOCKS),
            'is_active' => $active,
        ]);
    }

    private function categoryTab(string $handle, string $title, array $attributes = []): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'category_handle' => $handle,
            'category_title' => $title,
            'category_gid' => 'gid://shopify/Collection/'.($handle === 'women' ? 1 : ($handle === 'men' ? 2 : 9)),
            'sections' => (new LegacyBlockConverter)->convert(self::DEFAULT_BLOCKS),
            'sections_source' => HomeTab::SOURCE_V2,
            'name' => $title,
            'status' => 'active',
            ...$attributes,
        ]);
    }

    /** @return list<array{handle: string, title: string, state: string}> the tab bar, in order */
    private function tabs(): array
    {
        return Livewire::test(HomeScreen::class)->instance()->tabsViewData()['tabs'];
    }

    // ---------- Tabs follow the layout ----------

    public function test_a_home_per_category_shows_one_tab_per_top_level_category_in_the_clients_order(): void
    {
        $this->choose(2, 1);

        $this->assertSame([
            ['handle' => 'men', 'title' => 'Men', 'state' => HomeTab::STATE_NOT_STARTED],
            ['handle' => 'women', 'title' => 'Women', 'state' => HomeTab::STATE_NOT_STARTED],
        ], $this->tabs());

        // The first tab opens; there is no tab for the Home itself.
        Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', 'men')
            ->assertSee(['Home layout', 'A Home screen for each top-level category', 'Change', 'Not started', 'Start the Men Home screen'])
            ->assertDontSee(['Default tab', 'Not set up']);
    }

    public function test_each_tab_has_a_status_badge(): void
    {
        $this->categoryTab('women', 'Women');
        $this->categoryTab('men', 'Men', ['draft_sections' => [], 'draft_updated_at' => now()]);

        $this->assertSame(
            ['women' => HomeTab::STATE_PUBLISHED, 'men' => HomeTab::STATE_DRAFT],
            array_column($this->tabs(), 'state', 'handle'),
        );

        $html = Livewire::test(HomeScreen::class)->html();
        $this->assertStringContainsString('data-home-tab-state="published"', $html);
        $this->assertStringContainsString('data-home-tab-state="draft"', $html);
        $this->assertStringContainsString('Published', $html);
        $this->assertStringContainsString('Draft changes', $html);
    }

    public function test_tab_names_come_from_the_category_never_the_collection_handle(): void
    {
        $this->menu([
            ['Summer edit', 'automated-collection', 1],
            ['', 'hydrogen', 2],
        ]);
        // A saved tab knows the category's earlier name; one without any name is "Untitled category".
        $this->categoryTab('automated-collection', 'Old name');

        $this->assertSame(['Summer edit', 'Untitled category'], array_column($this->tabs(), 'title'));
    }

    public function test_one_home_screen_shows_no_tab_bar(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $this->categoryTab('women', 'Women');

        $page = Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', null)
            ->assertSet('selectedTabId', $this->defaultTab->id)
            ->assertSee(['One Home screen for everyone', 'Change'])
            ->assertDontSeeHtml('data-home-tab=');

        $this->assertSame([], $page->instance()->tabsViewData()['tabs']);

        // Category tabs can't be opened while the client has one Home.
        $page->call('selectTab', 'women')->assertSet('activeTab', null)->assertSet('selectedTabId', $this->defaultTab->id);
    }

    public function test_a_home_per_category_without_top_level_categories_edits_the_home(): void
    {
        $this->menu([]);

        Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', null)
            ->assertSet('selectedTabId', $this->defaultTab->id)
            ->assertSee(['Pick your top-level categories', 'Until then, shoppers see this one Home screen.']);
    }

    public function test_tabs_of_categories_that_are_no_longer_top_level_are_hidden_but_kept(): void
    {
        $this->choose(1, 2);
        $kids = $this->categoryTab('kids', 'Kids');

        $page = Livewire::test(HomeScreen::class);
        $this->assertSame(['women', 'men'], array_column($page->instance()->tabsViewData()['tabs'], 'handle'));
        $page->call('selectTab', 'kids')->assertSet('activeTab', 'women')->assertDontSeeHtml('data-home-tab="kids"');

        // Kept as it was.
        $this->assertSame((new LegacyBlockConverter)->convert(self::DEFAULT_BLOCKS), $kids->fresh()->sections);

        // Staff see every Home screen on the Client page, kept ones marked.
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'secret']);
        $staff->assignRole('super_admin');
        $this->actingAs($staff);

        Livewire::test(HomeTabsRelationManager::class, ['ownerRecord' => $this->tenant, 'pageClass' => EditTenant::class])
            ->assertOk()
            ->assertCanSeeTableRecords([$kids, $this->defaultTab])
            ->assertSee(['Home screens', 'Kids', 'Kept, not a top-level category now', 'Home', 'Published']);
    }

    public function test_clients_cannot_see_the_staff_list_of_home_screens(): void
    {
        $this->assertFalse(HomeTabsRelationManager::canViewForRecord($this->tenant, EditTenant::class));
    }

    // ---------- Starting a tab ----------

    public function test_a_tab_not_started_offers_only_templates_of_the_clients_industry(): void
    {
        $this->preset('Fashion look', 'fashion');
        $this->preset('Grocery look', 'grocery');
        $this->preset('Retired look', 'fashion', active: false);

        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->assertSet('activeTab', 'women')
            ->assertSet('selectedTabId', null)
            ->assertSee(['Start the Women Home screen', 'Fashion look', 'Copy your one Home screen', 'Start empty'])
            ->assertDontSee(['Grocery look', 'Retired look']);
    }

    public function test_starting_from_a_template_creates_the_category_tab_as_an_unpublished_draft(): void
    {
        $preset = $this->preset('Fashion look', 'fashion');

        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->call('startFromPreset', $preset->id)
            ->assertNotified('Template applied');

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();

        // The preset's only block (a product list without products) has no v2 equivalent.
        $this->assertSame([], $tab->draft_sections);
        $this->assertNotNull($tab->draft_updated_at);
        // Nothing reaches shoppers before the first publish: hidden, nothing published.
        $this->assertSame([], $tab->sections);
        $this->assertNull($tab->published_at);
        $this->assertSame('inactive', $tab->status);
        $this->assertSame('Women', $tab->category_title);
        $this->assertSame('gid://shopify/Collection/1', $tab->category_gid);
        $page->assertSet('selectedTabId', $tab->id)->assertSet('data.sections', [])->assertSee('Not published');

        // Shoppers still get the Home for the category.
        $this->getJson('/api/v1/home?category=women', ['X-App-Key' => $this->tenant->app_key])
            ->assertJsonPath('sections.0.type', 'product_rail');
    }

    public function test_starting_from_a_starter_template_fills_the_draft_with_its_sections(): void
    {
        $starter = Preset::where('theme_id', $this->tenant->theme_id)->whereNotNull('sections')->orderBy('id')->firstOrFail();

        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->assertSee($starter->name)
            ->call('startFromPreset', $starter->id)
            ->assertNotified('Template applied');

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();

        $this->assertNotEmpty($tab->draft_sections);
        $this->assertContains('shop_by_category', array_column($tab->draft_sections, 'type'));
        $this->assertSame([], $tab->sections);
        $this->assertNull($tab->published_at);
    }

    public function test_templates_of_another_industry_cannot_be_applied(): void
    {
        $grocery = $this->preset('Grocery look', 'grocery');

        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->call('startFromPreset', $grocery->id);

        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->first());
    }

    public function test_copying_the_home_then_publishing_the_tab(): void
    {
        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'men')
            ->call('copyFromTab', $this->defaultTab->id)
            ->assertNotified('Tab copied');

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('men')->firstOrFail();
        $this->assertSame($this->defaultTab->fresh()->sections, $tab->draft_sections);
        $this->assertSame('inactive', $tab->status);

        // The first publish shows it.
        $page->call('publish')->assertHasNoErrors()->assertNotified('Men published');
        $tab->refresh();
        $this->assertSame('active', $tab->status);
        $this->assertSame($this->defaultTab->fresh()->sections, $tab->sections);
        $this->assertSame(HomeTab::STATE_PUBLISHED, $tab->editorState());
    }

    public function test_saving_a_category_tab_only_changes_that_tab(): void
    {
        $tab = $this->categoryTab('women', 'Women', ['sections_source' => null]);
        $defaultSections = $this->defaultTab->fresh()->sections;

        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->assertSet('selectedTabId', $tab->id);

        $key = array_key_first($page->get('data.sections'));

        $page->set("data.sections.{$key}.data.props.title.en", 'Women new in')
            ->set("data.sections.{$key}.data.props.limit", 4)
            ->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Women published');

        $tab->refresh();
        $this->assertSame(HomeTab::SOURCE_V2, $tab->sections_source);
        $this->assertSame(['en' => 'Women new in'], $tab->sections[0]['props']['title']);
        $this->assertSame(4, $tab->sections[0]['props']['limit']);
        $this->assertSame($defaultSections, $this->defaultTab->fresh()->sections);
        $this->assertNull($this->tenant->fresh()->home_layout);
    }

    public function test_unknown_or_locked_tab_state_is_ignored(): void
    {
        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'not-a-category')
            ->assertSet('activeTab', 'women')
            ->call('selectTab', null)
            ->assertSet('activeTab', 'women');

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(HomeScreen::class)->set('selectedTabId', 999);
    }

    public function test_the_layout_cannot_be_changed_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(HomeScreen::class)->set('layoutMode', 'single');
    }
}
