<?php

namespace Tests\Feature\Contract;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Countries\ClientCountries;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 9.1: validates the catalog countries contract (contracts/catalog/v1/countries) and every
 * countries fixture in contracts/fixtures/catalog-v1, and that the API answers exactly those fixtures.
 */
class CatalogCountriesV1ContractTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const SCHEMA = self::BASE_URI.'catalog/v1/countries.schema.json';

    private JsonSchemaValidator $validator;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new JsonSchemaValidator(self::BASE_URI, self::contractsDir());
        $this->store = new FakeCommerceProvider;
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    private static function contractsDir(): string
    {
        return dirname(__DIR__, 3).'/contracts';
    }

    private static function read(string $relative): mixed
    {
        return json_decode(file_get_contents(self::contractsDir().'/'.$relative), false, 512, JSON_THROW_ON_ERROR);
    }

    public static function fixtures(): array
    {
        return collect(glob(self::contractsDir().'/fixtures/catalog-v1/countries.*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/catalog-v1/'.basename($f)]])
            ->all();
    }

    public function test_schema_id_matches_path_and_uses_only_supported_keywords(): void
    {
        $this->assertSame(self::SCHEMA, $this->validator->load(self::SCHEMA)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords(self::SCHEMA));
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_the_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::SCHEMA));
    }

    private function tenant(): Tenant
    {
        return Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ])->forceFill(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'en']);
    }

    private function assertAnswers(string $fixture, Tenant $tenant, array $headers = []): void
    {
        $response = $this->getJson('/api/v1/catalog/countries', ['X-App-Key' => $tenant->app_key, ...$headers])->assertOk();

        $this->assertSame([], $this->validator->validate(json_decode($response->getContent()), self::SCHEMA));
        $this->assertSame(json_decode(json_encode(self::read("fixtures/catalog-v1/{$fixture}.json")), true), $response->json());
    }

    public function test_the_api_answers_the_store_countries(): void
    {
        $tenant = tap($this->tenant())->save();

        $this->assertAnswers('countries.ae-sa', $tenant);
    }

    public function test_the_api_answers_in_the_shoppers_language(): void
    {
        $this->store->countryNames = ['ar' => ['AE' => 'الإمارات العربية المتحدة', 'SA' => 'المملكة العربية السعودية']];
        $tenant = tap($this->tenant())->save();

        $this->assertAnswers('countries.ae-sa-arabic', $tenant, ['Accept-Language' => 'ar']);
    }

    public function test_the_api_answers_the_clients_pick(): void
    {
        $this->store->markets = new StoreMarkets([
            new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'),
            new StoreCountry('SA', 'Saudi Arabia', 'SAR', 'ر.س'),
            new StoreCountry('KW', 'Kuwait', 'KWD'),
            new StoreCountry('US', 'United States', 'USD', '$'),
        ], 'AE');
        $tenant = tap($this->tenant())->save();
        $this->getJson('/api/v1/catalog/countries', ['X-App-Key' => $tenant->app_key])->assertOk();

        ClientCountries::offer($tenant, ['US', 'SA'], 'KW');

        $this->assertAnswers('countries.picked', $tenant);
    }

    public function test_the_api_answers_a_store_selling_to_no_country(): void
    {
        $this->store->markets = new StoreMarkets([], null);
        $tenant = tap($this->tenant())->save();

        $this->assertAnswers('countries.none', $tenant);
    }

    public static function brokenPayloads(): array
    {
        return [
            'no countries but a default' => [function (stdClass $r) {
                $r->data->countries = [];
            }, 'default_country'],
            'countries without a default' => [function (stdClass $r) {
                $r->data->default_country = null;
            }, 'default_country'],
            'lowercase code' => [function (stdClass $r) {
                $r->data->countries[0]->code = 'ae';
            }, "'ae' does not match"],
            'name as a map' => [function (stdClass $r) {
                $r->data->countries[0]->name = (object) ['en' => 'UAE'];
            }, 'name'],
            'currency as a string' => [function (stdClass $r) {
                $r->data->countries[0]->currency = 'AED';
            }, 'currency'],
            'phone code without plus' => [function (stdClass $r) {
                $r->data->countries[0]->phone_code = '971';
            }, "'971' does not match"],
            'missing default' => [function (stdClass $r) {
                unset($r->data->default_country);
            }, "missing required 'default_country'"],
            'extra key' => [function (stdClass $r) {
                $r->data->countries[0]->default = true;
            }, "unexpected property 'default'"],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(Closure $break, string $expectedError): void
    {
        $response = self::read('fixtures/catalog-v1/countries.ae-sa.json');
        $break($response);

        $errors = $this->validator->validate($response, self::SCHEMA);

        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }
}
