<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\LegacyBlockConverter;
use Database\Seeders\StarterPresetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 2.3: the old "Home Layout Assignments" page now lives inside the Home
 * screen page as tabs (default tab + one per top category).
 */
class HomeScreenTabsTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULT_BLOCKS = [['type' => 'new_releases', 'data' => ['title' => 'New in', 'limit' => 8]]];

    private const PRESET_BLOCKS = [['type' => 'product_list', 'data' => ['title' => 'Preset picks', 'products' => []]]];

    private Tenant $tenant;

    private HomeTab $defaultTab;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(StarterPresetSeeder::class);
        Http::preventStrayRequests();
        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => [
            ['id' => 'gid://shopify/MenuItem/1', 'title' => 'Women', 'type' => 'COLLECTION', 'url' => 'https://shop.example.com/collections/women', 'resource' => ['id' => 'gid://shopify/Collection/1', 'handle' => 'women', 'title' => 'Women']],
            ['id' => 'gid://shopify/MenuItem/2', 'title' => 'Men', 'type' => 'COLLECTION', 'url' => 'https://shop.example.com/collections/men', 'resource' => ['id' => 'gid://shopify/Collection/2', 'handle' => 'men', 'title' => 'Men']],
        ]]]])]);

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);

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

    private function preset(string $name, string $themeKey, bool $active = true): Preset
    {
        return Preset::create([
            'name' => $name,
            'theme_id' => Theme::where('key', $themeKey)->value('id'),
            'layout_json' => json_encode(self::PRESET_BLOCKS),
            'is_active' => $active,
        ]);
    }

    public function test_page_shows_default_tab_and_a_tab_per_category(): void
    {
        Livewire::test(HomeScreen::class)
            ->assertSee(['Default tab', 'Women', 'Men', 'Not set up'])
            ->assertSet('activeTab', null)
            ->assertSet('selectedTabId', $this->defaultTab->id)
            ->assertSet('data.sections', fn (array $state): bool => count($state) === 1
                && array_values($state)[0]['type'] === 'product_rail'
                && array_values($state)[0]['data']['props']['title']['en'] === 'New in'
                && array_values($state)[0]['data']['props']['source']['type'] === 'newest');
    }

    public function test_category_without_a_tab_offers_only_presets_of_the_clients_theme(): void
    {
        $this->preset('Fashion look', 'fashion');
        $this->preset('Grocery look', 'grocery');
        $this->preset('Retired look', 'fashion', active: false);

        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->assertSet('activeTab', 'women')
            ->assertSet('selectedTabId', null)
            ->assertSee(['Set up the Women tab', 'Fashion look', 'Copy Default tab', 'Start empty'])
            ->assertDontSee(['Grocery look', 'Retired look']);
    }

    public function test_starting_from_a_preset_creates_the_category_tab_as_an_unpublished_draft(): void
    {
        $preset = $this->preset('Fashion look', 'fashion');

        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->call('startFromPreset', $preset->id)
            ->assertNotified('Preset applied');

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

        // Shoppers still get the default tab for the category.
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
            ->assertNotified('Preset applied');

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();

        $this->assertNotEmpty($tab->draft_sections);
        $this->assertContains('shop_by_category', array_column($tab->draft_sections, 'type'));
        $this->assertSame([], $tab->sections);
        $this->assertNull($tab->published_at);
    }

    public function test_presets_of_another_theme_cannot_be_applied(): void
    {
        $grocery = $this->preset('Grocery look', 'grocery');

        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->call('startFromPreset', $grocery->id);

        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->first());
    }

    public function test_copying_another_tab_and_hiding_it(): void
    {
        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'men')
            ->call('copyFromTab', $this->defaultTab->id)
            ->assertNotified('Tab copied');

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('men')->firstOrFail();
        $this->assertSame($this->defaultTab->fresh()->sections, $tab->draft_sections);

        // A tab that was never published can't be shown yet.
        $page->call('toggleShown')->assertNotified('Couldn’t do that');
        $this->assertSame('inactive', $tab->fresh()->status);

        // The first publish shows it.
        $page->call('publish')->assertHasNoErrors()->assertNotified('Home screen published');
        $tab->refresh();
        $this->assertSame('active', $tab->status);
        $this->assertSame($this->defaultTab->fresh()->sections, $tab->sections);

        $page->call('toggleShown')->assertNotified('Tab hidden');
        $this->assertSame('inactive', $tab->fresh()->status);

        $page->call('toggleShown');
        $this->assertSame('active', $tab->fresh()->status);
    }

    public function test_saving_a_category_tab_only_changes_that_tab(): void
    {
        $tab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'category_handle' => 'women',
            'category_title' => 'Women',
            'sections' => (new LegacyBlockConverter)->convert(self::DEFAULT_BLOCKS),
            'name' => 'Women',
            'status' => 'active',
        ]);
        $defaultSections = $this->defaultTab->fresh()->sections;

        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->assertSet('selectedTabId', $tab->id);

        $key = array_key_first($page->get('data.sections'));

        $page->set("data.sections.{$key}.data.props.title.en", 'Women new in')
            ->set("data.sections.{$key}.data.props.limit", 4)
            ->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Home screen published');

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
            ->assertSet('activeTab', null);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(HomeScreen::class)->set('selectedTabId', 999);
    }
}
