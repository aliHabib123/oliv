<?php

namespace Tests\Feature\Contract;

use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\StoreSettings;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the catalog languages contract (contracts/catalog/v1, card 2.4) and every fixture
 * in contracts/fixtures/catalog-v1, and that the API answers exactly those fixtures.
 */
class CatalogV1ContractTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const SCHEMA = self::BASE_URI.'catalog/v1/languages.schema.json';

    private JsonSchemaValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new JsonSchemaValidator(self::BASE_URI, self::contractsDir());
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
        return collect(glob(self::contractsDir().'/fixtures/catalog-v1/languages.*.json'))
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

    /**
     * The app supports en, ar, fr, es and it (config yottocode.supported_languages); de and pt-BR stand
     * for a language it can't show yet.
     *
     * @return array<string, array{string, list<array{string, string}>}>
     */
    public static function stores(): array
    {
        return [
            'English and Arabic' => ['languages.en-ar', [['en', 'English'], ['ar', 'العربية']]],
            'Arabic default with more languages' => ['languages.ar-default', [['ar', 'العربية'], ['fr', 'Français'], ['en-GB', 'English (UK)'], ['en', 'English']]],
            'French default' => ['languages.fr-en', [['fr', 'Français'], ['en', 'English']]],
            'Arabic only' => ['languages.ar-only', [['ar', 'العربية']]],
            'English only' => ['languages.en-only', [['en', 'English']]],
            'German store, app without German' => ['languages.en-only', [['de', 'Deutsch'], ['en', 'English']]],
            'unsupported languages only' => ['languages.en-only', [['de', 'Deutsch'], ['pt-BR', 'Português (Brasil)']]],
            'no languages reported' => ['languages.en-only', []],
        ];
    }

    #[DataProvider('stores')]
    public function test_the_api_answers_the_fixture(string $fixture, array $storeLanguages): void
    {
        $store = new FakeCommerceProvider;
        $store->settings = new StoreSettings('AED', 'AE', languages: array_map(fn (array $l) => new StoreLanguage(...$l), $storeLanguages));
        $this->app->instance(CommerceProvider::class, $store);
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);

        $response = $this->getJson('/api/v1/catalog/languages', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertSame([], $this->validator->validate(json_decode($response->getContent()), self::SCHEMA));
        $this->assertSame(json_decode(json_encode(self::read("fixtures/catalog-v1/{$fixture}.json")), true), $response->json());
    }

    /** Card 9.2: only the languages the client allows are served, in the same shape. */
    public function test_the_api_serves_only_the_allowed_languages(): void
    {
        $store = new FakeCommerceProvider;
        $this->app->instance(CommerceProvider::class, $store);
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $tenant->forceFill([
            'store_languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية'], ['code' => 'fr', 'name' => 'Français']],
            'languages' => [['code' => 'en', 'name' => 'English']],
            'default_language' => 'en',
        ])->save();

        $response = $this->getJson('/api/v1/catalog/languages', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertSame([], $this->validator->validate(json_decode($response->getContent()), self::SCHEMA));
        $this->assertSame(json_decode(json_encode(self::read('fixtures/catalog-v1/languages.en-only.json')), true), $response->json());
        $this->assertNotContains('storeSettings', $store->calls);
    }

    public static function brokenPayloads(): array
    {
        return [
            'no languages' => [function (stdClass $r) {
                $r->data->languages = [];
            }, 'needs at least 1 items'],
            'language name as code' => [function (stdClass $r) {
                $r->data->languages[0]->code = 'English';
            }, "'English' does not match"],
            'uppercase code' => [function (stdClass $r) {
                $r->data->default_language = 'EN';
            }, "'EN' does not match"],
            'underscore region' => [function (stdClass $r) {
                $r->data->languages[0]->code = 'en_GB';
            }, "'en_GB' does not match"],
            'empty name' => [function (stdClass $r) {
                $r->data->languages[1]->name = '';
            }, 'shorter than 1'],
            'missing default' => [function (stdClass $r) {
                unset($r->data->default_language);
            }, "missing required 'default_language'"],
            'extra key' => [function (stdClass $r) {
                $r->data->languages[0]->rtl = false;
            }, "unexpected property 'rtl'"],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(Closure $break, string $expectedError): void
    {
        $response = self::read('fixtures/catalog-v1/languages.en-ar.json');
        $break($response);

        $errors = $this->validator->validate($response, self::SCHEMA);

        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }
}
