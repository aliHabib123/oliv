<?php

namespace Tests\Feature;

use App\Models\CardBrand;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Card 2.4 moved the last controllers that called Shopify directly onto the CommerceProvider.
 * Their answers must stay the same. The JSON under tests/Fixtures/store-calls-snapshot was
 * recorded on b5c362b (before the move) against the faked store below, which answers both the
 * old and the new queries.
 *
 * Re-record only on purpose: UPDATE_SNAPSHOTS=1 php artisan test --filter StoreCallsSnapshotTest
 */
class StoreCallsSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private bool $storeDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'storefront-token',
            'shopify_admin_token' => 'admin-token',
        ]);

        Http::fake(fn (Request $request) => $this->storeDown ? Http::response('', 500) : Http::response($this->answer($request['query'] ?? '')));
    }

    public function test_payment_settings_with_the_clients_gateways_and_card_brands(): void
    {
        PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_test_secret'],
            'apple_pay_enabled' => true,
            'wallet_config' => ['apple_pay_merchant_id' => 'merchant.acme', 'apple_pay_country_code' => 'AE'],
        ]);
        CardBrand::create(['tenant_id' => $this->tenant->id, 'name' => 'Visa', 'slug' => 'visa', 'is_enabled' => true]);

        $this->assertSnapshot('payment-settings-configured', $this->getJson('/api/v1/payment-settings', $this->headers())->assertOk()->json());
    }

    public function test_payment_settings_fall_back_to_the_stores_cards_and_wallets(): void
    {
        $this->assertSnapshot('payment-settings-store', $this->getJson('/api/v1/payment-settings', $this->headers())->assertOk()->json());
    }

    public function test_payment_settings_when_the_store_is_down(): void
    {
        $this->storeDown = true;

        $this->assertSnapshot('payment-settings-store-down', $this->getJson('/api/v1/payment-settings', $this->headers())->assertOk()->json());
    }

    private function headers(): array
    {
        return ['X-App-Key' => $this->tenant->app_key];
    }

    private function assertSnapshot(string $name, array $actual): void
    {
        $path = base_path("tests/Fixtures/store-calls-snapshot/{$name}.json");

        if (env('UPDATE_SNAPSHOTS')) {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $this->assertSame(json_decode(file_get_contents($path), true), json_decode(json_encode($actual), true));
    }

    /**
     * One answer per kind of call, holding the fields of both the old and the new query.
     */
    private function answer(string $query): array
    {
        if (str_contains($query, 'paymentSettings')) {
            return ['data' => [
                'shop' => ['paymentSettings' => [
                    'acceptedCardBrands' => ['VISA', 'MASTERCARD', 'AMERICAN_EXPRESS'],
                    'cardVaultUrl' => 'https://elb.deposit.shopifycs.com/sessions',
                    'countryCode' => 'AE',
                    'currencyCode' => 'AED',
                    'enabledPresentmentCurrencies' => ['AED', 'SAR'],
                    'shopifyPaymentsAccountId' => null,
                    'supportedDigitalWallets' => ['APPLE_PAY', 'GOOGLE_PAY'],
                ]],
                'localization' => [
                    'language' => ['isoCode' => 'EN', 'endonymName' => 'English'],
                    'availableLanguages' => [['isoCode' => 'EN', 'endonymName' => 'English'], ['isoCode' => 'AR', 'endonymName' => 'العربية']],
                ],
            ]];
        }

        throw new \RuntimeException('Unexpected store call: '.$query);
    }
}
