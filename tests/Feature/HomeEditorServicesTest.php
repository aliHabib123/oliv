<?php

namespace Tests\Feature;

use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Forms\Components\LocalizedTextInput;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Home\CatalogLookup;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Home\LegacyBlockWriter;
use App\Services\Home\SectionValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1: the services behind the Home screen editor.
 */
class HomeEditorServicesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    // ---------- Catalog lookup (link picker search) ----------

    public function test_searches_each_kind_of_store_item(): void
    {
        // A menu item that links to a web page can't be a category link.
        $this->store->categories[] = new Category('menu-sale', 'Sale', type: CategoryType::Url, url: 'https://acme.example.com/sale');
        $lookup = CatalogLookup::for($this->tenant);

        $this->assertSame(['fake-product-1' => 'Linen Shirt · Maison Nour'], $lookup->search('product', 'linen'));
        $this->assertSame([], $lookup->search('product', '  '));
        $this->assertSame(['fake-collection-women' => 'Women'], $lookup->search('collection', 'wom'));
        // Category picks are keyed by the category's collection id (Women and Women › All share one: listed once).
        $this->assertSame(['fake-collection-women' => 'Women'], $lookup->search('category', null));
        $this->assertSame([], $lookup->search('category', 'sale'));
        $this->assertSame(['Maison Nour' => 'Maison Nour'], $lookup->search('brand', 'nour'));
        $this->assertSame([], $lookup->search('url', 'anything'));
    }

    public function test_labels_stored_ids(): void
    {
        $lookup = CatalogLookup::for($this->tenant);

        $this->assertSame('Silk Scarf · Arabian Oud', $lookup->label('product', 'fake-product-2'));
        $this->assertSame('Women', $lookup->label('collection', 'fake-collection-women'));
        $this->assertSame('Women', $lookup->label('category', 'fake-collection-women'));
        $this->assertSame('Arabian Oud', $lookup->label('brand', 'Arabian Oud'));
        $this->assertNull($lookup->label('product', 'gone'));
        $this->assertSame(['fake-product-2' => 'Silk Scarf · Arabian Oud', 'gone' => 'gone'], $lookup->productLabels(['fake-product-2', 'gone']));
        $this->assertSame(['fake-collection-women' => 'Women'], $lookup->parentCategories());
    }

    public function test_searches_are_cached_like_the_catalog_api(): void
    {
        CatalogLookup::for($this->tenant)->search('product', 'Linen');
        CatalogLookup::for($this->tenant)->search('product', 'linen ');
        CatalogLookup::for($this->tenant)->search('category', null);
        CatalogLookup::for($this->tenant)->search('category', 'all');
        CatalogLookup::for($this->tenant)->search('brand', 'nour');
        CatalogLookup::for($this->tenant)->search('brand', 'oud');

        $this->assertSame(['search', 'categories', 'brands'], $this->store->calls);
    }

    public function test_store_errors_give_no_results_instead_of_breaking_the_editor(): void
    {
        $failing = new class extends FakeCommerceProvider
        {
            public function search(string $term, $query = null): ProductPage
            {
                throw new UnavailableException('down');
            }
        };
        app(CommerceManager::class)->extend('fake', fn () => $failing);

        $this->assertSame([], CatalogLookup::for($this->tenant)->search('product', 'linen'));
    }

    public function test_link_and_text_fields_produce_contract_shapes(): void
    {
        $this->assertSame(['type' => 'url', 'value' => 'https://acme.example.com'], LinkPicker::toContract(['type' => 'url', 'value' => ' https://acme.example.com ']));
        $this->assertSame(['type' => 'brand', 'value' => 'Maison Nour'], LinkPicker::toContract(['type' => 'brand', 'value' => 'Maison Nour']));
        $this->assertNull(LinkPicker::toContract(['type' => null, 'value' => 'x']));
        $this->assertNull(LinkPicker::toContract(['type' => 'product', 'value' => '']));
        $this->assertNull(LinkPicker::toContract(['type' => 'page', 'value' => 'x']));

        $this->assertSame(['en' => 'Hi', 'ar' => null], LocalizedTextInput::toContract(['en' => ' Hi ', 'ar' => '']));
        $this->assertSame(['en' => 'Hi', 'ar' => 'مرحبا'], LocalizedTextInput::toContract(['en' => 'Hi', 'ar' => 'مرحبا']));
        $this->assertNull(LocalizedTextInput::toContract(['en' => '', 'ar' => null]));
    }

    // ---------- Section validator ----------

    public function test_validator_checks_sections_against_the_contract_and_theme(): void
    {
        $theme = Theme::where('key', 'grocery')->firstOrFail();
        $validator = app(SectionValidator::class);

        $valid = ['id' => 'sec_1', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
            'image' => ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'banner'],
            'link' => ['type' => 'url', 'value' => 'https://acme.example.com'],
        ]];
        $this->assertSame([], $validator->validate([$valid], $theme));

        $errors = $validator->validate([
            [...$valid, 'props' => [...$valid['props'], 'link' => ['type' => 'url', 'value' => 'javascript:alert(1)']]],
            [...$valid, 'id' => 'sec_2', 'props' => ['image' => ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'Banner'], 'cta_label' => ['en' => 'Go', 'ar' => null], 'html' => '<b>']],
            ['id' => 'sec_3', 'type' => 'hero', 'version' => 2, 'visible' => true, 'props' => ['slides' => []]],
            ['id' => 'sec_1', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [['link' => ['type' => 'category', 'value' => 'c1'], 'title' => ['en' => 'A', 'ar' => null]]]]],
            ['id' => 'sec_5', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [['link' => ['type' => 'brand', 'value' => 'b1'], 'title' => ['en' => '', 'ar' => null]]]]],
            ['id' => 'sec_6', 'type' => 'countdown', 'version' => 1, 'visible' => true, 'props' => []],
            ['id' => 'sec_7', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [['link' => ['type' => 'category', 'value' => 'c2'], 'title' => ['en' => 'B', 'ar' => null]]]]],
        ], $theme);

        $find = fn (int $section, array $path) => collect($errors)->first(fn ($error) => $error['section'] === $section && $error['path'] === $path)['message'] ?? null;

        $this->assertSame('Enter a web address that starts with http:// or https://.', $find(0, ['props', 'link', 'value']));
        $this->assertSame('This value isn’t valid.', $find(1, ['props', 'image', 'ratio']));
        $this->assertSame('Choose where the button goes, or remove the button label.', $find(1, ['props', 'link']));
        $this->assertNotNull($find(1, ['props']));
        $this->assertNotNull($find(2, ['version']));
        $this->assertSame('Add at least one.', $find(2, ['props', 'slides']));
        $this->assertSame('Two sections share the same id. Remove one and add it again.', $find(3, ['id']));
        // Grocery allows two shop by category sections per tab: the third is over the cap.
        $this->assertNull($find(4, ['type']));
        $this->assertSame('Your theme allows up to 2 Shop by category sections on a tab. Remove one to save.', $find(6, ['type']));
        $this->assertSame('Pick one of the options.', $find(4, ['props', 'items', 0, 'link', 'type']));
        $this->assertSame('This can’t be empty.', $find(4, ['props', 'items', 0, 'title', 'en']));
        $this->assertSame('Your theme doesn’t include this kind of section. Remove it to save.', $find(5, ['type']));
    }

    // ---------- Legacy writer ----------

    public function test_legacy_writer_round_trips_through_the_legacy_converter(): void
    {
        $sections = [
            ['id' => 'a', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => [
                ['image' => ['url' => 'https://cdn.example.com/1.jpg', 'ratio' => 'hero'], 'badge' => ['en' => 'New', 'ar' => 'جديد'], 'cta_label' => ['en' => 'Shop', 'ar' => null], 'link' => ['type' => 'product', 'value' => 'p1']],
                ['image' => ['url' => 'https://cdn.example.com/2.jpg', 'ratio' => 'hero'], 'link' => ['type' => 'url', 'value' => 'https://acme.example.com']],
            ]]],
            ['id' => 'b', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['title' => ['en' => 'Shop', 'ar' => null], 'items' => [
                ['link' => ['type' => 'category', 'value' => 'collection-1'], 'title' => ['en' => 'Women', 'ar' => null], 'image' => ['url' => 'https://cdn.example.com/w.jpg', 'ratio' => 'tile']],
            ]]],
            ['id' => 'c', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['source' => ['type' => 'newest'], 'limit' => 6]],
            ['id' => 'd', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['source' => ['type' => 'brand', 'value' => 'Nour'], 'limit' => 6]],
            ['id' => 'e', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => ['image' => ['url' => 'https://cdn.example.com/p.jpg', 'ratio' => 'banner'], 'link' => ['type' => 'url', 'value' => 'https://acme.example.com/sale']]],
            ['id' => 'f', 'type' => 'promo_banner', 'version' => 1, 'visible' => false, 'props' => ['image' => ['url' => 'https://cdn.example.com/hidden.jpg', 'ratio' => 'banner']]],
            ['id' => 'g', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'schedule' => ['starts_at' => null, 'ends_at' => '2026-01-01T00:00:00Z'], 'props' => ['image' => ['url' => 'https://cdn.example.com/old.jpg', 'ratio' => 'banner']]],
            ['id' => 'h', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true, 'props' => ['messages' => [['text' => ['en' => 'Hi', 'ar' => null]]]]],
        ];

        $blocks = app(LegacyBlockWriter::class)->write($sections, fn (string $id) => $id, Carbon::parse('2026-11-30T00:00:00Z'));

        $this->assertSame(['banner', 'banner', 'category_grid', 'new_releases', 'mini_banner'], array_column($blocks, 'type'));
        $this->assertSame(['title' => 'New', 'image_url' => 'https://cdn.example.com/1.jpg', 'cta_label' => 'Shop', 'cta_target_type' => 'product', 'cta_target_id' => 'p1'], $blocks[0]['data']);
        $this->assertSame('collection-1', $blocks[2]['data']['categories'][0]['category_id']);
        $this->assertSame(['image_url' => 'https://cdn.example.com/p.jpg', 'url' => 'https://acme.example.com/sale'], $blocks[4]['data']);

        // Converting back gives the same content, minus what legacy blocks can't hold (Arabic).
        $back = app(LegacyBlockConverter::class)->convert($blocks);
        $this->assertSame(['hero', 'shop_by_category', 'product_rail', 'promo_banner'], array_column($back, 'type'));
        $this->assertCount(2, $back[0]['props']['slides']);
        $this->assertSame(['type' => 'url', 'value' => 'https://acme.example.com'], $back[0]['props']['slides'][1]['link']);
        $this->assertSame(['type' => 'url', 'value' => 'https://acme.example.com/sale'], $back[3]['props']['link']);
    }
}
