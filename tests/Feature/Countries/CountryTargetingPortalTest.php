<?php

namespace Tests\Feature\Countries;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Notifications;
use App\Filament\Pages\SendNotification;
use App\Filament\Pages\WelcomeScreens;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Livewire\HomeScreenPreview;
use App\Livewire\LandingPagePreview;
use App\Livewire\WelcomeScreensPreview;
use App\Models\CountrySettings;
use App\Models\DeviceToken;
use App\Models\HomeTab;
use App\Models\InAppMessage;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Countries\ClientCountries;
use App\Services\Push\PushAudience;
use App\Services\Welcome\WelcomePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\FakesFirebase;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 9.3 in the portal: "Countries: All · Change" on sections, landing pages, welcome screens, in-app
 * messages and push (By country, or any audience narrowed to some countries); the editors keep the pick
 * when they save; the phone previews get a country switch that drops what isn't for that country.
 */
class CountryTargetingPortalTest extends TestCase
{
    use FakesFirebase;
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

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
            'timezone' => 'Asia/Dubai',
        ]);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
        $this->countries(['AE', 'SA', 'KW']);

        $this->actingAs($this->makeClient($this->tenant));
    }

    /**
     * @param  list<string>  $codes
     */
    private function countries(array $codes): void
    {
        $names = ['AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia', 'KW' => 'Kuwait'];

        CountrySettings::saveFor($this->tenant, [
            'store_countries' => array_map(fn (string $code): array => ['code' => $code, 'name' => ['en' => $names[$code]], 'currency' => 'AED', 'currency_symbol' => null], $codes),
            'store_default_country' => $codes[0],
            'offered_countries' => null,
        ]);
    }

    private function rail(string $id, string $title, array $extra = []): array
    {
        return ['id' => $id, 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['title' => ['en' => $title], 'source' => ['type' => 'newest'], 'limit' => 4], ...$extra];
    }

    private function home(array $sections): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => now(),
        ]);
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

    public function test_a_section_is_limited_to_countries_in_the_editor_and_keeps_them_when_saved(): void
    {
        $tab = $this->home([$this->rail('sec_all', 'For everyone'), $this->rail('sec_gulf', 'Gulf picks', ['countries' => ['SA', 'KW']])]);

        $page = Livewire::test(HomeScreen::class)
            ->assertSee('Countries: All')
            ->assertSee('Countries: 🇸🇦 Saudi Arabia, 🇰🇼 Kuwait')
            ->assertSeeHtml('data-countries="SA KW"');

        $all = $this->key($page, 'sec_all');
        $this->assertSame([], $page->get("data.sections.{$all}.data.countries"));

        $page->set("data.sections.{$all}.data.countries", ['KW'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([['KW'], ['SA', 'KW']], array_map(fn (array $section) => $section['countries'] ?? null, $tab->refresh()->draft_sections));

        // Saving again without a change in the form keeps both picks.
        Livewire::test(HomeScreen::class)->call('save')->assertHasNoErrors();
        $this->assertSame([['KW'], ['SA', 'KW']], array_map(fn (array $section) => $section['countries'] ?? null, $tab->refresh()->draft_sections));

        // All countries again.
        $page = Livewire::test(HomeScreen::class);
        $page->set('data.sections.'.$this->key($page, 'sec_gulf').'.data.countries', [])->call('save')->assertHasNoErrors();
        $this->assertArrayNotHasKey('countries', $tab->refresh()->draft_sections[1]);
    }

    public function test_only_offered_countries_can_be_picked(): void
    {
        $this->home([$this->rail('sec_all', 'For everyone')]);
        $page = Livewire::test(HomeScreen::class);

        $page->set('data.sections.'.$this->key($page, 'sec_all').'.data.countries', ['FR'])
            ->call('save')
            ->assertHasErrors();

        $this->assertNull(HomeTab::where('tenant_id', $this->tenant->id)->value('draft_sections'));
    }

    public function test_a_country_turned_off_is_left_out_of_the_picker_and_one_country_hides_it(): void
    {
        $this->home([$this->rail('sec_gulf', 'Gulf picks', ['countries' => ['SA', 'KW']])]);
        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');

        $page = Livewire::test(HomeScreen::class)->assertSee('Countries: 🇸🇦 Saudi Arabia')->assertDontSee('Kuwait');
        $this->assertSame(['SA'], $page->get('data.sections.'.$this->key($page, 'sec_gulf').'.data.countries'));

        $this->countries(['AE']);
        Livewire::test(HomeScreen::class)->assertDontSee('Countries:');
    }

    public function test_the_home_preview_shows_each_countrys_home(): void
    {
        $sections = [$this->rail('sec_all', 'For everyone'), $this->rail('sec_kw', 'Kuwait only', ['countries' => ['KW']])];

        Livewire::test(HomeScreenPreview::class, ['sections' => $sections])
            ->assertSeeHtml('data-yc-preview-country')
            ->assertSee(['Every country', '🇰🇼 Kuwait', 'For everyone', 'Kuwait only'])
            ->set('country', 'SA')
            ->assertSee('For everyone')
            ->assertDontSee('Kuwait only')
            ->set('country', 'KW')
            ->assertSee('Kuwait only')
            ->set('country', 'FR')
            ->assertSet('country', '')
            ->assertSee('Kuwait only');

        $this->countries(['AE']);
        Livewire::test(HomeScreenPreview::class, ['sections' => $sections])->assertDontSeeHtml('data-yc-preview-country');
    }

    public function test_a_landing_page_is_limited_to_countries_and_its_preview_says_so(): void
    {
        $content = self::contentOf(self::landingFixture('landing_page.back-to-school'));
        $page = $this->publishedPage($this->tenant, 'gulf', ['starts_at' => null, 'ends_at' => null] + $content);

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->assertSee('Countries: All')
            ->set('data.countries', ['SA'])
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame(['SA'], $page->refresh()->countries);
        $this->getJson('/api/v1/landing-pages/gulf', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'KW'])->assertNotFound();
        $this->getJson('/api/v1/landing-pages/gulf', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'SA'])->assertOk();

        Livewire::test(EditLandingPage::class, ['record' => $page->id])->assertSet('data.countries', ['SA']);

        Livewire::test(LandingPagePreview::class, ['content' => ['countries' => ['SA']] + $content])
            ->assertDontSeeHtml('data-yc-country-hidden')
            ->set('country', 'KW')
            ->assertSeeHtml('data-yc-country-hidden')
            ->assertSee('Not shown in 🇰🇼 Kuwait');
    }

    public function test_welcome_screens_are_limited_to_countries_and_their_preview_says_so(): void
    {
        Storage::disk('public')->put("welcome-screens/{$this->tenant->id}/slide.jpg", UploadedFile::fake()->image('slide.jpg', 900, 1200)->getContent());
        $welcome = ['version' => 1, 'enabled' => true, 'preset' => 'single_hero', 'screens' => [[
            'image' => ['url' => "welcome-screens/{$this->tenant->id}/slide.jpg", 'ratio' => 'welcome'],
            'title' => ['en' => 'Welcome'], 'text' => ['en' => 'Shop the season'], 'button_label' => ['en' => 'Start'],
        ]]];
        app(WelcomePublisher::class)->saveDraft($this->tenant, $welcome);

        Livewire::test(WelcomeScreens::class)
            ->assertSee('Countries: All')
            ->set('data.countries', ['KW', 'SA'])
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame(['SA', 'KW'], $this->tenant->refresh()->welcome_screens['countries']);
        $this->getJson('/api/v1/welcome', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'AE'])->assertJsonPath('enabled', false);
        $this->getJson('/api/v1/welcome', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'KW'])->assertJsonPath('enabled', true);

        Livewire::test(WelcomeScreens::class)->assertSet('data.countries', ['SA', 'KW']);

        Livewire::test(WelcomeScreensPreview::class, ['welcome' => ['countries' => ['SA']] + $welcome])
            ->set('country', 'AE')
            ->assertSee('Not shown in 🇦🇪 United Arab Emirates');
    }

    public function test_an_in_app_message_is_limited_to_countries(): void
    {
        $page = Livewire::test(Notifications::class)
            ->assertSee('Countries: All')
            ->fillForm(['title' => ['en' => 'Gulf sale'], 'countries' => ['KW']])
            ->call('save')
            ->assertHasNoErrors();

        $message = InAppMessage::sole();
        $this->assertSame(['KW'], $message->countries);
        $page->assertSee('Everyone in 🇰🇼 Kuwait');

        $feed = fn (string $country) => $this->getJson('/api/v1/in-app-messages', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => $country])->json('messages');
        $this->assertCount(1, $feed('KW'));
        $this->assertCount(0, $feed('AE'));

        Livewire::test(Notifications::class)
            ->call('edit', $message->id)
            ->assertSet('data.countries', ['KW'])
            ->fillForm(['countries' => []])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertNull($message->refresh()->countries);

        Livewire::test(Notifications::class)
            ->fillForm(['title' => ['en' => 'Nowhere'], 'countries' => ['FR']])
            ->call('save')
            ->assertHasErrors();
        $this->assertSame(1, InAppMessage::count());
    }

    public function test_a_push_by_country_counts_and_reaches_the_phones_there(): void
    {
        $this->withFirebase($this->tenant);
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-sa', platform: 'ios', language: 'en', country: 'SA');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-kw', platform: 'ios', language: 'en', country: 'KW');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-none', platform: 'android');

        Livewire::test(SendNotification::class)
            ->assertSee(['By country', 'Phones using your app in some of your countries.'])
            ->fillForm(['target' => PushAudience::COUNTRY])
            ->assertSee('Countries: none picked yet')
            ->fillForm(['countries' => ['SA', 'AE']])
            ->assertSee('About 2 devices will get this notification')
            ->fillForm(['title' => ['en' => 'Sale'], 'message' => ['en' => 'Today']])
            ->call('send')
            ->assertHasNoFormErrors()
            ->assertSee('By country: 🇦🇪 United Arab Emirates, 🇸🇦 Saudi Arabia');

        $this->assertEqualsCanonicalizing(['phone-sa', 'phone-none'], array_column($this->fcmSent, 'token'));
        // In the store's order.
        $this->assertSame(['countries' => ['AE', 'SA']], PushSend::sole()->target_options);
    }

    public function test_by_country_needs_a_country_and_other_audiences_can_be_narrowed(): void
    {
        $this->withFirebase($this->tenant);
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-sa', platform: 'ios', country: 'SA');
        DeviceToken::registerToken(tenantId: $this->tenant->id, pushToken: 'phone-kw', platform: 'ios', country: 'KW');

        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::COUNTRY, 'title' => ['en' => 'Sale'], 'message' => ['en' => 'Today']])
            ->call('send')
            ->assertHasFormErrors(['countries' => 'required']);
        $this->assertSame(0, PushSend::count());

        Livewire::test(SendNotification::class)
            ->fillForm(['target' => PushAudience::ALL_DEVICES, 'countries' => ['KW'], 'title' => ['en' => 'Sale'], 'message' => ['en' => 'Today']])
            ->assertSee('About 1 device will get this notification')
            ->call('send')
            ->assertHasNoFormErrors()
            ->assertSee('Everyone in 🇰🇼 Kuwait');

        $this->assertSame(['phone-kw'], array_column($this->fcmSent, 'token'));
        $this->assertSame(['countries' => ['KW']], PushSend::sole()->target_options);
    }

    public function test_a_one_country_client_has_no_by_country(): void
    {
        $this->countries(['AE']);

        Livewire::test(SendNotification::class)->assertDontSee('By country')->assertDontSee('Countries:');
    }
}
