<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Filament\Resources\TenantResource;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1: the Home screen editor edits v2 sections (home_tabs.sections) directly.
 */
class HomeScreenEditorTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $defaultTab;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        // The Shopify category menu (tabs per top category) has one item: Women.
        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => [
            ['title' => 'Women', 'url' => 'https://shop.example.com/collections/women', 'resourceId' => 'gid://shopify/Collection/1'],
        ]]]])]);
        $this->setUpPortal();

        $this->tenant = $this->makeTenant('Acme', 'fashion');
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->defaultTab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'layout_data' => [],
            'sections' => self::sections(),
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    private function makeTenant(string $name, string $themeKey): Tenant
    {
        $tenant = Tenant::create([
            'name' => $name,
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', $themeKey)->value('id'),
        ]);
        $tenant->forceFill(['shopify_shop_domain' => strtolower($name).'.myshopify.com', 'shopify_storefront_token' => 'token'])->save();

        return $tenant;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function sections(): array
    {
        return [
            ['id' => 'sec_bar', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true, 'props' => [
                'messages' => [['text' => ['en' => 'Free delivery', 'ar' => 'توصيل مجاني']]],
            ]],
            ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
                'slides' => [[
                    'image' => ['url' => 'https://cdn.example.com/hero.jpg', 'ratio' => 'hero'],
                    'badge' => ['en' => 'New', 'ar' => null],
                    'cta_label' => ['en' => 'Shop now', 'ar' => null],
                    'link' => ['type' => 'collection', 'value' => 'fake-collection-women'],
                ]],
            ]],
            ['id' => 'sec_rail', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
                'title' => ['en' => 'Picks', 'ar' => null],
                'source' => ['type' => 'manual', 'product_ids' => ['fake-product-1', 'fake-product-2']],
                'limit' => 2,
            ]],
            ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
                'title' => ['en' => 'Sale', 'ar' => null],
            ]],
        ];
    }

    /**
     * Form key of the section with this id.
     */
    private function key(Testable $page, string $sectionId): string
    {
        foreach ($page->get('data.sections') as $key => $item) {
            if (($item['data']['id'] ?? null) === $sectionId) {
                return $key;
            }
        }

        $this->fail("No section {$sectionId} in the editor");
    }

    private function builder(Testable $page): Builder
    {
        return collect($page->instance()->form->getFlatFields(withHidden: true))->first(fn ($field) => $field instanceof Builder);
    }

    private function useTheme(string $key, array $allowed): void
    {
        $theme = Theme::where('key', 'fashion')->firstOrFail()->replicate();
        $theme->fill(['key' => $key, 'name' => ucfirst($key), 'allowed_sections' => $allowed, 'default_order' => array_column($allowed, 'type')])->save();
        $this->tenant->update(['theme_id' => $theme->id]);
    }

    // ---------- Access ----------

    public function test_client_loads_the_editor(): void
    {
        $this->get('/admin/home-screen')
            ->assertOk()
            ->assertSee(['Add section', 'Announcement bar', 'Hero banner', 'Product row · Picks', 'Fashion theme']);
    }

    public function test_staff_are_sent_to_the_clients_list(): void
    {
        $this->actingAs($this->makeStaff())
            ->get('/admin/home-screen')
            ->assertRedirect(TenantResource::getUrl());
    }

    public function test_every_section_type_of_the_theme_opens_in_the_editor(): void
    {
        $page = Livewire::test(HomeScreen::class)->set('data.sections', []);

        foreach (['announcement_bar', 'hero', 'shop_by_category', 'shop_by_brand', 'product_rail', 'promo_banner', 'banner_pair'] as $type) {
            $page->set("data.sections.new-{$type}", ['type' => $type, 'data' => ['id' => "sec_{$type}", 'visible' => true, 'props' => []]]);
        }

        $page->assertOk()
            ->assertSee(['Announcement bar', 'Hero banner', 'Shop by category', 'Shop by brand', 'Product row', 'Promo banner', 'Two banners'])
            ->assertSee(['When tapped, open', 'Products shown', 'Show on the home screen', 'in Arabic']);
    }

    // ---------- Allowed types and caps ----------

    public function test_add_menu_offers_only_the_themes_section_types_within_their_caps(): void
    {
        $this->useTheme('mini', [
            ['type' => 'hero', 'max' => 1],
            ['type' => 'product_rail', 'max' => 2],
            ['type' => 'promo_banner', 'max' => null],
        ]);

        $page = Livewire::test(HomeScreen::class);
        $builder = $this->builder($page);
        $names = fn (array $blocks) => array_values(array_map(fn (Block $block) => $block->getName(), $blocks));

        $this->assertSame(['hero', 'product_rail', 'promo_banner'], $names($builder->getBlocks()));
        // One hero and one rail are on the tab already (the announcement bar isn't in this theme).
        $this->assertSame(['product_rail', 'promo_banner'], $names($builder->getBlockPickerBlocks()));
        $page->assertSet('sectionsLeftOut', ['Announcement bar'])->assertSee('Some sections aren’t part of your theme');
    }

    public function test_saving_more_sections_than_the_theme_allows_is_rejected(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $hero = $page->get('data.sections.'.$this->key($page, 'sec_hero'));
        $hero['data']['id'] = 'sec_hero_2';

        $page->set('data.sections.second-hero', $hero)
            ->call('publish')
            ->assertHasErrors(['data.sections'])
            ->assertSee('Your theme allows only 1 Hero banner section on a tab.');

        $this->assertSame(self::sections(), $this->defaultTab->fresh()->sections);
    }

    public function test_a_section_type_outside_the_theme_cannot_be_saved(): void
    {
        $this->useTheme('mini', [
            ['type' => 'hero', 'max' => 1],
            ['type' => 'product_rail', 'max' => null],
            ['type' => 'promo_banner', 'max' => null],
        ]);

        Livewire::test(HomeScreen::class)
            ->set('data.sections.injected', ['type' => 'shop_by_brand', 'data' => ['id' => 'sec_brand', 'visible' => true, 'props' => [
                'items' => [['link' => ['type' => 'brand', 'value' => 'Maison Nour'], 'title' => ['en' => 'Maison Nour', 'ar' => null]]],
            ]]])
            ->call('publish')
            ->assertHasErrors(['data.sections']);

        $this->assertSame(self::sections(), $this->defaultTab->fresh()->sections);
    }

    // ---------- Show/hide, reorder, text ----------

    public function test_show_hide_and_reorder_persist_into_sections(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $page->set('data.sections.'.$this->key($page, 'sec_hero').'.data.visible', false);

        // Drag the promo banner to the top (the builder keeps items in key order).
        $items = $page->get('data.sections');
        $promo = $this->key($page, 'sec_promo');
        $page->set('data.sections', [$promo => $items[$promo]] + $items)
            ->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Home screen published');

        $sections = $this->defaultTab->fresh()->sections;
        $this->assertSame(['sec_promo', 'sec_bar', 'sec_hero', 'sec_rail'], array_column($sections, 'id'));
        $this->assertSame([true, true, false, true], array_column($sections, 'visible'));

        // Shoppers get the new order without the hidden hero.
        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('sections.*.id', ['sec_promo', 'sec_bar', 'sec_rail']);
    }

    public function test_text_saves_english_and_optional_arabic(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $rail = $this->key($page, 'sec_rail');
        $promo = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$rail}.data.props.title", ['en' => '  Best sellers ', 'ar' => 'الأكثر مبيعاً'])
            ->set("data.sections.{$promo}.data.props.title", ['en' => 'Summer sale', 'ar' => ''])
            ->set("data.sections.{$promo}.data.props.text", ['en' => '', 'ar' => null])
            ->call('publish')
            ->assertHasNoErrors();

        $sections = collect($this->defaultTab->fresh()->sections)->keyBy('id');
        $this->assertSame(['en' => 'Best sellers', 'ar' => 'الأكثر مبيعاً'], $sections['sec_rail']['props']['title']);
        $this->assertSame(['en' => 'Summer sale', 'ar' => null], $sections['sec_promo']['props']['title']);
        $this->assertArrayNotHasKey('text', $sections['sec_promo']['props']);
    }

    public function test_uploaded_images_are_saved_with_the_themes_ratio_name(): void
    {
        Storage::fake('public');

        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image('summer.jpg', 1600, 900)])
            ->call('publish')
            ->assertHasNoErrors();

        $image = collect($this->defaultTab->fresh()->sections)->firstWhere('id', 'sec_promo')['props']['image'];
        $this->assertSame('banner', $image['ratio']);
        $this->assertStringStartsWith('http', $image['url']);
        $this->assertStringContainsString('/home-screen/'.$this->tenant->id.'/', $image['url']);
        Storage::disk('public')->assertExists('home-screen/'.$this->tenant->id.'/'.basename($image['url']));
    }

    // ---------- Invalid saves ----------

    public function test_invalid_sections_are_rejected_with_field_errors(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');
        $hero = $this->key($page, 'sec_hero');
        $slide = array_key_first($page->get("data.sections.{$hero}.data.props.slides"));

        $page->set("data.sections.{$promo}.data.props.link", ['type' => 'url', 'value' => 'javascript:alert(1)'])
            ->set("data.sections.{$promo}.data.props.text", ['en' => '', 'ar' => 'نص'])
            ->set("data.sections.{$hero}.data.props.slides.{$slide}.image.url", [])
            ->call('publish')
            ->assertHasErrors([
                "data.sections.{$promo}.data.props.link.value",
                "data.sections.{$promo}.data.props.text.en",
                "data.sections.{$hero}.data.props.slides.{$slide}.image.url",
            ]);

        $this->assertSame(self::sections(), $this->defaultTab->fresh()->sections);
    }

    public function test_a_banner_pair_needs_exactly_two_banners(): void
    {
        $page = Livewire::test(HomeScreen::class)
            ->set('data.sections.pair', ['type' => 'banner_pair', 'data' => ['id' => 'sec_pair', 'visible' => true, 'props' => [
                'items' => ['only' => ['image' => ['url' => ['https://cdn.example.com/a.jpg']], 'title' => ['en' => 'A', 'ar' => null], 'link' => ['type' => null, 'value' => null]]],
            ]]])
            ->call('publish')
            ->assertHasErrors(['data.sections.pair.data.props.items']);

        $this->assertSame(self::sections(), $this->defaultTab->fresh()->sections);
    }

    // ---------- v2 flag and legacy compatibility ----------

    public function test_a_legacy_save_after_a_v2_save_does_not_overwrite_sections(): void
    {
        $legacyTab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'category_handle' => 'women',
            'category_title' => 'Women',
            'name' => 'Women',
            'status' => 'active',
            'layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'New in', 'limit' => 8]]],
        ]);
        $this->assertNull($legacyTab->sections_source);

        $page = Livewire::test(HomeScreen::class)->call('selectTab', 'women');
        $rail = array_key_first($page->get('data.sections'));
        $page->set("data.sections.{$rail}.data.props.title.ar", 'وصل حديثاً')->call('publish')->assertHasNoErrors();

        $legacyTab->refresh();
        $saved = $legacyTab->sections;
        $this->assertSame(HomeTab::SOURCE_V2, $legacyTab->sections_source);
        $this->assertSame(['en' => 'New in', 'ar' => 'وصل حديثاً'], $saved[0]['props']['title']);

        // An old-style save of layout_data (legacy editor, category sync, scripts) no longer rebuilds sections.
        $legacyTab->update(['layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'Overwritten', 'limit' => 3]]]]);

        $this->assertSame($saved, $legacyTab->fresh()->sections);
        $this->getJson('/api/v1/home?category=women', ['X-App-Key' => $this->tenant->app_key])
            ->assertJsonPath('sections.0.props.title', ['en' => 'New in', 'ar' => 'وصل حديثاً']);
    }

    public function test_a_tab_not_yet_saved_in_the_editor_still_follows_legacy_saves(): void
    {
        $tab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'category_handle' => 'women',
            'name' => 'Women',
            'status' => 'active',
            'layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'New in', 'limit' => 8]]],
        ]);

        $tab->update(['layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'Fresh', 'limit' => 3]]]]);

        $this->assertSame(['en' => 'Fresh', 'ar' => null], $tab->fresh()->sections[0]['props']['title']);
    }

    public function test_v1_home_returns_the_edited_sections(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $page->set('data.sections.'.$this->key($page, 'sec_rail').'.data.props.title', ['en' => 'Our picks', 'ar' => 'اختياراتنا'])
            ->call('publish')
            ->assertHasNoErrors();

        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('version', 2)
            ->assertJsonPath('sections.*.id', ['sec_bar', 'sec_hero', 'sec_rail', 'sec_promo'])
            ->assertJsonPath('sections.2.props', [
                'title' => ['en' => 'Our picks', 'ar' => 'اختياراتنا'],
                'source' => ['type' => 'manual', 'product_ids' => ['fake-product-1', 'fake-product-2']],
                'limit' => 2,
            ]);
    }

    public function test_v1_home_layout_gets_a_best_effort_copy_for_old_app_builds(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $page->set('data.sections.'.$this->key($page, 'sec_promo').'.data.visible', false)
            ->call('publish')
            ->assertHasNoErrors();

        // Announcement bars have no legacy block and hidden sections are left out; Arabic text falls back to English.
        $this->getJson('/api/v1/home-layout', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('layout', [
                ['type' => 'banner', 'data' => [
                    'title' => 'New',
                    'image_url' => 'https://cdn.example.com/hero.jpg',
                    'cta_label' => 'Shop now',
                    'cta_target_type' => 'category',
                    'cta_target_id' => 'fake-collection-women',
                ]],
                ['type' => 'product_list', 'data' => [
                    'title' => 'Picks',
                    'products' => [['product_id' => 'fake-product-1'], ['product_id' => 'fake-product-2']],
                ]],
            ]);
    }

    // ---------- Link picker ----------

    public function test_link_picker_stores_the_contract_link_for_every_type(): void
    {
        $links = [
            'product' => 'fake-product-2',
            'collection' => 'fake-collection-women',
            'category' => 'fake-collection-women',
            'brand' => 'Maison Nour',
            'url' => 'https://acme.example.com/sale',
        ];

        foreach ($links as $type => $value) {
            $page = Livewire::test(HomeScreen::class);
            $promo = $this->key($page, 'sec_promo');

            $page->set("data.sections.{$promo}.data.props.link.type", $type)
                ->set("data.sections.{$promo}.data.props.link.value", $value)
                ->call('publish')
                ->assertHasNoErrors();

            $this->assertSame(
                ['type' => $type, 'value' => $value],
                collect($this->defaultTab->fresh()->sections)->firstWhere('id', 'sec_promo')['props']['link'],
                "link type {$type}",
            );
        }

        // Clearing the type removes the link.
        $page = Livewire::test(HomeScreen::class);
        $page->set('data.sections.'.$this->key($page, 'sec_promo').'.data.props.link.type', null)->call('publish')->assertHasNoErrors();
        $this->assertArrayNotHasKey('link', collect($this->defaultTab->fresh()->sections)->firstWhere('id', 'sec_promo')['props']);
    }

    public function test_link_picker_shows_store_names_and_searches_products(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$promo}.data.props.link", ['type' => 'product', 'value' => 'fake-product-1']);

        $select = collect($page->instance()->form->getFlatFields())
            ->first(fn ($field) => $field->getStatePath() === "data.sections.{$promo}.data.props.link.value");

        $this->assertSame('Linen Shirt · Maison Nour', $select->getOptionLabel());

        $this->assertSame(
            [['label' => 'Silk Scarf · Arabian Oud', 'value' => 'fake-product-2', 'isDisabled' => false]],
            $select->getSearchResultsForJs('silk'),
        );
    }

    public function test_link_picker_accepts_only_http_web_addresses(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');

        $page->set("data.sections.{$promo}.data.props.link", ['type' => 'url', 'value' => 'ftp://acme.example.com/file'])
            ->call('publish')
            ->assertHasErrors(["data.sections.{$promo}.data.props.link.value"]);
    }

    public function test_shop_by_category_links_offer_only_categories_and_collections(): void
    {
        $page = Livewire::test(HomeScreen::class)
            ->set('data.sections.grid', ['type' => 'shop_by_category', 'data' => ['id' => 'sec_grid', 'visible' => true, 'props' => [
                'title' => ['en' => null, 'ar' => null],
                'items' => ['one' => ['link' => ['type' => 'brand', 'value' => 'Maison Nour'], 'title' => ['en' => 'Nour', 'ar' => null], 'image' => ['url' => []]]],
            ]]])
            ->call('publish')
            ->assertHasErrors(['data.sections.grid.data.props.items.one.link.type']);

        $page->set('data.sections.grid.data.props.items.one.link', ['type' => 'category', 'value' => 'fake-collection-women'])
            ->call('publish')
            ->assertHasNoErrors();

        $grid = collect($this->defaultTab->fresh()->sections)->firstWhere('id', 'sec_grid');
        $this->assertSame([['link' => ['type' => 'category', 'value' => 'fake-collection-women'], 'title' => ['en' => 'Nour', 'ar' => null]]], $grid['props']['items']);
    }

    // ---------- Client scoping ----------

    public function test_a_client_cannot_load_or_save_another_clients_tab(): void
    {
        $other = $this->makeTenant('Other', 'fashion');
        $otherSections = [['id' => 'sec_other', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => 'Other shop', 'ar' => null], 'source' => ['type' => 'newest'], 'limit' => 5,
        ]]];
        $otherTab = HomeTab::create([
            'tenant_id' => $other->id,
            'category_handle' => 'women',
            'name' => 'Women',
            'status' => 'active',
            'layout_data' => [],
            'sections' => $otherSections,
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        // Acme's Women tab isn't set up: the other client's tab is never opened.
        Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->assertSet('activeTab', 'women')
            ->assertSet('selectedTabId', null)
            ->assertDontSee('Other shop')
            ->call('copyFromTab', $otherTab->id)
            ->assertNotified('Couldn’t do that')
            ->call('selectTab', null)
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame($otherSections, $otherTab->fresh()->sections);
        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->first());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(HomeScreen::class)->set('selectedTabId', $otherTab->id);
    }
}
