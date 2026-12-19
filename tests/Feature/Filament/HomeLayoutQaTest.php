<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Categories\StoreCategories;
use App\Services\CategorySyncService;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Home\HomeStoreHealth;
use App\Services\Home\TopLevelTabs;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Database\Seeders\StarterPresetSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 8.8 QA: hidden tabs from before 8.8, tabs matched by collection id then handle, moving sections
 * without dragging, publishing a switch during a store outage, the Setup step counting the editor's
 * categories, editing what shoppers see while a switch waits, and Add section on a tab not started.
 */
class HomeLayoutQaTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $home;

    /** @var list<array{0: string, 1: string, 2: int}> the store's menu: [title, handle, collection number] */
    private array $menu = [['Women', 'women', 1], ['Men', 'men', 2]];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(StarterPresetSeeder::class);
        Http::preventStrayRequests();
        Http::fake(['*/graphql.json' => fn () => Http::response(['data' => ['menu' => ['items' => array_map(fn (array $item): array => [
            'id' => 'gid://shopify/MenuItem/'.$item[2],
            'title' => $item[0],
            'type' => 'COLLECTION',
            'url' => 'https://shop.example.com/collections/'.$item[1],
            'resource' => ['id' => 'gid://shopify/Collection/'.$item[2], 'handle' => $item[1], 'title' => $item[0]],
        ], $this->menu)]]])]);

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();
        $this->home = $this->tab(null, 'Home picks');

        $user = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret']);
        $user->assignRole('owner');
        $this->actingAs($user);
    }

    private function setMenu(array $menu): void
    {
        $this->menu = $menu;
        CachingCommerceProvider::forget($this->tenant);
    }

    private static function sections(string $title): array
    {
        return [['id' => 'sec_'.md5($title), 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => $title], 'source' => ['type' => 'newest'], 'limit' => 6,
        ]]];
    }

    private function tab(?string $handle, string $title, array $extra = []): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => $handle === null,
            'category_handle' => $handle,
            'category_title' => $handle ? ucfirst($handle) : null,
            'category_gid' => $handle ? 'gid://shopify/Collection/'.(['women' => 1, 'men' => 2][$handle] ?? 9) : null,
            'name' => $handle ? ucfirst($handle) : 'Default tab',
            'status' => 'active',
            'sections' => self::sections($title),
            'sections_source' => HomeTab::SOURCE_V2,
            ...$extra,
        ]);
    }

    private function served(?string $category = null): array
    {
        $json = $this->getJson('/api/v1/home'.($category ? '?category='.$category : ''), ['X-App-Key' => $this->tenant->app_key])->assertOk()->json();

        return ['home_layout' => $json['home_layout'], 'title' => $json['sections'][0]['props']['title']['en'] ?? null];
    }

    private function setupStep(): SetupStatus
    {
        SetupChecklist::forget($this->tenant->id);

        return collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'home_screen')['status'];
    }

    private function key(Testable $page, string $title): string
    {
        foreach ($page->get('data.sections') as $key => $item) {
            if (($item['data']['props']['title']['en'] ?? null) === $title) {
                return $key;
            }
        }

        $this->fail("No section {$title}");
    }

    // ---------- 1. Hidden tabs from before 8.8 ----------

    public function test_a_hidden_published_tab_is_shown_by_publishing_it_and_then_counts(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $this->tab('women', 'Women picks');
        $men = $this->tab('men', 'Men picks', ['status' => 'inactive', 'published_at' => now()->subWeek()]);

        // Switch to tabs keeping both: Men was hidden, so it isn't published yet as far as shoppers go.
        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToTabs', ['starts' => ['women' => HomeLayoutSwitch::START_KEEP, 'men' => HomeLayoutSwitch::START_KEEP]])
            ->assertHasNoActionErrors();
        $this->assertSame(HomeTab::STATE_DRAFT, $men->fresh()->editorState());
        $this->assertSame(SetupStatus::ToDo, $this->setupStep());
        $this->assertSame('single', $this->served()['home_layout']);

        // Publishing Men (no draft) shows it: it counts for the switch and for Setup.
        $page->call('selectTab', 'men')->call('publish')->assertNotified('Home screen published');

        $this->assertSame('active', $men->fresh()->status);
        $this->assertSame(HomeTab::STATE_PUBLISHED, $men->fresh()->editorState());
        $this->assertSame(['home_layout' => 'per_category', 'title' => 'Men picks'], $this->served('men'));
        $this->assertSame(SetupStatus::Done, $this->setupStep());
    }

    public function test_every_publish_shows_the_tab(): void
    {
        $women = $this->tab('women', 'Women picks', ['status' => 'inactive', 'draft_sections' => self::sections('New'), 'draft_updated_at' => now()]);

        Livewire::test(HomeScreen::class)->call('selectTab', 'women')->call('publish')->assertHasNoErrors();

        $this->assertTrue($women->fresh()->isLive());
    }

    public function test_a_tab_the_client_hid_stays_hidden_until_they_publish_it(): void
    {
        // Hidden on purpose before 8.8: shoppers browsing Women get the Home, the editor offers to publish it.
        $women = $this->tab('women', 'Women picks', ['status' => 'inactive', 'published_at' => now()->subWeek()]);
        $this->tab('men', 'Men picks');

        $this->assertSame('Home picks', $this->served('women')['title']);
        $this->assertSame(HomeTab::STATE_DRAFT, $women->fresh()->editorState());
        $this->assertFalse($women->fresh()->isLive());
        $this->assertSame(1, app(HomeLayoutSwitch::class)->publishedTabs($this->tenant, [
            ['handle' => 'women', 'gid' => 'gid://shopify/Collection/1'], ['handle' => 'men', 'gid' => 'gid://shopify/Collection/2'],
        ]));

        Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', 'women')
            ->assertSee('Draft changes')
            ->call('publish')
            ->assertNotified('Women published');

        $this->assertTrue($women->fresh()->isLive());
        $this->assertSame('Women picks', $this->served('women')['title']);
    }

    // ---------- 2. Tabs matched by collection id, then handle ----------

    public function test_a_renamed_collection_keeps_its_tab(): void
    {
        $women = $this->tab('women', 'Women picks');
        // Renamed in Shopify: same collection id, new handle.
        $this->setMenu([['Ladies', 'ladies', 1], ['Men', 'men', 2]]);

        $page = Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', 'ladies')
            ->assertSet('selectedTabId', $women->id);
        $this->assertSame(HomeTab::STATE_PUBLISHED, $page->instance()->tabsViewData()['tabs'][0]['state']);

        // Publishing moves the tab to the new handle and name, so the app finds it.
        $page->set('data.sections.'.$this->key($page, 'Women picks').'.data.props.title.en', 'Ladies picks')
            ->call('publish')->assertHasNoErrors();

        $women->refresh();
        $this->assertSame(['ladies', 'Ladies', 'gid://shopify/Collection/1'], [$women->category_handle, $women->category_title, $women->category_gid]);
        $this->assertSame('Ladies picks', $this->served('ladies')['title']);
    }

    public function test_a_recreated_collection_keeps_its_tab(): void
    {
        $women = $this->tab('women', 'Women picks');
        // Deleted and made again in Shopify: same handle, new collection id.
        $this->setMenu([['Women', 'women', 7], ['Men', 'men', 2]]);

        $page = Livewire::test(HomeScreen::class)->assertSet('selectedTabId', $women->id);

        $page->set('data.sections.'.$this->key($page, 'Women picks').'.data.props.title.en', 'Women new')
            ->call('save')->assertHasNoErrors();

        $this->assertSame('gid://shopify/Collection/7', $women->fresh()->category_gid);
        $this->assertSame(1, app(HomeLayoutSwitch::class)->publishedTabs($this->tenant, [['handle' => 'women', 'gid' => 'gid://shopify/Collection/7']]));
    }

    public function test_switching_to_tabs_finds_a_renamed_categorys_tab(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $women = $this->tab('women', 'Women picks');
        $this->setMenu([['Ladies', 'ladies', 1], ['Men', 'men', 2]]);

        Livewire::test(HomeScreen::class)
            ->mountAction('switchToTabs')
            ->assertMountedActionModalSee('Keep the one you made before')
            ->setActionData(['starts' => ['ladies' => HomeLayoutSwitch::START_KEEP, 'men' => HomeLayoutSwitch::START_COPY]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $women->refresh();
        $this->assertSame('ladies', $women->category_handle, 'the kept tab follows its category');
        $this->assertSame(self::sections('Women picks'), $women->sections);
        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->where('category_handle', 'women')->first());
    }

    // ---------- 3. Move up / Move down ----------

    public function test_sections_move_up_and_down_without_dragging(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $this->home->forceFill(['sections' => [...self::sections('A'), ...self::sections('B'), ...self::sections('C')]])->save();

        $page = Livewire::test(HomeScreen::class);
        $move = fn (string $name, string $title) => TestAction::make($name)->schemaComponent('sections', 'form')->arguments(['item' => $this->key($page, $title)]);

        // The first row can't move up, the last can't move down.
        $page->assertActionHidden($move('moveSectionUp', 'A'))
            ->assertActionVisible($move('moveSectionDown', 'A'))
            ->assertActionVisible($move('moveSectionUp', 'C'))
            ->assertActionHidden($move('moveSectionDown', 'C'));

        $page->callAction($move('moveSectionDown', 'A'))
            ->callAction($move('moveSectionUp', 'C'))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['B', 'C', 'A'], array_map(fn (array $section): string => $section['props']['title']['en'], $this->home->fresh()->draft_sections));
        $this->assertStringContainsString('data-section-move="down"', $page->html());
    }

    // ---------- 4. Store outage ----------

    public function test_a_switch_to_tabs_is_not_published_during_a_store_outage(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToTabs', ['starts' => ['women' => HomeLayoutSwitch::START_COPY, 'men' => HomeLayoutSwitch::START_COPY]])
            ->assertHasNoActionErrors()
            ->call('publish');

        // The store goes down; the editor works from its last list. Men is published, but the layout waits.
        HomeStoreHealth::markDown($this->tenant->id, 'test outage');
        $page = Livewire::test(HomeScreen::class)->assertSet('storeRead', false);
        $page->call('selectTab', 'men')->call('publish')->assertNotified('Men published');

        $this->assertTrue(app(HomeLayoutSwitch::class)->pending($this->tenant->fresh()));
        $this->assertSame('single', $this->served()['home_layout']);

        // Back up: the next publish publishes the layout.
        cache()->flush();
        Livewire::test(HomeScreen::class)->assertSet('storeRead', true)->call('publish')->assertNotified('Home screen published');
        $this->assertSame('per_category', $this->served()['home_layout']);
    }

    public function test_a_failed_store_read_never_publishes_a_switch(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToTabs', ['starts' => ['women' => HomeLayoutSwitch::START_COPY, 'men' => HomeLayoutSwitch::START_COPY]])
            ->assertHasNoActionErrors()
            ->call('publish');
        // Men gets published elsewhere: the switch is ready, waiting for the next publish.
        HomeTab::where('tenant_id', $this->tenant->id)->where('category_handle', 'men')->firstOrFail()
            ->forceFill(['status' => 'active', 'published_at' => now(), 'draft_sections' => null])->save();

        // A read that fails without being an outage (a bad answer) is "not read", not "no categories".
        $this->mock(CategorySyncService::class)->shouldReceive('menuCategories')->andThrow(new \RuntimeException('Unexpected menu answer'));

        Livewire::test(HomeScreen::class)
            ->assertSet('storeRead', false)
            ->assertSet('categories', fn (array $categories): bool => array_column($categories, 'handle') === ['women', 'men'])
            ->call('publish');

        $this->assertTrue(app(HomeLayoutSwitch::class)->pending($this->tenant->fresh()));
        $this->assertSame('single', $this->served()['home_layout']);
    }

    public function test_an_empty_menu_is_never_kept_as_the_last_list(): void
    {
        app(TopLevelTabs::class)->for($this->tenant);
        $this->setMenu([]);

        $this->assertSame([], app(TopLevelTabs::class)->for($this->tenant)['categories']);
        HomeStoreHealth::markDown($this->tenant->id, 'test outage');

        // During an outage the stand-in is the saved tabs, not an empty "last list".
        $this->tab('women', 'Women picks');
        $this->assertSame(['women'], array_column(app(TopLevelTabs::class)->for($this->tenant)['categories'], 'handle'));
    }

    // ---------- 5. Setup counts the editor's categories ----------

    public function test_a_chosen_collection_removed_from_the_store_does_not_hold_setup(): void
    {
        $this->tab('women', 'Women picks');
        $this->tab('men', 'Men picks');
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['categories' => ['collection_ids' => [
            'gid://shopify/Collection/1', 'gid://shopify/Collection/2', 'gid://shopify/Collection/3',
        ]]]]);

        // Before the store was read, Setup counts the chosen ones (Kids has no tab yet).
        $this->assertSame(SetupStatus::ToDo, $this->setupStep());

        // The editor reads the store: Kids is no longer there, and Setup counts what the editor shows.
        $this->assertCount(2, Livewire::test(HomeScreen::class)->instance()->tabsViewData()['tabs']);
        $this->assertSame(SetupStatus::Done, $this->setupStep());

        // A new top-level category without a tab opens it again, in the editor and in Setup alike.
        $this->setMenu([['Women', 'women', 1], ['Men', 'men', 2], ['Kids', 'kids', 3]]);
        $this->assertSame('not_started', Livewire::test(HomeScreen::class)->instance()->tabsViewData()['tabs'][2]['state']);
        $this->assertSame(SetupStatus::ToDo, $this->setupStep());
    }

    public function test_saving_categories_drops_the_last_list_so_setup_sees_them(): void
    {
        $this->tab('women', 'Women picks');
        $this->tab('men', 'Men picks');
        app(StoreCategories::class)->remember($this->tenant, ['gid://shopify/Collection/1', 'gid://shopify/Collection/2']);
        app(TopLevelTabs::class)->for($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->setupStep());

        // Kids is added (Store details, the sign-up step and the sync all save through StoreCategories).
        app(StoreCategories::class)->remember($this->tenant, ['gid://shopify/Collection/1', 'gid://shopify/Collection/2', 'gid://shopify/Collection/3']);

        $this->assertSame(SetupStatus::ToDo, $this->setupStep(), 'Setup sees Kids without the editor being opened');
    }

    // ---------- 6. Edit what shoppers see now ----------

    public function test_the_live_layout_can_be_edited_while_a_switch_waits(): void
    {
        $this->tab('women', 'Women picks');
        $this->tab('men', 'Men picks');

        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToSingle', ['keep' => 'home'])
            ->assertSee('Edit what shoppers see now')
            ->call('editLive')
            ->assertSet('editingLive', true)
            ->assertSet('layoutMode', 'per_category')
            ->assertSet('activeTab', 'women')
            ->assertSee(['You’re editing what shoppers see now', 'Back to your new layout'])
            ->assertActionHidden('switchToSingle');

        // Publishing a live tab publishes that tab only; the switch keeps waiting.
        $page->set('data.sections.'.$this->key($page, 'Women picks').'.data.props.title.en', 'Women today')
            ->call('publish')->assertHasNoErrors();
        $this->assertSame(['home_layout' => 'per_category', 'title' => 'Women today'], $this->served('women'));
        $this->assertTrue(app(HomeLayoutSwitch::class)->pending($this->tenant->fresh()));

        $page->call('editLive', false)->assertSet('layoutMode', 'single')->assertSet('activeTab', null);
    }

    public function test_editing_live_needs_a_pending_switch(): void
    {
        Livewire::test(HomeScreen::class)->call('editLive')->assertSet('editingLive', false)->assertDontSee('Edit what shoppers see now');
    }

    // ---------- 7. Add section on a tab not started ----------

    public function test_a_refused_section_type_does_not_start_a_tab(): void
    {
        Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', 'women')
            ->assertSet('selectedTabId', null)
            ->callAction('addSection', arguments: ['type' => 'not_a_section'])
            ->assertNotified('Couldn’t add that section')
            ->assertSet('selectedTabId', null);

        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->where('category_handle', 'women')->first());
    }
}
