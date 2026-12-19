<?php

namespace Tests\Feature\Countries;

use App\Jobs\CheckStoreMarkets;
use App\Models\CountrySettings;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\ClientStoreReset;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\StoreMarketsCheck;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 9.1: the countries the client's store sells to (Shopify Markets) are read through the commerce
 * layer on connect and nightly, with names in each of the client's languages, and stored on the client.
 */
class StoreMarketsTest extends TestCase
{
    use RefreshDatabase;

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new FakeCommerceProvider;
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

    public function test_the_job_stores_the_store_countries_with_names_in_the_clients_languages(): void
    {
        CheckStoreMarkets::dispatchSync($this->tenant->id);

        $settings = CountrySettings::for($this->tenant);
        $this->assertTrue($settings->exists);
        $this->assertSame([
            ['code' => 'AE', 'name' => ['en' => 'United Arab Emirates', 'ar' => 'الإمارات'], 'currency' => 'AED', 'currency_symbol' => 'د.إ'],
            ['code' => 'SA', 'name' => ['en' => 'Saudi Arabia', 'ar' => 'السعودية'], 'currency' => 'SAR', 'currency_symbol' => 'ر.س'],
        ], $settings->store_countries);
        $this->assertSame('AE', $settings->store_default_country);
        $this->assertNotNull($settings->store_checked_at);
        $this->assertSame(['en', 'ar'], $this->store->marketLanguages);
        $this->assertSame(['AE', 'SA'], ClientCountries::codesOf($this->tenant));
        $this->assertSame('AE', ClientCountries::defaultOf($this->tenant));
    }

    public function test_the_nightly_check_updates_every_connected_client_and_keeps_the_last_answer_on_errors(): void
    {
        $this->artisan('commerce:check-markets')->assertSuccessful();
        $this->assertSame(['AE', 'SA'], ClientCountries::codesOf($this->tenant));

        // The store starts selling to Kuwait and makes Saudi Arabia its default.
        $this->store->markets = new StoreMarkets([...$this->store->markets->countries, new StoreCountry('KW', 'Kuwait', 'KWD', 'د.ك')], 'SA');
        $this->artisan('commerce:check-markets')->assertSuccessful();
        $this->assertSame(['AE', 'SA', 'KW'], ClientCountries::codesOf($this->tenant));
        $this->assertSame('SA', ClientCountries::defaultOf($this->tenant));
        $this->assertSame('KWD', ClientCountries::currencyOf($this->tenant, 'KW'));

        // The store can't be read: the last answer stays.
        $this->store->markets = null;
        $this->artisan('commerce:check-markets')->assertFailed();
        $this->assertSame(['AE', 'SA', 'KW'], ClientCountries::codesOf($this->tenant));

        // A store naming no country changes nothing either.
        $this->store->markets = new StoreMarkets([], null);
        $this->artisan('commerce:check-markets')->assertFailed();
        $this->assertSame(['AE', 'SA', 'KW'], ClientCountries::codesOf($this->tenant));

        // A client without a store is skipped.
        $other = Tenant::create(['name' => 'No store', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store->markets = new StoreMarkets([new StoreCountry('AE', 'United Arab Emirates', 'AED')], 'AE');
        $this->artisan('commerce:check-markets')->assertSuccessful();
        $this->assertFalse(CountrySettings::for($other)->exists);
    }

    public function test_a_default_country_the_store_doesnt_sell_to_is_not_kept(): void
    {
        $this->store->markets = new StoreMarkets([new StoreCountry('SA', 'Saudi Arabia', 'SAR')], 'AE');

        CheckStoreMarkets::dispatchSync($this->tenant->id);

        $this->assertNull(CountrySettings::for($this->tenant)->store_default_country);
        $this->assertSame('SA', ClientCountries::defaultOf($this->tenant));
    }

    public function test_the_check_runs_nightly(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'commerce:check-markets'));

        $this->assertNotNull($event);
        $this->assertSame('15 3 * * *', $event->expression);
    }

