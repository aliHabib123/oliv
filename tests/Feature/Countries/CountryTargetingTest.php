<?php

namespace Tests\Feature\Countries;

use App\Models\CountrySettings;
use App\Models\DeviceToken;
use App\Models\HomeTab;
use App\Models\InAppMessage;
use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\ClientCountriesMemo;
use App\Services\Home\HomeTabCache;
use App\Services\Home\HomeTabPublisher;
use App\Services\Home\InvalidSectionsException;
use App\Services\LandingPages\InvalidLandingPageException;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\Push\PushAudience;
use App\Services\Welcome\InvalidWelcomeScreensException;
use App\Services\Welcome\WelcomePublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Support\JsonSchemaValidator;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 9.3: Home and landing page sections, landing pages, welcome screens and in-app messages can be
 * limited to some of the client's countries; the API serves each shopper what is for their X-Country.
 * Pushes "By country" use the country the device registered with.
 */
class CountryTargetingTest extends TestCase
{
    use LandingPageFixtures;
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        Storage::fake('public', ['url' => 'https://cdn.test/storage']);
        $this->travelTo('2026-09-01 12:00:00');

        $this->tenant = $this->landingClient();
        CountrySettings::saveFor($this->tenant, [
            'store_countries' => [
                ['code' => 'AE', 'name' => ['en' => 'United Arab Emirates'], 'currency' => 'AED', 'currency_symbol' => null],
                ['code' => 'SA', 'name' => ['en' => 'Saudi Arabia'], 'currency' => 'SAR', 'currency_symbol' => null],
                ['code' => 'KW', 'name' => ['en' => 'Kuwait'], 'currency' => 'KWD', 'currency_symbol' => null],
            ],
            'store_default_country' => 'AE',
        ]);
    }

    private function section(string $id, array $overrides = []): array
    {
        return ['id' => $id, 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['source' => ['type' => 'newest'], 'limit' => 4], ...$overrides];
    }

    private function homeTab(array $sections): HomeTab
    {
        $tab = HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active']);
        $publisher = app(HomeTabPublisher::class);
        $publisher->saveDraft($tab, $sections, $this->tenant->theme);
        $publisher->publish($tab->refresh(), $this->tenant->theme);

        return $tab->refresh();
    }

    private function api(string $uri, ?string $country = null)
    {
        return $this->getJson('/api/'.$uri, ['X-App-Key' => $this->tenant->app_key] + ($country === null ? [] : ['X-Country' => $country]));
    }

    /**
     * @return list<string>
     */
    private function homeIds(?string $country = null): array
    {
        return array_column($this->api('v1/home', $country)->assertOk()->json('sections'), 'id');
    }

    public function test_home_sections_are_served_per_country_and_to_all_countries_by_default(): void
    {
        $this->homeTab([
            $this->section('everywhere'),
            $this->section('gulf', ['countries' => ['ae', 'SA']]),
            $this->section('kuwait', ['countries' => ['KW']]),
        ]);

        $this->assertSame(['everywhere', 'gulf'], $this->homeIds('AE'));
        $this->assertSame(['everywhere', 'gulf'], $this->homeIds('SA'));
        $this->assertSame(['everywhere', 'kuwait'], $this->homeIds('KW'));
        // No country, or one the app doesn't offer, is the default country (AE).
        $this->assertSame(['everywhere', 'gulf'], $this->homeIds());
        $this->assertSame(['everywhere', 'gulf'], $this->homeIds('FR'));

        $response = $this->api('v1/home', 'KW')->json();
        $this->assertStringNotContainsString('countries', json_encode($response['sections']));
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode(json_encode($response), false), self::BASE_URI.'home/v2/home.schema.json'));
    }

    public function test_the_home_cache_is_shared_but_never_carries_one_countrys_home_to_another(): void
    {
        $this->homeTab([$this->section('kuwait', ['countries' => ['KW']]), $this->section('saudi', ['countries' => ['SA']])]);

        $this->assertSame(['kuwait'], $this->homeIds('KW'));
        $this->assertTrue(Cache::has(HomeTabCache::key($this->tenant->id, 'v2', HomeTabCache::categoryTabId($this->tenant->id, null))));
        $this->assertSame(['saudi'], $this->homeIds('SA'));
        $this->assertSame([], $this->homeIds('AE'));
        $this->assertSame(['kuwait'], $this->homeIds('KW'));
    }

    public function test_theme_caps_count_only_the_sections_for_the_shoppers_country(): void
    {
        $hero = fn (string $id, array $countries) => $this->section($id, ['type' => 'hero', 'countries' => $countries, 'props' => ['slides' => [['image' => ['url' => 'https://x.test/1.jpg', 'ratio' => 'hero']]]]]);
        // The fashion theme allows one hero: each country gets its own.
        HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active', 'sections' => [$hero('hero_sa', ['SA']), $hero('hero_kw', ['KW'])]]);

        $this->assertSame(['hero_kw'], $this->homeIds('KW'));
        $this->assertSame(['hero_sa'], $this->homeIds('SA'));
    }

    public function test_targeting_is_stored_and_only_offered_countries_are_accepted(): void
    {
        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');
        $tab = HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Home', 'status' => 'active']);
        $publisher = app(HomeTabPublisher::class);

        $publisher->saveDraft($tab, [$this->section('gulf', ['countries' => ['sa', 'SA', 'AE']]), $this->section('all', ['countries' => []])], $this->tenant->theme);
        $this->assertSame([['SA', 'AE'], null], array_map(fn (array $section) => $section['countries'] ?? null, $tab->refresh()->draft_sections));

        foreach ([['KW'], ['ZZ'], 'AE', [['AE']]] as $countries) {
            try {
                $publisher->saveDraft($tab, [$this->section('bad', ['countries' => $countries])], $this->tenant->theme);
                $this->fail('Saved countries '.json_encode($countries));
            } catch (InvalidSectionsException $e) {
                $this->assertSame(['countries'], $e->errors[0]['path']);
            }
        }
    }

    public function test_a_country_the_client_stops_offering_is_dropped_and_none_left_means_all_countries(): void
    {
        $this->homeTab([$this->section('gulf', ['countries' => ['SA', 'KW']]), $this->section('kuwait', ['countries' => ['KW']])]);

        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');

        // Gulf keeps Saudi Arabia; Kuwait has no country left, so it is for all countries again.
        $this->assertSame(['kuwait'], $this->homeIds('AE'));
        $this->assertSame(['gulf', 'kuwait'], $this->homeIds('SA'));

        $tab = HomeTab::where('tenant_id', $this->tenant->id)->first();
        $tab->forceFill(['draft_sections' => $tab->sections])->save();
        app(HomeTabPublisher::class)->publish($tab->refresh(), $this->tenant->theme);

        $this->assertSame([['SA'], null], array_map(fn (array $section) => $section['countries'] ?? null, $tab->refresh()->sections));
        $this->assertSame(['kuwait'], $this->homeIds('AE'));
    }

    public function test_landing_pages_and_their_sections_follow_the_country(): void
    {
        $content = self::contentOf(self::landingFixture('landing_page.back-to-school'));
        $content['sections'][0]['countries'] = ['KW'];
        $this->publishedPage($this->tenant, 'gulf-sale', ['countries' => ['SA', 'KW']] + $content);
        $this->publishedPage($this->tenant, 'everywhere', $content);

        $this->api('v1/landing-pages/gulf-sale', 'AE')->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->api('v1/landing-pages/gulf-sale/products', 'AE')->assertNotFound();
        $this->api('v1/landing-pages/gulf-sale')->assertNotFound();
        $this->api('v1/landing-pages/gulf-sale/products', 'SA')->assertOk();

        $saudi = $this->api('v1/landing-pages/gulf-sale', 'SA')->assertOk()->json();
        $kuwait = $this->api('v1/landing-pages/gulf-sale', 'KW')->assertOk()->json();
        $this->assertCount(count($kuwait['sections']) - 1, $saudi['sections']);
        $this->assertStringNotContainsString('countries', json_encode($kuwait));

        $this->assertCount(count($saudi['sections']), $this->api('v1/landing-pages/everywhere', 'AE')->assertOk()->json('sections'));
    }

    public function test_landing_page_countries_are_stored_validated_and_pruned_on_publish(): void
    {
        $content = self::contentOf(self::landingFixture('landing_page.back-to-school'));
        $publisher = app(LandingPagePublisher::class);

        try {
            $publisher->create($this->tenant, 'nowhere', ['countries' => ['FR']] + $content);
            $this->fail('A country the client doesn\'t offer was saved.');
        } catch (InvalidLandingPageException $e) {
            $this->assertContains(['countries'], array_column($e->errors, 'path'));
        }

        $page = $publisher->create($this->tenant, 'gulf', ['countries' => ['kw', 'SA']] + $content);
        $this->assertSame(['KW', 'SA'], $page->editorContent()['countries']);

        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');
        $publisher->publish($page);

        $this->assertSame(['SA'], $page->refresh()->countries);
        $this->assertSame(['SA'], $page->publishedContent()['countries']);
        $this->api('v1/landing-pages/gulf', 'AE')->assertNotFound();

        $this->assertNull(LandingPage::create(['tenant_id' => $this->tenant->id, 'handle' => 'x'])->countries);
    }

    public function test_welcome_screens_can_be_for_some_countries(): void
    {
        $welcome = json_decode(file_get_contents(base_path('contracts/fixtures/welcome-v1/benefits.json')), true);
        unset($welcome['ok']);
        $publisher = app(WelcomePublisher::class);

        try {
            $publisher->saveDraft($this->tenant, ['countries' => ['FR']] + $welcome);
            $this->fail('A country the client doesn\'t offer was saved.');
        } catch (InvalidWelcomeScreensException $e) {
            $this->assertSame([['path' => ['countries'], 'message' => 'Your app doesn’t offer FR. Pick from your app’s countries.']], $e->errors);
        }

        $publisher->saveDraft($this->tenant, ['countries' => ['sa']] + $welcome);
        $publisher->publish($this->tenant->refresh());
        $this->assertSame(['SA'], $this->tenant->refresh()->welcome_screens['countries']);

        $this->api('v1/welcome', 'SA')->assertOk()->assertExactJson(['ok' => true, ...$welcome]);
        $this->api('v1/welcome', 'AE')->assertOk()->assertExactJson(['ok' => true, 'version' => 1, 'enabled' => false, 'preset' => null, 'screens' => []]);
        $this->api('v1/welcome')->assertOk()->assertJsonPath('enabled', false);

        $publisher->saveDraft($this->tenant, $welcome);
        $publisher->publish($this->tenant->refresh());
        $this->assertArrayNotHasKey('countries', $this->tenant->refresh()->welcome_screens);
        $this->api('v1/welcome', 'AE')->assertOk()->assertExactJson(['ok' => true, ...$welcome]);
    }

    public function test_in_app_messages_follow_the_country(): void
    {
        $message = fn (string $title, ?array $countries) => InAppMessage::create([
            'tenant_id' => $this->tenant->id,
            'type' => InAppMessage::TYPE_POPUP,
            'title' => ['en' => $title],
            'audience' => InAppMessage::AUDIENCE_EVERYONE,
            'countries' => $countries,
            'frequency' => InAppMessage::FREQUENCY_ONCE,
            'active' => true,
        ]);
        $message('Everyone', null);
        $message('Saudi', ['SA']);
        $message('Kuwait', ['KW']);
        $titles = fn (?string $country) => array_column(array_column($this->api('v1/in-app-messages', $country)->assertOk()->json('messages'), 'title'), 'en');

        $this->assertSame(['Saudi', 'Everyone'], $titles('SA'));
        $this->assertSame(['Kuwait', 'Everyone'], $titles('KW'));
        $this->assertSame(['Everyone'], $titles('AE'));
        $this->assertSame(['Everyone'], $titles(null));

        // Kuwait turned off: the Kuwait message has no country left, so it shows everywhere again.
        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');
        $this->assertSame(['Kuwait', 'Everyone'], $titles('AE'));
    }

    public function test_device_registration_stores_the_country(): void
    {
        $register = fn (array $body) => $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'token-1', ...$body], ['X-App-Key' => $this->tenant->app_key]);

        $register(['country' => 'sa'])->assertCreated();
        $this->assertSame('SA', DeviceToken::where('push_token', 'token-1')->value('country'));

        $register([])->assertCreated();
        $this->assertSame('SA', DeviceToken::where('push_token', 'token-1')->value('country'));

        $register(['country' => 'KW'])->assertCreated();
        $this->assertSame('KW', DeviceToken::where('push_token', 'token-1')->value('country'));

        foreach (['ZZ', 'UAE', 'A', 12] as $country) {
            $register(['country' => $country])->assertUnprocessable()->assertJsonValidationErrors('country', 'errors');
        }
    }

    public function test_push_audience_counts_per_country(): void
    {
        foreach (['AE', 'AE', 'SA', 'KW', null, 'FR'] as $i => $country) {
            DeviceToken::create(['tenant_id' => $this->tenant->id, 'push_token' => "t{$i}", 'provider' => DeviceToken::PROVIDER_FIREBASE, 'country' => $country, 'language' => $i === 2 ? 'ar' : 'en']);
        }
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        DeviceToken::create(['tenant_id' => $other->id, 'push_token' => 'other', 'provider' => DeviceToken::PROVIDER_FIREBASE, 'country' => 'SA']);
        $audience = app(PushAudience::class);
        $count = fn (array $countries, string $target = PushAudience::COUNTRY, array $options = []) => $audience->count($this->tenant, $target, ['countries' => $countries, ...$options])['devices'];

        // The default country (AE) also has the phones that never sent a country or sent one the app doesn't offer.
        $this->assertSame(4, $count(['AE']));
        $this->assertSame(1, $count(['SA']));
        $this->assertSame(2, $count(['SA', 'KW']));
        $this->assertSame(6, $count(['AE', 'SA', 'KW']));
        $this->assertSame(6, $count([], PushAudience::ALL_DEVICES));

        // Combined with a language.
        $this->assertSame(1, $count(['SA'], PushAudience::LANGUAGE, ['language' => 'ar']));
        $this->assertSame(0, $count(['KW'], PushAudience::LANGUAGE, ['language' => 'ar']));
        $this->assertSame(5, $count(['AE', 'KW'], PushAudience::LANGUAGE, ['language' => 'en']));

        $this->assertSame(['t2'], $audience->pushTokens($this->tenant, PushAudience::COUNTRY, ['countries' => ['SA']])->all());

        // A country turned off after a push was scheduled matches no phone; the default still has its own.
        ClientCountries::offer($this->tenant, ['AE', 'SA'], 'AE');
        $this->assertSame(0, $count(['KW']));
        $this->assertSame(0, $audience->count($this->tenant, PushAudience::COUNTRY)['devices']);
        $this->assertSame(5, $count(['AE']));
    }

    public function test_push_countries_must_be_the_clients(): void
    {
        $this->assertSame(['SA'], PushAudience::countries($this->tenant, ['countries' => ['SA', 'SA']], required: true));
        $this->assertSame([], PushAudience::countries($this->tenant, []));

        foreach ([[['FR'], false], [[], true], ['SA', false], [[1], false]] as [$countries, $required]) {
            try {
                PushAudience::countries($this->tenant, ['countries' => $countries], $required);
                $this->fail('Accepted '.json_encode($countries));
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Pick one or more of your app\'s countries.', $e->getMessage());
            }
        }

    }

    public function test_a_client_without_countries_serves_everything(): void
    {
        CountrySettings::where('tenant_id', $this->tenant->id)->delete();
        $this->homeTab([$this->section('kuwait')]);
        HomeTab::where('tenant_id', $this->tenant->id)->update(['sections' => json_encode([$this->section('kuwait', ['countries' => ['KW']])])]);
        HomeTabCache::forgetTenant($this->tenant->id);

        $this->assertSame(['kuwait'], $this->homeIds('SA'));
        $this->assertSame(['kuwait'], $this->homeIds());
    }

    public function test_the_device_contract_fixture_sends_the_country(): void
    {
        $validator = new JsonSchemaValidator(self::BASE_URI, base_path('contracts'));
        $body = json_decode(file_get_contents(base_path('contracts/fixtures/devices-v1/requests/register.json')));

        $this->assertSame('AE', $body->country);
        $this->assertSame([], $validator->validate($body, self::BASE_URI.'devices/v1/requests/register.schema.json'));

        $body->country = 'ae';
        $this->assertNotSame([], $validator->validate($body, self::BASE_URI.'devices/v1/requests/register.schema.json'));
    }

    /**
     * Card 9.3 QA: with the database cache store, the client's countries are read once per request,
     * however many sections or messages are targeted.
     */
    public function test_queries_stay_flat_however_many_items_are_targeted(): void
    {
        config(['cache.default' => 'database']);
        Cache::setDefaultDriver('database');
        $queries = function (string $uri): int {
            $this->api($uri, 'SA')->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->api($uri, 'SA')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };
        $targeted = fn (int $n) => array_map(fn (int $i) => $this->section("sec_{$i}", ['countries' => $i % 2 ? ['SA'] : ['KW']]), range(1, $n));
        $message = fn (int $i) => InAppMessage::create([
            'tenant_id' => $this->tenant->id, 'type' => InAppMessage::TYPE_POPUP, 'title' => ['en' => "Message {$i}"],
            'audience' => InAppMessage::AUDIENCE_EVERYONE, 'countries' => ['KW'], 'frequency' => InAppMessage::FREQUENCY_ONCE, 'active' => true,
        ]);

        $tab = $this->homeTab($targeted(1));
        $message(1);
        $oneSection = $queries('v1/home');
        $oneMessage = $queries('v1/in-app-messages');

        app(HomeTabPublisher::class)->saveDraft($tab->refresh(), $targeted(3), $this->tenant->theme);
        app(HomeTabPublisher::class)->publish($tab->refresh(), $this->tenant->theme);
        $message(2);
        $message(3);

        $this->assertSame($oneSection, $queries('v1/home'));
        $this->assertSame($oneMessage, $queries('v1/in-app-messages'));
    }

    public function test_the_countries_memo_lasts_one_request_and_is_cleared_on_save(): void
    {
        $memo = app(ClientCountriesMemo::class);
        $this->assertSame(['AE', 'SA', 'KW'], ClientCountries::codesOf($this->tenant));

        ClientCountries::offer($this->tenant, ['AE'], 'AE');
        $this->assertSame(['AE'], ClientCountries::codesOf($this->tenant));

        // Scoped: a queue worker forgets it between jobs.
        $this->app->forgetScopedInstances();
        $this->assertNotSame($memo, app(ClientCountriesMemo::class));
    }
}
