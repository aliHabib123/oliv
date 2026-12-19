<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\WelcomeScreens;
use App\Livewire\WelcomeScreensPreview;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Welcome\InvalidWelcomeScreensException;
use App\Services\Welcome\WelcomeEditor;
use App\Services\Welcome\WelcomePublisher;
use App\Services\Welcome\WelcomeScreens as WelcomeDocument;
use App\Support\StoredImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 3.2: the Welcome screens editor (/admin/welcome-screens) edits the welcome/v1
 * document behind GET /v1/welcome, with a draft → publish step like the Home screen.
 */
class WelcomeScreensEditorTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Storage::fake('public');

        // An English and Arabic client (card 3.18: text inputs follow the client's languages).
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en']);
        $this->actingAs($this->makeClient($this->tenant));
    }

    /** A welcome/v1 fixture without `ok`, i.e. a stored document. */
    private static function fixture(string $name): array
    {
        $welcome = json_decode((string) file_get_contents(base_path("contracts/fixtures/welcome-v1/{$name}.json")), true);
        unset($welcome['ok']);

        return $welcome;
    }

    private function publishDocument(array $welcome, ?Tenant $tenant = null): void
    {
        $tenant ??= $this->tenant;
        $tenant->welcome_screens = $welcome;
        $tenant->save();
    }

    private function assertMatchesContract(array $welcome): void
    {
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));

        $this->assertSame([], $validator->validate(json_decode((string) json_encode(StoredImage::toUrls($welcome))), WelcomeDocument::SCHEMA));
    }

    private function welcomeApi(?Tenant $tenant = null): array
    {
        return $this->getJson('/api/v1/welcome', ['X-App-Key' => ($tenant ?? $this->tenant)->app_key])->assertOk()->json();
    }

    /** A 3:4 photo, large enough for the welcome ratio (at least 540 × 720). */
    private static function photo(string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 900, 1200);
    }

    private function fillText(Testable $page, string $path, string $en, ?string $ar = null): Testable
    {
        $page->set("{$path}.en", $en);

        return $ar === null ? $page : $page->set("{$path}.ar", $ar);
    }

    /**
     * Card 8.9: three slides are a reorderable list, keyed like a repeater's items (in slide order).
     *
     * @return list<string>
     */
    private function slideKeys(Testable $page): array
    {
        return array_keys($page->get('data.screens'));
    }

    /**
     * @return list<string>
     */
    private function itemKeys(Testable $page): array
    {
        return array_keys($page->get('data.screens.0.items'));
    }

    // ---------- Access ----------

    public function test_client_opens_the_editor_and_sees_the_layouts(): void
    {
        $this->get('/admin/welcome-screens')
            ->assertOk()
            ->assertSee('Welcome screens')
            ->assertSee('Single screen')
            ->assertSee('Three slides')
            ->assertSee('Benefits list')
            ->assertSee('You haven’t set up welcome screens yet', false);
    }

    public function test_staff_are_sent_to_clients(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/welcome-screens')->assertRedirect('/admin/clients');
    }

    public function test_page_with_published_screens_renders_with_the_form_and_preview(): void
    {
        $this->publishDocument(self::fixture('benefits'));

        $this->get('/admin/welcome-screens')
            ->assertOk()
            ->assertSee('Your benefits screen')
            ->assertSee('Why shop with us?')
            ->assertSee('Preview of your draft')
            ->assertSee('Published');
    }

    // ---------- Each preset saves valid welcome/v1 ----------

    public function test_single_screen_preset_publishes_valid_json(): void
    {
        $page = Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'single_hero')
            ->assertSet('preset', 'single_hero')
            ->set('data.screens.0.image.url', [self::photo()]);

        $this->fillText($page, 'data.screens.0.title', 'Welcome to Acme', 'أهلاً بك');
        $this->fillText($page, 'data.screens.0.text', 'New arrivals every week.');

        $page->call('publish')->assertHasNoErrors()->assertNotified('Welcome screens published');

        $welcome = $this->tenant->fresh()->welcome_screens;
        $this->assertMatchesContract($welcome);
        $this->assertSame('single_hero', $welcome['preset']);
        $this->assertTrue($welcome['enabled']);
        $this->assertSame(['en' => 'Welcome to Acme', 'ar' => 'أهلاً بك'], $welcome['screens'][0]['title']);
        $this->assertSame(['en' => 'Get started', 'ar' => 'ابدأ الآن'], $welcome['screens'][0]['button_label']);
        $this->assertSame('welcome', $welcome['screens'][0]['image']['ratio']);
        $this->assertStringStartsWith('welcome-screens/'.$this->tenant->id.'/', $welcome['screens'][0]['image']['url']);
        $this->assertCount(1, Storage::disk('public')->files('welcome-screens/'.$this->tenant->id));
    }

    public function test_three_slides_preset_publishes_valid_json(): void
    {
        $page = Livewire::test(WelcomeScreens::class)->call('choosePreset', 'carousel');

        foreach ($this->slideKeys($page) as $slide => $key) {
            $page->set("data.screens.{$key}.image.url", [self::photo("slide-{$slide}.jpg")]);
            $this->fillText($page, "data.screens.{$key}.title", 'Slide '.($slide + 1));
            $this->fillText($page, "data.screens.{$key}.text", 'About slide '.($slide + 1));
        }

        $page->call('publish')->assertHasNoErrors();

        $welcome = $this->tenant->fresh()->welcome_screens;
        $this->assertMatchesContract($welcome);
        $this->assertSame('carousel', $welcome['preset']);
        $this->assertCount(3, $welcome['screens']);
        $this->assertSame(['Slide 1', 'Slide 2', 'Slide 3'], array_map(fn ($s) => $s['title']['en'], $welcome['screens']));
        $this->assertArrayNotHasKey('button_label', $welcome['screens'][0]);
    }

    public function test_benefits_preset_publishes_valid_json_with_icons(): void
    {
        $page = Livewire::test(WelcomeScreens::class)->call('choosePreset', 'benefits');

        $this->fillText($page, 'data.screens.0.title', 'Why shop with us?');
        $this->fillText($page, 'data.screens.0.text', 'Everything you need.');

        foreach ($this->itemKeys($page) as $index => $key) {
            $page->set("data.screens.0.items.{$key}.icon", ['truck', 'return', 'secure'][$index]);
            $this->fillText($page, "data.screens.0.items.{$key}.title", ['Free delivery', 'Easy returns', 'Secure payment'][$index]);
        }

        $page->set('data.screens.0.items.'.$this->itemKeys($page)[0].'.text.en', 'On orders over AED 100.');

        $page->call('publish')->assertHasNoErrors();

        $welcome = $this->tenant->fresh()->welcome_screens;
        $this->assertMatchesContract($welcome);
        $this->assertSame('benefits', $welcome['preset']);
        $this->assertArrayNotHasKey('image', $welcome['screens'][0], 'The optional image is left out when empty.');
        $this->assertSame(['truck', 'return', 'secure'], array_column($welcome['screens'][0]['items'], 'icon'));
        $this->assertSame(['en' => 'On orders over AED 100.'], $welcome['screens'][0]['items'][0]['text']);
        $this->assertArrayNotHasKey('text', $welcome['screens'][0]['items'][1], 'Item text is optional.');
    }

    #[DataProvider('fixtures')]
    public function test_stored_screens_open_and_save_unchanged(string $fixture): void
    {
        $welcome = self::fixture($fixture);
        // The editor doesn't edit image alt text; leave it out of the round trip.
        $welcome['screens'] = array_map(function (array $screen): array {
            unset($screen['image']['alt']);

            return $screen;
        }, $welcome['screens']);
        $this->publishDocument($welcome);

        Livewire::test(WelcomeScreens::class)
            ->assertSet('preset', $welcome['preset'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('No changes to publish');

        $this->assertNull($this->tenant->fresh()->welcome_screens_draft);
        $this->assertSame($welcome, $this->tenant->fresh()->welcome_screens);
    }

    public static function fixtures(): array
    {
        return [
            'single screen' => ['single-hero'],
            'three slides' => ['carousel'],
            'benefits' => ['benefits'],
            'turned off' => ['disabled'],
        ];
    }

    // ---------- Invalid saves are rejected ----------

    public function test_missing_required_fields_are_rejected_with_field_errors(): void
    {
        Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'single_hero')
            ->call('save')
            ->assertHasErrors(['data.screens.0.image.url', 'data.screens.0.title.en', 'data.screens.0.text.en']);

        $this->assertNull($this->tenant->fresh()->welcome_screens_draft);
        $this->assertNull($this->tenant->fresh()->welcome_screens);
    }

    public function test_benefits_need_at_least_three_items(): void
    {
        $this->publishDocument(self::fixture('benefits'));

        $page = Livewire::test(WelcomeScreens::class);
        $items = $page->get('data.screens.0.items');
        $page->set('data.screens.0.items', array_slice($items, 0, 2, true))
            ->call('save')
            ->assertHasErrors(['data.screens.0.items']);

        $this->assertNull($this->tenant->fresh()->welcome_screens_draft);
    }

    public function test_wrong_shaped_image_is_rejected(): void
    {
        $page = Livewire::test(WelcomeScreens::class)->call('choosePreset', 'single_hero');
        $this->fillText($page, 'data.screens.0.title', 'Hi');
        $this->fillText($page, 'data.screens.0.text', 'Hello');

        $page->set('data.screens.0.image.url', [UploadedFile::fake()->image('wide.jpg', 1600, 900)])
            ->call('save')
            ->assertHasErrors(['data.screens.0.image.url']);
    }

    public function test_publisher_checks_the_schema_and_points_at_the_field(): void
    {
        $welcome = self::fixture('carousel');
        unset($welcome['screens'][2]);

        try {
            app(WelcomePublisher::class)->saveDraft($this->tenant, $welcome);
            $this->fail('A carousel with two slides was accepted.');
        } catch (InvalidWelcomeScreensException $exception) {
            $this->assertSame(['screens'], $exception->errors[0]['path']);
        }

        $welcome = self::fixture('single-hero');
        $welcome['screens'][0]['title'] = null;

        try {
            app(WelcomePublisher::class)->saveDraft($this->tenant, $welcome);
            $this->fail('A missing title was accepted.');
        } catch (InvalidWelcomeScreensException $exception) {
            $this->assertSame(['screens', 0, 'title'], $exception->errors[0]['path']);
            $this->assertSame('This is required.', $exception->errors[0]['message']);
        }

        $this->assertNull($this->tenant->fresh()->welcome_screens_draft);
    }

    public function test_preset_cannot_be_set_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(WelcomeScreens::class)->set('preset', 'carousel');
    }

    public function test_unknown_preset_is_ignored(): void
    {
        Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'video')
            ->assertSet('preset', null);
    }

    // ---------- Switching preset ----------

    public function test_switching_keeps_what_fits_without_asking(): void
    {
        $this->publishDocument(self::fixture('single-hero'));
        $hero = self::fixture('single-hero')['screens'][0];
        // The default button label is the only thing the single screen has that slides don't.
        $this->tenant->welcome_screens = array_replace_recursive($this->tenant->welcome_screens, ['screens' => [['button_label' => WelcomeEditor::defaultButtonLabel($this->tenant)]]]);
        $this->tenant->save();

        $page = Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'carousel')
            ->assertSet('preset', 'carousel');
        [$first, $second] = $this->slideKeys($page);

        $page->assertSet("data.screens.{$first}.title", $hero['title'])
            ->assertSet("data.screens.{$first}.text", $hero['text'])
            ->assertSet("data.screens.{$second}.title", ['en' => null, 'ar' => null]);

        $this->assertSame($hero['image']['url'], array_values($page->get("data.screens.{$first}.image.url"))[0]);
    }

    public function test_an_unsaved_upload_moves_with_a_switch(): void
    {
        $page = Livewire::test(WelcomeScreens::class)->call('choosePreset', 'carousel');
        $page->set('data.screens.'.$this->slideKeys($page)[0].'.image.url', [self::photo('first.jpg')])
            ->call('choosePreset', 'single_hero')
            ->assertSet('preset', 'single_hero');

        $this->fillText($page, 'data.screens.0.title', 'Hi');
        $this->fillText($page, 'data.screens.0.text', 'Hello');

        $page->call('save')->assertHasNoErrors();

        $image = $this->tenant->fresh()->welcome_screens_draft['screens'][0]['image'];
        $this->assertSame('welcome', $image['ratio']);
        $this->assertStringStartsWith('welcome-screens/'.$this->tenant->id.'/', $image['url']);
    }

    public function test_switching_asks_before_dropping_content(): void
    {
        $this->publishDocument(self::fixture('benefits'));

        $page = Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'single_hero')
            ->assertActionMounted('switchPreset')
            ->assertSet('preset', 'benefits')
            ->assertMountedActionModalSee(['Switch to Single screen?', 'Benefit 1 (Free delivery)', 'Benefit 4 (24/7 support)']);

        $page->callMountedAction()
            ->assertSet('preset', 'single_hero')
            ->assertSet('data.screens.0.title', ['en' => 'Why shop with us?', 'ar' => 'لماذا تتسوق معنا؟']);

        // Single screen: the benefits are gone; the button label starts as "Get started".
        $page->call('save')->assertHasNoErrors();
        $draft = $this->tenant->fresh()->welcome_screens_draft;
        $this->assertSame('single_hero', $draft['preset']);
        $this->assertSame(WelcomeEditor::defaultButtonLabel($this->tenant), $draft['screens'][0]['button_label']);
        $this->assertArrayNotHasKey('items', $draft['screens'][0]);
        $this->assertMatchesContract($draft);
    }

    public function test_switching_can_be_cancelled(): void
    {
        $this->publishDocument(self::fixture('benefits'));

        Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'carousel')
            ->assertActionMounted('switchPreset')
            ->call('unmountAction')
            ->assertSet('preset', 'benefits');
    }

    public function test_slides_become_benefits_and_back(): void
    {
        $carousel = self::fixture('carousel');

        $benefits = WelcomeEditor::switchPreset('carousel', 'benefits', WelcomeEditor::toEditor($carousel));
        $items = array_values($benefits['screens'][0]['items']);

        $this->assertSame($carousel['screens'][0]['title'], $benefits['screens'][0]['title']);
        $this->assertSame($carousel['screens'][0]['image'], $benefits['screens'][0]['image']);
        $this->assertSame([$carousel['screens'][1]['title'], $carousel['screens'][2]['title']], [$items[0]['title'], $items[1]['title']]);
        $this->assertCount(3, $items, 'Padded to the minimum of three benefits.');
        $this->assertSame(['Slide 2 image', 'Slide 3 image'], $benefits['dropped']);

        $back = WelcomeEditor::switchPreset('benefits', 'carousel', $benefits['screens']);
        $this->assertSame($carousel['screens'][1]['title'], $back['screens'][1]['title']);
        $this->assertNull($back['screens'][1]['image'], 'Images that were dropped stay dropped.');
        $this->assertSame([], $back['dropped']);

        $fixtureBenefits = WelcomeEditor::toEditor(self::fixture('benefits'));
        $toSlides = WelcomeEditor::switchPreset('benefits', 'carousel', $fixtureBenefits);
        $this->assertSame([
            'Benefit 3 (Secure payment)',
            'Benefit 4 (24/7 support)',
            'The icons of the benefits that become slides 2 and 3',
        ], $toSlides['dropped']);
    }

    public function test_custom_button_label_is_listed_when_switching_away(): void
    {
        $switch = WelcomeEditor::switchPreset('single_hero', 'benefits', WelcomeEditor::toEditor(self::fixture('single-hero')));

        $this->assertSame(['The button label'], $switch['dropped']);
    }

    // ---------- Enabled toggle ----------

    public function test_turning_welcome_screens_off_and_on(): void
    {
        $this->publishDocument(self::fixture('single-hero'));

        Livewire::test(WelcomeScreens::class)
            ->assertSet('data.enabled', true)
            ->set('data.enabled', false)
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertFalse($this->tenant->fresh()->welcome_screens['enabled']);
        $this->assertFalse($this->welcomeApi()['enabled']);

        Livewire::test(WelcomeScreens::class)
            ->assertSet('data.enabled', false)
            ->set('data.enabled', true)
            ->call('publish');

        $this->assertTrue($this->welcomeApi()['enabled']);
    }

    // ---------- Draft → publish and /v1/welcome ----------

    public function test_draft_is_not_served_until_published_and_publish_clears_the_cache(): void
    {
        $this->publishDocument(self::fixture('single-hero'));

        $this->assertSame('Welcome to Acme', $this->welcomeApi()['screens'][0]['title']['en']);
        $this->assertTrue(Cache::has(WelcomeDocument::cacheKey($this->tenant->id)));

        $page = Livewire::test(WelcomeScreens::class)
            ->set('data.screens.0.title.en', 'Hello again')
            ->call('save')
            ->assertNotified('Draft saved');

        $this->assertSame('Hello again', $this->tenant->fresh()->welcome_screens_draft['screens'][0]['title']['en']);
        $this->assertSame('Welcome to Acme', $this->welcomeApi()['screens'][0]['title']['en'], 'Shoppers keep the published version.');

        $page->call('publish')->assertNotified('Welcome screens published');

        $this->assertFalse(Cache::has(WelcomeDocument::cacheKey($this->tenant->id)));
        $this->assertSame('Hello again', $this->welcomeApi()['screens'][0]['title']['en']);
        $this->assertNull($this->tenant->fresh()->welcome_screens_draft);
        $this->assertNotNull($this->tenant->fresh()->welcome_screens_published_at);

        Livewire::test(WelcomeScreens::class)->call('publish')->assertNotified('Nothing to publish');
    }

    public function test_editor_reopens_on_the_draft_and_discarding_goes_back(): void
    {
        $this->publishDocument(self::fixture('single-hero'));

        Livewire::test(WelcomeScreens::class)
            ->set('data.screens.0.title.en', 'Draft title')
            ->call('save');

        Livewire::test(WelcomeScreens::class)
            ->assertSet('data.screens.0.title.en', 'Draft title')
            ->call('discardDraft')
            ->assertNotified('Draft discarded')
            ->assertSet('data.screens.0.title.en', 'Welcome to Acme');

        $this->assertNull($this->tenant->fresh()->welcome_screens_draft);
    }

    // ---------- Preview ----------

    #[DataProvider('previewCases')]
    public function test_preview_renders_each_preset_in_english_and_arabic(string $fixture, string $en, string $ar): void
    {
        $welcome = self::fixture($fixture);

        Livewire::test(WelcomeScreensPreview::class, ['welcome' => $welcome])
            ->assertSee('data-preset="'.$welcome['preset'].'"', false)
            ->assertSee('dir="ltr"', false)
            ->assertSee($en)
            ->call('setLocale', 'ar')
            ->assertSee('dir="rtl"', false)
            ->assertSee($ar)
            ->assertDontSee($en);
    }

    public static function previewCases(): array
    {
        return [
            'single screen' => ['single-hero', 'Welcome to Acme', 'أهلاً بك في أكمي'],
            'three slides' => ['carousel', 'Fresh every morning', 'طازج كل صباح'],
            'benefits' => ['benefits', 'Why shop with us?', 'لماذا تتسوق معنا؟'],
        ];
    }

    public function test_preview_shows_each_slide_and_falls_back_to_english(): void
    {
        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('carousel')])
            ->call('setLocale', 'ar')
            ->call('showSlide', 1)
            ->assertSee('data-slide="2"', false)
            // Slide 2 has no Arabic: the app shows English.
            ->assertSee('Delivered in 30 minutes')
            ->call('showSlide', 9)
            ->assertSee('data-slide="3"', false);
    }

    public function test_preview_marks_turned_off_screens_and_draws_benefit_icons(): void
    {
        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('disabled')])
            ->assertSee('shoppers skip these screens');

        Livewire::test(WelcomeScreensPreview::class, ['welcome' => self::fixture('benefits')])
            ->assertSee('yc-welcome-benefit-icon', false)
            ->assertSee('<svg', false);
    }

    public function test_editor_sends_unsaved_edits_to_the_preview(): void
    {
        $this->publishDocument(self::fixture('single-hero'));

        Livewire::test(WelcomeScreens::class)
            ->set('data.screens.0.title.en', 'Typed, not saved')
            ->assertDispatched(WelcomeScreensPreview::EVENT, fn (string $event, array $params) => $params['welcome']['screens'][0]['title']['en'] === 'Typed, not saved'
                && $params['welcome']['preset'] === 'single_hero');
    }

    // ---------- Client scoping ----------

    public function test_each_client_edits_only_their_own_welcome_screens(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'theme_id' => Theme::where('key', 'grocery')->value('id')]);
        $this->publishDocument(self::fixture('carousel'), $other);
        $this->publishDocument(self::fixture('single-hero'));

        $page = Livewire::test(WelcomeScreens::class)
            ->assertSet('preset', 'single_hero')
            ->assertDontSee('Fresh every morning');

        $page->set('data.screens.0.title.en', 'Mine')->call('publish');

        $this->assertSame('Mine', $this->tenant->fresh()->welcome_screens['screens'][0]['title']['en']);
        $this->assertSame(self::fixture('carousel'), $other->fresh()->welcome_screens);
        $this->assertNull($other->fresh()->welcome_screens_draft);
        $this->assertSame('carousel', $this->welcomeApi($other)['preset']);
    }

    public function test_user_without_a_client_is_refused(): void
    {
        $user = $this->makeClient($this->tenant);
        $user->forceFill(['tenant_id' => null])->save();
        $this->actingAs($user);

        $this->get('/admin/welcome-screens')->assertForbidden();
    }
}
