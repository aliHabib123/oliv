<?php

namespace Tests\Feature\Countries;

use App\Models\CheckoutSession;
use App\Models\CountrySettings;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\StoreMarketsCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 9.5: "Show in" on each payment provider. /v1/payment-settings lists only the providers shown in
 * the shopper's country (wallets follow their provider), and a checkout session, wallet-pay, Tamara and
 * Tabby initialize, Tap initialize and hash and the APS SDK token refuse a provider not shown in the session's country (provider_not_available_in_country).
 * Ali's example: a client selling in Lebanon, the UAE, Saudi Arabia and Germany shows Tabby only in the UAE
 * and Saudi Arabia.
 */
class PaymentProvidersPerCountryTest extends TestCase
{
    use RefreshDatabase;

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    private string $contracts;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->contracts = dirname(__DIR__, 3).'/contracts';
        $this->withHeader('X-Device-ID', 'country-device-1');
        $this->store = FakeCommerceProvider::withSampleCatalog();
        $this->store->markets = new StoreMarkets([
            new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'),
            new StoreCountry('SA', 'Saudi Arabia', 'SAR', 'ر.س'),
            new StoreCountry('LB', 'Lebanon', 'USD', '$'),
            new StoreCountry('DE', 'Germany', 'EUR', '€'),
        ], 'AE');
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
        app(StoreMarketsCheck::class)->check($this->tenant);