    public function test_connecting_the_store_queues_the_check(): void
    {
        Bus::fake([CheckStoreMarkets::class]);
        config(['services.shopify.client_id' => 'cid', 'services.shopify.client_secret' => 'secret']);
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => ['storefrontAccessToken' => ['accessToken' => 'sft_new'], 'userErrors' => []]]]),
        ]);

        $client = Tenant::create(['name' => 'New', 'status' => 'active']);
        $params = ['code' => 'auth-code', 'shop' => 'new.myshopify.com', 'state' => 'state123', 'timestamp' => '1700000000'];
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), 'secret');

        $this->withSession(['shopify_oauth' => ['state' => 'state123', 'tenant_id' => $client->id, 'shop' => 'new.myshopify.com']])
            ->get(route('onboarding.shopify.callback', $params))
            ->assertRedirect();

        Bus::assertDispatched(CheckStoreMarkets::class, fn (CheckStoreMarkets $job) => $job->tenantId === $client->id);
    }

    public function test_shopify_markets_come_from_the_storefront_localization(): void
    {
        $this->tenant->forceFill(['commerce_platform' => 'shopify', 'shopify_storefront_token' => 'sft_static'])->save();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->assertStringContainsString('/api/', $request->url());
            $this->assertStringContainsString('availableCountries { isoCode name currency { isoCode symbol } }', $request['query']);
            $language = $request['variables']['language'] ?? null;
            $this->assertSame($language !== null, str_contains($request['query'], '@inContext(language: $language)'));
            $arabic = $language === 'AR';

            return Http::response(['data' => ['localization' => [
                'country' => ['isoCode' => 'AE'],
                'availableCountries' => [
                    ['isoCode' => 'AE', 'name' => $arabic ? 'الإمارات' : 'United Arab Emirates', 'currency' => ['isoCode' => 'AED', 'symbol' => 'د.إ']],
                    ['isoCode' => 'US', 'name' => $arabic ? 'الولايات المتحدة' : 'United States', 'currency' => ['isoCode' => 'USD', 'symbol' => '$']],
                ],
            ]]]);
        });

        $markets = app(CommerceManager::class)->forTenant($this->tenant)->storeMarkets();

        $this->assertEquals(new StoreMarkets([
            new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'),
            new StoreCountry('US', 'United States', 'USD', '$'),
        ], 'AE'), $markets);

        CheckStoreMarkets::dispatchSync($this->tenant->id);

        $this->assertSame(['en' => 'United States', 'ar' => 'الولايات المتحدة'], ClientCountries::storeCountries($this->tenant)[1]['name']);
    }

    public function test_a_store_reset_removes_the_countries(): void
    {
        CheckStoreMarkets::dispatchSync($this->tenant->id);
        $this->assertTrue(ClientCountries::hasStored($this->tenant));

        $this->assertContains('country_settings', ClientStoreReset::TABLES);
        CountrySettings::query()->where('tenant_id', $this->tenant->id)->delete();
        ClientCountries::forget($this->tenant->id);

        $this->assertFalse(ClientCountries::hasStored($this->tenant));
    }

    public function test_two_first_writes_at_once_end_with_one_row(): void
    {
        // Another request creates the client's row right after this one looked for it.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced) {
            if (! $raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"country_settings"')) {
                $raced = true;
                DB::table('country_settings')->insert(['tenant_id' => $this->tenant->id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->assertNotNull(app(StoreMarketsCheck::class)->check($this->tenant));
        $this->assertTrue($raced);
        $this->assertSame(1, CountrySettings::where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(['AE', 'SA'], ClientCountries::codesOf($this->tenant));

        // The client's pick goes through the same write.
        ClientCountries::offer($this->tenant, ['SA'], 'SA');
        $this->assertSame(1, CountrySettings::where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(['SA'], ClientCountries::codesOf($this->tenant));
    }

    public function test_only_clients_with_a_connected_store_are_checked(): void
    {
        $noToken = Tenant::create(['name' => 'No token', 'status' => 'active', 'commerce_platform' => 'fake', 'shopify_shop_domain' => 'no-token.myshopify.com']);
        $noStore = Tenant::create(['name' => 'No store', 'status' => 'active', 'commerce_platform' => 'fake', 'shopify_shop_domain' => '']);

        $this->assertTrue($this->tenant->hasConnectedStore());
        $this->assertFalse($noToken->hasConnectedStore());
        $this->assertFalse($noStore->hasConnectedStore());
        $this->assertSame([$this->tenant->id], Tenant::withConnectedStore()->pluck('id')->all());
        $this->assertNull(app(StoreMarketsCheck::class)->check($noToken));

        $this->artisan('commerce:check-markets')->assertSuccessful();
        $this->artisan('commerce:check-sign-in')->assertSuccessful();
        $this->assertFalse(CountrySettings::where('tenant_id', $noToken->id)->exists());
        $this->assertSame(1, SignInSettings::count());
    }
}
