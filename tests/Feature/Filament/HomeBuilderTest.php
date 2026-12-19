<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Home\StarterHome;
use Database\Seeders\StarterPresetSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 8.8 items 3 and 4: the section builder (compact rows with a summary and a visibility eye, the Add
 * section gallery of the theme's types, editing in place, the whole Home on the phone) and the empty state
 * that never leaves a blank page.
 */
class HomeBuilderTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->seed(StarterPresetSeeder::class);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            'home_layout_mode' => HomeLayoutMode::Single,
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    /** The Home, published with these sections. */
    private function home(array $sections): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
        ]);
    }

    private static function rail(string $id, string $title): array
    {
        return ['id' => $id, 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => $title], 'source' => ['type' => 'newest'], 'limit' => 6,
        ]];
    }

    private static function hero(string $id): array
    {
        return ['id' => $id, 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => [[
            'image' => ['url' => 'https://cdn.example.com/hero.jpg', 'ratio' => 'hero'],
            'cta_label' => ['en' => 'Shop now'],
            'link' => ['type' => 'collection', 'value' => 'fake-collection-women'],
        ]]]];
    }

    private function useTheme(array $allowed): void
    {
        $theme = Theme::where('key', 'fashion')->firstOrFail()->replicate();
        $theme->fill(['key' => 'mini', 'name' => 'Mini', 'allowed_sections' => $allowed, 'default_order' => array_column($allowed, 'type')])->save();
        $this->tenant->update(['theme_id' => $theme->id]);
    }

    private function key(Testable $page, string $sectionId): string
    {
        foreach ($page->get('data.sections') as $key => $item) {
            if (($item['data']['id'] ?? null) === $sectionId) {
                return $key;
            }
        }

        $this->fail("No section {$sectionId} in the editor");
    }

    private function eye(string $key): TestAction
    {
        return TestAction::make('toggleVisible')->schemaComponent('sections', 'form')->arguments(['item' => $key]);
    }

    // ---------- Rows ----------

    public function test_sections_are_compact_rows_with_a_summary_and_an_eye(): void
    {
        $this->home([self::hero('sec_hero'), self::rail('sec_rail', 'New in')]);

        $html = Livewire::test(HomeScreen::class)->html();

        $this->assertStringContainsString('data-section-row="hero"', $html);
        $this->assertMatchesRegularExpression('/yc-section-row-name">Hero banner<\/span><span class="yc-section-row-summary">1 slide<\/span>/', $html);
        $this->assertMatchesRegularExpression('/yc-section-row-name">Product row<\/span><span class="yc-section-row-summary">New in · Newest products<\/span>/', $html);
        $this->assertSame(2, substr_count($html, 'data-section-eye'));
        // Rows: every section starts closed, dragged by its handle; no up/down buttons, no picker dropdown.
        preg_match_all('/isCollapsed:\s+(true|false)\s*,\s*\}"[^>]*class="fi-fo-builder-item /', $html, $collapsed);
        $this->assertSame(['true', 'true'], $collapsed[1]);
        $this->assertStringContainsString('x-sortable-handle', $html);
        $this->assertStringNotContainsString('fi-fo-builder-block-picker', $html);
        $this->assertStringContainsString('data-add-section', $html);
    }

    public function test_the_eye_hides_and_shows_a_section(): void
    {
        $tab = $this->home([self::hero('sec_hero'), self::rail('sec_rail', 'New in')]);
        $page = Livewire::test(HomeScreen::class);
        $hero = $this->key($page, 'sec_hero');

        $page->callAction($this->eye($hero))
            ->assertSet("data.sections.{$hero}.data.visible", false)
            ->assertSeeHtml('yc-section-row-hidden')
            ->assertSet('previewSections', fn (array $sections): bool => $sections[0]['visible'] === false);

        $page->call('save')->assertHasNoErrors();
        $this->assertSame([false, true], array_column($tab->fresh()->draft_sections, 'visible'));

        $page->callAction($this->eye($hero))->assertSet("data.sections.{$hero}.data.visible", true);
    }

    public function test_reordering_by_drag_keeps_the_new_order(): void
    {
        $tab = $this->home([self::hero('sec_hero'), self::rail('sec_a', 'A'), self::rail('sec_b', 'B')]);
        $page = Livewire::test(HomeScreen::class);
        $keys = [$this->key($page, 'sec_b'), $this->key($page, 'sec_hero'), $this->key($page, 'sec_a')];

        $page->callAction(TestAction::make('reorder')->schemaComponent('sections', 'form')->arguments(['items' => $keys]))
            ->assertSet('previewSections', fn (array $sections): bool => array_column($sections, 'id') === ['sec_b', 'sec_hero', 'sec_a'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['sec_b', 'sec_hero', 'sec_a'], array_column($tab->fresh()->draft_sections, 'id'));
    }

    public function test_editing_a_section_in_place_updates_its_row_and_the_phone(): void
    {
        $tab = $this->home([self::rail('sec_rail', 'New in')]);
        $page = Livewire::test(HomeScreen::class);
        $rail = $this->key($page, 'sec_rail');

        $page->set("data.sections.{$rail}.data.props.title.en", 'Best sellers')
            ->assertSeeHtml('<span class="yc-section-row-summary">Best sellers · Newest products</span>')
            ->assertSet('previewSections', fn (array $sections): bool => $sections[0]['props']['title']['en'] === 'Best sellers')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Best sellers', $tab->fresh()->draft_sections[0]['props']['title']['en']);
    }

    // ---------- Gallery ----------

    public function test_the_gallery_shows_only_the_themes_types_in_groups(): void
    {
        $this->useTheme([
            ['type' => 'hero', 'max' => 1],
            ['type' => 'product_rail', 'max' => null],
            ['type' => 'announcement_bar', 'max' => 1],
        ]);
        $this->home([self::hero('sec_hero')]);

        $page = Livewire::test(HomeScreen::class)->mountAction('addSection')
            ->assertMountedActionModalSee(['Add a section', 'Banners', 'Products', 'Text', 'Hero banner', 'Product row', 'Announcement bar'])
            ->assertMountedActionModalDontSee(['Categories', 'Shop by category', 'Two banners', 'Promo banner'])
            ->assertMountedActionModalSeeHtml(['data-gallery-type="product_rail"', 'class="yc-section-thumb"']);

        // The Home has its one hero already: shown, but it can't be picked.
        $this->assertSame(
            ['Banners' => ['hero' => false], 'Products' => ['product_rail' => true], 'Text' => ['announcement_bar' => true]],
            collect($page->instance()->sectionGallery())->mapWithKeys(fn (array $group): array => [$group['label'] => array_column($group['types'], 'available', 'type')])->all(),
        );
    }

    public function test_adding_from_the_gallery_puts_the_section_at_the_end_open(): void
    {
        $tab = $this->home([self::hero('sec_hero')]);

        $page = Livewire::test(HomeScreen::class)
            ->callAction('addSection', arguments: ['type' => 'product_rail'])
            ->assertDispatched('yc-section-added');

        $items = array_values($page->get('data.sections'));
        $this->assertSame(['hero', 'product_rail'], array_column($items, 'type'));
        $this->assertNotEmpty($items[1]['data']['id'], 'a new section gets its id, which links it to the phone');
        $this->assertTrue($items[1]['data']['visible']);

        // Saved like any other section once filled in.
        $key = array_key_last($page->get('data.sections'));
        $page->set("data.sections.{$key}.data.props.title.en", 'Picks')
            ->set("data.sections.{$key}.data.props.source", ['type' => 'newest'])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['hero', 'product_rail'], array_column($tab->fresh()->draft_sections, 'type'));
    }

    public function test_the_gallery_refuses_types_the_theme_does_not_allow_or_has_no_room_for(): void
    {
        $this->useTheme([['type' => 'hero', 'max' => 1], ['type' => 'product_rail', 'max' => null]]);
        $this->home([self::hero('sec_hero')]);

        $page = Livewire::test(HomeScreen::class);

        foreach (['shop_by_brand', 'hero', 'not_a_section'] as $type) {
            $page->callAction('addSection', arguments: ['type' => $type])->assertNotified('Couldn’t add that section');
        }

        $this->assertSame(['hero'], array_column(array_values($page->get('data.sections')), 'type'));
    }

    // ---------- Phone ----------

    public function test_the_phone_draws_the_whole_home_with_the_apps_header_and_tab_bar(): void
    {
        $this->home([self::rail('sec_rail', 'New in')]);

        $html = $this->get('/admin/home-screen')->assertOk()->getContent();

        $this->assertStringContainsString('data-yc-home-view', $html);
        $this->assertStringContainsString('yc-brand-home-head', $html);
        $this->assertStringContainsString('yc-brand-tabbar', $html);
        $this->assertStringContainsString('data-yc-part="section-sec_rail"', $html);
        // One Home: the category tabs under the header stay hidden.
        $this->assertMatchesRegularExpression('/data-yc-home-tabs hidden/', $html);
        // "Preview at" is a small control under the phone.
        $this->assertStringContainsString('Preview at', $html);
    }

    public function test_with_tabs_the_phone_draws_the_categories_with_the_open_one_selected(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::PerCategory]);
        $this->home([self::rail('sec_rail', 'New in')]);
        HomeTab::create(['tenant_id' => $this->tenant->id, 'category_handle' => 'women', 'category_gid' => 'fake-collection-women', 'category_title' => 'Women',
            'name' => 'Women', 'status' => 'active', 'sections' => [self::rail('sec_w', 'Women picks')], 'sections_source' => HomeTab::SOURCE_V2]);

        Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', 'women')
            ->assertDispatched('home-preview-updated', fn (string $name, array $params): bool => $params['tabs'] === ['titles' => ['Women'], 'selected' => 0]);
    }

    // ---------- Empty state ----------

    public function test_an_empty_home_offers_a_template_or_a_first_section(): void
    {
        $this->home([]);

        Livewire::test(HomeScreen::class)
            ->assertSee(['Start your Home screen', 'Start from template', 'Add your first section'])
            ->assertSeeHtml(['data-home-empty', 'data-start-from-template', 'data-add-first-section'])
            ->assertDontSeeHtml('data-add-section');
    }

    public function test_start_from_template_fills_the_draft_from_the_clients_template(): void
    {
        $tab = $this->home([]);
        $template = app(StarterHome::class)->templateFor($this->tenant);

        Livewire::test(HomeScreen::class)
            ->call('startFromTemplate')
            ->assertNotified('Template applied')
            ->assertDontSeeHtml('data-home-empty')
            ->assertSeeHtml('data-add-section');

        $this->assertSame(
            array_column($template->startingSections($this->tenant), 'type'),
            array_column($tab->fresh()->draft_sections, 'type'),
        );
        $this->assertSame([], $tab->fresh()->sections, 'shoppers see nothing new until the client publishes');
    }

    public function test_add_your_first_section_opens_the_gallery_and_adds_it(): void
    {
        $this->home([]);

        Livewire::test(HomeScreen::class)
            ->mountAction('addSection')
            ->assertMountedActionModalSee('Add a section')
            ->callMountedAction(['type' => 'hero'])
            ->assertSet('data.sections', fn (array $items): bool => array_column(array_values($items), 'type') === ['hero'])
            ->assertDontSeeHtml('data-home-empty');
    }

    public function test_a_tab_not_started_offers_the_same_two_starts(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::PerCategory]);
        $this->home([self::rail('sec_rail', 'New in')]);

        $page = Livewire::test(HomeScreen::class)
            ->assertSet('activeTab', 'women')
            ->assertSet('selectedTabId', null)
            ->assertSee(['Start the Women Home screen', 'Start from template', 'Add your first section']);

        // Add your first section starts the tab with that section.
        $page->callAction('addSection', arguments: ['type' => 'promo_banner']);
        $women = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();
        $page->assertSet('selectedTabId', $women->id)
            ->assertSet('data.sections', fn (array $items): bool => array_column(array_values($items), 'type') === ['promo_banner']);
        $this->assertNull($women->published_at);
    }

    public function test_start_from_template_on_a_tab_draws_the_template_for_its_category(): void
    {
        $this->tenant->update(['home_layout_mode' => HomeLayoutMode::PerCategory]);
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['template' => [
            'preset_id' => Preset::query()->availableFor($this->tenant)->orderBy('id')->value('id'),
        ]]]]);
        $this->home([self::rail('sec_rail', 'New in')]);

        Livewire::test(HomeScreen::class)->call('startFromTemplate')->assertNotified('Template applied');

        $women = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();
        $this->assertSame(
            app(StarterHome::class)->forCategory($this->tenant, ['handle' => 'women', 'title' => 'Women', 'gid' => 'fake-collection-women']),
            $women->draft_sections,
        );
    }
}
