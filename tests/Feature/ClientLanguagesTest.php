<?php

namespace Tests\Feature;

use App\Filament\Forms\Components\LocalizedTextInput;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Jobs\SyncClientLanguages;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Home\HomeTabPublisher;
use App\Services\Home\InvalidSectionsException;
use App\Services\Welcome\InvalidWelcomeScreensException;
use App\Services\Welcome\WelcomePublisher;
use App\Support\LocalizedText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.18: a client's languages (stored on the client, from the store's supported languages, staff
 * can edit them) and text in those languages (the localized_text map, default language required).
 */
class ClientLanguagesTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const EN = ['code' => 'en', 'name' => 'English'];

    private const AR = ['code' => 'ar', 'name' => 'العربية'];

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->store = new FakeCommerceProvider;
        $this->store->settings = new StoreSettings('AED', 'AE', languages: [new StoreLanguage('ar', 'العربية'), new StoreLanguage('de', 'Deutsch'), new StoreLanguage('en', 'English')]);
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    private function tenant(array $attributes = []): Tenant
    {
        return Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake', ...$attributes]);
    }

    public function test_a_client_without_stored_languages_is_english_only(): void
    {
        $tenant = $this->tenant();

        $this->assertSame([self::EN], $tenant->contentLanguages());
        $this->assertSame('en', $tenant->defaultLanguage());
    }

    public function test_connecting_the_store_fills_the_languages_only_while_none_are_stored(): void
    {
        $tenant = $this->tenant();

        $tenant->forceFill(['shopify_connected_at' => now()])->save();

        $tenant->refresh();
        $this->assertSame([self::AR, self::EN], $tenant->languages);
        $this->assertSame('ar', $tenant->default_language);

        // A reconnect keeps the stored set (staff may have edited it; they refresh it on the Client form).
        $tenant->forceFill(['languages' => [self::EN, self::AR], 'default_language' => 'en'])->save();
        $this->store->settings = new StoreSettings('EUR', 'DE', languages: [new StoreLanguage('de', 'Deutsch'), new StoreLanguage('en-GB', 'English (UK)')]);
        $tenant->forceFill(['shopify_connected_at' => now()->addMinute()])->save();

        $tenant->refresh();
        $this->assertSame([self::EN, self::AR], $tenant->languages);
        $this->assertSame('en', $tenant->default_language);

        // With none stored, a reconnect reads them. A store whose primary language the app doesn't
        // support: the first supported one is the default.
        $tenant->forceFill(['languages' => null, 'default_language' => null])->save();
        $tenant->forceFill(['shopify_connected_at' => now()->addMinutes(2)])->save();

        $tenant->refresh();
        $this->assertSame([['code' => 'en-GB', 'name' => 'English (UK)']], $tenant->languages);
        $this->assertSame('en-GB', $tenant->defaultLanguage());
    }

    public function test_a_store_offering_none_of_the_supported_languages_changes_nothing(): void
    {
        $this->store->settings = new StoreSettings('EUR', 'DE', languages: [new StoreLanguage('de', 'Deutsch')]);
        $tenant = $this->tenant();

        $tenant->forceFill(['shopify_connected_at' => now()])->save();

        $this->assertNull($tenant->refresh()->languages);
        $this->assertSame([self::EN], $tenant->contentLanguages());
    }

    public function test_the_language_job_leaves_a_stored_set_alone(): void
    {
        $tenant = $this->tenant(['languages' => [self::EN], 'default_language' => 'en']);

        (new SyncClientLanguages($tenant->id))->handle(app(ClientLanguages::class));

        $this->assertSame([self::EN], $tenant->refresh()->languages);
    }

    public function test_the_supported_languages_are_listed_in_one_place(): void
    {
        // Card 9.2: English, Arabic, French, Spanish and Italian.
        $this->assertSame(['en' => 'English', 'ar' => 'العربية', 'fr' => 'Français', 'es' => 'Español', 'it' => 'Italiano'], ClientLanguages::supported());
        $this->assertTrue(ClientLanguages::isSupported('fr'));
        $this->assertTrue(ClientLanguages::isSupported('en-GB'));
        $this->assertFalse(ClientLanguages::isSupported('de'));
        $this->assertSame(['ar', 'en'], array_column(ClientLanguages::offered($this->store->settings->languages)['languages'], 'code'));

        $this->getJson('/api/v1/catalog/products', ['X-App-Key' => $this->tenant()->app_key, 'Accept-Language' => 'fr-FR'])->assertOk();
        $this->assertSame('fr', $this->store->context->language);
    }

    public function test_staff_edit_the_languages_and_default_on_the_client_form(): void
    {
        $tenant = $this->tenant(['languages' => [self::AR, self::EN], 'default_language' => 'ar']);
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->assertFormSet(['languages' => ['ar', 'en'], 'default_language' => 'ar'])
            ->fillForm(['languages' => ['en', 'ar'], 'default_language' => 'en'])
            ->call('save')
            ->assertHasNoFormErrors();

        $tenant->refresh();
        $this->assertSame([self::EN, self::AR], $tenant->languages);
        $this->assertSame('en', $tenant->default_language);

        // The default must be one of the languages, and there is at least one.
        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->fillForm(['languages' => ['en'], 'default_language' => 'ar'])
            ->call('save')
            ->assertHasFormErrors(['default_language']);
        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->fillForm(['languages' => []])
            ->call('save')
            ->assertHasFormErrors(['languages']);
        $this->assertSame('en', $tenant->refresh()->default_language);
    }

    public function test_saving_the_client_form_untouched_keeps_the_store_languages_pending(): void
    {
        $tenant = $this->tenant();
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->assertFormSet(['languages' => ['en'], 'default_language' => 'en'])
            ->fillForm(['name' => 'Acme Store'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($tenant->refresh()->languages);
    }

    public function test_staff_can_take_the_languages_from_the_store(): void
    {
        $tenant = $this->tenant(['languages' => [self::EN], 'default_language' => 'en']);
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->callFormComponentAction('languages', 'languagesFromStore')
            ->assertFormSet(['languages' => ['ar', 'en'], 'default_language' => 'ar']);

        $this->assertSame([self::AR, self::EN], $tenant->refresh()->languages);
    }

    public function test_clients_cannot_see_or_change_their_languages(): void
    {
        $tenant = $this->tenant(['languages' => [self::EN], 'default_language' => 'en']);
        $this->actingAs($this->makeClient($tenant));

        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->assertFormFieldIsHidden('languages')
            ->assertFormFieldIsHidden('default_language')
            ->set('data.languages', ['ar'])
            ->set('data.default_language', 'ar')
            ->call('save');

        $tenant->refresh();
        $this->assertSame([self::EN], $tenant->languages);
        $this->assertSame('en', $tenant->default_language);
    }

    public function test_text_is_a_map_without_empty_languages(): void
    {
        $this->assertSame(['fr' => 'Bonjour', 'en' => 'Hello'], LocalizedTextInput::toContract(['fr' => ' Bonjour ', 'en' => 'Hello', 'ar' => '  ', 'de' => null]));
        $this->assertSame(['ar' => 'مرحبا'], LocalizedTextInput::toContract(['en' => '', 'ar' => 'مرحبا']));
        $this->assertNull(LocalizedTextInput::toContract(['en' => null, 'ar' => '']));

        $this->assertSame('Bonjour', LocalizedText::pick(['fr' => 'Bonjour', 'en' => 'Hello'], 'ar', 'fr'));
        $this->assertSame('Hello', LocalizedText::pick(['en' => 'Hello'], 'ar', 'fr'));
    }

    public function test_home_sections_need_the_clients_default_language(): void
    {
        $tenant = $this->tenant(['languages' => [self::AR, self::EN], 'default_language' => 'ar', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $tab = HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active', 'sections' => []]);
        $rail = ['id' => 'sec_rail', 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => 'New arrivals'], 'source' => ['type' => 'newest'], 'limit' => 10,
        ]];

        try {
            app(HomeTabPublisher::class)->saveDraft($tab, [$rail], $tenant->theme);
            $this->fail('A text without the default language was saved.');
        } catch (InvalidSectionsException $exception) {
            $this->assertSame([['section' => 0, 'path' => ['props', 'title', 'ar'], 'message' => 'Add this text in العربية.']], $exception->errors);
        }

        $rail['props']['title'] = ['ar' => 'وصل حديثاً'];
        app(HomeTabPublisher::class)->saveDraft($tab, [$rail], $tenant->theme);
        $this->assertSame(['ar' => 'وصل حديثاً'], $tab->refresh()->draft_sections[0]['props']['title']);
    }

    public function test_welcome_screens_need_the_clients_default_language(): void
    {
        $tenant = $this->tenant(['languages' => [self::AR], 'default_language' => 'ar']);
        $document = json_decode(file_get_contents(base_path('contracts/fixtures/welcome-v1/arabic-only.json')), true);
        unset($document['ok']);

        app(WelcomePublisher::class)->saveDraft($tenant, $document);
        $this->assertSame($document, $tenant->refresh()->welcome_screens_draft);

        $tenant->forceFill(['languages' => [self::EN, self::AR], 'default_language' => 'en'])->save();

        try {
            app(WelcomePublisher::class)->saveDraft($tenant, $document);
            $this->fail('Welcome screens without the default language were saved.');
        } catch (InvalidWelcomeScreensException $exception) {
            $this->assertSame(['screens', 0, 'title', 'en'], $exception->errors[0]['path']);
            $this->assertSame('Add this text in English.', $exception->errors[0]['message']);
            $this->assertCount(3, $exception->errors);
        }
    }

    public function test_the_delivery_time_is_stored_as_a_map_in_the_default_language(): void
    {
        $tenant = $this->tenant(['languages' => [self::AR, self::EN], 'default_language' => 'ar']);
        $this->actingAs($this->makeClient($tenant));

        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.en', 'Delivery in 60 minutes')
            ->call('save')
            ->assertHasErrors(['data.store.delivery_eta_text.ar']);

        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.en', 'Delivery in 60 minutes')
            ->set('data.store.delivery_eta_text.ar', 'التوصيل خلال 60 دقيقة')
            ->call('save')
            ->assertHasNoErrors();

        $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])
            ->assertJsonPath('config.store.delivery_eta_text', ['ar' => 'التوصيل خلال 60 دقيقة', 'en' => 'Delivery in 60 minutes']);
    }

    public function test_the_migration_turns_stored_text_into_maps(): void
    {
        $tenant = $this->tenant(['theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $old = ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => [[
            'image' => ['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'hero', 'alt' => ['en' => 'A dress', 'ar' => null]],
            'title' => ['en' => 'Summer', 'ar' => 'الصيف'],
            'subtitle' => ['en' => 'New in', 'ar' => ''],
            'badge' => ['en' => '', 'ar' => null],
        ]]]];
        $tab = HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active', 'sections' => [$old], 'draft_sections' => [$old]]);
        $tenant->forceFill(['welcome_screens' => ['version' => 1, 'enabled' => true, 'preset' => 'single_hero', 'screens' => [[
            'image' => ['url' => 'https://cdn.example.com/w.jpg', 'ratio' => 'welcome'],
            'title' => ['en' => 'Welcome', 'ar' => null], 'text' => ['en' => 'Hi', 'ar' => 'أهلاً'], 'button_label' => ['en' => 'Start', 'ar' => null],
        ]]]])->save();
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['store' => ['delivery_eta_text' => ['en' => 'Fast', 'ar' => null]]]]);

        (require database_path('migrations/2026_12_10_100100_store_localized_text_as_language_maps.php'))->up();

        $slide = $tab->refresh()->sections[0]['props']['slides'][0];
        $this->assertSame(['url' => 'https://cdn.example.com/a.jpg', 'ratio' => 'hero', 'alt' => ['en' => 'A dress']], $slide['image']);
        $this->assertSame(['en' => 'Summer', 'ar' => 'الصيف'], $slide['title']);
        $this->assertSame(['en' => 'New in'], $slide['subtitle']);
        $this->assertArrayNotHasKey('badge', $slide);
        $this->assertSame($tab->sections, $tab->draft_sections);

        $screen = $tenant->refresh()->welcome_screens['screens'][0];
        $this->assertSame([['en' => 'Welcome'], ['en' => 'Hi', 'ar' => 'أهلاً'], ['en' => 'Start']], [$screen['title'], $screen['text'], $screen['button_label']]);
        $this->assertSame(['en' => 'Fast'], AppConfiguration::where('tenant_id', $tenant->id)->sole()->config['store']['delivery_eta_text']);

        $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->assertJsonPath('sections.0.props.slides.0.title', ['en' => 'Summer', 'ar' => 'الصيف']);
    }
}
