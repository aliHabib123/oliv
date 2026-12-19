<?php

namespace Tests\Feature\Countries;

use App\Models\CountrySettings;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\StoreMarketsCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 9.1: GET /v1/catalog/countries serves the countries the client offers, with the default and
 * names in the shopper's language; X-Country outside them falls back to the default country.
 */
class CountriesApiTest extends TestCase
{
    use RefreshDatabase;

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = FakeCommerceProvider::withSampleCatalog();
        $this->store->markets = new StoreMarkets([
            new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'),
            new StoreCountry('SA', 'Saudi Arabia', 'SAR', 'ر.س'),
            new StoreCountry('KW', 'Kuwait', 'KWD', 'د.ك'),
        ], 'AE');
        $this->store->countryNames = ['ar' => ['AE' => 'الإمارات', 'SA' => 'السعودية']];
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en'])->save();
    }

    private function countries(array $headers = [])
    {
        return $this->getJson('/api/v1/catalog/countries', ['X-App-Key' => $this->tenant->app_key, ...$headers]);
    }

    public function test_the_first_call_reads_the_store_and_later_ones_answer_from_the_client(): void
    {
        $this->countries()->assertOk()
            ->assertJsonPath('data.default_country', 'AE')
            ->assertJsonPath('data.countries.0', ['code' => 'AE', 'name' => 'United Arab Emirates', 'flag' => '🇦🇪', 'currency' => ['code' => 'AED', 'symbol' => 'د.إ'], 'phone_code' => '+971'])
            ->assertJsonPath('data.countries.2.code', 'KW');

        $this->store->markets = null;
        $this->countries()->assertOk()->assertJsonCount(3, 'data.countries');
        $this->assertCount(2, $this->store->marketLanguages);
    }

    public function test_names_follow_the_shoppers_language_and_fall_back_to_the_default_language(): void
    {
        $response = $this->countries(['Accept-Language' => 'ar'])->assertOk();

        $this->assertSame(['الإمارات', 'السعودية', 'Kuwait'], array_column($response->json('data.countries'), 'name'));
        $this->assertSame(['United Arab Emirates', 'Saudi Arabia', 'Kuwait'], array_column($this->countries()->json('data.countries'), 'name'));
    }

    public function test_only_the_countries_the_client_offers_with_its_default(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);
        ClientCountries::offer($this->tenant, ['SA', 'KW'], 'KW');

        $response = $this->countries()->assertOk()->assertJsonPath('data.default_country', 'KW');

        $this->assertSame(['SA', 'KW'], array_column($response->json('data.countries'), 'code'));
    }

    public function test_the_store_unavailable_with_nothing_stored_is_a_503(): void
    {
        $this->store->markets = null;

        $this->countries()->assertStatus(503)->assertJsonPath('ok', false);
    }

    public function test_a_store_selling_to_no_country_is_an_empty_list_not_a_503(): void
    {
        $this->store->markets = new StoreMarkets([], null);

        $this->countries()->assertOk()->assertExactJson(['ok' => true, 'data' => ['default_country' => null, 'countries' => []]]);
        $this->assertFalse(ClientCountries::hasStored($this->tenant));

        // Once countries were read, a store that later names none keeps the stored answer.
        $this->store->markets = new StoreMarkets([new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ')], 'AE');
        $this->countries()->assertOk()->assertJsonPath('data.default_country', 'AE');
        $this->store->markets = new StoreMarkets([], null);
        $this->assertSame([], app(StoreMarketsCheck::class)->check($this->tenant)->countries);
        $this->countries()->assertOk()->assertJsonPath('data.countries.0.code', 'AE');

        // A client without a connected store is a 503.
        $this->tenant->forceFill(['shopify_admin_token' => null])->save();
        CountrySettings::query()->delete();
        ClientCountries::forget($this->tenant->id);
        $this->countries()->assertStatus(503);
    }

    public function test_a_country_the_app_doesnt_offer_falls_back_to_the_default(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);
        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'SA');
        $catalog = fn (array $headers) => $this->getJson('/api/v1/catalog/categories', ['X-App-Key' => $this->tenant->app_key, ...$headers])->assertOk();

        $catalog(['X-Country' => 'AE']);
        $this->assertSame('AE', $this->store->context->country);

        // Sold by the store but turned off by the client, or not sold by the store at all.
        $catalog(['X-Country' => 'KW']);
        $this->assertSame('SA', $this->store->context->country);
        $catalog(['X-Country' => 'FR']);
        $this->assertSame('SA', $this->store->context->country);

        // No country is the default one too.
        $catalog([]);
        $this->assertSame('SA', $this->store->context->country);

        // Not a country code at all: still a 422 here, the default on the lenient Home.
        $this->getJson('/api/v1/catalog/categories', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'Mars'])->assertUnprocessable();
        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'Mars'])->assertOk();
    }

    public function test_without_countries_read_the_country_is_left_as_asked(): void
    {
        $this->getJson('/api/v1/catalog/categories', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => 'FR'])->assertOk();
        $this->assertSame('FR', $this->store->context->country);

        $this->getJson('/api/v1/catalog/categories', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertNull($this->store->context->country);
    }

    public function test_the_client_pick_is_validated_against_the_store(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);

        foreach ([[[], 'FR'], [['SA'], 'FR'], [['FR'], 'SA']] as [$codes, $default]) {
            try {
                ClientCountries::offer($this->tenant, $codes, $default);
                $this->assertSame('SA', $default, 'A default from the store is turned on with it.');
            } catch (\InvalidArgumentException) {
                $this->assertSame('FR', $default);
            }
        }

        $this->assertSame(['SA'], ClientCountries::codesOf($this->tenant));
        $this->assertSame(['🇦🇪', '🇺🇸', '🇽🇰'], array_map(ClientCountries::flag(...), ['AE', 'us', 'XK']));
    }
}
