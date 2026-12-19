<?php

namespace Tests\Feature\Contract;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the checkout contract (contracts/checkout/v1, card 3.9: wallet payments) and every
 * fixture in contracts/fixtures/checkout-v1, which the mobile app is also tested against.
 *
 * Fixture naming: fixtures/checkout-v1/<schema>[.<case>].json is checked against
 * checkout/v1/<schema>.schema.json; fixtures/checkout-v1/requests/<schema>[.<case>].json against
 * checkout/v1/requests/<schema>.schema.json.
 */
class CheckoutV1ContractTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const RESPONSES = ['wallet_pay', 'error', 'payment_wallets', 'session_error', 'payment_pending'];

    private const REQUESTS = ['wallet_pay'];

    private JsonSchemaValidator $validator;

    private Tenant $tenant;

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

    private static function schemaFor(string $fixture): string
    {
        $isRequest = str_starts_with($fixture, 'fixtures/checkout-v1/requests/');
        $name = explode('.', basename($fixture))[0];

        return self::BASE_URI.'checkout/v1/'.($isRequest ? 'requests/' : '').$name.'.schema.json';
    }

    public static function schemas(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/checkout/v1/*.schema.json'),
            glob(self::contractsDir().'/checkout/v1/requests/*.schema.json'),
        );

        return collect($files)
            ->mapWithKeys(fn ($f) => [$rel = substr($f, strlen(self::contractsDir()) + 1) => [self::BASE_URI.$rel]])
            ->all();
    }

    public static function fixtures(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/fixtures/checkout-v1/*.json'),
            glob(self::contractsDir().'/fixtures/checkout-v1/requests/*.json'),
        );

        return collect($files)
            ->mapWithKeys(fn ($f) => [$rel = substr($f, strlen(self::contractsDir()) + 1) => [$rel]])
            ->all();
    }

    #[DataProvider('schemas')]
    public function test_schema_id_matches_path_and_uses_only_supported_keywords(string $uri): void
    {
        $this->assertSame($uri, $this->validator->load($uri)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords($uri));
    }

    public function test_every_schema_has_fixtures_and_every_fixture_has_a_schema(): void
    {
        $responses = collect(glob(self::contractsDir().'/checkout/v1/*.schema.json'))->map(fn ($f) => basename($f, '.schema.json'))->all();
        $requests = collect(glob(self::contractsDir().'/checkout/v1/requests/*.schema.json'))->map(fn ($f) => basename($f, '.schema.json'))->all();

        $this->assertEqualsCanonicalizing(self::RESPONSES, $responses);
        $this->assertEqualsCanonicalizing(self::REQUESTS, $requests);

        $used = collect(array_keys(self::fixtures()))->map(fn ($f) => self::schemaFor($f))->unique();
        foreach ([...array_map(fn ($n) => "checkout/v1/{$n}", self::RESPONSES), ...array_map(fn ($n) => "checkout/v1/requests/{$n}", self::REQUESTS)] as $schema) {
            $this->assertContains(self::BASE_URI.$schema.'.schema.json', $used, "{$schema} has at least one fixture");
        }
        foreach ($used as $schema) {
            $this->assertFileExists(self::contractsDir().'/'.substr($schema, strlen(self::BASE_URI)), 'Fixture names map to an existing schema');
        }
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_its_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::schemaFor($relative)));
    }

    public function test_fixtures_cover_every_error_code_but_the_app_key_one(): void
    {
        $codes = collect(glob(self::contractsDir().'/fixtures/checkout-v1/error.*.json'))
            ->map(fn ($f) => self::read('fixtures/checkout-v1/'.basename($f))->error)->unique()->values()->all();
        $enum = $this->validator->load(self::BASE_URI.'checkout/v1/error.schema.json')->properties->error->enum;

        $this->assertEqualsCanonicalizing(array_values(array_diff($enum, ['client_not_found'])), $codes);
    }

    public static function brokenPayloads(): array
    {
        return [
            'request with an amount' => ['requests/wallet_pay.apple-pay', function (stdClass $p) {
                $p->amount = '0.01';
            }, "unexpected property 'amount'"],
            'apple pay token as a string' => ['requests/wallet_pay.apple-pay', function (stdClass $p) {
                $p->token = json_encode($p->token);
            }, 'token'],
            'google pay token as an object' => ['requests/wallet_pay.google-pay', function (stdClass $p) {
                $p->token = json_decode($p->token);
            }, 'token'],
            'unsupported psp' => ['requests/wallet_pay.apple-pay', function (stdClass $p) {
                $p->psp_type = 'tabby';
            }, 'psp_type'],
            'redirect url on a captured payment' => ['wallet_pay.captured', function (stdClass $p) {
                $p->redirect_url = 'https://example.com/3ds';
            }, 'redirect_url'],
            'psp_unavailable without retry_after' => ['error.psp-unavailable', function (stdClass $p) {
                unset($p->retry_after);
            }, 'retry_after'],
            'secret in google pay wallet' => ['payment_wallets.tap', function (stdClass $p) {
                $p->google_pay->secret_key = 'sk_live';
            }, "unexpected property 'secret_key'"],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payloads(string $fixture, Closure $break, string $expected): void
    {
        $relative = "fixtures/checkout-v1/{$fixture}.json";
        $payload = self::read($relative);
        $break($payload);

        $errors = $this->validator->validate($payload, self::schemaFor($relative));
        $this->assertNotSame([], $errors);
        $this->assertStringContainsString($expected, implode("\n", $errors));
    }

    private function liveSetup(): void
    {
        $this->tenant = Tenant::create(['name' => 'Sahara Studio', 'status' => 'active', 'commerce_platform' => 'fake']);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
        $this->withHeader('X-Device-ID', 'contract-device-1');

        PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tap',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['public_key' => 'pk_test', 'secret_key' => 'sk_test', 'merchant_id' => '1234567'],
            'apple_pay_enabled' => true,
            'google_pay_enabled' => true,
            'wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.sahara', 'google_pay_merchant_id' => 'BCR2DN4T'],
        ]);
    }

    private function checkoutSession(): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function postFixture(string $fixture, array $overrides = [])
    {
        $body = json_decode(file_get_contents(self::contractsDir()."/fixtures/checkout-v1/requests/{$fixture}.json"), true);

        return $this->postJson('/api/v1/checkout/wallet-pay', [...$body, 'session_id' => $this->checkoutSession()->session_uuid, ...$overrides], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function assertMatches(string $schema, string $json): void
    {
        $this->assertSame([], $this->validator->validate(json_decode($json, false), self::BASE_URI."checkout/v1/{$schema}.schema.json"));
    }

    /**
     * The request fixtures are accepted as sent, and the live answers follow the schemas.
     */
    public function test_live_wallet_pay_answers_match_the_contract(): void
    {
        $this->liveSetup();

        $status = 'CAPTURED';
        $reachable = true;
        $charges = 0;
        Http::fake(function ($request) use (&$status, &$reachable, &$charges) {
            if (! $reachable) {
                throw new ConnectionException('timed out');
            }

            // Tap charge ids are unique: one per charge request.
            return str_ends_with($request->url(), '/v2/tokens')
                ? Http::response(['id' => 'tok_1'])
                : Http::response(['id' => 'chg_'.(++$charges), 'status' => $status, 'transaction' => ['url' => 'https://sandbox.payments.tap.company/3ds/chg_1']]);
        });

        foreach (['wallet_pay.apple-pay', 'wallet_pay.google-pay'] as $fixture) {
            $this->assertMatches('wallet_pay', $this->postFixture($fixture)->assertOk()->getContent());
        }

        $status = 'INITIATED';
        $this->assertMatches('wallet_pay', $this->postFixture('wallet_pay.google-pay')->assertOk()->assertJsonPath('status', 'pending')->getContent());

        $status = 'DECLINED';
        $this->assertMatches('error', $this->postFixture('wallet_pay.apple-pay')->assertStatus(402)->getContent());

        $reachable = false;
        $this->assertMatches('error', $this->postFixture('wallet_pay.apple-pay')->assertStatus(503)->getContent());

        $this->assertMatches('error', $this->postFixture('wallet_pay.apple-pay', ['psp_type' => 'aps'])->assertStatus(422)->getContent());
        $this->assertMatches('error', $this->postFixture('wallet_pay.apple-pay', ['token' => 'x'])->assertStatus(422)->getContent());
        $this->assertMatches('error', $this->postFixture('wallet_pay.apple-pay', ['session_id' => (string) Str::uuid()])->assertStatus(404)->getContent());

        $closed = $this->checkoutSession();
        $closed->update(['status' => CheckoutSession::STATUS_EXPIRED]);
        $this->assertMatches('error', $this->postFixture('wallet_pay.apple-pay', ['session_id' => $closed->session_uuid])->assertStatus(409)->getContent());
    }

    public function test_live_payment_settings_wallets_match_the_contract(): void
    {
        $this->liveSetup();
        Http::fake();

        $methods = $this->getJson('/api/v1/payment-settings', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('payment_settings.payment_methods');

        $this->assertNotEmpty($methods);
        foreach ($methods as $method) {
            $this->assertMatches('payment_wallets', json_encode((object) $method['wallets']));
        }
        $this->assertSame(['apple_pay', 'google_pay'], array_keys($methods[0]['wallets']));
    }
}
