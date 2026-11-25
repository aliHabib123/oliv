<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\HomeScreen;
use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Home\HomeTabPublisher;
use App\Services\Home\InvalidSectionsException;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1 (last item): images cropped to the theme's ratio, draft → publish, and the
 * phone preview of the draft.
 */
class HomeScreenDraftPublishTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $tab;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => [
            ['title' => 'Women', 'url' => 'https://shop.example.com/collections/women', 'resourceId' => 'gid://shopify/Collection/1'],
        ]]]])]);
        $this->setUpPortal();

        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        $this->tenant = $this->makeTenant('Acme', 'fashion');
        $this->tab = $this->publishedTab($this->tenant, self::sections());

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

    private function publishedTab(Tenant $tenant, array $sections, ?string $category = null): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => $category === null,
            'category_handle' => $category,
            'name' => $category ?? 'Default tab',
            'status' => 'active',
            'layout_data' => [['type' => 'new_releases', 'data' => ['title' => 'Published', 'limit' => 10]]],
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function sections(string $title = 'Published picks'): array
    {
        return [
            ['id' => 'sec_rail', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
                'title' => ['en' => $title, 'ar' => null],
                'source' => ['type' => 'newest'],
                'limit' => 10,
            ]],
            ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
                'title' => ['en' => 'Sale', 'ar' => 'تخفيضات'],
            ]],
        ];
    }

    /**
     * Every section type of the Fashion theme, as stored (contracts/fixtures/home-v2).
     *
     * @return list<array<string, mixed>>
     */
    private static function everyType(): array
    {
        return json_decode((string) file_get_contents(base_path('contracts/fixtures/home-v2/fashion-default.json')), true)['sections'];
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

    private function retitle(Testable $page, string $title): Testable
    {
        return $page->set('data.sections.'.$this->key($page, 'sec_rail').'.data.props.title.en', $title);
    }

    private function home(?Tenant $tenant = null): array
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => ($tenant ?? $this->tenant)->app_key])->assertOk()->json('sections');
    }

    private function generation(?Tenant $tenant = null): mixed
    {
        return Cache::get('home_tab_generation:'.($tenant ?? $this->tenant)->id);
    }

    /**
     * Image fields of the editor, keyed by state path.
     *
     * @return array<string, FileUpload>
     */
    private function imageFields(Testable $page): array
    {
        return collect($page->instance()->form->getFlatFields(withHidden: true))
            ->filter(fn ($field) => $field instanceof FileUpload)
            ->mapWithKeys(fn (FileUpload $field) => [$field->getStatePath() => $field])
            ->all();
    }

    // ---------- Crop to the theme's ratio ----------

    public function test_each_image_field_crops_to_its_themes_ratio_and_size(): void
    {
        $this->tab->update(['sections' => self::everyType()]);

        $expected = [
            // section type => [theme ratio, target size, plain words]
            'hero' => ['4:5', [1080, 1350], '1080 × 1350, tall (4:5)'],
            'promo_banner' => ['16:9', [1088, 612], '1088 × 612, wide (16:9)'],
            'banner_pair' => ['3:4', [720, 960], '720 × 960, tall (3:4)'],
            'shop_by_category' => ['3:4', [540, 720], '540 × 720, tall (3:4)'],
            'shop_by_brand' => ['1:1', [400, 400], '400 × 400, square (1:1)'],
        ];

        $page = Livewire::test(HomeScreen::class);
        $seen = [];

        foreach ($this->imageFields($page) as $path => $field) {
            $type = $page->get(implode('.', array_slice(explode('.', $path), 0, 3)).'.type');
            [$ratio, [$width, $height], $words] = $expected[$type];

            $this->assertSame($ratio, $field->getAutomaticallyCropImagesAspectRatio(), "{$type} crop ratio");
            $this->assertTrue($field->hasImageEditor(), "{$type} has the crop tool");
            $this->assertSame('cover', $field->getAutomaticallyResizeImagesMode());
            $this->assertSame([(string) $width, (string) $height], [$field->getAutomaticallyResizeImagesWidth(), $field->getAutomaticallyResizeImagesHeight()]);
            $this->assertFalse($field->shouldAutomaticallyUpscaleImagesWhenResizing(), 'small images are never blown up');
            $page->assertSee("Shown at {$words}");

            $seen[$type] = true;
        }

        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($seen));
    }

    public function test_crop_ratio_follows_the_clients_theme(): void
    {
        $this->tenant->update(['theme_id' => Theme::where('key', 'grocery')->value('id')]);
        $this->tab->update(['sections' => [self::sections()[1]]]);

        $page = Livewire::test(HomeScreen::class);
        $field = collect($this->imageFields($page))->first();

        // Grocery banners are 7:3 (Figma); the target is a whole multiple of the ratio.
        $this->assertSame('7:3', $field->getAutomaticallyCropImagesAspectRatio());
        $this->assertSame(['1078', '462'], [$field->getAutomaticallyResizeImagesWidth(), $field->getAutomaticallyResizeImagesHeight()]);
        $page->assertSee('Shown at 1078 × 462, wide (7:3)');
    }

    public function test_images_smaller_than_the_minimum_are_rejected_with_a_clear_message(): void
    {
        Storage::fake('public');

        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');

        // Banner (16:9) minimum is half of 1088 × 612.
        $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image('tiny.jpg', 480, 270)])
            ->call('save')
            ->assertHasErrors(["data.sections.{$promo}.data.props.image.url"])
            ->assertSee('This image is too small (480 × 270). Use one at least 544 × 306 (wide, 16:9).');

        $this->assertNull($this->tab->fresh()->draft_sections);
        $this->assertSame([], Storage::disk('public')->allFiles('home-screen'));
    }

    public function test_images_of_another_shape_are_rejected(): void
    {
        Storage::fake('public');

        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');

        // Big enough, but square: the browser crops before upload, so this only gets here if that was skipped.
        $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image('square.jpg', 1200, 1200)])
            ->call('save')
            ->assertHasErrors(["data.sections.{$promo}.data.props.image.url"])
            ->assertSee('This image isn’t wide, 16:9 (1200 × 1200). Crop it to that shape when you upload it.');

        $this->assertNull($this->tab->fresh()->draft_sections);
    }

    public function test_cropped_images_are_stored_with_the_ratio_name(): void
    {
        Storage::fake('public');

        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');

        // A small source cropped in the browser (not scaled up) can be a pixel off the exact ratio.
        $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image('cropped.jpg', 1000, 563)])
            ->call('save')
            ->assertHasNoErrors();

        $image = collect($this->tab->fresh()->draft_sections)->firstWhere('id', 'sec_promo')['props']['image'];
        $this->assertSame('banner', $image['ratio']);
        Storage::disk('public')->assertExists('home-screen/'.$this->tenant->id.'/'.basename($image['url']));
    }

    // ---------- Draft → publish ----------

    public function test_saving_stores_a_draft_and_shoppers_keep_the_published_version(): void
    {
        $this->home(); // cached
        $generation = $this->generation();

        $page = $this->retitle(Livewire::test(HomeScreen::class), 'Draft picks')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Draft saved');

        $this->tab->refresh();
        $this->assertSame('Draft picks', $this->tab->draft_sections[0]['props']['title']['en']);
        $this->assertNotNull($this->tab->draft_updated_at);
        $this->assertSame(self::sections(), $this->tab->sections);

        // Published content only, and the cache is left alone.
        $this->assertSame($generation, $this->generation());
        $this->assertSame('Published picks', $this->home()[0]['props']['title']['en']);
        $this->getJson('/api/v1/home-layout', ['X-App-Key' => $this->tenant->app_key])
            ->assertJsonPath('layout.0.data.title', 'Published');
        Cache::flush();
        $this->assertSame('Published picks', $this->home()[0]['props']['title']['en']);

        // The editor reopens the draft, flagged on the tab and above the editor.
        $page->assertSee(['Unpublished changes', 'Shoppers still see the version published']);
        Livewire::test(HomeScreen::class)->assertSet('data.sections', fn (array $items) => array_values($items)[0]['data']['props']['title']['en'] === 'Draft picks');
    }

    public function test_publishing_makes_the_draft_live_writes_the_legacy_copy_and_bumps_the_cache(): void
    {
        $this->retitle(Livewire::test(HomeScreen::class), 'Draft picks')->call('save');
        $this->home();
        $generation = $this->generation();

        Livewire::test(HomeScreen::class)
            ->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Home screen published')
            ->assertSee('Published');

        $this->tab->refresh();
        $this->assertNull($this->tab->draft_sections);
        $this->assertNull($this->tab->draft_updated_at);
        $this->assertSame('Draft picks', $this->tab->sections[0]['props']['title']['en']);
        $this->assertTrue($this->tab->published_at->isToday());
        $this->assertNotSame($generation, $this->generation());

        $this->assertSame('Draft picks', $this->home()[0]['props']['title']['en']);
        $this->getJson('/api/v1/home-layout', ['X-App-Key' => $this->tenant->app_key])
            ->assertJsonPath('layout.0', ['type' => 'new_releases', 'data' => ['title' => 'Draft picks', 'limit' => 10]]);
    }

    public function test_publish_saves_unsaved_edits_first(): void
    {
        $this->retitle(Livewire::test(HomeScreen::class), 'Straight to the app')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame('Straight to the app', $this->home()[0]['props']['title']['en']);
    }

    public function test_a_save_with_no_changes_leaves_no_draft(): void
    {
        Livewire::test(HomeScreen::class)
            ->call('save')
            ->assertNotified('No changes to publish');

        $this->assertNull($this->tab->fresh()->draft_sections);

        Livewire::test(HomeScreen::class)->call('publish')->assertNotified('Nothing to publish');
    }

    public function test_discarding_the_draft_goes_back_to_the_published_version(): void
    {
        $this->retitle(Livewire::test(HomeScreen::class), 'Draft picks')->call('save');
        $generation = $this->generation();

        Livewire::test(HomeScreen::class)
            ->call('discardDraft')
            ->assertNotified('Draft discarded')
            ->assertSet('data.sections', fn (array $items) => array_values($items)[0]['data']['props']['title']['en'] === 'Published picks')
            ->assertSet('previewSections', fn (array $sections) => $sections[0]['props']['title']['en'] === 'Published picks');

        $this->tab->refresh();
        $this->assertNull($this->tab->draft_sections);
        $this->assertSame(self::sections(), $this->tab->sections);
        $this->assertSame($generation, $this->generation());
    }

    public function test_a_new_tab_is_hidden_until_its_first_publish_and_discarding_it_removes_it(): void
    {
        $page = Livewire::test(HomeScreen::class)
            ->call('selectTab', 'women')
            ->call('copyFromTab', $this->tab->id);

        $women = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();
        $this->assertSame('inactive', $women->status);
        $this->assertNull($women->published_at);
        $this->getJson('/api/v1/home?category=women', ['X-App-Key' => $this->tenant->app_key])->assertJsonPath('sections.0.id', 'sec_rail');

        $page->call('discardDraft')->assertNotified('Draft discarded')->assertSet('selectedTabId', null)->assertSee('Set up the Women tab');
        $this->assertNull($women->fresh());

        // Set up again and publish: now it is shown.
        $page->call('copyFromTab', $this->tab->id);
        $this->retitle($page, 'Women picks')->call('publish')->assertHasNoErrors();

        $women = HomeTab::where('tenant_id', $this->tenant->id)->forCategory('women')->firstOrFail();
        $this->assertSame('active', $women->status);
        $this->getJson('/api/v1/home?category=women', ['X-App-Key' => $this->tenant->app_key])
            ->assertJsonPath('sections.0.props.title.en', 'Women picks');
    }

    public function test_the_default_tab_first_save_does_not_replace_the_earlier_home_screen(): void
    {
        $this->tab->delete();
        $this->tenant->update(['home_layout' => [['type' => 'new_releases', 'data' => ['title' => 'Before tabs', 'limit' => 5]]]]);

        $page = Livewire::test(HomeScreen::class);
        $page->set('data.sections.'.array_key_first($page->get('data.sections')).'.data.props.title.en', 'First draft')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Before tabs', $this->home()[0]['props']['title']['en']);

        $page->call('publish')->assertHasNoErrors();
        $this->assertSame('First draft', $this->home()[0]['props']['title']['en']);
    }

    public function test_publish_checks_the_draft_again(): void
    {
        // Two heroes where the theme allows one (e.g. the theme changed after the draft was saved).
        $hero = ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
            'slides' => [['image' => ['url' => 'https://cdn.example.com/hero.jpg', 'ratio' => 'hero']]],
        ]];
        $draft = [$hero, ['id' => 'sec_hero_2'] + $hero];
        $this->tab->update(['draft_sections' => $draft, 'draft_updated_at' => now()]);

        try {
            app(HomeTabPublisher::class)->publish($this->tab->fresh(), $this->tenant->theme);
            $this->fail('An invalid draft was published.');
        } catch (InvalidSectionsException $exception) {
            $this->assertStringContainsString('Your theme allows only 1 Hero banner section', $exception->errors[0]['message']);
        }

        Livewire::test(HomeScreen::class)
            ->call('publish')
            ->assertHasErrors(['data.sections'])
            ->assertNotNotified('Home screen published');

        $this->assertSame(self::sections(), $this->tab->fresh()->sections);
        $this->assertSame('Published picks', $this->home()[0]['props']['title']['en']);
    }

    public function test_publish_rechecks_a_draft_against_a_changed_theme(): void
    {
        $this->retitle(Livewire::test(HomeScreen::class), 'Draft picks')->call('save');

        // The client's theme now leaves out promo banners.
        $theme = Theme::where('key', 'fashion')->firstOrFail()->replicate();
        $theme->fill(['key' => 'mini', 'allowed_sections' => [['type' => 'product_rail', 'max' => null]], 'default_order' => ['product_rail']])->save();
        $this->tenant->update(['theme_id' => $theme->id]);

        $this->expectException(InvalidSectionsException::class);
        app(HomeTabPublisher::class)->publish($this->tab->fresh(), $theme);
    }

    public function test_existing_tabs_start_with_no_draft_and_count_as_published(): void
    {
        $migration = require base_path('database/migrations/2026_12_01_100000_add_draft_to_home_tabs_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('home_tabs', 'draft_sections'));

        DB::table('home_tabs')->insert([
            'tenant_id' => $this->tenant->id, 'category_handle' => 'old', 'name' => 'Old', 'status' => 'active',
            'is_default' => false, 'layout_data' => '[]', 'created_at' => now(), 'updated_at' => '2026-01-02 03:04:05',
        ]);

        $migration->up();

        $old = HomeTab::where('category_handle', 'old')->firstOrFail();
        $this->assertNull($old->draft_sections);
        $this->assertFalse($old->hasDraft());
        $this->assertSame('2026-01-02 03:04:05', $old->published_at->format('Y-m-d H:i:s'));
        $this->assertTrue($this->tab->fresh()->isPublished());
    }

    // ---------- Client scoping ----------

    public function test_publish_discard_and_preview_only_touch_the_clients_own_tab(): void
    {
        $other = $this->makeTenant('Other', 'fashion');
        $otherTab = $this->publishedTab($other, self::sections('Other published'));
        $otherTab->update(['draft_sections' => self::sections('Other draft'), 'draft_updated_at' => now()]);
        $otherGeneration = $this->generation($other);

        $page = $this->retitle(Livewire::test(HomeScreen::class), 'Acme draft')
            ->call('save')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertDontSee(['Other draft', 'Other published'])
            ->call('previewTab', $otherTab->id)
            ->assertNotified('Couldn’t do that')
            ->assertSet('previewSectionsModal', []);

        $this->retitle($page, 'Acme second draft')->call('save')->call('discardDraft');

        $otherTab->refresh();
        $this->assertSame('Other draft', $otherTab->draft_sections[0]['props']['title']['en']);
        $this->assertSame(self::sections('Other published'), $otherTab->sections);
        $this->assertSame($otherGeneration, $this->generation($other));
        $this->assertSame('Other published', $this->home($other)[0]['props']['title']['en']);
        $this->assertSame('Acme draft', $this->home()[0]['props']['title']['en']);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(HomeScreen::class)->set('selectedTabId', $otherTab->id);
    }

    public function test_the_preview_uses_the_signed_in_clients_theme(): void
    {
        $grocer = $this->makeTenant('Grocer', 'grocery');
        $this->actingAs($this->makeClient($grocer));

        Livewire::test(HomeScreenPreview::class, ['sections' => self::sections()])
            ->assertSeeHtml('family=nunito-sans')
            ->assertDontSeeHtml('family=montserrat');
    }

    // ---------- Live preview ----------

    public function test_the_page_previews_the_draft(): void
    {
        $this->retitle(Livewire::test(HomeScreen::class), 'Draft picks')->call('save');

        Livewire::test(HomeScreen::class)
            ->assertSet('previewSections', fn (array $sections) => $sections[0]['props']['title']['en'] === 'Draft picks');

        $this->get('/admin/home-screen')
            ->assertOk()
            ->assertSee(['Save draft', 'Publish', 'Discard draft', 'Unpublished changes'])
            ->assertSee(['Preview of your draft', 'English', 'العربية', 'Draft picks'])
            ->assertSeeHtml('data-section-type="product_rail"');
    }

    public function test_the_preview_follows_edits_as_you_type(): void
    {
        $this->retitle(Livewire::test(HomeScreen::class), 'Typed title')
            ->assertDispatched(HomeScreenPreview::EVENT, fn (string $event, array $params) => $params['sections'][0]['props']['title']['en'] === 'Typed title');
    }

    public function test_the_preview_draws_every_section_type_in_english_and_arabic(): void
    {
        Carbon::setTestNow('2026-11-24 12:00:00');

        $preview = Livewire::test(HomeScreenPreview::class, ['sections' => self::everyType()]);

        foreach (['announcement_bar', 'hero', 'shop_by_category', 'shop_by_brand', 'product_rail', 'promo_banner', 'banner_pair'] as $type) {
            $preview->assertSeeHtml("data-section-type=\"{$type}\"");
        }

        $preview->assertSeeHtml('dir="ltr"')
            ->assertSeeHtml('family=montserrat')
            ->assertSeeHtml('--yc-app-primary: #252621')
            ->assertSeeHtml('--yc-app-radius-md: 4px')
            ->assertSeeHtml('--yc-app-ratio-hero: 4 / 5')
            ->assertSee(['Free delivery on orders over AED 200', 'The winter edit', 'Shop by category', 'Women', 'Our brands', 'New arrivals', 'See all', 'For her', 'Up to 50% off'])
            ->assertSeeHtml('https://cdn.example.com/yottocode/demo/hero-winter.jpg');

        $preview->call('setLocale', 'ar')
            ->assertSet('locale', 'ar')
            ->assertSeeHtml('dir="rtl"')
            ->assertSeeHtml('lang="ar"')
            ->assertSeeHtml('family=tajawal')
            ->assertSee(['توصيل مجاني للطلبات فوق 200 درهم', 'تشكيلة الشتاء', 'تسوق حسب الفئة', 'عرض الكل', 'لها', 'خصم حتى 50٪'])
            // No Arabic for this one: English, like the app.
            ->assertSee('Accessories');

        $preview->call('setLocale', 'fr')->assertSet('locale', 'en');
    }

    public function test_hidden_and_scheduled_sections_are_greyed_with_a_label(): void
    {
        Carbon::setTestNow('2026-11-24 12:00:00');

        $sections = self::everyType();
        $sections[1]['visible'] = false; // hero
        $sections[] = ['id' => 'sec_ended', 'type' => 'promo_banner', 'version' => 1, 'visible' => true,
            'schedule' => ['ends_at' => '2026-11-01T00:00:00Z'],
            'props' => ['image' => ['url' => 'https://cdn.example.com/old.jpg', 'ratio' => 'banner'], 'title' => ['en' => 'Old sale', 'ar' => null]]];

        Livewire::test(HomeScreenPreview::class, ['sections' => $sections])
            ->assertSee(['Hero banner · Hidden', 'Promo banner · Scheduled: shows from 27 Nov 2026', 'Promo banner · Schedule ended 1 Nov 2026', 'The winter edit', 'Old sale'])
            ->assertSeeHtml('yc-app-section-muted');
    }

    public function test_product_rows_show_store_products_or_placeholders(): void
    {
        $rail = self::sections()[0];

        Livewire::test(HomeScreenPreview::class, ['sections' => [$rail]])
            ->assertSee(['Linen Shirt', 'AED 149.00', 'Silk Scarf'])
            ->assertDontSee('Sample cards');

        // Picked products, in the client's order.
        $rail['props']['source'] = ['type' => 'manual', 'product_ids' => ['fake-product-2']];
        Livewire::test(HomeScreenPreview::class, ['sections' => [$rail]])
            ->assertSee('Silk Scarf')
            ->assertDontSee('Linen Shirt');

        // The store fails: placeholders, and no new store calls for a minute.
        Cache::flush();
        $calls = 0;
        app(CommerceManager::class)->extend('fake', function () use (&$calls) {
            $calls++;
            throw new UnavailableException('Store down');
        });

        Livewire::test(HomeScreenPreview::class, ['sections' => [$rail]])
            ->assertSee('Sample cards: your store’s products couldn’t be loaded for this row.')
            ->assertSeeHtml('yc-app-card-placeholder');
        Livewire::test(HomeScreenPreview::class, ['sections' => [$rail]])->assertSeeHtml('yc-app-card-placeholder');

        $this->assertSame(1, $calls);
    }

    // ---------- /v1/home country ----------

    public function test_an_unknown_country_on_v1_home_is_ignored(): void
    {
        $this->getJson('/api/v1/home?country=ZZ', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('sections.0.id', 'sec_rail');

        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'not-a-country'])->assertOk();

        // The catalog still refuses it.
        $this->getJson('/api/v1/catalog/products?country=ZZ', ['X-App-Key' => $this->tenant->app_key])->assertStatus(422);
    }
}
