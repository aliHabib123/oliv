<?php

namespace Tests\Feature;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Exceptions\UnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 3.11: the server creates the Tamara checkout with the client's token; the app only opens
 * the checkout_url. contracts/payments/v1.
 */
class TamaraServerCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'tamara-secret-token-3f9a';

    private const SCHEMAS = 'https://contracts.yottocode.com/payments/v1/';

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    /** @var list<array{message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://yottocode.com']);

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = ['message' => $e->message, 'context' => $e->context]);
    }

    private function gateway(array $config = ['api_token' => self::TOKEN], bool $enabled = true): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tamara',
            'is_enabled' => $enabled,
            'is_test_mode' => true,
            'config' => $config,
        ]);
    }

    private function checkoutSession(array $overrides = []): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '313.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000001',
            'shipping_address' => [
                'first_name' => 'Sara', 'last_name' => 'Haddad', 'address1' => 'Villa 12, Street 4', 'city' => 'Dubai',
                'province' => 'Jumeirah', 'country_code' => 'AE', 'phone' => '+971500000002',
            ],
            'line_items' => [
                ['variant_id' => 'fake-product-1-v1', 'quantity' => 1],
                ['variant_id' => 'fake-product-2-v1', 'quantity' => 2],
            ],
            'expires_at' => now()->addMinutes(30),
            ...$overrides,
        ]);
    }

    private function fakeTamara(int $status = 200, ?array $body = null): void
    {
        Http::fake(['api-sandbox.tamara.co/*' => Http::response($body ?? [
            'order_id' => 'tamara-order-1',
            'checkout_id' => 'tamara-checkout-1',
            'checkout_url' => 'https://checkout-sandbox.tamara.co/checkout/tamara-order-1',
            'status' => 'new',
        ], $status)]);
    }

    private function initialize(array $body, bool $withKey = true)
    {
        return $this->postJson('/api/v1/payments/tamara/initialize', $body, $withKey ? ['X-App-Key' => $this->tenant->app_key] : []);
    }

    private function sentPayload(): array
    {
        $sent = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/checkout'));
        $this->assertCount(1, $sent);

        return $sent[0][0]->data();
    }

    private function assertMatchesSchema(string $schema, string $json): void
    {
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($json), self::SCHEMAS.$schema.'.schema.json'));
    }

    public function test_server_creates_the_tamara_checkout_from_the_session_with_its_own_token(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession();

        $response = $this->initialize(['session_id' => $session->session_uuid, 'amount' => '0.01'])->assertOk();

        $transaction = PaymentTransaction::sole();
        $response->assertExactJson([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'order_id' => 'tamara-order-1',
            'checkout_url' => 'https://checkout-sandbox.tamara.co/checkout/tamara-order-1',
            'psp_type' => 'tamara',
        ]);
        $this->assertMatchesSchema('tamara_checkout', $response->getContent());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-sandbox.tamara.co/checkout'
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN));

        $payload = $this->sentPayload();
        $money = fn (float $amount) => ['amount' => $amount, 'currency' => 'AED'];
        $this->assertSame($session->session_uuid, $payload['order_reference_id']);
        $this->assertEquals($money(313), $payload['total_amount'], 'The amount is the session\'s, never the request\'s.');
        $this->assertSame('en_US', $payload['locale']);
        $this->assertSame('AE', $payload['country_code']);
        $this->assertSame('AE', $this->store->context?->country, 'Lines are priced for the shipping country.');
        $this->assertEquals([
            ['reference_id' => 'fake-product-1-v1', 'type' => 'Physical', 'name' => 'Linen Shirt', 'sku' => 'fake-product-1-v1', 'quantity' => 1,
                'unit_price' => $money(149), 'discount_amount' => $money(0), 'tax_amount' => $money(0), 'total_amount' => $money(149)],
            ['reference_id' => 'fake-product-2-v1', 'type' => 'Physical', 'name' => 'Silk Scarf', 'sku' => 'fake-product-2-v1', 'quantity' => 2,
                'unit_price' => $money(89.5), 'discount_amount' => $money(0), 'tax_amount' => $money(0), 'total_amount' => $money(179)],
        ], $payload['items']);
        $this->assertEquals($money(0), $payload['tax_amount']);
        $this->assertArrayHasKey('discount', $payload, '149 + 179 is over the session amount, so the difference is a discount.');
        $this->assertEquals(['name' => 'Discount', 'amount' => $money(15)], $payload['discount']);
        $this->assertEquals($money(0), $payload['shipping_amount']);
        $this->assertSame(['email' => 'sara@example.com', 'phone_number' => '+971500000001', 'first_name' => 'Sara', 'last_name' => 'Haddad'], $payload['consumer']);
        $this->assertSame([
            'first_name' => 'Sara', 'last_name' => 'Haddad', 'line1' => 'Villa 12, Street 4', 'region' => 'Jumeirah',
            'city' => 'Dubai', 'country_code' => 'AE', 'phone_number' => '+971500000002',
        ], $payload['shipping_address']);
        $this->assertSame($payload['shipping_address'], $payload['billing_address']);
        $this->assertSame([
            'success' => 'https://yottocode.com/payments/tamara/success',
            'failure' => 'https://yottocode.com/payments/tamara/failure',
            'cancel' => 'https://yottocode.com/payments/tamara/cancel',
            'notification' => 'https://yottocode.com/api/webhooks/tamara',
        ], $payload['merchant_url']);

        $this->assertSame('tamara', $transaction->psp_type);
        $this->assertSame('tamara-order-1', $transaction->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $transaction->status);
        $this->assertSame('313.00', $transaction->amount);
        $this->assertSame('AED', $transaction->currency);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame('tamara', $session->fresh()->psp_type);
    }

    public function test_the_difference_above_the_lines_is_shipping(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession(['amount' => '348.00']);

        $this->initialize(['session_id' => $session->session_uuid])->assertOk();

        $payload = $this->sentPayload();
        $this->assertEquals(['amount' => 20, 'currency' => 'AED'], $payload['shipping_amount']);
        $this->assertArrayNotHasKey('discount', $payload);
    }

    public static function unpricedStores(): array
    {
        return [
            'store down' => ['down'],
            'other currency' => ['currency'],
            'unknown variant' => ['variant'],
        ];
    }

    #[DataProvider('unpricedStores')]
    public function test_one_line_for_the_whole_order_when_the_store_cannot_price_the_lines(string $case): void
    {
        $this->gateway();
        $this->fakeTamara();
        $lines = [['variant_id' => $case === 'variant' ? 'gone-v1' : 'fake-product-1-v1', 'quantity' => 1]];
        $session = $this->checkoutSession(['line_items' => $lines, 'currency' => $case === 'currency' ? 'SAR' : 'AED']);

        if ($case === 'down') {
            app(CommerceManager::class)->extend('fake', fn () => throw new UnavailableException('Store unavailable.'));
        }

        $this->initialize(['session_id' => $session->session_uuid])->assertOk();

        $payload = $this->sentPayload();
        $currency = $case === 'currency' ? 'SAR' : 'AED';
        $this->assertCount(1, $payload['items']);
        $this->assertSame($session->session_uuid, $payload['items'][0]['reference_id']);
        $this->assertEquals(['amount' => 313, 'currency' => $currency], $payload['items'][0]['total_amount']);
        $this->assertEquals(['amount' => 0, 'currency' => $currency], $payload['shipping_amount']);
        $this->assertArrayNotHasKey('discount', $payload);
    }

    public function test_arabic_shoppers_get_the_arabic_checkout(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession();

        $this->initialize(['session_id' => $session->session_uuid, 'language' => 'ar'])->assertOk();

        $this->assertSame('ar_SA', $this->sentPayload()['locale']);
    }

    public function test_a_repeat_call_answers_the_same_open_checkout_without_a_second_tamara_order(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession();

        $first = $this->initialize(['session_id' => $session->session_uuid])->assertOk()->json();
        $second = $this->initialize(['session_id' => $session->session_uuid])->assertOk()->json();

        $this->assertSame($first, $second);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/checkout')));
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_a_concurrent_call_is_told_to_retry(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession();
        $lock = Cache::lock("checkout:tamara:{$this->tenant->id}:{$session->id}", 90);
        $lock->get();

        $response = $this->initialize(['session_id' => $session->session_uuid])
            ->assertStatus(409)
            ->assertHeader('Retry-After', '5')
            ->assertExactJson(['ok' => false, 'error' => 'payment_in_progress', 'message' => 'The Tamara checkout for this session is being created.', 'retry_after' => 5]);
        $this->assertMatchesSchema('error', $response->getContent());
        Http::assertNothingSent();

        $lock->release();
        $this->initialize(['session_id' => $session->session_uuid])->assertOk();
    }

    public function test_another_methods_payment_on_the_session_is_not_replaced(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession(['status' => CheckoutSession::STATUS_PAYMENT_INITIATED, 'psp_type' => 'tabby']);
        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'tabby',
            'psp_transaction_id' => 'tabby-1', 'status' => PaymentTransaction::STATUS_PENDING, 'amount' => '313.00',
            'currency' => 'AED', 'idempotency_key' => (string) Str::uuid(),
        ]);

        $response = $this->initialize(['session_id' => $session->session_uuid])
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'payment_in_progress'])
            ->assertJsonMissingPath('retry_after');
        $this->assertMatchesSchema('error', $response->getContent());
        Http::assertNothingSent();
    }

    public static function unpayableSessions(): array
    {
        return [
            'failed' => [['status' => CheckoutSession::STATUS_FAILED], 'failed'],
            'expired' => [['status' => CheckoutSession::STATUS_EXPIRED], 'expired'],
            'past its expiry, not yet reaped' => [['expires_at' => now()->subMinute()], 'expired'],
            'already paid' => [['status' => CheckoutSession::STATUS_AUTHORIZED], 'authorized'],
            'order placed' => [['status' => CheckoutSession::STATUS_ORDER_CREATED], 'order_created'],
        ];
    }

    #[DataProvider('unpayableSessions')]
    public function test_a_session_that_cannot_be_paid_is_refused(array $overrides, string $status): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession($overrides);

        $response = $this->initialize(['session_id' => $session->session_uuid])
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'session_not_payable', 'current_status' => $status]);
        $this->assertMatchesSchema('error', $response->getContent());
        Http::assertNothingSent();
    }

    public static function missingGateways(): array
    {
        return ['none' => [false], 'switched off' => [true]];
    }

    #[DataProvider('missingGateways')]
    public function test_a_client_without_tamara_gets_psp_not_configured(bool $disabledGateway): void
    {
        if ($disabledGateway) {
            $this->gateway(enabled: false);
        }
        $this->fakeTamara();
        $session = $this->checkoutSession();

        $response = $this->initialize(['session_id' => $session->session_uuid])
            ->assertStatus(422)
            ->assertExactJson(['ok' => false, 'error' => 'psp_not_configured', 'message' => 'Tamara is not set up for this store.', 'fallback_checkout_url' => null]);
        $this->assertMatchesSchema('error', $response->getContent());
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
    }

    public static function tamaraFailures(): array
    {
        return [
            'refused' => [400, 502, 'psp_error'],
            'bad token' => [401, 502, 'psp_error'],
            'tamara down' => [503, 503, 'psp_unavailable'],
            'unreachable' => [0, 503, 'psp_unavailable'],
        ];
    }

    #[DataProvider('tamaraFailures')]
    public function test_tamara_failures_leave_the_session_open_and_log_no_secrets_or_shopper_details(int $tamaraStatus, int $status, string $error): void
    {
        $this->gateway();
        $session = $this->checkoutSession();
        Http::fake(['api-sandbox.tamara.co/*' => $tamaraStatus === 0
            ? fn () => throw new ConnectionException('cURL error 28: Operation timed out')
            : Http::response(['message' => 'Consumer sara@example.com +971500000001 is not eligible', 'errors' => [['error_code' => 'consumer_not_eligible', 'data' => ['phone_number' => '+971500000001']]]], $tamaraStatus)]);

        $response = $this->initialize(['session_id' => $session->session_uuid])
            ->assertStatus($status)
            ->assertJson(['ok' => false, 'error' => $error]);
        $this->assertMatchesSchema('error', $response->getContent());

        $this->assertSame(0, PaymentTransaction::count());
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);

        $logs = json_encode($this->logged);
        $this->assertStringContainsString('Tamara', $logs);
        foreach ([self::TOKEN, 'sara@example.com', '+971500000001', '+971500000002', 'Haddad', 'Villa 12'] as $secret) {
            $this->assertStringNotContainsString($secret, $logs);
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        if ($tamaraStatus >= 400) {
            $this->assertStringContainsString('consumer_not_eligible', $logs);
        }
    }

    public function test_the_tamara_token_is_never_in_an_answer_or_a_log(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession();

        $response = $this->initialize(['session_id' => $session->session_uuid])->assertOk();

        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, json_encode($this->logged));
        $this->assertStringNotContainsString(self::TOKEN, json_encode(PaymentTransaction::sole()->psp_session_data));
    }

    public function test_request_errors(): void
    {
        $this->initialize([])
            ->assertStatus(422)
            ->assertExactJson(['ok' => false, 'error' => 'validation_failed', 'message' => 'The session id field is required.', 'errors' => ['session_id' => ['The session id field is required.']]]);

        $this->initialize(['session_id' => 'x', 'language' => 'fr'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonStructure(['errors' => ['language']]);

        $response = $this->initialize(['session_id' => (string) Str::uuid()])
            ->assertStatus(404)
            ->assertExactJson(['ok' => false, 'error' => 'session_not_found', 'message' => 'Checkout session not found.']);
        $this->assertMatchesSchema('error', $response->getContent());

        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $theirs = $this->checkoutSession(['tenant_id' => $other->id]);
        $this->initialize(['session_id' => $theirs->session_uuid])->assertStatus(404)->assertJsonPath('error', 'session_not_found');

        $this->initialize(['session_id' => $theirs->session_uuid], withKey: false)
            ->assertStatus(404)
            ->assertJsonPath('error', 'client_not_found');
    }

    public function test_record_payment_accepts_only_the_tamara_order_the_server_created(): void
    {
        $this->gateway();
        $this->fakeTamara();
        $session = $this->checkoutSession();
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'test-device-1'];

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tamara', 'psp_transaction_id' => 'made-by-the-app'], $headers)
            ->assertStatus(409)
            ->assertJsonPath('ok', false);
        $this->assertSame(0, PaymentTransaction::count());
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);

        $transactionId = $this->initialize(['session_id' => $session->session_uuid])->assertOk()->json('transaction_id');

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tamara', 'psp_transaction_id' => 'tamara-order-1'], $headers)
            ->assertOk()
            ->assertJson(['ok' => true, 'transaction_id' => $transactionId]);
        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tamara', 'psp_transaction_id' => 'another-order'], $headers)
            ->assertStatus(409);
        $this->assertSame(1, PaymentTransaction::count());
    }
}
