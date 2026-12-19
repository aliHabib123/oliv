<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\HomeLayoutSwitch;
use App\Services\Home\StarterHome;
use Database\Seeders\StarterPresetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 8.8: switching between one Home screen and a Home screen per top-level category from the editor
 * (HomeLayoutSwitch). Drafts are never lost, a new tab starts as a copy of the Home or from the template,
 * each tab is published on its own, and /v1/home serves the last published layout and content until the
 * client publishes the new layout.
 */
class HomeLayoutSwitchTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $home;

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

        // Fashion: a Home screen for each top-level category by default.
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();

        $this->home = $this->tab(null, 'Home picks');

        $user = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret']);
        $user->assignRole('owner');
        $this->actingAs($user);
    }

    /** @return list<array<string, mixed>> */
    private static function sections(string $title): array
    {
        return [['id' => 'sec_'.md5($title), 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => $title], 'source' => ['type' => 'newest'], 'limit' => 6,
        ]]];
    }

    /** A published tab (the Home when $handle is null), with a draft when $draft is given. */
    private function tab(?string $handle, string $title, ?string $draft = null): HomeTab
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
            'draft_sections' => $draft !== null ? self::sections($draft) : null,
            'draft_updated_at' => $draft !== null ? now() : null,
        ]);
    }

    /** @return array{home_layout: string, title: ?string} what the app gets from /v1/home */
    private function served(?string $category = null): array
    {
        $json = $this->getJson('/api/v1/home'.($category ? '?category='.$category : ''), ['X-App-Key' => $this->tenant->app_key])->assertOk()->json();

        return ['home_layout' => $json['home_layout'], 'title' => $json['sections'][0]['props']['title']['en'] ?? null];
    }

    private function title(?array $sections): ?string
    {
        return $sections[0]['props']['title']['en'] ?? null;
    }

    // ---------- Tabs → one Home ----------

    public function test_tabs_to_one_home_keeps_the_chosen_tab_and_every_draft(): void
    {
        $women = $this->tab('women', 'Women picks');
        $men = $this->tab('men', 'Men picks', draft: 'Men draft');
        $this->assertSame(['home_layout' => 'per_category', 'title' => 'Home picks'], $this->served());

        $page = Livewire::test(HomeScreen::class)
            ->assertActionVisible('switchToSingle')
            ->assertActionHidden('switchToTabs')
            ->mountAction('switchToSingle')
            ->assertMountedActionModalSee(['Switch to one Home screen for everyone', 'Women', 'Men', 'Your one Home screen from before', 'Draft changes'])
            ->assertMountedActionModalSeeHtml(['data-keep-option="'.$women->id.'"', 'data-keep-option="home"', 'yc-phone-wrap-xs'])
            ->setActionData(['keep' => (string) $men->id])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Switched to one Home screen')
            ->assertSet('layoutMode', 'single')
            ->assertSet('activeTab', null)
            ->assertSet('selectedTabId', $this->home->id)
            ->assertSee(['One Home screen for everyone', 'Not published yet: shoppers still see a Home screen for each top-level category.'])
            ->assertSet('data.sections', fn (array $items): bool => array_values($items)[0]['data']['props']['title']['en'] === 'Men draft');

        // The kept tab (as its editor shows it: its draft) is the Home's draft; the Home's published version
        // and every tab stay as they were.
        $this->home->refresh();
        $this->assertSame('Men draft', $this->title($this->home->draft_sections));
        $this->assertSame('Home picks', $this->title($this->home->sections));
        $this->assertSame(self::sections('Women picks'), $women->fresh()->sections);
        $this->assertSame(self::sections('Men picks'), $men->fresh()->sections);
        $this->assertSame(self::sections('Men draft'), $men->fresh()->draft_sections);

        // Saved as the client's choice; shoppers keep the tabs until the client publishes.
        $this->tenant->refresh();
        $this->assertSame(HomeLayoutMode::Single, $this->tenant->home_layout_mode);
        $this->assertSame(HomeLayoutMode::PerCategory, $this->tenant->published_home_layout_mode);
        $this->assertSame(['home_layout' => 'per_category', 'title' => 'Home picks'], $this->served());
        $this->assertSame(['home_layout' => 'per_category', 'title' => 'Women picks'], $this->served('women'));

        // Publishing the Home publishes the layout too.
        $page->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Home screen published');

        $this->assertNull($this->tenant->fresh()->published_home_layout_mode);
        $this->assertSame(['home_layout' => 'single', 'title' => 'Men draft'], $this->served());
        $this->assertSame(self::sections('Men draft'), $men->fresh()->draft_sections, 'Men stays a draft');
        $page->assertDontSee('Not published yet');
    }

    public function test_switching_back_to_tabs_brings_the_kept_tabs_back(): void
    {
        $women = $this->tab('women', 'Women picks');
        $men = $this->tab('men', 'Men picks', draft: 'Men draft');

        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToSingle', ['keep' => (string) $women->id])
            ->assertHasNoActionErrors();

        // Back to tabs before publishing: each tab the client made is offered as "keep" and comes back as it was.
        $page->mountAction('switchToTabs')
            ->assertMountedActionModalSee(['Keep the one you made before', 'Copy your current Home', 'Start from the template'])
            ->setActionData(['starts' => ['women' => HomeLayoutSwitch::START_KEEP, 'men' => HomeLayoutSwitch::START_KEEP]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Switched to tabs')
            ->assertSet('layoutMode', 'per_category')
            ->assertSet('activeTab', 'women');

        $this->assertSame(self::sections('Women picks'), $women->fresh()->sections);
        $this->assertNull($women->fresh()->draft_sections);
        $this->assertSame(self::sections('Men draft'), $men->fresh()->draft_sections);

        // Back to what shoppers see: nothing waits to be published.
        $this->tenant->refresh();
        $this->assertNull($this->tenant->home_layout_mode, 'Fashion\'s default is stored as null');
        $this->assertNull($this->tenant->published_home_layout_mode);
        $this->assertFalse(app(HomeLayoutSwitch::class)->pending($this->tenant));
        $this->assertSame('per_category', $this->served()['home_layout']);

        // The Home's draft from the first switch is kept too.
        $this->assertSame('Women picks', $this->title($this->home->fresh()->draft_sections));
    }

    public function test_the_keep_choice_is_one_of_the_offered_tabs(): void
    {
        $this->tab('women', 'Women picks');
        $stale = $this->tab('kids', 'Kids picks');

        Livewire::test(HomeScreen::class)
            ->callAction('switchToSingle', ['keep' => (string) $stale->id])
            ->assertHasActionErrors(['keep']);

        $this->assertNull($this->tenant->fresh()->home_layout_mode);
        $this->assertNull($this->home->fresh()->draft_sections);
    }

    // ---------- One Home → tabs ----------

    public function test_one_home_to_tabs_copies_the_home_or_starts_from_the_template(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $starter = Preset::where('theme_id', $this->tenant->theme_id)->whereNotNull('sections')->orderBy('id')->firstOrFail();
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => $starter->id]]]]);
        $this->assertSame(['home_layout' => 'single', 'title' => 'Home picks'], $this->served());

        Livewire::test(HomeScreen::class)
            ->assertActionVisible('switchToTabs')
            ->mountAction('switchToTabs')
            ->assertMountedActionModalSee(['Switch to a Home screen for each top-level category', 'Women', 'Men', 'Copy your current Home', 'Start from the template'])
            ->assertMountedActionModalDontSee('Keep the one you made before')
            ->setActionData(['starts' => ['women' => HomeLayoutSwitch::START_COPY, 'men' => HomeLayoutSwitch::START_TEMPLATE]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('activeTab', 'women')
            ->assertSee(['Draft changes', 'Not published yet: shoppers still see one Home screen for everyone.', '0 of 2 done']);

        $women = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();
        $men = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('men')->firstOrFail();

        // Copy: the Home as the editor shows it.
        $this->assertSame($this->home->fresh()->sections, $women->draft_sections);

        // Template: the client's template drawn for Men: its first collection row is Men's own products; Men has
        // no subcategories, so the category grid is left out (StarterHomeCategoryTest covers one that has).
        $expected = app(StarterHome::class)->forCategory($this->tenant->fresh(), ['handle' => 'men', 'title' => 'Men', 'gid' => 'gid://shopify/Collection/2']);
        $this->assertSame($expected, $men->draft_sections);
        $this->assertNotEmpty($men->draft_sections);
        $rail = collect($men->draft_sections)->first(fn (array $section): bool => ($section['props']['source']['type'] ?? null) === 'collection');
        $this->assertSame('gid://shopify/Collection/2', $rail['props']['source']['value']);
        $this->assertSame(['en' => 'Men'], array_intersect_key($rail['props']['title'], ['en' => true]));
        $this->assertNull(collect($men->draft_sections)->firstWhere('type', 'shop_by_category'));
        $this->assertNotSame($this->home->fresh()->sections, $men->draft_sections);

        // New tabs are drafts: hidden and unpublished, and shoppers keep one Home.
        foreach ([$women, $men] as $tab) {
            $this->assertNull($tab->published_at);
            $this->assertSame('inactive', $tab->status);
            $this->assertSame([], $tab->sections);
        }

        $this->assertSame(['home_layout' => 'single', 'title' => 'Home picks'], $this->served());
        $this->assertSame(['home_layout' => 'single', 'title' => 'Home picks'], $this->served('men'));
    }

    public function test_each_tab_is_published_on_its_own_and_shoppers_get_tabs_once_every_tab_is(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);

        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToTabs', ['starts' => ['women' => HomeLayoutSwitch::START_COPY, 'men' => HomeLayoutSwitch::START_COPY]])
            ->assertHasNoActionErrors();

        $page->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Women published');

        $women = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();
        $men = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('men')->firstOrFail();
        $this->assertNotNull($women->published_at);
        $this->assertSame('active', $women->status);
        $this->assertNull($men->published_at, 'Publishing Women leaves Men a draft');
        $this->assertNotNull($men->draft_sections);

        // One of two: shoppers keep one Home.
        $this->assertSame('single', $this->served()['home_layout']);
        $page->assertSee('1 of 2 done');

        $page->call('selectTab', 'men')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Home screen published');

        $this->assertNull($this->tenant->fresh()->published_home_layout_mode);
        $this->assertSame(['home_layout' => 'per_category', 'title' => 'Home picks'], $this->served('men'));
        $page->assertDontSee('Not published yet');
    }

    public function test_publishing_nothing_new_still_publishes_a_ready_layout(): void
    {
        // Both tabs are published already: switching to one Home and straight back to tabs, then to one Home
        // keeping the Home, leaves only the layout to publish.
        $this->tab('women', 'Women picks');
        $this->tab('men', 'Men picks');

        $page = Livewire::test(HomeScreen::class)
            ->callAction('switchToSingle', ['keep' => 'home'])
            ->assertHasNoActionErrors();

        $this->assertNull($this->home->fresh()->draft_sections, 'Keeping the Home changes nothing in it');
        $this->assertSame('per_category', $this->served()['home_layout']);

        $page->call('publish')->assertNotified('Home screen published');

        $this->assertSame('single', $this->served()['home_layout']);
    }

    public function test_switching_to_tabs_without_top_level_categories_asks_for_them_first(): void
    {
        // A client whose store has no top-level categories yet: no tab could be made.
        $other = Tenant::create(['name' => 'Bare', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id'), 'home_layout_mode' => HomeLayoutMode::Single]);
        $owner = User::create(['tenant_id' => $other->id, 'name' => 'Bare', 'email' => 'bare@example.com', 'password' => 'secret']);
        $owner->assignRole('owner');
        $this->actingAs($owner);

        Livewire::test(HomeScreen::class)
            ->mountAction('switchToTabs')
            ->assertMountedActionModalSee(['Pick your top-level categories first', 'Pick top-level categories'])
            ->assertMountedActionModalDontSee('Switch to tabs');
    }
}
