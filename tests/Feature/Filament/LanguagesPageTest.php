<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\Settings\Languages;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Livewire\HomeScreenPreview;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 9.2: the languages the client allows. Settings > Languages switches the store's languages that
 * the app supports on and off (with the default), lists the ones the app can't show yet, and reads the
 * store again; every editor and /v1/catalog/languages follow the allowed set; text in a language that
 * is turned off is kept.
 */
class LanguagesPageTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const EN = ['code' => 'en', 'name' => 'English'];

    private const AR = ['code' => 'ar', 'name' => 'العربية'];

    private const FR = ['code' => 'fr', 'name' => 'Français'];

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->store = FakeCommerceProvider::withSampleCatalog();
        $this->publishes(['en' => 'English', 'ar' => 'العربية', 'fr' => 'Français', 'de' => 'Deutsch']);
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    /** @param  array<string, string>  $languages  code => name, the store's primary language first */
    private function publishes(array $languages): void
    {
        $this->store->settings = new StoreSettings('AED', 'AE', languages: array_map(
            fn (string $code, string $name) => new StoreLanguage($code, $name),
            array_keys($languages),
            $languages,
        ));
    }

    private function client(?array $languages = [self::EN, self::AR], ?string $default = 'en', string $role = 'owner'): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            'home_layout_mode' => HomeLayoutMode::Single,
            'languages' => $languages,
            'default_language' => $default,
        ]);

        $user = $this->makeClient($tenant);
        $user->syncRoles([$role]);
        $this->actingAs($user);

        return $tenant;
    }

    /** Pages read the client through the signed-in user: sign in again to see a change made here. */
    private function signInAgain(): void
    {
        $this->actingAs(auth()->user()->fresh());
    }

    private function served(Tenant $tenant): array
    {
        return $this->getJson('/api/v1/catalog/languages', ['X-App-Key' => $tenant->app_key])->assertOk()->json('data');
    }

    // ---------- The page by role ----------

    public function test_owners_and_admins_open_the_page_from_settings(): void
    {
        $this->client();
        $this->assertContains('Languages', $this->sidebar($this->get('/admin')->assertOk()));
        $this->get('/admin/languages')->assertOk()->assertSee('Languages in your app')->assertSee('Refresh from the store');
    }

    public function test_admins_open_the_page(): void
    {
        $this->client(role: 'admin');

        $this->get('/admin/languages')->assertOk();
        $this->assertContains('Languages', $this->sidebar($this->get('/admin')->assertOk()));
    }

    public function test_editors_cannot_open_the_page(): void
    {
        $this->client(role: 'editor');

        $this->get('/admin/languages')->assertForbidden();
        $this->assertNotContains('Languages', $this->sidebar($this->get('/admin')->assertOk()));
    }

    public function test_staff_are_sent_to_the_clients_list_and_keep_the_client_form(): void
    {
        $tenant = $this->client([self::EN, self::AR], 'en');
        $this->actingAs($this->makeStaff());

        $this->get('/admin/languages')->assertRedirect('/admin/clients');
        $this->assertNotContains('Languages', $this->sidebar($this->get('/admin')->assertOk()));

        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->assertFormSet(['languages' => ['en', 'ar'], 'default_language' => 'en'])
            ->fillForm(['languages' => ['en', 'fr'], 'default_language' => 'fr'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['default_language' => 'fr', 'languages' => [self::FR, self::EN]], $this->served($tenant->refresh()));
    }

    // ---------- Switching languages ----------

    public function test_the_page_lists_the_stores_languages_with_the_unsupported_ones_greyed_out(): void
    {
        $tenant = $this->client();
        app(ClientLanguages::class)->refresh($tenant);

        Livewire::test(Languages::class)
            ->assertFormSet(['languages' => ['en' => true, 'ar' => true, 'fr' => false, 'de' => false], 'default_language' => 'en'])
            ->assertFormFieldIsEnabled('languages.fr')
            ->assertFormFieldIsDisabled('languages.en')
            ->assertFormFieldIsDisabled('languages.de')
            ->assertSeeInOrder(['English', 'Default language: always on', 'العربية', 'Français', 'Deutsch', 'Not supported in the app yet']);
    }

    public function test_turning_languages_on_and_off_changes_what_the_app_offers(): void
    {
        $tenant = $this->client();
        app(ClientLanguages::class)->refresh($tenant);

        Livewire::test(Languages::class)
            ->set('data.languages.fr', true)
            ->set('data.languages.ar', false)
            ->call('save')
            ->assertNotified('Languages saved');

        $this->assertSame(['default_language' => 'en', 'languages' => [self::EN, self::FR]], $this->served($tenant->refresh()));

        // A language the app can't show can't be turned on, even posted by hand.
        Livewire::test(Languages::class)
            ->set('data.languages.de', true)
            ->call('save');

        $this->assertSame(['en', 'fr'], ClientLanguages::codesOf($tenant->refresh()));
    }

    public function test_the_default_language_is_always_on_and_one_language_stays_on(): void
    {
        $tenant = $this->client();
        app(ClientLanguages::class)->refresh($tenant);

        // The default's switch is off-limits: posted off, it stays on.
        Livewire::test(Languages::class)
            ->set('data.languages.en', false)
            ->set('data.languages.ar', false)
            ->call('save');

        $this->assertSame(['default_language' => 'en', 'languages' => [self::EN]], $this->served($tenant->refresh()));

        // A new default is turned on with it.
        Livewire::test(Languages::class)
            ->set('data.default_language', 'fr')
            ->assertSet('data.languages.fr', true)
            ->assertFormFieldIsDisabled('languages.fr')
            ->assertFormFieldIsEnabled('languages.en')
            ->call('save');

        // Default first, as the app reads it.
        $this->assertSame(['default_language' => 'fr', 'languages' => [self::FR, self::EN]], $this->served($tenant->refresh()));

        // The service refuses an empty set and a default that is off.
        $this->assertThrows(fn () => ClientLanguages::allow($tenant, [], 'en'), InvalidArgumentException::class, 'Keep at least one language on.');
        $this->assertThrows(fn () => ClientLanguages::allow($tenant, ['en'], 'ar'), InvalidArgumentException::class, 'Your default language must be on.');
        $this->assertSame('fr', $tenant->refresh()->default_language);
    }

    public function test_text_in_a_language_turned_off_is_kept_and_back_when_it_is_turned_on(): void
    {
        $tenant = $this->client([self::EN, self::FR], 'en');
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['store' => ['delivery_eta_text' => ['en' => 'Delivery in 60 minutes', 'fr' => 'Livraison en 60 minutes']]]]);

        ClientLanguages::allow($tenant, ['en'], 'en');
        $this->signInAgain();

        // French has no field while it is off; saving the page keeps the French text.
        Livewire::test(StoreDetails::class)
            ->assertFormFieldDoesNotExist('store.delivery_eta_text.fr')
            ->set('data.store.delivery_eta_text.en', 'Delivery in 45 minutes')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['en' => 'Delivery in 45 minutes', 'fr' => 'Livraison en 60 minutes'], AppConfiguration::where('tenant_id', $tenant->id)->sole()->config['store']['delivery_eta_text']);
        $this->assertSame([self::EN], $this->served($tenant)['languages']);

        ClientLanguages::allow($tenant->refresh(), ['en', 'fr'], 'en');
        $this->signInAgain();

        Livewire::test(StoreDetails::class)
            ->assertFormFieldExists('store.delivery_eta_text.fr')
            ->assertSet('data.store.delivery_eta_text.fr', 'Livraison en 60 minutes');
    }

    // ---------- Reading the store ----------

    public function test_french_spanish_and_italian_appear_when_the_store_publishes_them(): void
    {
        $this->publishes(['fr' => 'Français', 'es' => 'Español', 'it' => 'Italiano', 'pt' => 'Português']);
        $tenant = $this->client(null, null);

        // Nothing allowed yet: the first read turns on every language the app supports.
        $this->assertSame([
            'default_language' => 'fr',
            'languages' => [self::FR, ['code' => 'es', 'name' => 'Español'], ['code' => 'it', 'name' => 'Italiano']],
        ], $this->served($tenant));

        Livewire::test(Languages::class)
            ->assertFormSet(['languages' => ['fr' => true, 'es' => true, 'it' => true, 'pt' => false], 'default_language' => 'fr'])
            ->assertFormFieldIsDisabled('languages.pt')
            ->assertSee('Not supported in the app yet');

        foreach (['fr', 'es', 'it'] as $code) {
            $this->assertSame('ltr', ClientLanguages::direction($code));
        }
        $this->assertSame('rtl', ClientLanguages::direction('ar'));
    }

    public function test_refreshing_keeps_the_clients_choices(): void
    {
        $tenant = $this->client([self::EN, self::AR], 'ar');

        $this->publishes(['en' => 'English', 'fr' => 'Français', 'es' => 'Español']);

        // Arabic is no longer published: off. French and Spanish are new: off until turned on.
        Livewire::test(Languages::class)
            ->assertFormSet(['languages' => ['en' => true, 'ar' => true]])
            ->assertSee('haven\'t been read yet')
            ->callAction('refreshFromStore')
            ->assertNotified('Languages read from your store')
            ->assertFormSet(['languages' => ['en' => true, 'fr' => false, 'es' => false], 'default_language' => 'en'])
            ->assertDontSee('haven\'t been read yet');

        $this->assertSame(['default_language' => 'en', 'languages' => [self::EN]], $this->served($tenant->refresh()));

        // The store can't be reached: nothing changes.
        $this->store->settings = null;

        Livewire::test(Languages::class)
            ->callAction('refreshFromStore')
            ->assertNotified('Your store can\'t be reached');

        $this->assertSame([self::EN], $tenant->refresh()->languages);
    }

    public function test_staff_can_still_turn_on_every_store_language(): void
    {
        $tenant = $this->client([self::EN], 'en');
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->callFormComponentAction('languages', 'languagesFromStore')
            ->assertFormSet(['languages' => ['en', 'ar', 'fr'], 'default_language' => 'en']);

        $this->assertSame([self::EN, self::AR, self::FR], $tenant->refresh()->languages);
        $this->assertSame([self::EN, self::AR, self::FR, ['code' => 'de', 'name' => 'Deutsch']], $tenant->store_languages);
    }

    // ---------- Editors follow the allowed set ----------

    public function test_editors_and_the_preview_switch_show_only_allowed_languages(): void
    {
        $tenant = $this->client([self::EN, self::AR, self::FR], 'en');

        Livewire::test(StoreDetails::class)
            ->assertFormFieldExists('store.delivery_eta_text.ar')
            ->assertFormFieldExists('store.delivery_eta_text.fr');

        ClientLanguages::allow($tenant, ['en', 'fr'], 'en');
        $this->signInAgain();

        Livewire::test(StoreDetails::class)
            ->assertFormFieldExists('store.delivery_eta_text.fr')
            ->assertFormFieldDoesNotExist('store.delivery_eta_text.ar');

        // Card 9.4: the switch that lists languages is the preview's own outside the editors.
        Livewire::test(HomeScreenPreview::class, ['sections' => [], 'followsEditor' => false])
            ->assertSeeHtmlInOrder(['English', 'Français'])
            ->assertDontSeeHtml('العربية')
            ->call('setLocale', 'ar')
            ->assertSet('locale', 'en');
    }

    public function test_every_supported_language_has_the_apps_own_words(): void
    {
        $keys = fn (array $words): array => array_keys(Arr::dot($words));
        $english = $keys(trans('storefront', [], 'en'));

        foreach (array_keys(ClientLanguages::supported()) as $code) {
            $this->assertSame($english, $keys(trans('storefront', [], $code)), "lang/{$code}/storefront.php");
        }

        $this->assertSame('Commencer', ClientLanguages::translation('storefront.welcome.button_label', 'fr'));
        $this->assertSame('Empezar', ClientLanguages::translation('storefront.welcome.button_label', 'es'));
        $this->assertSame('Inizia', ClientLanguages::translation('storefront.welcome.button_label', 'it-IT'));
    }
}
