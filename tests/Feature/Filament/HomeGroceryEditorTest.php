<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Support\JsonSchema\JsonSchemaValidator;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1 after the M3.1 merge: the editor offers everything the Grocery theme allows
 * (tile_rail, banner_grid and the new optional props), so nothing is dropped on save.
 */
class HomeGroceryEditorTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $tab;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        $this->tenant = $this->makeTenant('Grocer', 'grocery');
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

    private function makeTenant(string $name, string $themeKey): Tenant
    {
        return Tenant::create([
            'name' => $name,
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', $themeKey)->value('id'),
            // Times typed in the editor are in the client's zone (card 3.4); UTC keeps the numbers plain here.
            'timezone' => 'UTC',
        ]);
    }

    private static function image(string $name): array
    {
        return ['url' => ["https://cdn.example.com/{$name}.jpg"]];
    }

    private static function noLink(): array
    {
        return ['type' => null, 'value' => null];
    }

    /**
     * Editor state (builder items) for every new type and new prop.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function items(): array
    {
        return [
            'hero' => ['type' => 'hero', 'data' => ['id' => 'sec_hero', 'visible' => true, 'props' => [
                'slides' => [
                    's1' => ['image' => self::image('hero-1'), 'title' => ['en' => 'Fresh today', 'ar' => 'طازج اليوم'], 'link' => self::noLink()],
                    's2' => ['image' => self::image('hero-2'), 'link' => self::noLink()],
                ],
                'style' => 'peek',
            ]]],
            'tiles' => ['type' => 'tile_rail', 'data' => ['id' => 'sec_tiles', 'visible' => true, 'props' => [
                'title' => ['en' => 'Deals', 'ar' => 'عروض'],
                'see_all' => ['type' => 'collection', 'value' => 'fake-collection-women'],
                'label_style' => 'bar',
                'items' => [
                    't1' => ['image' => self::image('tile-fruit'), 'title' => ['en' => 'Fruit'], 'link' => ['type' => 'collection', 'value' => 'fake-collection-women']],
                    't2' => ['image' => self::image('tile-milk'), 'link' => ['type' => 'url', 'value' => 'https://grocer.example.com/milk']],
                ],
            ]]],
            'grid' => ['type' => 'banner_grid', 'data' => ['id' => 'sec_grid', 'visible' => true, 'props' => [
                'title' => ['en' => 'This week'],
                'see_all' => self::noLink(),
                'gap' => 'xs',
                'rows' => [
                    'r1' => ['items' => ['b1' => ['image' => self::image('strip'), 'link' => ['type' => 'collection', 'value' => 'fake-collection-women']]]],
                    'r2' => ['items' => [
                        'b2' => ['image' => self::image('left'), 'title' => ['en' => 'Bakery'], 'link' => self::noLink(), 'flex' => 2],
                        'b3' => ['image' => self::image('right'), 'link' => self::noLink(), 'flex' => '3'],
                    ]],
                ],
            ]]],
            'rail' => ['type' => 'product_rail', 'data' => ['id' => 'sec_rail', 'visible' => true, 'props' => [
                'title' => ['en' => 'Flash deals'],
                'source' => ['type' => 'newest'],
                'limit' => 8,
                'see_all' => self::noLink(),
                'layout' => 'compact',
                'countdown_ends_at' => '2026-12-01 18:00:00',
                'background' => 'sale_surface',
            ]]],
            'cats' => ['type' => 'shop_by_category', 'data' => ['id' => 'sec_cats', 'visible' => true, 'props' => [
                'title' => ['en' => 'Aisles'],
                'source' => ['type' => 'manual'],
                'items' => ['c1' => ['link' => ['type' => 'category', 'value' => 'fake-collection-women'], 'title' => ['en' => 'Dairy'], 'image' => ['url' => []]]],
                'layout' => 'grid',
                'columns' => '3',
                'show_view_all' => true,
            ]]],
        ];
    }

    private function editor(): Testable
    {
        return Livewire::test(HomeScreen::class)->set('data.sections', self::items());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function home(): array
    {
        $response = $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), 'https://contracts.yottocode.com/home/v2/home.schema.json'));

        return $response->json('sections');
    }

    private function blockNames(Testable $page): array
    {
        $builder = collect($page->instance()->form->getFlatFields(withHidden: true))->first(fn ($field) => $field instanceof Builder);

        return array_values(array_map(fn (Block $block) => $block->getName(), $builder->getBlocks()));
    }

    public function test_grocery_offers_the_new_section_types_and_fashion_does_not(): void
    {
        $this->assertContains('tile_rail', $this->blockNames(Livewire::test(HomeScreen::class)));
        $this->assertContains('banner_grid', $this->blockNames(Livewire::test(HomeScreen::class)));

        $this->tenant->update(['theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $fashion = $this->blockNames(Livewire::test(HomeScreen::class));
        $this->assertNotContains('tile_rail', $fashion);
        $this->assertNotContains('banner_grid', $fashion);
    }

    public function test_every_new_type_and_prop_saves_publishes_and_reaches_v1_home(): void
    {
        $this->editor()->call('publish')->assertHasNoErrors()->assertNotified('Home screen published');

        $sections = collect($this->home())->keyBy('id');
        $this->assertSame(['sec_hero', 'sec_tiles', 'sec_grid', 'sec_rail', 'sec_cats'], $sections->keys()->all());

        $this->assertSame('peek', $sections['sec_hero']['props']['style']);

        $this->assertSame([
            'title' => ['en' => 'Deals', 'ar' => 'عروض'],
            'see_all' => ['type' => 'collection', 'value' => 'fake-collection-women'],
            'label_style' => 'bar',
            'items' => [
                ['image' => ['url' => 'https://cdn.example.com/tile-fruit.jpg', 'ratio' => 'tile_portrait'], 'title' => ['en' => 'Fruit'], 'link' => ['type' => 'collection', 'value' => 'fake-collection-women']],
                ['image' => ['url' => 'https://cdn.example.com/tile-milk.jpg', 'ratio' => 'tile_portrait'], 'link' => ['type' => 'url', 'value' => 'https://grocer.example.com/milk']],
            ],
        ], $sections['sec_tiles']['props']);

        $this->assertSame([
            'title' => ['en' => 'This week'],
            'gap' => 'xs',
            'rows' => [
                ['items' => [['image' => ['url' => 'https://cdn.example.com/strip.jpg', 'ratio' => 'banner_strip'], 'link' => ['type' => 'collection', 'value' => 'fake-collection-women']]]],
                ['items' => [
                    ['image' => ['url' => 'https://cdn.example.com/left.jpg', 'ratio' => 'banner_half'], 'title' => ['en' => 'Bakery'], 'flex' => 2],
                    ['image' => ['url' => 'https://cdn.example.com/right.jpg', 'ratio' => 'banner_half'], 'flex' => 3],
                ]],
            ],
        ], $sections['sec_grid']['props']);

        $rail = $sections['sec_rail']['props'];
        $this->assertSame(['compact', '2026-12-01T18:00:00Z', 'sale_surface'], [$rail['layout'], $rail['countdown_ends_at'], $rail['background']]);

        $cats = $sections['sec_cats']['props'];
        $this->assertSame(['grid', 3, true], [$cats['layout'], $cats['columns'], $cats['show_view_all']]);
    }

    public function test_optional_props_left_empty_are_not_stored(): void
    {
        $items = self::items();
        unset($items['hero']['data']['props']['style'], $items['rail']['data']['props']['layout'], $items['rail']['data']['props']['background']);
        $items['rail']['data']['props']['countdown_ends_at'] = null;
        $items['cats']['data']['props'] = [...$items['cats']['data']['props'], 'layout' => null, 'columns' => null, 'show_view_all' => false];

        Livewire::test(HomeScreen::class)->set('data.sections', $items)->call('publish')->assertHasNoErrors();

        $sections = collect($this->home())->keyBy('id');
        $this->assertArrayNotHasKey('style', $sections['sec_hero']['props']);
        $this->assertSame(['title', 'source', 'limit'], array_keys($sections['sec_rail']['props']));
        $this->assertArrayNotHasKey('show_view_all', $sections['sec_cats']['props']);
        $this->assertArrayNotHasKey('layout', $sections['sec_cats']['props']);
    }

    public function test_banner_grid_images_crop_to_the_ratio_for_their_row_size(): void
    {
        $page = $this->editor();

        $ratios = collect($page->instance()->form->getFlatFields(withHidden: true))
            ->filter(fn ($field) => $field instanceof FileUpload && str_contains($field->getStatePath(), '.rows.'))
            ->mapWithKeys(fn (FileUpload $field) => [explode('.', $field->getStatePath())[8] => $field->getAutomaticallyCropImagesAspectRatio()])
            ->all();

        // Grocery: banner_strip 11:3 for a row of one, banner_half 9:5 for two.
        $this->assertSame(['b1' => '11:3', 'b2' => '9:5', 'b3' => '9:5'], $ratios);

        $tile = collect($page->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field) => $field instanceof FileUpload && str_contains($field->getStatePath(), '.t1.'));
        $this->assertSame('14:15', $tile->getAutomaticallyCropImagesAspectRatio());
    }

    public function test_the_preview_draws_the_new_types_and_props(): void
    {
        Carbon::setTestNow('2026-12-01 16:30:00');

        $this->editor()->call('save')->assertHasNoErrors();

        Livewire::test(HomeScreenPreview::class, ['sections' => $this->tab->fresh()->draft_sections])
            ->assertSeeHtml('data-section-type="tile_rail"')
            ->assertSeeHtml('data-section-type="banner_grid"')
            // Card 8.16: Grocery's own hero and compact thumbnails.
            ->assertSeeHtml('yc-grocery-hero-peek')
            ->assertSeeHtml('yc-app-tile-bar')
            ->assertSeeHtml('yc-app-ratio-banner-strip')
            ->assertSeeHtml('yc-app-flex-3')
            ->assertSeeHtml('yc-app-gap-xs')
            ->assertSeeHtml('yc-app-rail-sale')
            ->assertSeeHtml('data-grocery-thumb')
            ->assertSee('01:30:00')
            ->assertSeeHtml('data-layout="grid"')
            // Card 8.16: Grocery's three-column categories are its own cards.
            ->assertSeeHtml('yc-grocery-categories-cards')
            ->assertSee(['View All', 'Deals', 'Fruit', 'Bakery'])
            ->assertSeeHtml('--yc-app-sale-surface');
    }
}
