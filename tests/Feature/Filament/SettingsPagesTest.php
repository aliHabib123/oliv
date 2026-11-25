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

    private const PAGES = [Branding::class, StoreDetails::class, CheckoutOptions::class];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    public function test_the_three_pages_cover_every_old_field_exactly_once(): void
    {
        $fields = array_merge(...array_map(fn (string $page) => $page::fields(), self::PAGES));

        $this->assertSame(count($fields), count(array_unique($fields)), 'A field is on two pages.');
        $this->assertEqualsCanonicalizing(self::OLD_APP_SETTINGS_FIELDS, $fields);
    }

    public function test_client_pages_load(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/branding')->assertOk()->assertSee('App name')->assertSee('Theme');
        $this->get('/admin/store-details')->assertOk()->assertSee('WhatsApp number')->assertSee('Privacy policy');
        $this->get('/admin/checkout-options')->assertOk()->assertSee('Shipping promise')->assertSee('Offer Tabby');
    }

    public function test_saving_all_three_pages_stores_what_the_old_page_stored(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        foreach (self::PAGES as $page) {
            $component = Livewire::test($page);

            foreach ($page::fields() as $field) {
                $component->set("data.{$field}", self::INPUT[$field]);
            }

            $component->call('save')->assertHasNoErrors();
        }

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;

        $expected = [];
        foreach (self::INPUT as $field => $value) {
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
