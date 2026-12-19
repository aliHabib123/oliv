<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\CheckoutOptions;
use App\Filament\Pages\Settings\StoreDetails;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 2.3 split App Settings into Branding, Store details and Checkout options. Storage must not
 * change: same app_configurations.config keys the old page wrote, the same values for the same
 * input, and /v1/app-config reads them as before.
 */
class SettingsPagesTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    /** Every field of the old App Settings page (app/Filament/Pages/AppSettings.php at 2788904). */
    private const OLD_APP_SETTINGS_FIELDS = [
        // Basic tab
        'basic.app_name', 'basic.logo', 'basic.primary_color', 'basic.secondary_color', 'basic.show_brands',
        'basic.use_multiple_home_layouts', 'basic.show_level_0_tabs', 'basic.show_category_selection_screen',
        // Contact Info tab
        'contact.email', 'contact.phone', 'contact.address',
        // Social Media tab
        'social_media.facebook', 'social_media.instagram', 'social_media.twitter', 'social_media.tiktok',
        // Static Pages tab
        'static_pages.privacy_policy', 'static_pages.return_policy', 'static_pages.shipping_policy',
        'static_pages.payment_policy', 'static_pages.about_us',
        // E-commerce tab
        'ecommerce.shipping_promise', 'ecommerce.payment_options_image', 'ecommerce.tabby_enabled',
        'ecommerce.tabby_text', 'ecommerce.tamara_enabled', 'ecommerce.tamara_text',
        // Add-ons tab
        'addons.whatsapp_chat_number',
    ];

    /**
     * Old fields no page writes any more. Card 8.7: tabs at the top of Home and a Home per category are the
     * Top-level categories question (tenants.home_layout_mode, served as /v1/home home_layout); the app never
     * read these two. Values clients already have are left as they are.
     */
    private const RETIRED_FIELDS = ['basic.use_multiple_home_layouts', 'basic.show_level_0_tabs'];

    /** One value per old field, as the old page would have stored it from the same input. */
    private const INPUT = [
        'basic.app_name' => 'Acme',
        'basic.logo' => null,
        'basic.primary_color' => '#112233',
        'basic.secondary_color' => '#ddeeff',
        'basic.show_brands' => false,
        'basic.use_multiple_home_layouts' => true,
        'basic.show_level_0_tabs' => true,
        'basic.show_category_selection_screen' => false,
        'contact.email' => 'hello@acme.test',
        'contact.phone' => '+971500000000',
        'contact.address' => '1 Market St, Dubai',
        'social_media.facebook' => 'https://facebook.com/acme',
        'social_media.instagram' => 'https://instagram.com/acme',
        'social_media.twitter' => 'https://twitter.com/acme',
        'social_media.tiktok' => 'https://tiktok.com/@acme',
        'static_pages.privacy_policy' => 'https://acme.test/privacy',
        'static_pages.return_policy' => 'https://acme.test/returns',
        'static_pages.shipping_policy' => 'https://acme.test/shipping',
        'static_pages.payment_policy' => 'https://acme.test/payment',
        'static_pages.about_us' => 'https://acme.test/about',
        'ecommerce.shipping_promise' => 'Free shipping over AED 200',
        'ecommerce.payment_options_image' => null,
        'ecommerce.tabby_enabled' => true,
        'ecommerce.tabby_text' => 'Split in 4',
        'ecommerce.tamara_enabled' => true,
        'ecommerce.tamara_text' => 'Pay in 3',
        'addons.whatsapp_chat_number' => '+971500000001',
    ];

    /** Keys added on card M3.1 (Grocery extras); stored only when filled. */
    private const M31_FIELDS = [
        'checkout.currency', 'checkout.minimum_order_amount', 'checkout.free_delivery_threshold', 'store.delivery_eta_text',
    ];

    /** Page links added on card 3.5; stored only when filled, https only. */
    private const PAGE_LINK_FIELDS = [
        'static_pages.terms_and_conditions', 'static_pages.faq', 'static_pages.contact_us',
    ];

    private const PAGES = [Branding::class, StoreDetails::class, CheckoutOptions::class];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        // An English and Arabic client (card 3.18: text inputs follow the client's languages).
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en']);
    }

    public function test_the_three_pages_cover_every_old_field_exactly_once(): void
    {
        $fields = array_merge(...array_map(fn (string $page) => $page::fields(), self::PAGES));
        $optional = array_merge(...array_map(fn (string $page) => $page::optionalFields(), self::PAGES));

        $this->assertSame(count($fields), count(array_unique($fields)), 'A field is on two pages.');
        $this->assertEqualsCanonicalizing([...array_diff(self::OLD_APP_SETTINGS_FIELDS, self::RETIRED_FIELDS), ...self::M31_FIELDS, ...self::PAGE_LINK_FIELDS], $fields);
        $this->assertEqualsCanonicalizing([...self::M31_FIELDS, ...self::PAGE_LINK_FIELDS], $optional, 'Only the new fields are left out when empty.');
    }

    public function test_client_pages_load(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/branding')->assertOk()->assertSee('App name')->assertDontSee('Theme');
        $this->get('/admin/store-details')->assertOk()->assertSee('WhatsApp number')->assertSee('Privacy policy')->assertSee('Terms and conditions')->assertSee('FAQ')->assertSee('Contact us')->assertSee('Editing:')->assertSee('Delivery time');
        $this->get('/admin/checkout-options')->assertOk()->assertSee('Shipping promise')->assertSee('Offer Tabby')->assertSee('Minimum order')->assertSee('Free delivery from');
    }

    public function test_saving_all_three_pages_stores_what_the_old_page_stored(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        foreach (self::PAGES as $page) {
            $component = Livewire::test($page);

            foreach (array_intersect($page::fields(), self::OLD_APP_SETTINGS_FIELDS) as $field) {
                $component->set("data.{$field}", self::INPUT[$field]);
            }

            $component->call('save')->assertHasNoErrors();
        }

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;

        $expected = [];
        foreach (Arr::except(self::INPUT, self::RETIRED_FIELDS) as $field => $value) {
            Arr::set($expected, $field, $value);
        }

        $this->assertEquals($expected, $config);

        // The app reads the same shape from /v1/app-config.
        $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $this->assertSame('Acme', $response->json('config.basic.app_name'));
        $this->assertSame('hello@acme.test', $response->json('config.contact.email'));
        $this->assertSame('Split in 4', $response->json('config.ecommerce.tabby_text'));
        $this->assertSame('+971500000001', $response->json('config.addons.whatsapp_chat_number'));
    }

    public function test_each_page_saves_only_its_own_fields(): void
    {
        AppConfiguration::create([
            'tenant_id' => $this->tenant->id,
            'config' => [
                'basic' => ['app_name' => 'Old name', 'show_brands' => true, 'sync_level_0_categories' => true],
                'contact' => ['email' => 'old@acme.test'],
                'ecommerce' => ['shipping_promise' => 'Old promise'],
                'categories' => ['collection_ids' => ['gid://shopify/Collection/1']], // written by onboarding
            ],
        ]);

        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->assertSet('data.basic.app_name', 'Old name')
            ->set('data.basic.app_name', 'New name')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Branding saved');

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;

        $this->assertSame('New name', $config['basic']['app_name']);
        $this->assertTrue($config['basic']['show_brands'], 'Store details field kept.');
        $this->assertTrue($config['basic']['sync_level_0_categories'], 'Onboarding flag kept.');
        $this->assertSame('old@acme.test', $config['contact']['email']);
        $this->assertSame('Old promise', $config['ecommerce']['shipping_promise']);
        $this->assertSame(['gid://shopify/Collection/1'], $config['categories']['collection_ids']);

        Livewire::test(StoreDetails::class)
            ->assertSet('data.contact.email', 'old@acme.test')
            ->set('data.contact.email', 'new@acme.test')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Store details saved');

        Livewire::test(CheckoutOptions::class)
            ->assertSet('data.ecommerce.shipping_promise', 'Old promise')
            ->set('data.ecommerce.shipping_promise', 'Next-day delivery')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Checkout options saved');

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;

        $this->assertSame('New name', $config['basic']['app_name']);
        $this->assertSame('new@acme.test', $config['contact']['email']);
        $this->assertSame('Next-day delivery', $config['ecommerce']['shipping_promise']);
        $this->assertSame(['gid://shopify/Collection/1'], $config['categories']['collection_ids']);
    }

    public function test_pay_later_text_is_dropped_when_turned_off_as_before(): void
    {
        AppConfiguration::create([
            'tenant_id' => $this->tenant->id,
            'config' => ['ecommerce' => ['tabby_enabled' => true, 'tabby_text' => 'Split in 4']],
        ]);

        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CheckoutOptions::class)
            ->set('data.ecommerce.tabby_enabled', false)
            ->call('save')
            ->assertHasNoErrors();

        $ecommerce = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['ecommerce'];

        $this->assertFalse($ecommerce['tabby_enabled']);
        $this->assertArrayNotHasKey('tabby_text', $ecommerce);
    }

    public function test_grocery_extras_round_trip_through_the_portal_and_app_config(): void
    {
        AppConfiguration::create([
            'tenant_id' => $this->tenant->id,
            'config' => ['ecommerce' => ['shipping_promise' => 'Kept'], 'contact' => ['email' => 'kept@acme.test']],
        ]);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CheckoutOptions::class)
            ->set('data.checkout.minimum_order_amount', '60')
            ->set('data.checkout.free_delivery_threshold', '150.5')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.en', '  Delivery in 60 minutes ')
            ->set('data.store.delivery_eta_text.ar', 'التوصيل خلال 60 دقيقة')
            ->call('save')
            ->assertHasNoErrors();

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;

        // No currency picked: AED (2 decimals), stored next to the amounts.
        $this->assertSame(['currency' => 'AED', 'minimum_order_amount' => 6000, 'free_delivery_threshold' => 15050], $config['checkout']);
        $this->assertSame(['delivery_eta_text' => ['en' => 'Delivery in 60 minutes', 'ar' => 'التوصيل خلال 60 دقيقة']], $config['store']);
        $this->assertSame('Kept', $config['ecommerce']['shipping_promise']);

        $response = $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertSame(6000, $response->json('config.checkout.minimum_order_amount'));
        $this->assertSame(15050, $response->json('config.checkout.free_delivery_threshold'));
        $this->assertSame(['en' => 'Delivery in 60 minutes', 'ar' => 'التوصيل خلال 60 دقيقة'], $response->json('config.store.delivery_eta_text'));

        // Reopening the pages shows the amounts in currency units and the text as saved.
        Livewire::test(CheckoutOptions::class)
            ->assertSet('data.checkout.currency', 'AED')
            ->assertSet('data.checkout.minimum_order_amount', '60')
            ->assertSet('data.checkout.free_delivery_threshold', '150.5');
        Livewire::test(StoreDetails::class)
            ->assertSet('data.store.delivery_eta_text.en', 'Delivery in 60 minutes');

        // English only: Arabic is left out (the app falls back to English).
        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.ar', '')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['en' => 'Delivery in 60 minutes'], AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['store']['delivery_eta_text']);

        // Emptying them removes the keys (and their groups) again.
        Livewire::test(CheckoutOptions::class)
            ->set('data.checkout.minimum_order_amount', null)
            ->set('data.checkout.free_delivery_threshold', '')
            ->call('save')
            ->assertHasNoErrors();
        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.en', '')
            ->call('save')
            ->assertHasNoErrors();

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;
        $this->assertArrayNotHasKey('checkout', $config);
        $this->assertArrayNotHasKey('store', $config);
        $this->assertSame('Kept', $config['ecommerce']['shipping_promise']);
        // Only the server-provided checkout keys (card 3.5) are left.
        $this->assertSame(['guest_email', 'return_urls'], array_keys($this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->json('config.checkout')));
    }

    public function test_amounts_use_the_decimals_of_the_store_currency(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        // AED: 2 decimals.
        Livewire::test(CheckoutOptions::class)
            ->assertSet('data.checkout.currency', 'AED')
            ->assertSee('AED')
            ->set('data.checkout.minimum_order_amount', '60.25')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['currency' => 'AED', 'minimum_order_amount' => 6025], AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['checkout']);

        // KWD: 3 decimals, so 10.505 is 10505 fils.
        Livewire::test(CheckoutOptions::class)
            ->set('data.checkout.currency', 'KWD')
            ->set('data.checkout.minimum_order_amount', '10.505')
            ->set('data.checkout.free_delivery_threshold', '25')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(
            ['currency' => 'KWD', 'minimum_order_amount' => 10505, 'free_delivery_threshold' => 25000],
            AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['checkout'],
        );
        $this->assertSame(10505, $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->json('config.checkout.minimum_order_amount'));

        Livewire::test(CheckoutOptions::class)
            ->assertSet('data.checkout.currency', 'KWD')
            ->assertSet('data.checkout.minimum_order_amount', '10.505')
            ->assertSet('data.checkout.free_delivery_threshold', '25')
            ->assertSee('KWD');
    }

    public function test_grocery_extras_are_validated(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CheckoutOptions::class)
            ->set('data.checkout.minimum_order_amount', '-5')
            ->set('data.checkout.free_delivery_threshold', '10.505')
            ->call('save')
            ->assertHasErrors(['data.checkout.minimum_order_amount', 'data.checkout.free_delivery_threshold']);

        // Too many decimals for the currency: 3 is fine for KWD, 4 is not.
        Livewire::test(CheckoutOptions::class)
            ->set('data.checkout.currency', 'KWD')
            ->set('data.checkout.minimum_order_amount', '10.5055')
            ->call('save')
            ->assertHasErrors(['data.checkout.minimum_order_amount'])
            ->assertSee('KWD amounts have at most 3 decimals.');

        Livewire::test(StoreDetails::class)
            ->set('data.store.delivery_eta_text.ar', 'التوصيل خلال 60 دقيقة')
            ->call('save')
            ->assertHasErrors(['data.store.delivery_eta_text.en' => 'required_with']);

        $this->assertNull(AppConfiguration::where('tenant_id', $this->tenant->id)->first()?->config['checkout'] ?? null);
    }

    public function test_page_links_round_trip_through_store_details_and_app_config(): void
    {
        AppConfiguration::create([
            'tenant_id' => $this->tenant->id,
            'config' => ['static_pages' => ['privacy_policy' => 'https://acme.test/privacy', 'about_us' => null]],
        ]);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(StoreDetails::class)
            ->set('data.static_pages.terms_and_conditions', 'https://acme.test/terms')
            ->set('data.static_pages.faq', 'https://acme.test/help/faq?lang=en')
            ->set('data.static_pages.contact_us', 'https://acme.test/contact')
            ->call('save')
            ->assertHasNoErrors();

        $pages = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['static_pages'];
        $this->assertSame([
            'privacy_policy' => 'https://acme.test/privacy',
            'return_policy' => null,
            'shipping_policy' => null,
            'payment_policy' => null,
            'about_us' => null,
            'terms_and_conditions' => 'https://acme.test/terms',
            'faq' => 'https://acme.test/help/faq?lang=en',
            'contact_us' => 'https://acme.test/contact',
        ], $pages, 'New links come after the existing ones.');

        $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('config.static_pages.terms_and_conditions', 'https://acme.test/terms')
            ->assertJsonPath('config.static_pages.faq', 'https://acme.test/help/faq?lang=en')
            ->assertJsonPath('config.static_pages.contact_us', 'https://acme.test/contact');

        Livewire::test(StoreDetails::class)->assertSet('data.static_pages.faq', 'https://acme.test/help/faq?lang=en');

        // Emptying one removes its key; the others stay.
        Livewire::test(StoreDetails::class)
            ->set('data.static_pages.faq', '')
            ->call('save')
            ->assertHasNoErrors();

        $pages = $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->json('config.static_pages');
        $this->assertArrayNotHasKey('faq', $pages);
        $this->assertSame('https://acme.test/terms', $pages['terms_and_conditions']);
        $this->assertSame('https://acme.test/contact', $pages['contact_us']);
    }

    public function test_page_links_must_be_https_urls(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        // Card 3.8: the five older links too.
        $fields = array_map(fn (string $field) => "data.{$field}", [...self::PAGE_LINK_FIELDS, ...array_filter(
            array_keys(self::INPUT),
            fn (string $field) => str_starts_with($field, 'static_pages.'),
        )]);
        $this->assertCount(8, $fields);

        foreach (['http://acme.test/terms', 'acme.test/terms', 'javascript:alert(1)', 'ftp://acme.test/terms', 'https://'.str_repeat('a', 250).'.test'] as $bad) {
            $component = Livewire::test(StoreDetails::class);

            foreach ($fields as $field) {
                $component->set($field, $bad);
            }

            $component->call('save')->assertHasErrors($fields);
        }

        Livewire::test(StoreDetails::class)
            ->set('data.static_pages.privacy_policy', 'http://acme.test/privacy')
            ->call('save')
            ->assertHasErrors(['data.static_pages.privacy_policy'])
            ->assertSee('Use a secure link that starts with https://.');

        Livewire::test(StoreDetails::class)
            ->set('data.static_pages.terms_and_conditions', 'http://acme.test/terms')
            ->call('save')
            ->assertSee('Use a secure link that starts with https://.');

        $this->assertArrayNotHasKey('terms_and_conditions', AppConfiguration::where('tenant_id', $this->tenant->id)->first()?->config['static_pages'] ?? []);
    }

    public function test_app_config_never_serves_a_page_link_that_is_not_https(): void
    {
        AppConfiguration::create([
            'tenant_id' => $this->tenant->id,
            'config' => ['static_pages' => [
                'privacy_policy' => 'http://acme.test/privacy',
                'return_policy' => 'https://acme.test/returns',
                'shipping_policy' => 'acme.test/shipping',
                'payment_policy' => null,
                'about_us' => 'javascript:alert(1)',
                'terms_and_conditions' => 'http://acme.test/terms',
                'faq' => 'https://acme.test/faq',
                'contact_us' => ['en' => 'https://acme.test/contact'],
            ]],
        ]);

        $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('config.static_pages', [
                'privacy_policy' => null,
                'return_policy' => 'https://acme.test/returns',
                'shipping_policy' => null,
                'payment_policy' => null,
                'about_us' => null,
                'faq' => 'https://acme.test/faq',
            ]);

        // Stored values are left alone; the client sees and fixes them in Store details.
        $this->assertSame('http://acme.test/privacy', AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['static_pages']['privacy_policy']);
    }

    public function test_app_name_is_required(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->set('data.basic.app_name', '')
            ->call('save')
            ->assertHasErrors(['data.basic.app_name' => 'required']);
    }

    public function test_a_client_only_ever_edits_their_own_settings(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        AppConfiguration::create(['tenant_id' => $other->id, 'config' => ['contact' => ['email' => 'other@other.test']]]);

        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(StoreDetails::class)
            ->assertSet('data.contact.email', null)
            ->set('data.contact.email', 'mine@acme.test')
            ->call('save');

        $this->assertSame('other@other.test', AppConfiguration::where('tenant_id', $other->id)->sole()->config['contact']['email']);
        $this->assertSame('mine@acme.test', AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['contact']['email']);
    }
}
