<?php

namespace Tests\Feature\Filament;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\WelcomeScreens;
use App\Livewire\HomeScreenPreview;
use App\Livewire\WelcomeScreensPreview;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\ClientLanguages;
use App\Services\Commerce\CommerceManager;
use App\Services\EditingLanguage;
use App\Services\Home\LegacyBlockConverter;
use App\Services\Welcome\WelcomeEditor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.18, item 3: text inputs follow the client's languages. One input per language, named in
 * the language itself ("Message (العربية)"), just "Message" for a one-language client; the default
 * language first and the only required one; lang/dir per language; no fixed English or Arabic in
 * labels, help text or the preview language switch.
 */
class ClientLanguageFieldsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const EN = ['code' => 'en', 'name' => 'English'];

    private const AR = ['code' => 'ar', 'name' => 'العربية'];

    private const FR = ['code' => 'fr', 'name' => 'Français'];

    private const MESSAGE = 'data.sections.bar.data.props.messages.m1.text';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => []]]])]);
        $this->setUpPortal();
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
        config(['yottocode.supported_languages' => ['en' => 'English', 'ar' => 'العربية', 'fr' => 'Français']]);
    }

    /**
     * @param  list<array{code: string, name: string}>|null  $languages  null: none stored (English only)
     */
    private function client(?array $languages, ?string $default = null): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            // Card 8.8: these tests edit the one Home screen.
            'home_layout_mode' => HomeLayoutMode::Single,
            'languages' => $languages,
            'default_language' => $default ?? $languages[0]['code'] ?? null,
        ]);
        $tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();

        $this->actingAs($this->makeClient($tenant));

        return $tenant;
    }

    /** The Home screen editor with one announcement bar whose message is $text. */
    private function homeWithBar(array $text): Testable
    {
        return Livewire::test(HomeScreen::class)
            ->set('data.sections', [])
            ->set('data.sections.bar', ['type' => 'announcement_bar', 'data' => ['id' => 'sec_bar', 'visible' => true, 'props' => [
                'messages' => ['m1' => ['text' => $text, 'link' => ['type' => null, 'value' => null]]],
            ]]]);
    }

    private function savedMessage(Tenant $tenant): mixed
    {
        return HomeTab::where('tenant_id', $tenant->id)->sole()->draft_sections[0]['props']['messages'][0]['text'];
    }

    // ---------- Home screen ----------

    public function test_an_english_only_client_gets_one_field_without_a_language_name(): void
    {
        $tenant = $this->client(null);

        $page = $this->homeWithBar(['en' => 'Free delivery'])
            ->assertSee('Message')
            ->assertDontSee('Message (English)')
            ->assertDontSee('العربية')
            ->assertDontSee('Arabic')
            ->assertSeeHtml('="'.self::MESSAGE.'.en"')
            ->assertDontSeeHtml(self::MESSAGE.'.ar');

        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['en' => 'Free delivery'], $this->savedMessage($tenant));

        // Required: an empty message is refused on the one field there is.
        $this->homeWithBar(['en' => ''])->call('save')->assertHasErrors([self::MESSAGE.'.en']);
    }

    public function test_an_english_and_arabic_client_gets_two_fields_with_english_required(): void
    {
        $tenant = $this->client([self::EN, self::AR]);

        $page = $this->homeWithBar(['en' => 'Free delivery', 'ar' => 'توصيل مجاني'])
            // Card 9.4: editing English, its input is just "Message"; Arabic's is hidden, named with its language.
            ->assertSeeHtmlInOrder(['Message', 'Message (العربية)', 'Optional'])
            ->assertSeeHtml('="'.self::MESSAGE.'.en"')
            ->assertSeeHtml('="'.self::MESSAGE.'.ar"')
            ->assertSeeHtml('dir="rtl" lang="ar"')
            ->assertSeeHtml('dir="ltr" lang="en"');

        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['en' => 'Free delivery', 'ar' => 'توصيل مجاني'], $this->savedMessage($tenant));

        // Arabic only is refused: English is the default language.
        $this->homeWithBar(['en' => '', 'ar' => 'توصيل مجاني'])->call('save')->assertHasErrors([self::MESSAGE.'.en']);

        // English alone is fine: Arabic is optional.
        $this->homeWithBar(['en' => 'Free delivery', 'ar' => ''])->call('save')->assertHasNoErrors();
        $this->assertSame(['en' => 'Free delivery'], $this->savedMessage($tenant));
    }

    public function test_an_arabic_only_client_gets_one_right_to_left_field_that_is_required(): void
    {
        $tenant = $this->client([self::AR]);

        $page = $this->homeWithBar(['ar' => 'توصيل مجاني'])
            ->assertSee('Message')
            ->assertDontSee('Message (العربية)')
            ->assertDontSee('English')
            ->assertSeeHtml('="'.self::MESSAGE.'.ar"')
            ->assertDontSeeHtml(self::MESSAGE.'.en"')
            ->assertSeeHtml('dir="rtl" lang="ar"');

        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['ar' => 'توصيل مجاني'], $this->savedMessage($tenant));

        $this->homeWithBar(['ar' => ''])->call('save')->assertHasErrors([self::MESSAGE.'.ar']);
    }

    public function test_a_french_and_english_client_gets_french_first_and_required(): void
    {
        $tenant = $this->client([self::FR, self::EN]);

        $page = $this->homeWithBar(['fr' => 'Livraison offerte', 'en' => 'Free delivery'])
            ->assertSeeHtmlInOrder(['Message', 'Message (English)', 'Optional'])
            ->assertSeeHtml('dir="ltr" lang="fr"')
            ->assertSee('Every text needs Français; English is optional.');

        $page->call('save')->assertHasNoErrors();
        $this->assertSame(['fr' => 'Livraison offerte', 'en' => 'Free delivery'], $this->savedMessage($tenant));

        $this->homeWithBar(['fr' => '', 'en' => 'Free delivery'])->call('save')->assertHasErrors([self::MESSAGE.'.fr']);
    }

    public function test_text_in_a_language_the_client_no_longer_has_is_kept_on_save(): void
    {
        $tenant = $this->client([self::EN]);

        $this->homeWithBar(['en' => 'Free delivery', 'ar' => 'توصيل مجاني'])
            ->assertDontSeeHtml(self::MESSAGE.'.ar"')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['en' => 'Free delivery', 'ar' => 'توصيل مجاني'], $this->savedMessage($tenant));
    }

    public function test_an_optional_text_left_only_in_a_removed_language_can_be_cleared(): void
    {
        // E.g. an Arabic-only client whose row title came in English (a preset, a copied tab, English removed).
        $tenant = $this->client([self::AR]);

        Livewire::test(HomeScreen::class)
            ->set('data.sections', [])
            ->set('data.sections.rail', ['type' => 'product_rail', 'data' => ['id' => 'sec_rail', 'visible' => true, 'props' => [
                'title' => ['en' => 'New arrivals', 'ar' => ''],
                'source' => ['type' => 'newest'],
                'limit' => 10,
            ]]])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertArrayNotHasKey('title', HomeTab::where('tenant_id', $tenant->id)->sole()->draft_sections[0]['props']);

        // A required text empty in every client language is reported on the visible field.
        $this->homeWithBar(['en' => 'Free delivery', 'ar' => ''])->call('save')->assertHasErrors([self::MESSAGE.'.ar']);
    }

    public function test_old_text_gets_the_default_language(): void
    {
        $converter = app(LegacyBlockConverter::class);

        $rail = $converter->convert([['type' => 'new_releases', 'data' => ['title' => 'وصل حديثاً', 'limit' => '12']]], [], 'ar')[0];
        $this->assertSame(['ar' => 'وصل حديثاً'], $rail['props']['title']);

        $rail = $converter->convert([['type' => 'new_releases', 'data' => ['title' => ['en' => 'New in'], 'limit' => '12']]], [], 'fr')[0];
        $this->assertSame(['fr' => 'New in', 'en' => 'New in'], $rail['props']['title']);
    }

    public function test_help_text_names_no_language(): void
    {
        $this->client([self::EN, self::AR]);

        Livewire::test(HomeScreen::class)
            ->set('data.sections', [])
            ->set('data.sections.pair', ['type' => 'banner_pair', 'data' => ['id' => 'sec_pair', 'visible' => true, 'props' => ['items' => ['a' => [], 'b' => []]]]])
            ->assertSee('The first banner sits on the left in left-to-right languages and on the right in right-to-left ones.')
            ->assertDontSee('in English')
            ->assertDontSee('in Arabic');
    }

    public function test_the_preview_switch_lists_the_clients_languages(): void
    {
        $this->client([self::FR, self::EN, self::AR]);

        // Card 9.4: in the editors the phone follows the "Editing:" switch (no switch of its own).
        Livewire::test(HomeScreenPreview::class, ['sections' => []])
            ->assertSet('locale', 'fr')
            ->assertDontSeeHtml('yc-preview-locale"')
            ->dispatch(EditingLanguage::EVENT, language: 'ar')
            ->assertSet('locale', 'ar')
            ->assertSeeHtml('dir="rtl"')
            ->dispatch(EditingLanguage::EVENT, language: 'de')
            ->assertSet('locale', 'fr');

        Livewire::test(WelcomeScreensPreview::class)
            ->assertSet('locale', 'fr')
            ->dispatch(EditingLanguage::EVENT, language: 'en')
            ->assertSet('locale', 'en');

        // Elsewhere (a template's or tab's preview) the phone keeps its own switch, in the client's order.
        Livewire::test(HomeScreenPreview::class, ['sections' => [], 'followsEditor' => false])
            ->assertSeeHtmlInOrder(['Français', 'English', 'العربية'])
            ->call('setLocale', 'ar')
            ->assertSet('locale', 'ar');
    }

    public function test_a_one_language_client_has_no_preview_switch(): void
    {
        $this->client([self::AR]);

        Livewire::test(HomeScreenPreview::class, ['sections' => []])
            ->assertSet('locale', 'ar')
            ->assertDontSeeHtml('aria-label="Preview language"')
            ->assertSeeHtml('dir="rtl"')
            ->call('setLocale', 'en')
            ->assertSet('locale', 'ar');
    }

    // ---------- Welcome screens ----------

    public function test_welcome_screens_follow_the_clients_languages(): void
    {
        $tenant = $this->client([self::AR]);

        $page = Livewire::test(WelcomeScreens::class)
            ->call('choosePreset', 'single_hero')
            ->assertSee(['Title', 'Button label'])
            ->assertDontSee('Title (العربية)')
            ->assertDontSee('English')
            ->assertSeeHtml('="data.screens.0.title.ar"')
            ->assertDontSeeHtml('data.screens.0.title.en"')
            ->assertSet('data.screens.0.button_label', ['ar' => 'ابدأ الآن']);

        $this->assertSame(['ar' => 'ابدأ الآن'], WelcomeEditor::defaultButtonLabel($tenant));
    }

    public function test_built_in_text_is_in_the_default_language_even_without_a_translation(): void
    {
        config(['yottocode.supported_languages' => [...config('yottocode.supported_languages'), 'de' => 'Deutsch']]);
        $german = Tenant::create(['name' => 'Berlin', 'status' => 'active', 'languages' => [['code' => 'de', 'name' => 'Deutsch'], self::EN], 'default_language' => 'de']);
        $french = Tenant::create(['name' => 'Paris', 'status' => 'active', 'languages' => [self::FR, self::EN], 'default_language' => 'fr']);
        $both = Tenant::create(['name' => 'Dubai', 'status' => 'active', 'languages' => [self::AR, self::EN], 'default_language' => 'ar']);

        // Without the app's words in German, German gets the English text, so the label can be saved as it is.
        $this->assertSame(['de' => 'Get started', 'en' => 'Get started'], WelcomeEditor::defaultButtonLabel($german));
        $this->assertSame(['fr' => 'Commencer', 'en' => 'Get started'], WelcomeEditor::defaultButtonLabel($french));
        $this->assertSame(['ar' => 'ابدأ الآن', 'en' => 'Get started'], WelcomeEditor::defaultButtonLabel($both));
        $this->assertSame(['en' => 'Get started'], WelcomeEditor::defaultButtonLabel());
        $this->assertTrue(WelcomeEditor::isDefaultButtonLabel(['en' => 'Get started', 'ar' => 'ابدأ الآن'], $both));
    }

    // ---------- Store details ----------

    public function test_the_delivery_time_follows_the_clients_languages(): void
    {
        $tenant = $this->client([self::FR, self::EN]);

        $this->get('/admin/store-details')->assertOk()
            ->assertSeeInOrder(['Editing:', 'Delivery time', 'Delivery time (English)'])
            ->assertDontSee('Arabic');

        Livewire::test(StoreDetails::class)
            ->assertFormFieldExists('store.delivery_eta_text.fr')
            ->assertFormFieldExists('store.delivery_eta_text.en')
            ->assertFormFieldDoesNotExist('store.delivery_eta_text.ar')
            ->set('data.store.delivery_eta_text.en', 'Delivery in 60 minutes')
            ->call('save')
            ->assertHasErrors(['data.store.delivery_eta_text.fr' => 'required_with']);

        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.fr', 'Livraison en 60 minutes')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['fr' => 'Livraison en 60 minutes'], AppConfiguration::where('tenant_id', $tenant->id)->sole()->config['store']['delivery_eta_text']);
    }

    public function test_store_details_save_with_the_delivery_time_left_only_in_a_removed_language(): void
    {
        $tenant = $this->client([self::AR]);
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['store' => ['delivery_eta_text' => ['en' => 'Delivery in 60 minutes']]]]);

        Livewire::test(StoreDetails::class)
            ->assertFormFieldDoesNotExist('store.delivery_eta_text.en')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertArrayNotHasKey('store', AppConfiguration::where('tenant_id', $tenant->id)->sole()->config);
    }

    public function test_an_english_only_client_sees_one_delivery_field(): void
    {
        $this->client(null);

        $this->get('/admin/store-details')->assertOk()
            ->assertSee('Delivery time')
            ->assertDontSee('Delivery time (English)')
            ->assertDontSee('Arabic');

        Livewire::test(StoreDetails::class)
            ->assertFormFieldExists('store.delivery_eta_text.en')
            ->assertFormFieldDoesNotExist('store.delivery_eta_text.ar');
    }

    public function test_language_direction_by_code(): void
    {
        foreach (['ar', 'he', 'fa', 'ur', 'ar-AE'] as $code) {
            $this->assertSame('rtl', ClientLanguages::direction($code), $code);
        }

        foreach (['en', 'fr', 'en-GB', 'tr'] as $code) {
            $this->assertSame('ltr', ClientLanguages::direction($code), $code);
        }
    }
}
