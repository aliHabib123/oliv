<?php

namespace Tests\Feature\Countries;

use App\Enums\PaymentGatewayType;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Countries\StoreMarketsCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 9.1: payment providers follow the shopper's currency. Each provider's currencies live in
 * PaymentGatewayType; /v1/payment-settings only offers the ones that take the country's currency, and
 * a checkout session in a currency the client can't take is refused (contracts/checkout/v1/session_error).
 */
class PaymentCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'currency-device-1');
        $this->store = FakeCommerceProvider::withSampleCatalog();
        $this->store->markets = new StoreMarkets([
            new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'),
            new StoreCountry('SA', 'Saudi Arabia', 'SAR', 'ر.س'),
            new StoreCountry('US', 'United States', 'USD', '$'),
        ], 'AE');
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);

        foreach (['tabby' => ['public_key' => 'pk_tabby', 'secret_key' => 'sk_tabby', 'merchant_code' => 'acme'], 'tap' => ['public_key' => 'pk_test', 'secret_key' => 'sk_test', 'merchant_id' => '1234567']] as $type => $config) {
            PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => $type, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $config]);
        }
    }

    private function paymentTypes(array $headers = [], string $query = ''): array
    {
        $response = $this->getJson('/api/v1/payment-settings'.$query, ['X-App-Key' => $this->tenant->app_key, ...$headers])->assertOk();

        return [$response->json('payment_settings.currency_code'), array_column($response->json('payment_settings.payment_methods'), 'type')];
    }

    private function createSession(string $currency, array $headers = []): TestResponse
    {
        return $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'shipping_address' => [
                'first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Market St',
                'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000',
            ],
            'amount' => '60.00',
            'currency' => $currency,
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid(), ...$headers]);
    }

    public function test_every_provider_lists_its_currencies_in_the_enum(): void
    {
        foreach (PaymentGatewayType::cases() as $type) {
            $currencies = $type->supportedCurrencies();
            $this->assertTrue($currencies === null || ($currencies !== [] && collect($currencies)->every(fn ($c) => preg_match('/^[A-Z]{3}$/', $c) === 1)), $type->value);
        }

        $this->assertTrue(PaymentGatewayType::TABBY->supportsCurrency('aed'));
        $this->assertFalse(PaymentGatewayType::TABBY->supportsCurrency('USD'));
        $this->assertTrue(PaymentGatewayType::STRIPE->supportsCurrency('USD'));
    }

    public function test_payment_settings_hide_a_provider_that_doesnt_take_the_countrys_currency(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);

        $this->assertSame(['AED', ['tabby', 'tap']], $this->paymentTypes(['X-Country' => 'AE']));
        $this->assertSame(['SAR', ['tabby', 'tap']], $this->paymentTypes(['X-Country' => 'SA']));
        // Tabby doesn't take US dollars.
        $this->assertSame(['USD', ['tap']], $this->paymentTypes(['X-Country' => 'US']));
        $this->assertSame(['USD', ['tap']], $this->paymentTypes([], '?country=US'));
        // A country the app doesn't offer is the default one.
        $this->assertSame(['AED', ['tabby', 'tap']], $this->paymentTypes(['X-Country' => 'FR']));
        $this->assertSame(['AED', ['tabby', 'tap']], $this->paymentTypes());
    }

    public function test_without_countries_read_the_stores_currency_decides(): void
    {
        $this->assertSame(['AED', ['tabby', 'tap']], $this->paymentTypes(['X-Country' => 'US']));

        $this->store->settings = new StoreSettings('USD', 'US');
        Cache::forget("payment_settings:{$this->tenant->id}");
        CachingCommerceProvider::forget($this->tenant);
        $this->assertSame(['USD', ['tap']], $this->paymentTypes());

        // The store can't be reached: no currency to go by, so nothing is hidden.
        $this->store->settings = null;
        Cache::forget("payment_settings:{$this->tenant->id}");
        CachingCommerceProvider::forget($this->tenant);
        $this->assertSame(['USD', ['tabby', 'tap']], $this->paymentTypes());
    }

    public function test_a_session_in_a_currency_the_client_cant_take_is_refused(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', dirname(__DIR__, 3).'/contracts');

        $this->createSession('AED')->assertCreated();
        $this->createSession('USD')->assertCreated();

        // None of the client's countries pays in euros.
        $refused = $this->createSession('EUR')->assertUnprocessable();
        $this->assertSame([], $validator->validate(json_decode($refused->getContent()), 'https://contracts.yottocode.com/checkout/v1/session_error.schema.json'));
        $refused->assertExactJson(['ok' => false, 'error' => 'currency_not_supported', 'message' => 'Checkout is not available in EUR.', 'currency' => 'EUR']);

        // Only Tabby left: it doesn't take US dollars.
        PaymentGateway::where('gateway_type', 'tap')->update(['is_enabled' => false]);
        $response = $this->createSession('USD')->assertUnprocessable()->assertJsonPath('error', 'currency_not_supported');
        $this->assertSame(json_decode(file_get_contents(dirname(__DIR__, 3).'/contracts/fixtures/checkout-v1/session_error.currency-not-supported.json'), true), $response->json());

        $this->assertSame(2, CheckoutSession::where('tenant_id', $this->tenant->id)->count());
    }

    private function checkoutSession(string $currency): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '60.00',
            'currency' => $currency,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function assertRefusal(TestResponse $response, string $schema, string $fixture): void
    {
        $contracts = dirname(__DIR__, 3).'/contracts';
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', $contracts);

        $response->assertUnprocessable();
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), "https://contracts.yottocode.com/{$schema}"));
        $this->assertSame(json_decode(file_get_contents("{$contracts}/fixtures/{$fixture}"), true), $response->json());
    }

    public function test_wallet_pay_refuses_a_provider_that_doesnt_take_the_session_currency(): void
    {
        PaymentGateway::where('gateway_type', 'tap')->update(['apple_pay_enabled' => true]);
        PaymentGateway::where('gateway_type', 'tap')->first()->update(['wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.acme']]);
        $token = json_decode(file_get_contents(dirname(__DIR__, 3).'/contracts/fixtures/checkout-v1/requests/wallet_pay.apple-pay.json'), true)['token'];
        $pay = fn (CheckoutSession $session) => $this->postJson('/api/v1/checkout/wallet-pay', [
            'session_id' => $session->session_uuid, 'psp_type' => 'tap', 'wallet' => 'apple_pay', 'token' => $token,
        ], ['X-App-Key' => $this->tenant->app_key]);

        // Tap doesn't take Indian rupees: nothing goes to Tap.
        $this->assertRefusal($pay($this->checkoutSession('INR')), 'checkout/v1/error.schema.json', 'checkout-v1/error.currency-not-supported.json');
        Http::assertNothingSent();
    }

    public function test_tamara_initialize_refuses_a_session_currency_tamara_doesnt_take(): void
    {
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tamara', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['api_token' => 'tamara-token', 'notification_token' => 'n', 'merchant_url' => 'https://acme.test']]);
        $session = $this->checkoutSession('USD');

        $this->assertRefusal(
            $this->postJson('/api/v1/payments/tamara/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]),
            'payments/v1/error.schema.json',
            'payments-v1/error.currency-not-supported.json',
        );
        Http::assertNothingSent();
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
    }

    public function test_a_wallet_goes_to_a_provider_that_takes_the_currency(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);
        PaymentGateway::where('gateway_type', 'tap')->delete();
        PaymentGateway::where('gateway_type', 'tabby')->update(['sort_order' => 2, 'apple_pay_enabled' => true]);
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'stripe', 'is_enabled' => true, 'is_test_mode' => true, 'sort_order' => 1, 'apple_pay_enabled' => true, 'config' => ['publishable_key' => 'pk_stripe', 'secret_key' => 'sk_stripe']]);
        $wallets = fn (string $country) => $this->getJson('/api/v1/payment-settings', ['X-App-Key' => $this->tenant->app_key, 'X-Country' => $country])
            ->assertOk()->json('payment_settings.supported_digital_wallets');

        // Tabby is last, but it doesn't take US dollars: Stripe serves Apple Pay there.
        $this->assertSame(['apple_pay' => 'stripe'], $wallets('US'));
        $this->assertSame(['apple_pay' => 'tabby'], $wallets('AE'));
    }
}
