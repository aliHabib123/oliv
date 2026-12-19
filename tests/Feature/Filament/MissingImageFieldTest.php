<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Forms\Components\MissingUpload;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\PresetEditor;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\WelcomeScreens;
use App\Livewire\HomeScreenPreview;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use Filament\Forms\Components\BaseFileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.19: an upload field whose stored file is gone loads empty with a note, instead of
 * FilePond loading it forever; the preview draws a plain placeholder.
 */
class MissingImageFieldTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Storage::fake('public');

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            // Card 8.8: these tests edit the one Home screen.
            'home_layout_mode' => HomeLayoutMode::Single,
            'languages' => [['code' => 'en', 'name' => 'English']],
            'default_language' => 'en',
        ]);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        Storage::disk('public')->put("home-screen/{$this->tenant->id}/hero.jpg", 'jpg');

        $this->actingAs($this->makeClient($this->tenant));
    }

    private function tab(): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections_source' => HomeTab::SOURCE_V2,
            'sections' => [
                ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
                    'slides' => [['image' => ['url' => "home-screen/{$this->tenant->id}/hero.jpg", 'ratio' => 'hero'], 'title' => ['en' => 'New in']]],
                ]],
                ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                    'image' => ['url' => "https://old-tunnel.sharedwithexpose.com/storage/home-screen/{$this->tenant->id}/gone.jpg", 'ratio' => 'banner'],
                    'title' => ['en' => 'Sale'],
                ]],
            ],
        ]);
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

    private function upload(Testable $page, string $statePath): BaseFileUpload
    {
        return collect($page->instance()->form->getFlatFields(withHidden: true))
            ->first(fn ($field) => $field instanceof BaseFileUpload && $field->getStatePath() === $statePath);
    }

    public function test_a_home_image_whose_file_is_missing_loads_empty_with_a_note(): void
    {
        $this->tab();

        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');
        $hero = $this->key($page, 'sec_hero');
        $slide = array_key_first($page->get("data.sections.{$hero}.data.props.slides"));

        $this->assertSame([], $page->get("data.sections.{$promo}.data.props.image.url"));
        $this->assertSame(["home-screen/{$this->tenant->id}/hero.jpg"], array_values($page->get("data.sections.{$hero}.data.props.slides.{$slide}.image.url")));
        $page->assertSee(MissingUpload::NOTE);
        $this->assertSame(1, substr_count($page->html(), MissingUpload::NOTE));
        $this->assertStringNotContainsString(MissingUpload::MARK, json_encode($page->get('data')), 'The note is kept outside the form data.');

        // A file that is there loads in FilePond (with its ✕) from the portal's own host.
        $files = $this->upload($page, "data.sections.{$hero}.data.props.slides.{$slide}.image.url")->getUploadedFiles();
        $this->assertSame("/storage/home-screen/{$this->tenant->id}/hero.jpg", reset($files)['url']);

        // The required image shows the normal required error on save, and the note stays.
        $page->call('save')->assertHasErrors(["data.sections.{$promo}.data.props.image.url" => 'required']);
        $page->assertSee(MissingUpload::NOTE);

        // Uploading it again clears the note and saves a path.
        $page->set("data.sections.{$promo}.data.props.image.url", [UploadedFile::fake()->image('promo.jpg', 1088, 612)])
            ->assertDontSee(MissingUpload::NOTE)
            ->call('save')
            ->assertHasNoErrors();

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->sole();
        $image = collect($tab->draft_sections)->firstWhere('id', 'sec_promo')['props']['image'];
        $this->assertStringStartsWith("home-screen/{$this->tenant->id}/", $image['url']);
        Storage::disk('public')->assertExists($image['url']);
        $this->assertStringNotContainsString(MissingUpload::MARK, $tab->getRawOriginal('draft_sections'));
    }

    public function test_an_old_full_address_of_a_file_that_exists_is_saved_as_a_path(): void
    {
        $this->tab()->forceFill(['sections' => [
            ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => "https://store-portal.test/storage/home-screen/{$this->tenant->id}/hero.jpg", 'ratio' => 'banner'],
            ]],
        ]])->save();

        Livewire::test(HomeScreen::class)->assertDontSee(MissingUpload::NOTE)->call('save')->assertHasNoErrors();

        $image = HomeTab::where('tenant_id', $this->tenant->id)->sole()->draft_sections[0]['props']['image'];
        $this->assertSame(['url' => "home-screen/{$this->tenant->id}/hero.jpg", 'ratio' => 'banner'], $image);
    }

    public function test_the_preview_draws_a_placeholder_for_a_missing_file(): void
    {
        Livewire::test(HomeScreenPreview::class, ['sections' => $this->tab()->sections])
            ->assertDontSeeHtml('src="https://old-tunnel.sharedwithexpose.com')
            ->assertSeeHtml('src="/storage/home-screen/'.$this->tenant->id.'/hero.jpg"');
    }

    public function test_a_welcome_image_whose_file_is_missing_loads_empty_with_a_note(): void
    {
        $this->tenant->forceFill(['welcome_screens' => ['version' => 1, 'enabled' => true, 'preset' => 'single_hero', 'screens' => [[
            'image' => ['url' => "welcome-screens/{$this->tenant->id}/gone.jpg", 'ratio' => 'welcome'],
            'title' => ['en' => 'Welcome'],
            'text' => ['en' => 'Hello'],
            'button_label' => ['en' => 'Start'],
        ]]]])->save();

        $page = Livewire::test(WelcomeScreens::class);

        $this->assertSame([], $page->get('data.screens.0.image.url'));
        $page->assertSee(MissingUpload::NOTE)
            ->call('save')
            ->assertHasErrors(['data.screens.0.image.url' => 'required'])
            ->assertSee(MissingUpload::NOTE)
            ->set('data.screens.0.image.url', [UploadedFile::fake()->image('hello.jpg', 900, 1200)])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertStringNotContainsString(MissingUpload::MARK, $this->tenant->fresh()->getRawOriginal('welcome_screens_draft'));
    }

    public function test_preset_images_whose_file_is_missing_are_never_saved_with_a_mark(): void
    {
        $this->actingAs($this->makeStaff());
        $preset = Preset::create(['name' => 'Spring', 'theme_id' => $this->tenant->theme_id, 'is_active' => true, 'layout_json' => json_encode([
            ['type' => 'mini_banner', 'data' => ['image_url' => 'home-layout/gone.jpg', 'url' => 'https://shop.example.com']],
            ['type' => 'category_grid', 'data' => ['title' => 'Shop', 'categories' => [
                ['title' => 'Women', 'image_url' => 'home-layout/gone-too.jpg', 'category_id' => 'gid://shopify/Collection/1'],
            ]]],
        ])]);

        $page = Livewire::test(PresetEditor::class, ['preset' => $preset->id]);

        $this->assertSame(2, substr_count($page->html(), MissingUpload::NOTE));
        $this->assertStringNotContainsString(MissingUpload::MARK, json_encode($page->get('data')));

        $page->call('save')->assertHasNoErrors()->assertSee(MissingUpload::NOTE);

        $this->assertStringNotContainsString(MissingUpload::MARK, $preset->fresh()->layout_json);
        $blocks = $preset->fresh()->blocks();
        $this->assertEmpty($blocks[0]['data']['image_url']);
        $this->assertEmpty(array_values($blocks[1]['data']['categories'])[0]['image_url']);
    }

    public function test_a_missing_branding_logo_loads_empty_with_a_note(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme', 'logo' => 'app-settings/gone.png']]]);

        $page = Livewire::test(Branding::class);

        $this->assertSame([], $page->get('data.basic.logo'));
        $page->assertSee(MissingUpload::NOTE)->call('save')->assertHasNoErrors();
        $this->assertStringNotContainsString(MissingUpload::MARK, AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->getRawOriginal('config'));

        Storage::disk('public')->put('app-settings/logo.png', 'png');
        AppConfiguration::where('tenant_id', $this->tenant->id)->update(['config' => json_encode(['basic' => ['app_name' => 'Acme', 'logo' => 'app-settings/logo.png']])]);

        $page = Livewire::test(Branding::class);
        $this->assertSame(['app-settings/logo.png'], array_values($page->get('data.basic.logo')));
        $page->assertDontSee(MissingUpload::NOTE);
    }
}
