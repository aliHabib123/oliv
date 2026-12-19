<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Notifications;
use App\Filament\Pages\SendNotification;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\WelcomeScreens;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Livewire\HomeScreenPreview;
use App\Livewire\LandingPagePreview;
use App\Models\DeviceToken;
use App\Models\HomeTab;
use App\Models\InAppMessage;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\EditingLanguage;
use App\Services\Home\HomePreview;
use App\Services\Push\PushAudience;
use App\Services\Welcome\WelcomePublisher;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\FakesFirebase;
use Tests\Support\JsonSchemaValidator;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 9.4: editing in several languages. The "Editing:" switch on every editor shows one language's
 * inputs (the others kept, hidden, and saved as they were), remembered per user and followed by the
 * phone; "N missing" per language, dots on rows, "Copy from <default>"; pictures per language
 * (image_by_language) saved, served with full addresses and falling back to the picture; push text per
 * language.
 */
class EditingInLanguagesTest extends TestCase
{
    use FakesFirebase;
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private Tenant $tenant;

    private HomeTab $home;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeFirebase();
        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => []]]])]);
        $this->setUpPortal();
        Storage::fake('public');

        $this->tenant = $this->landingClient('Acme', [
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            'home_layout_mode' => HomeLayoutMode::Single,
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية'], ['code' => 'fr', 'name' => 'Français']],
            'default_language' => 'en',
            'timezone' => 'Asia/Dubai',
        ]);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        $this->picture("home-screen/{$this->tenant->id}/promo.jpg");
        $this->picture("home-screen/{$this->tenant->id}/promo-ar.jpg");

        $this->home = HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => $this->sections(),
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => now(),
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    /**
     * Missing in Arabic: the promo's title and text (2). Missing in French: the hero title and the promo's
     * title and text (3).
     *
     * @return list<array<string, mixed>>
     */
    private function sections(): array
    {
        return [
            ['id' => 'sec_bar', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true, 'props' => [
                'messages' => [['text' => ['en' => 'Free delivery', 'ar' => 'توصيل مجاني', 'fr' => 'Livraison offerte']]],
            ]],
            ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => [
                'slides' => [[
                    'image' => ['url' => 'https://cdn.example.com/hero.jpg', 'ratio' => 'hero'],
                    'title' => ['en' => 'New in', 'ar' => 'وصل حديثاً'],
                ]],
            ]],
            ['id' => 'sec_promo', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
                'image' => ['url' => "home-screen/{$this->tenant->id}/promo.jpg", 'ratio' => 'banner'],
                'title' => ['en' => 'Sale'],
                'text' => ['en' => 'Up to 50% off'],
            ]],
        ];
    }

    private function picture(string $path, int $width = 1080, int $height = 608): string
    {
        Storage::disk('public')->put($path, UploadedFile::fake()->image(basename($path), $width, $height)->getContent());

        return $path;
    }

    private function key(Testable $page, string $sectionId): string
    {
        foreach ($page->get('data.sections') as $key => $item) {
            if (($item['data']['id'] ?? null) === $sectionId) {
                return $key;
            }
        }

        $this->fail("No section {$sectionId}");
    }

    /**
     * The language wrappers on a page: code => [shown, hidden].
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private static function languageWrappers(string $html): array
    {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $wrappers = [];

        foreach ((new DOMXPath($dom))->query('//*[@data-yc-lang]') as $node) {
            $code = $node->getAttribute('data-yc-lang');
            $hidden = str_contains(' '.$node->getAttribute('class').' ', ' yc-lang-off ');
            $wrappers[$code] ??= [0, 0];
            $wrappers[$code][$hidden ? 1 : 0]++;
        }

        return $wrappers;
    }

    /** The Home as the editor saved it: its draft, or what is published when the save changed nothing. */
    private function draftSections(): array
    {
        $this->home->refresh();

        return $this->home->draft_sections ?? $this->home->sections;
    }

    private function section(array $sections, string $id): array
    {
        return collect($sections)->firstWhere('id', $id);
    }

    // ---------- The switch ----------

    /** Welcome screens with a layout picked (before that the page shows only the layout choice). */
    private function welcomeDraft(array $screen = []): void
    {
        $text = fn (string $en): array => ['en' => $en];

        app(WelcomePublisher::class)->saveDraft($this->tenant, ['version' => 1, 'enabled' => true, 'preset' => 'single_hero', 'screens' => [$screen + [
            'image' => ['url' => $this->picture("welcome-screens/{$this->tenant->id}/slide.jpg", 900, 1200), 'ratio' => 'welcome'],
            'title' => $text('Welcome'), 'text' => $text('Shop the season'), 'button_label' => $text('Start'),
        ]]]);
    }

    public function test_every_editor_has_the_switch_with_the_allowed_languages_default_first_and_marked(): void
    {
        $this->welcomeDraft();

        foreach (['/admin/home-screen', '/admin/welcome-screens', '/admin/notifications', '/admin/send-notification', '/admin/store-details'] as $url) {
            $this->get($url)->assertOk()
                ->assertSeeInOrder(['Editing:', 'English', 'Default', 'العربية', 'Français'])
                ->assertSee('data-editing-language="en"', false);
        }

        $page = $this->publishedFixture($this->tenant, 'landing_page.back-to-school');
        $this->get(EditLandingPage::getUrl(['record' => $page]))->assertOk()->assertSeeInOrder(['Editing:', 'English', 'Default']);

        // Staff edit no client's content here: they are sent to Clients, as before.
        $this->actingAs($this->makeStaff());
        $this->get('/admin/home-screen')->assertRedirect();
    }

    public function test_the_form_shows_only_the_language_being_edited_and_arabic_reads_right_to_left(): void
    {
        $html = $this->get('/admin/home-screen')->assertOk()->getContent();
        $wrappers = self::languageWrappers($html);

        $this->assertGreaterThan(0, $wrappers['en'][0]);
        $this->assertSame(0, $wrappers['en'][1], 'English inputs show');
        $this->assertSame(0, $wrappers['ar'][0], 'Arabic inputs are hidden');
        $this->assertSame(0, $wrappers['fr'][0], 'French inputs are hidden');
        $this->assertGreaterThan(0, $wrappers['ar'][1]);

        session([EditingLanguage::SESSION_KEY => 'ar']);
        $html = $this->get('/admin/home-screen')->getContent();
        $wrappers = self::languageWrappers($html);
        $this->assertSame([0, 0], [$wrappers['en'][0], $wrappers['ar'][1]], 'Only Arabic shows');

        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $arabic = (new DOMXPath($dom))->query('//input[@lang="ar"] | //textarea[@lang="ar"]');
        $this->assertGreaterThan(0, $arabic->length);
        foreach ($arabic as $input) {
            $this->assertSame('rtl', $input->getAttribute('dir'));
        }

        // The hidden inputs' CSS: hidden unless they show an error.
        $css = file_get_contents(resource_path('css/filament/admin/theme.css'));
        $this->assertStringContainsString('.yc-lang-off:not(:has(.fi-fo-field-wrp-error-message)),', $css);
        $this->assertStringContainsString('.fi-grid-col:has(> .yc-lang-off):not(:has(.fi-fo-field-wrp-error-message))', $css, 'No :has() inside :has() (that drops the whole rule)');
    }

    public function test_the_choice_is_remembered_across_editors_and_only_allowed_languages_count(): void
    {
        $this->welcomeDraft();

        Livewire::test(HomeScreen::class)
            ->call('setEditingLanguage', 'fr')
            ->assertDispatched(EditingLanguage::EVENT, language: 'fr');

        $this->assertSame('fr', session(EditingLanguage::SESSION_KEY));
        $this->get('/admin/welcome-screens')->assertSee('data-editing-language="fr"', false);
        $this->get('/admin/notifications')->assertSee('data-editing-language="fr"', false);

        // A language the client doesn't allow is the default one.
        Livewire::test(HomeScreen::class)->call('setEditingLanguage', 'de');
        $this->assertSame('en', EditingLanguage::current($this->tenant));

        // Turned off later: back to the default.
        session([EditingLanguage::SESSION_KEY => 'fr']);
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']]])->save();
        $this->assertSame('en', EditingLanguage::current($this->tenant->refresh()));
    }

    public function test_a_one_language_client_has_no_switch_and_sees_its_inputs(): void
    {
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English']]])->save();

        $html = $this->get('/admin/home-screen')->assertOk()->assertDontSee('Editing:')->getContent();
        $this->assertSame([], self::languageWrappers($html));
    }

    public function test_saving_while_editing_one_language_keeps_every_language_as_it_was(): void
    {
        $page = Livewire::test(HomeScreen::class)->call('setEditingLanguage', 'fr');
        $hero = $this->key($page, 'sec_hero');
        $slide = array_key_first($page->get("data.sections.{$hero}.data.props.slides"));

        $page->set("data.sections.{$hero}.data.props.slides.{$slide}.title.fr", 'Nouveautés')
            ->call('save')
            ->assertHasNoErrors();

        $sections = $this->draftSections();
        $this->assertSame(['en' => 'New in', 'ar' => 'وصل حديثاً', 'fr' => 'Nouveautés'], $this->section($sections, 'sec_hero')['props']['slides'][0]['title']);
        $this->assertSame(['en' => 'Free delivery', 'ar' => 'توصيل مجاني', 'fr' => 'Livraison offerte'], $this->section($sections, 'sec_bar')['props']['messages'][0]['text']);
        $this->assertSame(['en' => 'Sale'], $this->section($sections, 'sec_promo')['props']['title']);
    }

    public function test_the_default_language_stays_required_while_editing_another(): void
    {
        $page = Livewire::test(HomeScreen::class)->call('setEditingLanguage', 'fr');
        $bar = $this->key($page, 'sec_bar');
        $message = array_key_first($page->get("data.sections.{$bar}.data.props.messages"));

        $page->set("data.sections.{$bar}.data.props.messages.{$message}.text.en", '')
            ->call('save')
            ->assertHasErrors(["data.sections.{$bar}.data.props.messages.{$message}.text.en"]);
    }

    // ---------- Missing translations ----------

    public function test_each_language_shows_how_many_texts_are_missing(): void
    {
        $page = Livewire::test(HomeScreen::class);
        $this->assertSame(['en' => 0, 'ar' => 2, 'fr' => 3], $page->instance()->missingTranslations());

        $html = $this->get('/admin/home-screen')->getContent();
        $this->assertStringContainsString('data-missing="2">2 missing', $html);
        $this->assertStringContainsString('data-missing="3">3 missing', $html);

        // Filling one in the form counts at once.
        $promo = $this->key($page, 'sec_promo');
        $page->set("data.sections.{$promo}.data.props.title.fr", 'Soldes');
        $this->assertSame(['en' => 0, 'ar' => 2, 'fr' => 2], $page->instance()->missingTranslations());
    }

    public function test_rows_with_missing_text_show_a_dot_in_the_language_being_edited(): void
    {
        $this->assertStringNotContainsString('yc-missing-dot', $this->get('/admin/home-screen')->getContent(), 'No dots while editing the default language');

        session([EditingLanguage::SESSION_KEY => 'fr']);
        $html = $this->get('/admin/home-screen')->getContent();

        // The hero and promo rows, and the hero's slide; not the announcement bar (written in French).
        $this->assertSame(3, substr_count($html, 'class="yc-missing-dot" data-missing-in="fr"'));
        $this->assertMatchesRegularExpression('/data-section-row="hero".*?<\/span><\/span> <span class="yc-missing-dot"/s', $html);
        $this->assertDoesNotMatchRegularExpression('/data-section-row="announcement_bar"[^<]*(<span[^>]*>[^<]*<\/span>)*<\/span> <span class="yc-missing-dot"/', $html);

        session([EditingLanguage::SESSION_KEY => 'ar']);
        $this->assertSame(1, substr_count($this->get('/admin/home-screen')->getContent(), 'data-missing-in="ar"'), 'Only the promo misses Arabic');
    }

    public function test_copy_from_the_default_language_fills_only_empty_texts_and_saves_nothing(): void
    {
        $page = Livewire::test(HomeScreen::class)->call('setEditingLanguage', 'ar');
        $html = $page->html();
        $this->assertStringContainsString('Copy from English', $html);

        $page->call('copyFromDefaultLanguage')->assertNotified('2 texts copied from English');

        $hero = $this->key($page, 'sec_hero');
        $promo = $this->key($page, 'sec_promo');
        $slide = array_key_first($page->get("data.sections.{$hero}.data.props.slides"));

        $this->assertSame('Sale', $page->get("data.sections.{$promo}.data.props.title.ar"));
        $this->assertSame('Up to 50% off', $page->get("data.sections.{$promo}.data.props.text.ar"));
        $this->assertSame('وصل حديثاً', $page->get("data.sections.{$hero}.data.props.slides.{$slide}.title.ar"), 'Arabic already written is kept');
        $this->assertNull($page->get("data.sections.{$hero}.data.props.slides.{$slide}.title.fr"), 'Other languages untouched');
        $this->assertSame(0, $page->instance()->missingTranslations()['ar']);
        $this->assertStringNotContainsString('Copy from English', $page->html());

        // Nothing saved: leaving without saving undoes it.
        $this->assertNull($this->home->refresh()->draft_sections);
        $this->assertSame(['en' => 'Sale'], $this->section($this->home->sections, 'sec_promo')['props']['title']);

        // Saving keeps the copies.
        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['en' => 'Sale', 'ar' => 'Sale'], $this->section($this->draftSections(), 'sec_promo')['props']['title']);
    }

    public function test_missing_counts_and_copy_work_on_any_text_shape(): void
    {
        $state = ['a' => ['title' => ['en' => 'Hi', 'fr' => ''], 'link' => ['type' => 'url', 'value' => 'https://x.test']], 'b' => [['text' => ['en' => 'Yo', 'fr' => 'Salut']]], 'pictures' => ['image_by_language' => ['fr' => ['url' => 'x.jpg', 'ratio' => 'banner']]], 'id' => ['id' => 'sec_1']];

        $this->assertSame(1, LocalizedText::untranslated($state, 'en', 'fr'));
        $this->assertSame(0, LocalizedText::untranslated($state, 'en', 'en'));

        $filled = 0;
        $copied = LocalizedText::fillUntranslated($state, 'en', 'fr', $filled);
        $this->assertSame([1, 'Hi', 'Salut'], [$filled, $copied['a']['title']['fr'], $copied['b'][0]['text']['fr']]);
        $this->assertSame($state['pictures'], $copied['pictures'], 'Pictures are not text');
    }

    // ---------- The phone follows the switch ----------

    public function test_the_phone_previews_follow_the_switch(): void
    {
        session([EditingLanguage::SESSION_KEY => 'ar']);

        Livewire::test(HomeScreenPreview::class, ['sections' => []])
            ->assertSet('locale', 'ar')
            ->assertDontSeeHtml('aria-label="Preview language"')
            ->assertSeeHtml('data-preview-language="ar"')
            ->dispatch(EditingLanguage::EVENT, language: 'fr')
            ->assertSet('locale', 'fr');

        Livewire::test(LandingPagePreview::class)
            ->assertSet('locale', 'ar')
            ->dispatch(EditingLanguage::EVENT, language: 'en')
            ->assertSet('locale', 'en');

        // The in-app and push phones are drawn by their pages, in the language being edited.
        Livewire::test(Notifications::class)
            ->fillForm(['title' => ['en' => 'Winter sale', 'ar' => 'تخفيضات الشتاء']])
            ->assertSee('تخفيضات الشتاء')
            ->call('setEditingLanguage', 'en')
            ->assertSee('Winter sale');

        Livewire::test(SendNotification::class)
            ->call('setEditingLanguage', 'fr')
            ->fillForm(['title' => ['en' => 'Sale', 'fr' => 'Soldes'], 'message' => ['en' => 'Today']])
            ->assertSeeHtml('Soldes');
    }

    // ---------- Pictures per language ----------

    public function test_a_home_picture_per_language_is_saved_served_and_falls_back(): void
    {
        $page = Livewire::test(HomeScreen::class)->call('setEditingLanguage', 'ar');
        $promo = $this->key($page, 'sec_promo');
        $props = "data.sections.{$promo}.data.props";

        $page->assertSee('Use a different picture for العربية')
            ->set("{$props}.picture_for_ar", true)
            ->set("{$props}.image_by_language.ar.url", ['ar' => "home-screen/{$this->tenant->id}/promo-ar.jpg"])
            ->call('publish')
            ->assertHasNoErrors();

        $stored = $this->section($this->home->refresh()->sections, 'sec_promo')['props'];
        $this->assertSame(['ar' => ['url' => "home-screen/{$this->tenant->id}/promo-ar.jpg", 'ratio' => 'banner']], $stored['image_by_language']);
        $this->assertArrayNotHasKey('picture_for_ar', $stored, 'The switch is not saved');

        // Served with full addresses, next to the picture; nothing for sections without one.
        $response = $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $served = collect($response->json('sections'))->keyBy('id');
        $this->assertSame(StoredImage::url("home-screen/{$this->tenant->id}/promo-ar.jpg"), $served['sec_promo']['props']['image_by_language']['ar']['url']);
        $this->assertSame('banner', $served['sec_promo']['props']['image_by_language']['ar']['ratio']);
        $this->assertArrayNotHasKey('image_by_language', $served['sec_hero']['props']['slides'][0]);
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), self::BASE_URI.'home/v2/home.schema.json'));

        // The phone: Arabic draws its own picture, French falls back to the picture.
        $preview = app(HomePreview::class);
        $promoOn = fn (string $locale): ?string => collect($preview->build($this->tenant, $this->home->sections, $locale)['sections'])->firstWhere('id', 'sec_promo')['data']['image'];
        $this->assertStringEndsWith('promo-ar.jpg', $promoOn('ar'));
        $this->assertStringEndsWith('promo.jpg', $promoOn('fr'));

        // The editor opens with the switch on; turning it off removes the picture.
        $page = Livewire::test(HomeScreen::class);
        $promo = $this->key($page, 'sec_promo');
        $page->assertSet("data.sections.{$promo}.data.props.picture_for_ar", true)
            ->set("data.sections.{$promo}.data.props.picture_for_ar", false)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertArrayNotHasKey('image_by_language', $this->section($this->draftSections(), 'sec_promo')['props']);
    }

    public function test_a_picture_in_a_language_turned_off_is_kept(): void
    {
        $sections = $this->sections();
        $sections[2]['props']['image_by_language'] = ['fr' => ['url' => "home-screen/{$this->tenant->id}/promo-ar.jpg", 'ratio' => 'banner']];
        $this->home->update(['sections' => $sections]);
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']]])->save();

        Livewire::test(HomeScreen::class)->call('save')->assertHasNoErrors();

        $this->assertSame(['fr' => ['url' => "home-screen/{$this->tenant->id}/promo-ar.jpg", 'ratio' => 'banner']], $this->section($this->draftSections(), 'sec_promo')['props']['image_by_language']);
    }

    public function test_welcome_pictures_per_language_round_trip_and_are_served(): void
    {
        $arabic = $this->picture("welcome-screens/{$this->tenant->id}/slide-ar.jpg", 900, 1200);
        $this->welcomeDraft(['image_by_language' => ['ar' => ['url' => $arabic, 'ratio' => 'welcome']]]);

        Livewire::test(WelcomeScreens::class)
            ->assertSet('data.screens.0.picture_for_ar', true)
            ->call('publish')
            ->assertHasNoErrors();

        $response = $this->getJson('/api/v1/welcome', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertSame(StoredImage::url($arabic), $response->json('screens.0.image_by_language.ar.url'));
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), self::BASE_URI.'welcome/v1/welcome.schema.json'));
    }

    public function test_a_landing_banner_picture_per_language_round_trips_and_is_served(): void
    {
        $banner = $this->picture("landing-pages/{$this->tenant->id}/banner.jpg");
        $arabic = $this->picture("landing-pages/{$this->tenant->id}/banner-ar.jpg");
        $fixture = self::landingFixture('landing_page.back-to-school');
        $content = self::contentOf($fixture);
        $content['banner']['image'] = ['url' => $banner, 'ratio' => 'banner'];
        $content['banner']['image_by_language'] = ['ar' => ['url' => $arabic, 'ratio' => 'banner']];
        // Open now (the fixture's dates are past).
        $content['starts_at'] = null;
        $content['ends_at'] = null;
        $page = $this->publishedPage($this->tenant, 'back-to-school', $content);

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->assertSet('data.banner.picture_for_ar', true)
            ->call('publish')
            ->assertHasNoErrors();

        $response = $this->getJson('/api/v1/landing-pages/back-to-school', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertSame(StoredImage::url($arabic), $response->json('banner.image_by_language.ar.url'));
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), self::BASE_URI.'landing-pages/v1/landing_page.schema.json'));
    }

    public function test_an_in_app_picture_per_language_is_saved_served_and_dropped_with_a_type_change(): void
    {
        $picture = $this->picture(InAppMessage::IMAGE_DIRECTORY."/{$this->tenant->id}/popup.jpg", 400, 300);
        $arabic = $this->picture(InAppMessage::IMAGE_DIRECTORY."/{$this->tenant->id}/popup-ar.jpg", 400, 300);

        Livewire::test(Notifications::class)
            ->call('setEditingLanguage', 'ar')
            ->fillForm(['title' => ['en' => 'Winter sale']])
            ->set('data.image.url', ['x' => $picture])
            ->set('data.picture_for_ar', true)
            ->set('data.image_by_language.ar.url', ['y' => $arabic])
            ->call('save')
            ->assertHasNoErrors();

        $message = InAppMessage::sole();
        $this->assertSame(['ar' => ['url' => $arabic, 'ratio' => 'landscape']], $message->image_by_language);

        $feed = $this->getJson('/api/v1/in-app-messages', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertSame(StoredImage::url($arabic), $feed->json('messages.0.image_by_language.ar.url'));
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($feed->getContent()), self::BASE_URI.'in-app-messages/v1/in_app_messages.schema.json'));

        // A message without one has no image_by_language (the app shows the picture).
        $message->update(['image_by_language' => null]);
        $this->assertArrayNotHasKey('image_by_language', $this->getJson('/api/v1/in-app-messages', ['X-App-Key' => $this->tenant->app_key])->json('messages.0'));

        // Another type has another shape: its pictures per language go too.
        $message->update(['image_by_language' => ['ar' => ['url' => $arabic, 'ratio' => 'landscape']]]);
        Livewire::withQueryParams(['message' => $message->id])->test(Notifications::class)
            ->call('chooseType', InAppMessage::TYPE_FULL_SCREEN)
            ->assertSet('data.image_by_language', null)
            ->assertSet('data.picture_for_ar', false);
    }

    // ---------- Push ----------

    public function test_a_push_goes_out_in_each_phones_language_with_the_default_as_fallback(): void
    {
        $this->withFirebase($this->tenant);
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-en', platform: 'ios', language: 'en');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-fr', platform: 'ios', language: 'fr-CA');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-none', platform: 'android');

        Livewire::test(SendNotification::class)
            ->fillForm(['title' => ['en' => 'Sale', 'fr' => 'Soldes'], 'message' => ['en' => 'Up to 50% off']])
            ->call('send')
            ->assertHasNoFormErrors();

        $sent = collect($this->fcmSent)->mapWithKeys(fn (array $call): array => [$call['token'] => $call['message']['notification']]);
        $this->assertSame(['title' => 'Soldes', 'body' => 'Up to 50% off'], $sent['phone-fr']);
        $this->assertSame(['title' => 'Sale', 'body' => 'Up to 50% off'], $sent['phone-en']);
        $this->assertSame(['title' => 'Sale', 'body' => 'Up to 50% off'], $sent['phone-none']);

        $send = PushSend::sole();
        $this->assertSame(['Sale', 'Up to 50% off', ['fr' => ['title' => 'Soldes']]], [$send->title, $send->message, $send->translations]);
        $this->assertSame(PushSend::STATUS_SENT, $send->status);
    }

    public function test_a_push_to_one_language_is_written_in_that_language_only(): void
    {
        $this->withFirebase($this->tenant);
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-fr', platform: 'ios', language: 'fr');

        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::LANGUAGE, 'language' => 'fr'])
            ->assertSet('data.language', 'fr')
            ->fillForm(['title' => ['fr' => 'Soldes'], 'message' => ['fr' => 'Aujourd’hui']])
            ->call('send')
            ->assertHasNoFormErrors();

        $this->assertSame(['title' => 'Soldes', 'body' => 'Aujourd’hui'], $this->fcmSent[0]['message']['notification']);
        $this->assertSame(['Soldes', null], [PushSend::sole()->title, PushSend::sole()->translations]);
        $this->assertSame('fr', EditingLanguage::current($this->tenant), 'Picking the language shows its inputs');
    }

    // ---------- Store details ----------

    public function test_store_details_edits_the_delivery_line_one_language_at_a_time(): void
    {
        Livewire::test(StoreDetails::class)
            ->assertSee('Editing:')
            ->call('setEditingLanguage', 'fr')
            ->set('data.store.delivery_eta_text.en', 'In 60 minutes')
            ->set('data.store.delivery_eta_text.fr', 'En 60 minutes')
            ->call('save')
            ->assertHasNoErrors();
    }

    // ---------- Contract ----------

    public function test_the_contract_takes_pictures_per_language_and_refuses_broken_ones(): void
    {
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $schema = self::BASE_URI.'sections/v1/promo_banner.schema.json';
        $section = fn (mixed $pictures): object => json_decode(json_encode(['id' => 'sec_1', 'type' => 'promo_banner', 'version' => 1, 'visible' => true, 'props' => [
            'image' => ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'banner'],
            ...($pictures === null ? [] : ['image_by_language' => $pictures]),
        ]]));

        $this->assertSame([], $validator->validate($section(null), $schema), 'Without: as before');
        $this->assertSame([], $validator->validate($section(['ar' => ['url' => 'https://cdn.example.com/a-ar.jpg', 'ratio' => 'banner']]), $schema));
        $this->assertNotSame([], $validator->validate($section(new \stdClass), $schema), 'Never empty');
        $this->assertNotSame([], $validator->validate($section(['Arabic' => ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'banner']]), $schema), 'Keys are language codes');
        $this->assertNotSame([], $validator->validate($section(['ar' => ['url' => 'a.jpg', 'ratio' => 'banner']]), $schema), 'Full addresses');
    }

    // ---------- QA follow-up ----------

    public function test_a_phone_in_a_regional_language_the_client_offers_gets_the_push_once(): void
    {
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'fr', 'name' => 'Français'], ['code' => 'fr-CA', 'name' => 'Français (Canada)']]])->save();
        $this->withFirebase($this->tenant);
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-fr', platform: 'ios', language: 'fr');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-ca', platform: 'ios', language: 'fr-CA');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-be', platform: 'ios', language: 'fr-BE');

        Livewire::test(SendNotification::class)
            ->fillForm(['title' => ['en' => 'Sale', 'fr' => 'Soldes', 'fr-CA' => 'Aubaines'], 'message' => ['en' => 'Today']])
            ->call('send')
            ->assertHasNoFormErrors();

        $sent = collect($this->fcmSent)->groupBy('token')->map(fn ($calls) => $calls->pluck('message.notification.title')->all())->all();
        $this->assertSame(['phone-be' => ['Soldes'], 'phone-ca' => ['Aubaines'], 'phone-fr' => ['Soldes']], collect($sent)->sortKeys()->all(), 'Each phone once, the exact language first');

        // The By language counts agree.
        $audience = app(PushAudience::class);
        $this->assertSame(2, $audience->count($this->tenant, PushAudience::LANGUAGE, ['language' => 'fr'])['devices']);
        $this->assertSame(1, $audience->count($this->tenant, PushAudience::LANGUAGE, ['language' => 'fr-CA'])['devices']);
    }

    public function test_welcome_pictures_per_language_need_the_screens_own_picture(): void
    {
        $arabic = $this->picture("welcome-screens/{$this->tenant->id}/benefits-ar.jpg", 900, 1200);
        $text = fn (string $en): array => ['en' => $en];
        app(WelcomePublisher::class)->saveDraft($this->tenant, ['version' => 1, 'enabled' => true, 'preset' => 'benefits', 'screens' => [[
            'title' => $text('Why us'), 'text' => $text('Three reasons'),
            'items' => [['icon' => 'truck', 'title' => $text('Fast')], ['icon' => 'gift', 'title' => $text('Gifts')], ['icon' => 'star', 'title' => $text('Quality')]],
        ]]]);

        Livewire::test(WelcomeScreens::class)
            ->set('data.screens.0.picture_for_ar', true)
            ->set('data.screens.0.image_by_language.ar.url', ['x' => $arabic])
            ->call('save')
            ->assertHasErrors(['data.screens.0.image.url']);

        $this->assertArrayNotHasKey('image_by_language', $this->tenant->refresh()->welcome_screens_draft['screens'][0]);
    }

    public function test_removing_the_landing_banner_picture_with_pictures_per_language_asks_for_it(): void
    {
        $banner = $this->picture("landing-pages/{$this->tenant->id}/banner.jpg");
        $arabic = $this->picture("landing-pages/{$this->tenant->id}/banner-ar.jpg");
        $content = self::contentOf(self::landingFixture('landing_page.back-to-school'));
        $content['banner']['image'] = ['url' => $banner, 'ratio' => 'banner'];
        $content['banner']['image_by_language'] = ['ar' => ['url' => $arabic, 'ratio' => 'banner']];
        $page = $this->publishedPage($this->tenant, 'back-to-school', $content);

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->set('data.banner.image.url', [])
            ->call('save')
            ->assertHasErrors(['data.banner.image.url']);

        $this->assertSame(['ar' => ['url' => $arabic, 'ratio' => 'banner']], $page->refresh()->editorContent()['banner']['image_by_language']);
    }

    public function test_a_picture_for_the_default_language_is_never_served(): void
    {
        // Pictures saved for Arabic, then Arabic became the default language.
        $sections = $this->sections();
        $sections[2]['props']['image_by_language'] = ['ar' => ['url' => "home-screen/{$this->tenant->id}/promo-ar.jpg", 'ratio' => 'banner']];
        $this->home->update(['sections' => $sections]);
        $arabic = $this->picture(InAppMessage::IMAGE_DIRECTORY."/{$this->tenant->id}/popup-ar.jpg", 400, 300);
        InAppMessage::create(['tenant_id' => $this->tenant->id, 'type' => InAppMessage::TYPE_POPUP, 'title' => ['ar' => 'مرحبا', 'en' => 'Hi'],
            'image' => ['url' => $this->picture(InAppMessage::IMAGE_DIRECTORY."/{$this->tenant->id}/popup.jpg", 400, 300), 'ratio' => 'landscape'],
            'image_by_language' => ['ar' => ['url' => $arabic, 'ratio' => 'landscape']],
            'audience' => InAppMessage::AUDIENCE_EVERYONE, 'frequency' => InAppMessage::FREQUENCY_ONCE, 'active' => true]);
        $welcome = $this->picture("welcome-screens/{$this->tenant->id}/slide-ar.jpg", 900, 1200);
        $this->welcomeDraft(['image_by_language' => ['ar' => ['url' => $welcome, 'ratio' => 'welcome']]]);
        app(WelcomePublisher::class)->publish($this->tenant->refresh());

        $headers = ['X-App-Key' => $this->tenant->app_key];
        $this->assertArrayHasKey('image_by_language', collect($this->getJson('/api/v1/home', $headers)->json('sections'))->firstWhere('id', 'sec_promo')['props']);

        $this->tenant->forceFill(['default_language' => 'ar'])->save();

        $this->assertArrayNotHasKey('image_by_language', collect($this->getJson('/api/v1/home', $headers)->json('sections'))->firstWhere('id', 'sec_promo')['props']);
        $this->assertArrayNotHasKey('image_by_language', $this->getJson('/api/v1/in-app-messages', $headers)->json('messages.0'));
        $this->assertArrayNotHasKey('image_by_language', $this->getJson('/api/v1/welcome', $headers)->json('screens.0'));
        $this->assertSame([], StoredImage::withoutPicturesIn(['image_by_language' => ['ar' => ['url' => 'x', 'ratio' => 'banner']]], 'ar'));
        $this->assertSame(['image_by_language' => ['fr' => 1]], StoredImage::withoutPicturesIn(['image_by_language' => ['ar' => 1, 'fr' => 1]], 'ar'));
    }
}
