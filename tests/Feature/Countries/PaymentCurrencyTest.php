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
 * Card 9.1: each provider's usual currencies live in PaymentGatewayType, and a checkout session in a
 * currency none of the client's countries pays in is refused (contracts/checkout/v1/session_error).
 * Card 9.5: those currencies are advice for the portal only: they no longer hide a provider from
 * /v1/payment-settings or refuse a session, wallet-pay or Tamara initialize.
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

    public function test_payment_settings_follow_the_countrys_currency_but_hide_nothing_by_it(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'paypal', 'is_enabled' => true, 'is_test_mode' => true, 'sort_order' => 5, 'config' => ['client_id' => 'paypal-client', 'client_secret' => 'paypal-secret']]);

        // PayPal usually doesn't take dirhams or riyals and Tabby usually doesn't take dollars: all still shown.
        $this->assertSame(['AED', ['tabby', 'tap', 'paypal']], $this->paymentTypes(['X-Country' => 'AE']));
        $this->assertSame(['SAR', ['tabby', 'tap', 'paypal']], $this->paymentTypes(['X-Country' => 'SA']));
        $this->assertSame(['USD', ['tabby', 'tap', 'paypal']], $this->paymentTypes(['X-Country' => 'US']));
        $this->assertSame(['USD', ['tabby', 'tap', 'paypal']], $this->paymentTypes([], '?country=US'));
        // A country the app doesn't offer is the default one.
        $this->assertSame(['AED', ['tabby', 'tap', 'paypal']], $this->paymentTypes(['X-Country' => 'FR']));
        $this->assertSame(['AED', ['tabby', 'tap', 'paypal']], $this->paymentTypes());
    }

    public function test_without_countries_read_the_stores_currency_is_used(): void
    {
        $this->assertSame(['AED', ['tabby', 'tap']], $this->paymentTypes(['X-Country' => 'US']));

        $this->store->settings = new StoreSettings('USD', 'US');
        Cache::forget("payment_settings:{$this->tenant->id}");
        CachingCommerceProvider::forget($this->tenant);
        $this->assertSame(['USD', ['tabby', 'tap']], $this->paymentTypes());

        $this->store->settings = null;
        Cache::forget("payment_settings:{$this->tenant->id}");
        CachingCommerceProvider::forget($this->tenant);
        $this->assertSame(['USD', ['tabby', 'tap']], $this->paymentTypes());
    }

    public function test_a_session_in_a_currency_none_of_the_clients_countries_pays_in_is_refused(): void
    {
        app(StoreMarketsCheck::class)->check($this->tenant);
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', dirname(__DIR__, 3).'/contracts');

        $this->createSession('AED')->assertCreated();
        $this->createSession('USD')->assertCreated();

        // None of the client's countries pays in euros.
        $refused = $this->createSession('EUR')->assertUnprocessable();
        $this->assertSame([], $validator->validate(json_decode($refused->getContent()), 'https://contracts.yottocode.com/checkout/v1/session_error.schema.json'));
        $this->assertSame(json_decode(file_get_contents(dirname(__DIR__, 3).'/contracts/fixtures/checkout-v1/session_error.currency-not-supported.json'), true), $refused->json());

        // Only Tabby left: it usually doesn't take US dollars, but that's the client's call.
        PaymentGateway::where('gateway_type', 'tap')->update(['is_enabled' => false]);
        $this->createSession('USD')->assertCreated();

        $this->assertSame(3, CheckoutSession::where('tenant_id', $this->tenant->id)->count());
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

    public function test_wallet_pay_no_longer_refuses_by_currency(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['code' => '1111', 'description' => 'Declined']]], 400)]);
        PaymentGateway::where('gateway_type', 'tap')->update(['apple_pay_enabled' => true]);
        PaymentGateway::where('gateway_type', 'tap')->first()->update(['wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.acme']]);
        $token = json_decode(file_get_contents(dirname(__DIR__, 3).'/contracts/fixtures/checkout-v1/requests/wallet_pay.apple-pay.json'), true)['token'];

        // Tap usually doesn't take Indian rupees: the charge still goes to Tap.
        $response = $this->postJson('/api/v1/checkout/wallet-pay', [
            'session_id' => $this->checkoutSession('INR')->session_uuid, 'psp_type' => 'tap', 'wallet' => 'apple_pay', 'token' => $token,
        ], ['X-App-Key' => $this->tenant->app_key]);

        $this->assertNotSame('currency_not_supported', $response->json('error'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'tap.company'));
    }

    public function test_tamara_initialize_no_longer_refuses_by_currency(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Bad request'], 400)]);
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tamara', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['api_token' => 'tamara-token', 'notification_token' => 'n', 'merchant_url' => 'https://acme.test']]);

        $response = $this->postJson('/api/v1/payments/tamara/initialize', ['session_id' => $this->checkoutSession('USD')->session_uuid], ['X-App-Key' => $this->tenant->app_key]);

        $this->assertNotSame('currency_not_supported', $response->json('error'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'tamara'));
    }
}
