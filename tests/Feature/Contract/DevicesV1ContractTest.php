<?php

namespace Tests\Feature\Contract;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Customer\CustomerApiTestCase;
use Tests\Support\JsonSchemaValidator;

/**
 * Validates the device registration contract (contracts/devices/v1, card 3.10) and every
 * fixture in contracts/fixtures/devices-v1, and that the API answers exactly those fixtures.
 */
class DevicesV1ContractTest extends CustomerApiTestCase
{
    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const RESPONSE = self::BASE_URI.'devices/v1/register.schema.json';

    private const REQUEST = self::BASE_URI.'devices/v1/requests/register.schema.json';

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
        return collect(glob(self::contractsDir().'/fixtures/devices-v1/{,requests/}*.json', GLOB_BRACE))
            ->mapWithKeys(fn ($f) => [str_replace(self::contractsDir().'/', '', $f) => [str_replace(self::contractsDir().'/', '', $f)]])
            ->all();
    }

    public function test_schema_ids_match_paths_and_use_only_supported_keywords(): void
    {
        foreach ([self::RESPONSE, self::REQUEST] as $schema) {
            $this->assertSame($schema, $this->validator->load($schema)->{'$id'});
            $this->assertSame([], $this->validator->unsupportedKeywords($schema));
        }
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_the_schema(string $relative): void
    {
        $schema = str_contains($relative, '/requests/') ? self::REQUEST : self::RESPONSE;

        $this->assertSame([], $this->validator->validate(self::read($relative), $schema));
    }

    public function test_the_request_schema_rejects_user_id(): void
    {
        $body = self::read('fixtures/devices-v1/requests/register.json');
        $body->user_id = 1;

        $this->assertNotSame([], $this->validator->validate($body, self::REQUEST));
    }

    public function test_only_firebase_tokens_are_registered(): void
    {
        $body = self::read('fixtures/devices-v1/requests/register.json');
        $body->provider = 'onesignal';
        $this->assertNotSame([], $this->validator->validate($body, self::REQUEST));

        $this->postJson('/api/v1/device-tokens/register', (array) $body, ['X-App-Key' => $this->tenant->app_key])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider', 'errors');

        unset($body->provider);
        $this->assertSame([], $this->validator->validate($body, self::REQUEST));
        $response = $this->postJson('/api/v1/device-tokens/register', (array) $body, ['X-App-Key' => $this->tenant->app_key])->assertCreated();
        $this->assertSame('firebase', $response->json('data.provider'));
        $this->assertSame([], $this->validator->validate(json_decode($response->getContent(), false), self::RESPONSE));
    }

    public function test_the_api_answers_the_fixtures(): void
    {
        Carbon::setTestNow('2026-11-26T09:30:00Z');
        [$token] = $this->signIn();
        $body = (array) self::read('fixtures/devices-v1/requests/register.json');

        $customer = $this->postJson('/api/v1/device-tokens/register', $body, ['X-App-Key' => $this->tenant->app_key, 'X-Customer-Token' => $token])->assertCreated();
        $this->assertEquals(self::read('fixtures/devices-v1/register.customer.json'), json_decode($customer->getContent(), false));

        $guest = $this->postJson('/api/v1/device-tokens/register', $body, ['X-App-Key' => $this->tenant->app_key])->assertCreated();
        $this->assertEquals(self::read('fixtures/devices-v1/register.guest.json'), json_decode($guest->getContent(), false));
    }
}
