<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\Image;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Home\HomeTabCache;
use App\Support\JsonSchema\JsonSchemaValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1 item 3: category and brand grids filled from the store (sections v1.2 source).
 */
class HomeGridSourcesTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $tab;

    private FakeCommerceProvider $store;

    /** @var array<string, string> English => Arabic menu titles the fake store returns for Arabic shoppers */
    public const ARABIC = ['Women' => 'نساء', 'Dresses' => 'فساتين'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            // Card 8.8: these tests edit the one Home screen.
            'home_layout_mode' => HomeLayoutMode::Single,
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']],
            'default_language' => 'en',
        ]);

        $this->store = $this->storeWithMenu();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->tab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [],
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    /**
     * Menu: Women (collection, image) > Dresses (collection) + Sale (web link); Men (collection, no image);
     * Gifts (page). Brands: Arabian Oud, Maison Nour. Arabic shoppers get translated titles.
     */
    private function storeWithMenu(): FakeCommerceProvider
    {
        $sample = FakeCommerceProvider::withSampleCatalog();

        $store = new class($sample->products, $sample->collections, $sample->collectionProducts) extends FakeCommerceProvider
        {
            public function categories(): array
            {
                $this->calls[] = 'categories';
                $ar = $this->context?->language === 'ar';
                $title = fn (string $en) => $ar ? (HomeGridSourcesTest::ARABIC[$en] ?? $en) : $en;

                return [
                    new Category('menu-women', $title('Women'), 'c-women', 'women', new Image('https://cdn.example.com/women.jpg'), children: [
                        new Category('menu-dresses', $title('Dresses'), 'c-dresses', 'dresses'),
                        new Category('menu-sale', 'Sale', type: CategoryType::Url, url: 'https://acme.example.com/sale'),
                    ]),
                    new Category('menu-men', $title('Men'), 'c-men', 'men'),
                    new Category('menu-gifts', 'Gifts', type: CategoryType::Page, url: 'https://acme.example.com/pages/gifts'),
                ];
            }
        };

        return $store;
    }

    private function grid(string $type, ?array $source, array $items = []): array
    {
        return ['id' => "sec_{$type}", 'type' => $type, 'version' => 1, 'visible' => true, 'props' => array_filter([
            'title' => ['en' => 'Shop'],
            'items' => $items,
            'source' => $source,
        ], fn ($value) => $value !== null)];
    }

    private function saveSections(array $sections): void
    {
        $this->tab->update(['sections' => $sections]);
    }

    private function home(array $headers = []): array
    {
        $response = $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key, ...$headers])->assertOk();

        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), 'https://contracts.yottocode.com/home/v2/home.schema.json'));

        return $response->json('sections');
    }

    private function item(string $type, string $value, string $en, ?string $ar = null, ?string $image = null, string $ratio = 'tile'): array
    {
        return array_filter([
            'link' => ['type' => $type, 'value' => $value],
            'title' => array_filter(['en' => $en, 'ar' => $ar]),
            'image' => $image ? ['url' => $image, 'ratio' => $ratio] : null,
        ]);
    }

    // ---------- /v1/home ----------

    public function test_menu_source_gives_the_top_level_categories_that_have_a_collection(): void
    {
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'menu'])]);

        $sections = $this->home();

        $this->assertArrayNotHasKey('source', $sections[0]['props']);
        $this->assertSame([
            $this->item('category', 'c-women', 'Women', 'نساء', 'https://cdn.example.com/women.jpg'),
            $this->item('category', 'c-men', 'Men'),
        ], $sections[0]['props']['items']);
    }

    public function test_menu_titles_follow_the_clients_languages(): void
    {
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'menu'])]);

        // Arabic default: the menu is read in Arabic first, English only translates.
        $this->tenant->forceFill(['default_language' => 'ar'])->save();
        $this->assertSame([
            ['link' => ['type' => 'category', 'value' => 'c-women'], 'title' => ['ar' => 'نساء', 'en' => 'Women'], 'image' => ['url' => 'https://cdn.example.com/women.jpg', 'ratio' => 'tile']],
            ['link' => ['type' => 'category', 'value' => 'c-men'], 'title' => ['ar' => 'Men']],
        ], $this->home()[0]['props']['items']);

        // English only: the store is not asked for Arabic.
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English']], 'default_language' => 'en'])->save();
        $this->store->calls = [];
        $this->assertSame([
            $this->item('category', 'c-women', 'Women', null, 'https://cdn.example.com/women.jpg'),
            $this->item('category', 'c-men', 'Men'),
        ], $this->home()[0]['props']['items']);
        $this->assertSame('en', $this->store->context->language);
    }

    public function test_menu_source_with_a_parent_gives_its_children(): void
    {
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'menu', 'parent' => 'c-women', 'limit' => 5])]);

        $this->assertSame([$this->item('category', 'c-dresses', 'Dresses', 'فساتين')], $this->home()[0]['props']['items']);
    }

    public function test_brand_source_gives_all_brands_or_the_first_n(): void
    {
        $this->saveSections([$this->grid('shop_by_brand', ['type' => 'brands'])]);
        $this->assertSame([
            $this->item('brand', 'Arabian Oud', 'Arabian Oud'),
            $this->item('brand', 'Maison Nour', 'Maison Nour'),
        ], $this->home()[0]['props']['items']);

        $this->saveSections([$this->grid('shop_by_brand', ['type' => 'brands', 'limit' => 1])]);
        $this->assertSame([$this->item('brand', 'Arabian Oud', 'Arabian Oud')], $this->home()[0]['props']['items']);
    }

    public function test_mixed_source_keeps_picked_items_first_and_fills_up_to_the_limit(): void
    {
        $picked = [
            $this->item('collection', 'c-sale', 'Sale', null, 'https://cdn.example.com/sale.jpg'),
            $this->item('category', 'c-men', 'Gentlemen'),
        ];
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'mixed', 'limit' => 3], $picked)]);

        $this->assertSame([
            ...$picked,
            $this->item('category', 'c-women', 'Women', 'نساء', 'https://cdn.example.com/women.jpg'),
        ], $this->home()[0]['props']['items']);
    }

    public function test_manual_grids_are_served_as_before(): void
    {
        $picked = [$this->item('brand', 'Maison Nour', 'Maison Nour')];
        $this->saveSections([$this->grid('shop_by_brand', null, $picked)]);

        $this->assertSame(['title' => ['en' => 'Shop'], 'items' => $picked], $this->home()[0]['props']);
        $this->assertSame([], $this->store->calls);
    }

    public function test_store_reads_are_cached_per_client_like_the_catalog(): void
    {
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'menu']), $this->grid('shop_by_brand', ['type' => 'brands'])]);

        $this->home();
        $this->home();
        $this->home(['X-Country' => 'AE']);

        // English + Arabic menu, brands once; a new country is a new cache entry, like /v1/catalog.
        $this->assertSame(['categories', 'categories', 'brands', 'categories', 'categories', 'brands'], $this->store->calls);
        $this->assertSame('AE', $this->store->context?->country);

        // An unknown country is ignored on /v1/home (the home screen always loads): served
        // from the no-country cache entry, no new store reads.
        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'ZZ'])->assertOk();
        $this->getJson('/api/v1/home?country=Narnia', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertCount(6, $this->store->calls);
    }

    public function test_an_empty_or_failing_store_leaves_out_grids_with_nothing_to_show(): void
    {
        $this->store = new FakeCommerceProvider;
        $picked = [$this->item('category', 'c-men', 'Men')];
        $this->saveSections([
            $this->grid('shop_by_category', ['type' => 'menu']),
            $this->grid('shop_by_brand', ['type' => 'mixed', 'limit' => 4], [$this->item('brand', 'Maison Nour', 'Maison Nour')]),
        ]);

        $sections = $this->home();
        $this->assertSame(['shop_by_brand'], array_column($sections, 'type'));
        $this->assertCount(1, $sections[0]['props']['items']);

        $this->store = new class extends FakeCommerceProvider
        {
            public function categories(): array
            {
                throw new UnavailableException('down');
            }
        };
        HomeTabCache::forgetTenant($this->tenant->id);
        CachingCommerceProvider::forget($this->tenant);
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'mixed', 'limit' => 6], $picked)]);

        $this->assertSame($picked, $this->home()[0]['props']['items']);
    }

    // ---------- Editor ----------

    public function test_editor_saves_each_source_and_shows_a_live_count(): void
    {
        $this->saveSections([
            $this->grid('shop_by_category', null, [$this->item('category', 'c-men', 'Men')]),
            $this->grid('shop_by_brand', null, [$this->item('brand', 'Maison Nour', 'Maison Nour')]),
        ]);

        $page = Livewire::test(HomeScreen::class);
        [$categories, $brands] = array_keys($page->get('data.sections'));

        $page->assertSet("data.sections.{$categories}.data.props.source.type", 'manual')
            ->set("data.sections.{$categories}.data.props.source.type", 'menu')
            ->set("data.sections.{$categories}.data.props.source.parent", 'c-women')
            ->assertSee('Shows 1 category right now.')
            ->set("data.sections.{$brands}.data.props.source.type", 'brands')
            ->set("data.sections.{$brands}.data.props.source.limit", '1')
            ->assertSee('Shows 1 brand right now.')
            ->call('publish')
            ->assertHasNoErrors();

        $saved = $this->tab->fresh()->sections;
        $this->assertSame([[], ['type' => 'menu', 'parent' => 'c-women']], [$saved[0]['props']['items'], $saved[0]['props']['source']]);
        $this->assertSame([[], ['type' => 'brands', 'limit' => 1]], [$saved[1]['props']['items'], $saved[1]['props']['source']]);
    }

    public function test_editor_mixed_source_needs_a_limit_and_keeps_picked_items(): void
    {
        $this->saveSections([$this->grid('shop_by_category', null, [$this->item('category', 'c-men', 'Men')])]);

        $page = Livewire::test(HomeScreen::class);
        $key = array_key_first($page->get('data.sections'));

        $page->set("data.sections.{$key}.data.props.source.type", 'mixed')
            ->call('publish')
            ->assertHasErrors(["data.sections.{$key}.data.props.source.limit"])
            ->set("data.sections.{$key}.data.props.source.limit", '2')
            ->assertSee('Shows 2 categories right now.')
            ->call('publish')
            ->assertHasNoErrors();

        $props = $this->tab->fresh()->sections[0]['props'];
        $this->assertSame(['type' => 'mixed', 'limit' => 2], $props['source']);
        $this->assertSame([$this->item('category', 'c-men', 'Men')], $props['items']);
    }

    public function test_switching_back_to_manual_removes_the_source(): void
    {
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'mixed', 'limit' => 4], [$this->item('category', 'c-men', 'Men')])]);

        $page = Livewire::test(HomeScreen::class);
        $key = array_key_first($page->get('data.sections'));
        $page->set("data.sections.{$key}.data.props.source.type", 'manual')->call('publish')->assertHasNoErrors();

        $this->assertArrayNotHasKey('source', $this->tab->fresh()->sections[0]['props']);
    }

    public function test_a_manual_grid_still_needs_at_least_one_item(): void
    {
        $this->saveSections([$this->grid('shop_by_category', ['type' => 'menu'])]);

        $page = Livewire::test(HomeScreen::class);
        $key = array_key_first($page->get('data.sections'));
        $page->set("data.sections.{$key}.data.props.source.type", 'manual')
            ->set("data.sections.{$key}.data.props.items", [])
            ->call('publish')
            ->assertHasErrors(["data.sections.{$key}.data.props.items"]);

        $this->assertSame(['type' => 'menu'], $this->tab->fresh()->sections[0]['props']['source']);
    }
}
