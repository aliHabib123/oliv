<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Home\HomeStoreHealth;
use App\Services\Home\SectionValidator;
use App\Support\StoreTimeout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\ChoosesTemplate;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1 QA fixes: upload types and sizes, the store-down flag for home reads,
 * preview and tab size limits, and the theme switch note about images.
 */
class HomeScreenHardeningTest extends TestCase
{
    use ChoosesTemplate;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private HomeTab $tab;

    /** The store the fake platform hands out; replaced per test. */
    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            // Card 8.8: these tests edit the one Home screen.
            'home_layout_mode' => HomeLayoutMode::Single,
        ]);
        $this->seedConfig($this->tenant);

        $this->tab = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [
                ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                    'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
                ]],
            ],
            'sections_source' => HomeTab::SOURCE_V2,
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    // ---------- Upload types and sizes ----------

    private function upload(UploadedFile $file): void
    {
        Storage::fake('public');

        $page = Livewire::test(HomeScreen::class);
        $promo = array_key_first($page->get('data.sections'));

        $page->set("data.sections.{$promo}.data.props.image.url", [$file])
            ->call('save')
            ->assertHasErrors(["data.sections.{$promo}.data.props.image.url"]);

        $this->assertNull($this->tab->fresh()->draft_sections, 'nothing saved');
        $this->assertSame([], Storage::disk('public')->allFiles(), 'nothing stored on the public disk');
    }

    private static function svg(string $body = ''): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="1600" height="900" viewBox="0 0 1600 900"><rect width="1600" height="900"/>'.$body.'</svg>';
    }

    public function test_svg_images_are_rejected(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('banner.svg', self::svg()));
    }

    public function test_svg_with_script_is_rejected(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('banner.svg', self::svg('<script>alert(document.cookie)</script>')));
    }

    public function test_svg_renamed_to_png_is_rejected(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('banner.png', self::svg('<script>alert(1)</script>')));
    }

    public function test_heic_and_tiff_are_rejected(): void
    {
        // ISO-BMFF "ftypheic" header, and a little-endian TIFF header with one IFD entry.
        $this->upload(UploadedFile::fake()->createWithContent('photo.heic', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64)));
        $this->upload(UploadedFile::fake()->createWithContent('scan.tiff', "II*\x00\x08\x00\x00\x00\x01\x00\x00\x01\x03\x00\x01\x00\x00\x00\x40\x06\x00\x00".str_repeat("\x00", 64)));
    }

    public function test_images_larger_than_4000_px_are_rejected(): void
    {
        Storage::fake('public');

        $page = Livewire::test(HomeScreen::class);
        $promo = array_key_first($page->get('data.sections'));

        $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image('huge.jpg', 4096, 2304)])
            ->call('save')
            ->assertHasErrors(["data.sections.{$promo}.data.props.image.url"])
            ->assertSee('This image is too large (4096 × 2304). Use one at most 4000 × 4000.');
    }

    public function test_jpeg_png_and_webp_are_stored_in_the_clients_folder(): void
    {
        foreach (['banner.jpg', 'banner.png', 'banner.webp'] as $name) {
            Storage::fake('public');

            $page = Livewire::test(HomeScreen::class);
            $promo = array_key_first($page->get('data.sections'));

            $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image($name, 1088, 612)])
                ->call('save')
                ->assertHasNoErrors();

            $url = $this->tab->fresh()->draft_sections[0]['props']['image']['url'];
            $this->assertStringStartsWith("home-screen/{$this->tenant->id}/", $url, $name);
            Storage::disk('public')->assertExists("home-screen/{$this->tenant->id}/".basename($url));
        }
    }

    public function test_temporary_upload_previews_never_serve_svg(): void
    {
        $this->assertNotContains('svg', config('livewire.temporary_file_upload.preview_mimes'));
        $this->assertContains('webp', config('livewire.temporary_file_upload.preview_mimes'));
    }

    // ---------- Store down ----------

    /**
     * A store whose reads fail until $down is false; counts every call.
     */
    private function flakyStore(): FakeCommerceProvider
    {
        return new class extends FakeCommerceProvider
        {
            public bool $down = true;

            /** @var list<int> */
            public array $timeouts = [];

            public function categories(): array
            {
                $this->calls[] = 'categories';
                $this->timeouts[] = StoreTimeout::seconds(30);

                if ($this->down) {
                    throw new UnavailableException('Store unavailable.');
                }

                return [new Category('menu-women', 'Women', 'c-women', 'women')];
            }

            public function brands(?string $search = null, int $limit = 100): array
            {
                $this->calls[] = 'brands';

                if ($this->down) {
                    throw new UnavailableException('Store unavailable.');
                }

                return [new Brand('Maison Nour', 'Maison Nour')];
            }
        };
    }

    private function useAutoGrids(): void
    {
        $this->tab->update(['sections' => [
            ['id' => 'sec_cats', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [], 'source' => ['type' => 'menu']]],
            ['id' => 'sec_cats_2', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [], 'source' => ['type' => 'menu']]],
            ['id' => 'sec_brands', 'type' => 'shop_by_brand', 'version' => 1, 'visible' => true, 'props' => ['items' => [], 'source' => ['type' => 'brands']]],
        ]]);
    }

    private function homeTypes(): array
    {
        return array_column($this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('sections'), 'type');
    }

    public function test_a_failing_store_is_tried_once_then_left_alone_until_the_window_ends(): void
    {
        Log::spy();
        $this->store = $this->flakyStore();
        $this->useAutoGrids();

        // Three automatic grids: one store attempt, then the flag is up.
        $this->assertSame([], $this->homeTypes());
        $this->assertSame(['categories'], $this->store->calls);
        $this->assertSame([HomeStoreHealth::TIMEOUT_SECONDS], $this->store->timeouts, 'home reads use the short timeout');
        $this->assertTrue(HomeStoreHealth::isDown($this->tenant->id));

        // Within the window: no store calls from /v1/home, the editor's live counts or the preview.
        $this->homeTypes();
        Livewire::test(HomeScreen::class)->assertSee('Your store can’t be reached right now');
        Livewire::test(HomeScreenPreview::class, ['sections' => [
            ['id' => 'sec_rail', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['source' => ['type' => 'newest'], 'limit' => 4]],
        ]])->assertSeeHtml('yc-app-card-placeholder');
        $this->assertSame(['categories'], $this->store->calls);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => str_contains($message, 'client store unavailable'))
            ->once();

        // The store is back; after the window the grids fill again.
        $this->store->down = false;
        $this->travel(HomeStoreHealth::DOWN_SECONDS + 1)->seconds();

        $this->assertSame(['shop_by_category', 'shop_by_category', 'shop_by_brand'], $this->homeTypes());
        $this->assertFalse(HomeStoreHealth::isDown($this->tenant->id));
    }

    public function test_store_timeout_is_only_shortened_inside_home_reads(): void
    {
        $this->assertSame(30, StoreTimeout::seconds(30));
        $this->assertSame(8, HomeStoreHealth::read(fn () => StoreTimeout::seconds(30)));
        $this->assertSame(30, StoreTimeout::seconds(30));
    }

    // ---------- Limits ----------

    public function test_the_preview_keeps_known_section_types_only_and_at_most_50(): void
    {
        $rail = ['id' => 'sec_x', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['source' => ['type' => 'newest'], 'limit' => 1]];
        $sections = [['type' => 'evil_widget', 'props' => []], 'not an array', ...array_fill(0, 60, $rail)];

        $preview = Livewire::test(HomeScreenPreview::class, ['sections' => $sections]);
        $this->assertCount(50, $preview->get('sections'));
        $this->assertSame('product_rail', $preview->get('sections')[0]['type']);

        $preview->dispatch(HomeScreenPreview::EVENT, sections: [['type' => 'evil_widget'], $rail]);
        $this->assertCount(1, $preview->get('sections'));

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $preview->set('sections', []);
    }

    public function test_a_tab_over_256_kb_is_rejected(): void
    {
        // ~13 KB per section; the size check runs before the per-field checks.
        $long = str_repeat('Lorem ipsum dolor sit amet. ', 400);
        $promo = fn (int $i) => ['id' => "sec_{$i}", 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
            'image' => ['url' => 'https://cdn.example.com/'.str_repeat('a', 2000).'.jpg', 'ratio' => 'banner'],
            'text' => ['en' => $long],
        ]];

        $errors = app(SectionValidator::class)->validate(array_map($promo, range(1, 30)), Theme::where('key', 'fashion')->firstOrFail());

        $this->assertSame([['section' => -1, 'path' => [], 'message' => 'This tab is too large to save (over 256 KB). Remove some sections, slides or long text.']], $errors);
    }

    // ---------- Theme switch ----------

    public function test_the_theme_switch_confirmation_asks_to_upload_images_again(): void
    {
        $html = view('filament.components.theme-switch-confirm', ['hidden' => []])->render();

        // Clients see this too (card 3.22), so no theme names.
        $this->assertStringContainsString("Banners and tiles you uploaded are cropped to your current industry's shapes", $html);
        $this->assertStringContainsString('upload them again on the Home screen so they fit the new one', $html);
        $this->assertStringNotContainsString('Fashion', $html);
    }
}
