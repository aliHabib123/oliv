<?php

namespace Tests\Feature\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the payments contract (contracts/payments/v1, card 3.11: Tamara checkout created by
 * the server; card 10.7: Stripe PaymentIntent; card 10.8: PayPal order) and every fixture in contracts/fixtures/payments-v1.
 * The live answers are checked against the same schemas in tests/Feature/TamaraServerCheckoutTest.php
 * tests/Feature/Commerce/StripeCheckoutTest.php and PayPalCheckoutTest.php.
 *
 * Fixture naming: fixtures/payments-v1/<schema>[.<case>].json is checked against
 * payments/v1/<schema>.schema.json; fixtures/payments-v1/requests/<schema>[.<case>].json against
 * payments/v1/requests/<schema>.schema.json.
 */
class PaymentsV1ContractTest extends TestCase
{
    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const RESPONSES = ['tamara_checkout', 'stripe_payment_intent', 'paypal_order', 'error'];

    private const REQUESTS = ['tamara_checkout', 'stripe_payment_intent', 'paypal_order'];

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

    private static function schemaFor(string $fixture): string
    {
        $isRequest = str_starts_with($fixture, 'fixtures/payments-v1/requests/');
        $name = explode('.', basename($fixture))[0];

        return self::BASE_URI.'payments/v1/'.($isRequest ? 'requests/' : '').$name.'.schema.json';
    }

    public static function schemas(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/payments/v1/*.schema.json'),
            glob(self::contractsDir().'/payments/v1/requests/*.schema.json'),
        );

        return collect($files)
            ->mapWithKeys(fn ($f) => [$rel = substr($f, strlen(self::contractsDir()) + 1) => [self::BASE_URI.$rel]])
            ->all();
    }

    public static function fixtures(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/fixtures/payments-v1/*.json'),
            glob(self::contractsDir().'/fixtures/payments-v1/requests/*.json'),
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
        $responses = collect(glob(self::contractsDir().'/payments/v1/*.schema.json'))->map(fn ($f) => basename($f, '.schema.json'))->all();
        $requests = collect(glob(self::contractsDir().'/payments/v1/requests/*.schema.json'))->map(fn ($f) => basename($f, '.schema.json'))->all();

        $this->assertEqualsCanonicalizing(self::RESPONSES, $responses);
        $this->assertEqualsCanonicalizing(self::REQUESTS, $requests);

        $used = collect(array_keys(self::fixtures()))->map(fn ($f) => self::schemaFor($f))->unique();
        foreach ([...array_map(fn ($n) => "payments/v1/{$n}", self::RESPONSES), ...array_map(fn ($n) => "payments/v1/requests/{$n}", self::REQUESTS)] as $schema) {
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
        $codes = collect(glob(self::contractsDir().'/fixtures/payments-v1/error.*.json'))
            ->map(fn ($f) => self::read('fixtures/payments-v1/'.basename($f))->error)->unique()->values()->all();
        $enum = $this->validator->load(self::BASE_URI.'payments/v1/error.schema.json')->properties->error->enum;

        $this->assertEqualsCanonicalizing(array_values(array_diff($enum, ['client_not_found'])), $codes);
    }

    public static function brokenPayloads(): array
    {
        return [
            'request with an amount' => ['requests/tamara_checkout', function (stdClass $p) {
                $p->amount = '0.01';
            }, "unexpected property 'amount'"],
            'request with a token' => ['requests/tamara_checkout', function (stdClass $p) {
                $p->merchant_token = 'secret';
            }, "unexpected property 'merchant_token'"],
            'request in french' => ['requests/tamara_checkout', function (stdClass $p) {
                $p->language = 'fr';
            }, 'must be one of'],
            'answer with a non-https checkout' => ['tamara_checkout.created', function (stdClass $p) {
                $p->checkout_url = 'http://checkout.tamara.co/x';
            }, 'does not match ^https://'],
            'answer for another psp' => ['tamara_checkout.created', function (stdClass $p) {
                $p->psp_type = 'tabby';
            }, 'must equal'],
            'answer without the transaction' => ['tamara_checkout.created', function (stdClass $p) {
                unset($p->transaction_id);
            }, "missing required 'transaction_id'"],
            'stripe request with an amount' => ['requests/stripe_payment_intent', function (stdClass $p) {
                $p->amount = '0.01';
            }, "unexpected property 'amount'"],
            'stripe answer with the secret key' => ['stripe_payment_intent.created', function (stdClass $p) {
                $p->secret_key = 'sk_test_1';
            }, "unexpected property 'secret_key'"],
            'stripe answer with a secret key as publishable' => ['stripe_payment_intent.created', function (stdClass $p) {
                $p->publishable_key = 'sk_test_1';
            }, 'does not match'],
            'stripe answer without the client secret' => ['stripe_payment_intent.created', function (stdClass $p) {
                unset($p->client_secret);
            }, "missing required 'client_secret'"],
            'stripe answer with an unknown wallet' => ['stripe_payment_intent.created', function (stdClass $p) {
                $p->wallets->paypal = new stdClass;
            }, "unexpected property 'paypal'"],
            'paypal request with a web scheme' => ['requests/paypal_order', function (stdClass $p) {
                $p->return_scheme = 'https';
            }, "must not match 'not'"],
            'paypal request with an uppercase scheme' => ['requests/paypal_order', function (stdClass $p) {
                $p->return_scheme = 'MyApp';
            }, 'does not match'],
            'paypal answer with a non-https approval' => ['paypal_order.created', function (stdClass $p) {
                $p->approval_url = 'http://www.paypal.com/checkoutnow';
            }, 'does not match ^https://'],
            'paypal answer with the client secret' => ['paypal_order.created', function (stdClass $p) {
                $p->client_secret = 'secret';
            }, "unexpected property 'client_secret'"],
            'unknown error code' => ['error.psp-error', function (stdClass $p) {
                $p->error = 'oops';
            }, 'must be one of'],
            'unavailable without retry_after' => ['error.psp-unavailable', function (stdClass $p) {
                unset($p->retry_after);
            }, "missing required 'retry_after'"],
            'not payable without its status' => ['error.session-not-payable', function (stdClass $p) {
                unset($p->current_status);
            }, "missing required 'current_status'"],
            'psp error without the fallback' => ['error.psp-error', function (stdClass $p) {
                unset($p->fallback_checkout_url);
            }, "missing required 'fallback_checkout_url'"],
            'not found with a fallback' => ['error.session-not-found', function (stdClass $p) {
                $p->fallback_checkout_url = null;
            }, "must not match 'not'"],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(string $fixture, Closure $break, string $expectedError): void
    {
        $relative = "fixtures/payments-v1/{$fixture}.json";
        $payload = self::read($relative);
        $break($payload);

        $errors = $this->validator->validate($payload, self::schemaFor($relative));

        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }
}
