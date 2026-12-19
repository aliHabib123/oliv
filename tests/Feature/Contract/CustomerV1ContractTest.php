<?php

namespace Tests\Feature\Contract;

use App\Models\CheckoutSession;
use App\Models\Tenant;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\TrackingStatus;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Validates the customer accounts contract (contracts/customer/v1, card 2.4) and every
 * fixture in contracts/fixtures/customer-v1, which the mobile app is also tested against.
 *
 * Fixture naming: fixtures/customer-v1/<schema>[.<case>].json is a response checked against
 * customer/v1/<schema>.schema.json; fixtures/customer-v1/requests/<schema>[.<case>].json is a
 * request body checked against customer/v1/requests/<schema>.schema.json.
 */
class CustomerV1ContractTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const RESPONSES = ['session', 'sign_in_options', 'profile', 'addresses', 'orders', 'order', 'wishlist', 'ack', 'error'];

    private const REQUESTS = ['signup', 'login', 'password_reset', 'profile_update', 'address_create', 'address_update', 'address_ref', 'wishlist_change', 'account_delete', 'store_login', 'social_login'];

    /**
     * Saved-address fields that POST /v1/checkout/session does not keep. Checkout validates
     * only the keys it knows, so these would be silently dropped. Empty since card 2.4.
     */
    private const CHECKOUT_DROPS = [];

    /**
     * Every endpoint of the contract (CHANGELOG). Ids travel in bodies and query strings only.
     */
    private const ENDPOINTS = [
        'POST signup', 'POST login', 'POST token/renew', 'POST logout', 'POST password/reset', 'POST delete',
        'GET sign-in-options', 'POST store-login', 'POST social-login', 'POST social-login/apple/callback',
        'GET profile', 'POST profile/update',
        'GET addresses', 'POST addresses/create', 'POST addresses/update', 'POST addresses/delete', 'POST addresses/set-default',
        'GET orders', 'GET order',
        'GET wishlist', 'POST wishlist/add', 'POST wishlist/remove',
    ];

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
        $isRequest = str_starts_with($fixture, 'fixtures/customer-v1/requests/');
        $name = explode('.', basename($fixture))[0];

        return self::BASE_URI.'customer/v1/'.($isRequest ? 'requests/' : '').$name.'.schema.json';
    }

    public static function schemas(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/customer/v1/*.schema.json'),
            glob(self::contractsDir().'/customer/v1/requests/*.schema.json'),
        );

        return collect($files)
            ->mapWithKeys(fn ($f) => [$rel = substr($f, strlen(self::contractsDir()) + 1) => [self::BASE_URI.$rel]])
            ->all();
    }

    public static function fixtures(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/fixtures/customer-v1/*.json'),
            glob(self::contractsDir().'/fixtures/customer-v1/requests/*.json'),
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
        $responses = collect(glob(self::contractsDir().'/customer/v1/*.schema.json'))
            ->map(fn ($f) => basename($f, '.schema.json'))->reject(fn ($n) => $n === 'common')->sort()->values()->all();
        $requests = collect(glob(self::contractsDir().'/customer/v1/requests/*.schema.json'))
            ->map(fn ($f) => basename($f, '.schema.json'))->sort()->values()->all();

        $this->assertEqualsCanonicalizing(self::RESPONSES, $responses);
        $this->assertEqualsCanonicalizing(self::REQUESTS, $requests);

        $used = collect(array_keys(self::fixtures()))->map(fn ($f) => self::schemaFor($f))->unique();
        foreach ([...array_map(fn ($n) => "customer/v1/{$n}", self::RESPONSES), ...array_map(fn ($n) => "customer/v1/requests/{$n}", self::REQUESTS)] as $schema) {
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

    public function test_fixtures_cover_every_error_case_the_app_handles(): void
    {
        $codes = collect(glob(self::contractsDir().'/fixtures/customer-v1/error.*.json'))
            ->map(fn ($f) => self::read('fixtures/customer-v1/'.basename($f))->error)->unique()->values()->all();

        $this->assertEqualsCanonicalizing(
            ['token_missing', 'token_invalid', 'invalid_credentials', 'validation_failed', 'rate_limited', 'not_found', 'wishlist_full', 'sign_in_not_offered', 'email_unverified', 'account_exists_sign_in_with_password'],
            $codes,
        );
    }

    public function test_every_endpoint_is_served_without_ids_in_the_path(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/v1/customer/'))
            ->flatMap(fn ($route) => array_map(fn ($method) => $method.' '.substr($route->uri(), strlen('api/v1/customer/')), array_diff($route->methods(), ['HEAD'])))
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(self::ENDPOINTS, $routes);
        $this->assertSame([], array_values(array_filter($routes, fn (string $route) => str_contains($route, '{'))));
    }

    public function test_status_enums_match_the_commerce_layer(): void
    {
        $common = $this->validator->load(self::BASE_URI.'customer/v1/common.schema.json')->{'$defs'};

        $this->assertSame(array_map(fn ($c) => $c->value, PaymentStatus::cases()), $common->payment_status->enum);
        $this->assertSame(array_map(fn ($c) => $c->value, FulfillmentStatus::cases()), $common->fulfillment_status->enum);
        $this->assertSame(
            array_map(fn ($c) => $c->value, TrackingStatus::cases()),
            $common->tracking_status->enum,
        );
    }

    public function test_order_keeps_every_commerce_order_field(): void
    {
        $order = $this->validator->load(self::BASE_URI.'customer/v1/order.schema.json')->{'$defs'};
        $dto = (new Order(id: 'o1'))->toArray();

        $this->assertSame([], array_values(array_diff(array_keys($dto), array_keys(get_object_vars($order->order->properties)))), 'Order keys from card 2.1');
        $this->assertSame([], array_values(array_diff(
            ['title', 'quantity', 'total', 'variant_title', 'sku', 'variant_id'],
            array_keys(get_object_vars($order->order_line->properties)),
        )), 'Order line keys from card 2.1');
        $this->assertSame([], array_values(array_diff(
            ['id', 'status', 'tracking', 'items', 'created_at', 'updated_at', 'delivered_at', 'estimated_delivery_at'],
            array_keys(get_object_vars($order->shipment->properties)),
        )), 'Shipment keys from card 2.1');
    }

    public function test_saved_address_and_create_request_use_the_same_fields(): void
    {
        $address = array_keys(get_object_vars($this->validator->load(self::BASE_URI.'customer/v1/common.schema.json')->{'$defs'}->address->properties));
        $create = array_keys(get_object_vars($this->validator->load(self::BASE_URI.'customer/v1/requests/address_create.schema.json')->properties));
        $postal = array_keys(get_object_vars($this->validator->load(self::BASE_URI.'customer/v1/common.schema.json')->{'$defs'}->postal_address->properties));

        $this->assertEqualsCanonicalizing(array_diff($address, ['id']), $create);
        $this->assertEqualsCanonicalizing(array_diff($address, ['id', 'is_default']), $postal);
    }

    /**
     * The app sends a saved address to checkout as is (minus id and is_default).
     */
    public function test_checkout_session_accepts_a_saved_address(): void
    {
        Http::preventStrayRequests();
        $tenant = Tenant::create(['name' => 'Sahara Studio', 'status' => 'active']);

        $saved = (array) self::read('fixtures/customer-v1/addresses.list.json')->data[0];
        unset($saved['id'], $saved['is_default']);
        // The first fixture address has no zip: checkout takes it without one.
        $this->assertNull($saved['zip']);
        $shipping = array_filter($saved, fn ($v) => $v !== null);

        $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'gid://shopify/ProductVariant/1', 'quantity' => 1]],
            'customer' => ['email' => 'sara.ali@example.com', 'phone' => '+971501234567'],
            'shipping_address' => $shipping,
            'amount' => '389.00',
            'currency' => 'AED',
        ], ['X-App-Key' => $tenant->app_key, 'X-Device-ID' => 'contract-device-1', 'Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();

        $stored = CheckoutSession::sole()->shipping_address;
        foreach ($shipping as $key => $value) {
            if (in_array($key, self::CHECKOUT_DROPS, true)) {
                $this->assertArrayNotHasKey($key, $stored, "Checkout now keeps '{$key}': remove it from CHECKOUT_DROPS");

                continue;
            }
            $this->assertSame($value, $stored[$key] ?? null, "Checkout keeps shipping_address.{$key}");
        }
    }

    public static function brokenPayloads(): array
    {
        return [
            'session without expiry' => ['session.login', function (stdClass $p) {
                unset($p->expires_at);
            }, "missing required 'expires_at'"],
            'expiry not in UTC' => ['session.login', function (stdClass $p) {
                $p->expires_at = '2026-12-09T14:30:00+04:00';
            }, 'does not match'],
            'token with spaces' => ['session.login', function (stdClass $p) {
                $p->token = 'Bearer c0a8f2b6e41d4f7a9b3e5d1c2f6a8b90';
            }, 'does not match'],
            'phone not international' => ['profile', function (stdClass $p) {
                $p->customer->phone = '0501234567';
            }, 'matches none of anyOf'],
            'shopify-style customer keys' => ['profile', function (stdClass $p) {
                $p->customer->firstName = 'Sara';
            }, "unexpected property 'firstName'"],
            'token without expiry on profile' => ['profile.password-changed', function (stdClass $p) {
                unset($p->expires_at);
            }, 'expires_at'],
            'address with lower-case country' => ['addresses.list', function (stdClass $p) {
                $p->data[0]->country_code = 'ae';
            }, 'does not match'],
            'address with 2.1 postal_code key' => ['addresses.list', function (stdClass $p) {
                $p->data[1]->postal_code = $p->data[1]->zip;
                unset($p->data[1]->zip);
            }, "unexpected property 'postal_code'"],
            'address without is_default' => ['addresses.list', function (stdClass $p) {
                unset($p->data[0]->is_default);
            }, "missing required 'is_default'"],
            'money as decimal string' => ['orders.first-page', function (stdClass $p) {
                $p->data[0]->total->amount = '389.00';
            }, 'expected integer'],
            'money with lower-case currency' => ['order.delivered', function (stdClass $p) {
                $p->data->total->currency = 'aed';
            }, 'does not match'],
            'unknown payment status' => ['order.delivered', function (stdClass $p) {
                $p->data->payment_status = 'PAID';
            }, 'must be one of'],
            'legacy tracking status' => ['order.delivered', function (stdClass $p) {
                $p->data->tracking_status = 'delivery_complete';
            }, 'must be one of'],
            'line options as a list' => ['order.delivered', function (stdClass $p) {
                $p->data->lines[0]->options = [['name' => 'Size', 'value' => 'M']];
            }, 'expected object'],
            'order without page info' => ['orders.empty', function (stdClass $p) {
                unset($p->page);
            }, "missing required 'page'"],
            'duplicate wishlist ids' => ['wishlist', function (stdClass $p) {
                $p->product_ids[] = $p->product_ids[0];
            }, 'unique'],
            'wishlist with product objects' => ['wishlist', function (stdClass $p) {
                $p->product_ids = [(object) ['id' => 'gid://shopify/Product/1']];
            }, 'expected string'],
            'validation error without field errors' => ['error.validation-signup', function (stdClass $p) {
                unset($p->errors);
            }, "missing required 'errors'"],
            'field errors as a string' => ['error.validation-signup', function (stdClass $p) {
                $p->errors->email = 'taken';
            }, 'expected array'],
            'rate limit without retry_after' => ['error.rate-limited', function (stdClass $p) {
                unset($p->retry_after);
            }, "missing required 'retry_after'"],
            'field errors on a 401' => ['error.token-invalid', function (stdClass $p) {
                $p->errors = (object) ['token' => ['expired']];
            }, "must not match 'not'"],
            'error with ok true' => ['error.not-found', function (stdClass $p) {
                $p->ok = true;
            }, 'must equal false'],
            'error code in title case' => ['error.not-found', function (stdClass $p) {
                $p->error = 'Order not found';
            }, 'does not match'],
            'signup password too short' => ['requests/signup.full', function (stdClass $p) {
                $p->password = 'abc123';
            }, 'shorter than 8'],
            'password change without current password' => ['requests/profile_update.password', function (stdClass $p) {
                unset($p->current_password);
            }, 'current_password'],
            'empty profile update' => ['requests/profile_update.clear-phone', function (stdClass $p) {
                unset($p->phone);
            }, 'at least 1'],
            'address create without country' => ['requests/address_create', function (stdClass $p) {
                unset($p->country_code);
            }, "missing required 'country_code'"],
            'address create with country name' => ['requests/address_create', function (stdClass $p) {
                $p->country = 'Kuwait';
            }, "unexpected property 'country'"],
            'address update without id' => ['requests/address_update', function (stdClass $p) {
                unset($p->id);
            }, "missing required 'id'"],
            'store login without a verifier' => ['requests/store_login', function (stdClass $p) {
                unset($p->code_verifier);
            }, "missing required 'code_verifier'"],
            'store login with a short verifier' => ['requests/store_login', function (stdClass $p) {
                $p->code_verifier = 'too-short';
            }, 'does not match'],
            'apple sign-in without a nonce' => ['requests/social_login.apple-first-time', function (stdClass $p) {
                unset($p->nonce);
            }, "missing required 'nonce'"],
            'social sign-in with another provider' => ['requests/social_login.google', function (stdClass $p) {
                $p->provider = 'facebook';
            }, 'must be one of'],
            'google sign-in without a nonce' => ['requests/social_login.google', function (stdClass $p) {
                unset($p->nonce);
            }, "missing required 'nonce'"],
            'store login without a nonce' => ['requests/store_login', function (stdClass $p) {
                unset($p->nonce);
            }, "missing required 'nonce'"],
            'session without created' => ['session.login', function (stdClass $p) {
                unset($p->created);
            }, "missing required 'created'"],
            'session without sign_in' => ['session.login', function (stdClass $p) {
                unset($p->sign_in);
            }, "missing required 'sign_in'"],
            'store sign-in with an https redirect' => ['sign_in_options.store', function (stdClass $p) {
                $p->store->redirect_uri = 'https://example.com/callback';
            }, 'none of anyOf'],
            'empty wishlist change' => ['requests/wishlist_change.merge', function (stdClass $p) {
                $p->product_ids = [];
            }, 'needs at least 1 items'],
        ];
    }

    #[DataProvider('brokenPayloads')]
    public function test_schema_rejects_broken_payload(string $fixture, Closure $break, string $expectedError): void
    {
        $relative = "fixtures/customer-v1/{$fixture}.json";
        $payload = self::read($relative);
        $this->assertSame([], $this->validator->validate($payload, self::schemaFor($relative)));
        $break($payload);

        $errors = $this->validator->validate($payload, self::schemaFor($relative));

        $this->assertNotSame([], $errors);
        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }
}