        $this->gateway('tabby', 1, ['public_key' => 'pk_tabby', 'secret_key' => 'sk_tabby', 'merchant_code' => 'acme'], PaymentGateway::SHOW_IN_ONLY, ['AE', 'SA']);
        $this->gateway('tamara', 2, ['api_token' => 'tamara-token', 'notification_token' => 'n', 'merchant_url' => 'https://acme.test'], PaymentGateway::SHOW_IN_EXCEPT, ['DE', 'LB']);
        $this->gateway('tap', 3, ['public_key' => 'pk_test', 'secret_key' => 'sk_test', 'merchant_id' => '1234567']);
    }

    private function gateway(string $type, int $order, array $config, string $showIn = PaymentGateway::SHOW_IN_ALL, ?array $countries = null): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'gateway_type' => $type, 'is_enabled' => true, 'is_test_mode' => true,
            'sort_order' => $order, 'config' => $config, 'show_in' => $showIn, 'show_in_countries' => $countries,
        ]);
    }

    private function settings(?string $country): array
    {
        $headers = ['X-App-Key' => $this->tenant->app_key, ...($country ? ['X-Country' => $country] : [])];

        return $this->getJson('/api/v1/payment-settings', $headers)->assertOk()->json('payment_settings');
    }

    private function types(?string $country): array
    {
        return array_column($this->settings($country)['payment_methods'], 'type');
    }

    private function createSession(string $country, string $currency, array $shipping = []): TestResponse
    {
        return $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'shipping_address' => [
                'first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Market St',
                'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000', ...$shipping,
            ],
            'amount' => '60.00',
            'currency' => $currency,
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid(), 'X-Country' => $country]);
    }

    private function checkoutSession(?string $country, string $currency = 'EUR'): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '60.00',
            'currency' => $currency,
            'country' => $country,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Berlin', 'country_code' => $country],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function assertRefusal(TestResponse $response, string $schema, string $fixture): void
    {
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', $this->contracts);

        $response->assertUnprocessable();
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), "https://contracts.yottocode.com/{$schema}"));
        $this->assertSame(json_decode(file_get_contents("{$this->contracts}/fixtures/{$fixture}"), true), $response->json());
    }

    public function test_the_three_show_in_modes(): void
    {
        $this->assertTrue(PaymentGateway::showsIn(PaymentGateway::SHOW_IN_ALL, null, 'DE'));
        $this->assertTrue(PaymentGateway::showsIn(PaymentGateway::SHOW_IN_ONLY, ['AE', 'SA'], 'AE'));
        $this->assertFalse(PaymentGateway::showsIn(PaymentGateway::SHOW_IN_ONLY, ['AE', 'SA'], 'DE'));
        $this->assertFalse(PaymentGateway::showsIn(PaymentGateway::SHOW_IN_EXCEPT, ['DE'], 'de'));
        $this->assertTrue(PaymentGateway::showsIn(PaymentGateway::SHOW_IN_EXCEPT, ['DE'], 'AE'));
        // No country known: nothing hidden.
        $this->assertTrue(PaymentGateway::showsIn(PaymentGateway::SHOW_IN_ONLY, ['AE'], null));
        $this->assertSame(PaymentGateway::SHOW_IN_ALL, (new PaymentGateway)->show_in);
    }

    public function test_payment_settings_list_the_providers_shown_in_the_shoppers_country(): void
    {
        $this->assertSame(['tabby', 'tamara', 'tap'], $this->types('AE'));
        $this->assertSame(['tabby', 'tamara', 'tap'], $this->types('SA'));
        $this->assertSame(['tap'], $this->types('LB'));
        $this->assertSame(['tap'], $this->types('DE'));
        // A country the app doesn't offer, or none, is the default country (AE).
        $this->assertSame(['tabby', 'tamara', 'tap'], $this->types('FR'));
        $this->assertSame(['tabby', 'tamara', 'tap'], $this->types(null));
        $this->assertSame('EUR', $this->settings('DE')['currency_code']);

        // One cache entry per client; the filtering happens after it.
        $this->assertNotNull(cache()->get("payment_settings:{$this->tenant->id}"));
    }

    public function test_a_country_the_client_stopped_offering_is_ignored(): void
    {
        ClientCountries::offer($this->tenant, ['AE', 'SA', 'LB'], 'AE');

        // Tamara stays hidden in Lebanon; Germany is no longer offered, so its shoppers get the default country.
        $this->assertSame(['tap'], $this->types('LB'));
        $this->assertSame(['tabby', 'tamara', 'tap'], $this->types('DE'));
    }

    public function test_wallets_follow_their_provider(): void
    {
        PaymentGateway::where('gateway_type', 'tap')->delete();
        PaymentGateway::where('gateway_type', 'tabby')->update(['apple_pay_enabled' => true]);
        $this->gateway('stripe', 0, ['publishable_key' => 'pk_stripe', 'secret_key' => 'sk_stripe'])->update(['apple_pay_enabled' => true]);

        // Tabby is last, but it isn't shown in Germany: Stripe serves Apple Pay there.
        $this->assertSame(['apple_pay' => 'tabby'], $this->settings('AE')['supported_digital_wallets']);
        $this->assertSame(['apple_pay' => 'stripe'], $this->settings('DE')['supported_digital_wallets']);

        PaymentGateway::where('gateway_type', 'stripe')->update(['show_in' => PaymentGateway::SHOW_IN_EXCEPT, 'show_in_countries' => ['DE']]);
        cache()->forget("payment_settings:{$this->tenant->id}");
        $this->assertSame([], $this->settings('DE')['supported_digital_wallets']);
        $this->assertSame(['stripe'], $this->types('LB'));
    }

    public function test_a_session_keeps_the_shoppers_country(): void
    {
        $session = $this->createSession('DE', 'EUR')->assertCreated();
        $this->assertSame('DE', CheckoutSession::where('session_uuid', $session->json('session_id'))->value('country'));

        // Without countries read from the store, the shipping country is the session's.
        CountrySettings::where('tenant_id', $this->tenant->id)->first()->delete();
        $session = $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'customer' => ['phone' => '+971500000000'],
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Rue', 'city' => 'Beirut', 'country_code' => 'lb'],
            'amount' => '60.00',
            'currency' => 'USD',
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame('LB', CheckoutSession::where('session_uuid', $session->json('session_id'))->value('country'));
    }

    public function test_a_session_is_refused_when_no_provider_is_shown_in_the_country(): void
    {
        PaymentGateway::where('gateway_type', 'tap')->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE']]);

        $this->assertRefusal($this->createSession('DE', 'EUR'), 'checkout/v1/session_error.schema.json', 'checkout-v1/session_error.provider-not-available-in-country.json');
        $this->createSession('AE', 'AED')->assertCreated();

        // Switched-off providers don't count.
        PaymentGateway::where('gateway_type', 'tap')->update(['show_in' => PaymentGateway::SHOW_IN_ALL, 'is_enabled' => false]);
        $this->createSession('DE', 'EUR')->assertUnprocessable()->assertJsonPath('error', 'provider_not_available_in_country');

        // A client without providers is not checked.
        PaymentGateway::where('tenant_id', $this->tenant->id)->delete();
        $this->createSession('DE', 'EUR')->assertCreated();

        $this->assertSame(2, CheckoutSession::where('tenant_id', $this->tenant->id)->count());
    }

    public function test_wallet_pay_refuses_a_provider_not_shown_in_the_sessions_country(): void
    {
        $tap = PaymentGateway::where('gateway_type', 'tap')->first();
        $tap->update(['apple_pay_enabled' => true, 'wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.acme'], 'show_in' => PaymentGateway::SHOW_IN_EXCEPT, 'show_in_countries' => ['DE']]);
        $token = json_decode(file_get_contents("{$this->contracts}/fixtures/checkout-v1/requests/wallet_pay.apple-pay.json"), true)['token'];
        $session = $this->checkoutSession('DE');

        $this->assertRefusal(
            $this->postJson('/api/v1/checkout/wallet-pay', ['session_id' => $session->session_uuid, 'psp_type' => 'tap', 'wallet' => 'apple_pay', 'token' => $token], ['X-App-Key' => $this->tenant->app_key]),
            'checkout/v1/error.schema.json',
            'checkout-v1/error.provider-not-available-in-country.json',
        );
        Http::assertNothingSent();
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
    }

    public function test_tamara_initialize_refuses_a_session_in_a_country_tamara_isnt_shown_in(): void
    {
        $session = $this->checkoutSession('DE');

        $this->assertRefusal(
            $this->postJson('/api/v1/payments/tamara/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]),
            'payments/v1/error.schema.json',
            'payments-v1/error.provider-not-available-in-country.json',
        );
        Http::assertNothingSent();
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
    }

    public function test_tabby_initialize_refuses_a_session_in_a_country_tabby_isnt_shown_in(): void
    {
        $session = $this->checkoutSession('LB', 'USD');

        $this->postJson('/api/v1/payments/tabby/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertUnprocessable()
            ->assertExactJson(['ok' => false, 'error' => 'provider_not_available_in_country', 'message' => 'Tabby is not available in LB.', 'country' => 'LB']);
        Http::assertNothingSent();
    }

    public function test_tap_initialize_refuses_a_session_in_a_country_tap_isnt_shown_in(): void
    {
        PaymentGateway::where('gateway_type', 'tap')->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE']]);
        $session = $this->checkoutSession('DE');

        $this->postJson('/api/v1/payments/tap/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertUnprocessable()
            ->assertExactJson(['ok' => false, 'error' => 'provider_not_available_in_country', 'message' => 'Tap Payments is not available in DE.', 'country' => 'DE']);
        Http::assertNothingSent();
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
        $this->assertSame(0, $session->paymentTransactions()->count());
    }

    private function tapHash(?CheckoutSession $session, ?Tenant $tenant = null): TestResponse
    {
        return $this->postJson('/api/v1/payments/tap/hash', array_filter([
            'session_id' => $session?->session_uuid,
            'amount' => '60.00',
            'currency' => $session?->currency ?? 'EUR',
            'transaction_reference' => 'yottocode_1',
            'post_url' => '',
        ], fn ($value) => $value !== null), ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
    }

    public function test_tap_hash_refuses_a_session_in_a_country_tap_isnt_shown_in(): void
    {
        PaymentGateway::where('gateway_type', 'tap')->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE']]);

        $this->tapHash($this->checkoutSession('DE'))
            ->assertUnprocessable()
            ->assertExactJson(['ok' => false, 'error' => 'provider_not_available_in_country', 'message' => 'Tap Payments is not available in DE.', 'country' => 'DE']);

        $this->tapHash($this->checkoutSession('AE', 'AED'))->assertOk()->assertJsonPath('ok', true)->assertJsonStructure(['hash']);
        Http::assertNothingSent();
    }

    public function test_tap_hash_needs_a_payable_session_of_the_client(): void
    {
        $this->tapHash(null)->assertUnprocessable()->assertJsonValidationErrors('session_id');

        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $this->tapHash($this->checkoutSession('AE', 'AED'), $other)->assertNotFound();

        $expired = $this->checkoutSession('AE', 'AED');
        $expired->update(['expires_at' => now()->subMinute()]);
        $this->tapHash($expired)->assertStatus(409)->assertJsonPath('current_status', CheckoutSession::STATUS_EXPIRED)->assertJsonMissingPath('hash');

        $failed = $this->checkoutSession('AE', 'AED');
        $failed->update(['status' => CheckoutSession::STATUS_FAILED]);
        $this->tapHash($failed)->assertStatus(409)->assertJsonPath('current_status', CheckoutSession::STATUS_FAILED);

        $started = $this->checkoutSession('AE', 'AED');
        $started->update(['status' => CheckoutSession::STATUS_PAYMENT_INITIATED]);
        $this->tapHash($started)->assertOk()->assertJsonStructure(['hash']);
    }

    public function test_aps_sdk_token_refuses_a_session_in_a_country_aps_isnt_shown_in(): void
    {
        $this->gateway('amazon_payment_services', 4, ['merchant_identifier' => 'MID1', 'access_code' => 'aps-access', 'sha_request_phrase' => 'aps-phrase', 'sha_type' => 'sha256'], PaymentGateway::SHOW_IN_EXCEPT, ['DE']);
        $session = $this->checkoutSession('DE');

        $this->postJson('/api/v1/payments/aps/sdk-token', ['session_id' => $session->session_uuid, 'device_id' => 'device-1'], ['X-App-Key' => $this->tenant->app_key])
            ->assertUnprocessable()
            ->assertExactJson(['ok' => false, 'error' => 'provider_not_available_in_country', 'message' => 'Amazon Payment Services is not available in DE.', 'country' => 'DE']);
        Http::assertNothingSent();
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
        $this->assertSame(0, $session->paymentTransactions()->count());
    }

    public function test_a_session_without_a_country_is_not_refused(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Bad request'], 400)]);

        $response = $this->postJson('/api/v1/payments/tamara/initialize', ['session_id' => $this->checkoutSession(null)->session_uuid], ['X-App-Key' => $this->tenant->app_key]);

        $this->assertNotSame('provider_not_available_in_country', $response->json('error'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'tamara'));
    }
}
