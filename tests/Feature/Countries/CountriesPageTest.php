<?php

namespace Tests\Feature\Countries;

use App\Filament\Pages\Settings\Countries;
use App\Models\CountrySettings;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Countries\ClientCountries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 9.1: Store details > Countries. Owners and admins pick which of the store's countries the app
 * offers and the default; the store is read when the page opens and on "Refresh from the store".
 */
class CountriesPageTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->store = new FakeCommerceProvider;
        $this->store->markets = new StoreMarkets([
            new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'),
            new StoreCountry('SA', 'Saudi Arabia', 'SAR', 'ر.س'),
            new StoreCountry('KW', 'Kuwait', 'KWD', 'د.ك'),
        ], 'AE');
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
    }

    public function test_owners_and_admins_open_the_page_under_store_details_and_editors_dont(): void
    {
        $owner = $this->makeClient($this->tenant);
        $page = $this->actingAs($owner)->get('/admin/store-details/countries')->assertOk()
            ->assertSee('Countries in your app')
            ->assertSee('🇦🇪 United Arab Emirates')
            ->assertSee('KWD (د.ك)');
        $sidebar = $this->sidebar($page);
        $this->assertSame('Countries', $sidebar[array_search('Store details', $sidebar, true) + 1]);

        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $this->flushSession();
        $this->actingAs($admin)->get('/admin/store-details/countries')->assertOk();

        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->flushSession();
        $this->actingAs($editor)->get('/admin/store-details/countries')->assertForbidden();
        $this->assertFalse(Countries::shouldRegisterNavigation());
    }

    public function test_staff_are_sent_to_the_clients_list(): void
    {
        $this->actingAs($this->makeStaff())->get('/admin/store-details/countries')->assertRedirect('/admin/clients');
    }

    public function test_opening_the_page_reads_a_store_not_read_yet(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Countries::class)
            ->assertFormSet(['countries' => ['AE' => true, 'SA' => true, 'KW' => true], 'default_country' => 'AE']);

        $this->assertTrue(ClientCountries::hasStored($this->tenant));
    }

    public function test_the_client_picks_the_countries_and_the_default(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Countries::class)
            ->fillForm(['countries' => ['AE' => false, 'SA' => true, 'KW' => true], 'default_country' => 'KW'])
            ->call('save')
            ->assertNotified('Countries saved');

        $settings = CountrySettings::for($this->tenant);
        $this->assertSame(['SA', 'KW'], $settings->offered_countries);
        $this->assertSame('KW', $settings->default_country);
        $this->assertSame(['SA', 'KW'], ClientCountries::codesOf($this->tenant));

        // A new default is turned on with it.
        Livewire::test(Countries::class)
            ->fillForm(['default_country' => 'AE'])
            ->assertFormSet(['countries.AE' => true])
            ->call('save');
        $this->assertSame(['AE', 'SA', 'KW'], ClientCountries::codesOf($this->tenant));
        $this->assertSame('AE', ClientCountries::defaultOf($this->tenant));
    }

    public function test_the_default_country_is_always_on(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Countries::class)
            ->fillForm(['countries' => ['AE' => false, 'SA' => false, 'KW' => false], 'default_country' => 'SA'])
            ->call('save')
            ->assertNotified('Countries saved');

        $this->assertSame(['SA'], ClientCountries::codesOf($this->tenant));
    }

    public function test_refresh_reads_the_store_again_and_new_countries_start_off(): void
    {
        $this->actingAs($this->makeClient($this->tenant));
        Livewire::test(Countries::class);
        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');

        $this->store->markets = new StoreMarkets([...$this->store->markets->countries, new StoreCountry('QA', 'Qatar', 'QAR', 'ر.ق')], 'AE');

        Livewire::test(Countries::class)
            ->call('refreshFromStore')
            ->assertNotified('Countries read from your store')
            ->assertFormSet(['countries' => ['AE' => true, 'SA' => true, 'KW' => false, 'QA' => false]]);

        $this->store->markets = new StoreMarkets([], null);
        Livewire::test(Countries::class)
            ->call('refreshFromStore')
            ->assertNotified('Your store sells to no country yet');
        $this->assertSame(['AE', 'SA'], ClientCountries::codesOf($this->tenant));

        $this->store->markets = null;
        Livewire::test(Countries::class)
            ->call('refreshFromStore')
            ->assertNotified('Your store can\'t be reached');
        $this->assertSame(['AE', 'SA'], ClientCountries::codesOf($this->tenant));
    }

    public function test_a_store_that_cant_be_read_shows_how_to_fix_it(): void
    {
        $this->store->markets = null;

        $this->actingAs($this->makeClient($this->tenant))->get('/admin/store-details/countries')
            ->assertOk()
            ->assertSee('Your store\'s countries couldn\'t be read yet.');
    }
}
