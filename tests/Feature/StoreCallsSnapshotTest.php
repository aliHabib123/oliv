<?php

namespace Tests\Feature;

use App\Models\CardBrand;
use App\Models\CheckoutEvent;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Tests\Support\Commerce\ShopifyFixtures;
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

        Http::fake(fn (Request $request) => $this->storeDown ? Http::response('', 500) : Http::response($this->answer($request['query'] ?? '', $request['variables'] ?? [])));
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

    public function test_web_checkout(): void
    {
        $response = $this->postJson('/api/v1/checkout/create', [
            'line_items' => [['variant_id' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]],
        ], $this->headers() + ['X-Device-ID' => 'device-1'])->assertOk()->json();

        $event = CheckoutEvent::sole()->only(['checkout_id', 'checkout_url', 'event_type', 'line_items', 'device_id', 'subtotal_price', 'total_price']);

        $this->assertSnapshot('checkout-create', ['response' => $response, 'event' => $event]);
    }

    public function test_default_variant(): void
    {
        // A GID can't travel in the path (it holds slashes), so callers send the numeric id.
        $response = $this->getJson('/api/v1/products/1001/default-variant', $this->headers())->assertOk()->json();

        $this->assertSnapshot('default-variant', $this->normaliseAmounts($response));
        $this->getJson('/api/v1/products/404/default-variant', $this->headers())->assertNotFound();
    }

    public function test_pay_reads_the_stores_currency_and_cards(): void
    {
        $pay = fn (string $type) => $this->postJson('/api/v1/pay', [
            'payment_type' => $type,
            'amount' => 100,
            'currency' => 'USD',
            'order_id' => 'ORD-1',
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'items' => [['name' => 'Linen Shirt']],
        ], $this->headers())->assertOk()->json();

        $this->assertSnapshot('pay', [
            'tabby' => Arr::only($pay('tabby'), ['success', 'payment_type', 'currency']),
            'stripe' => Arr::only($pay('stripe'), ['success', 'payment_type', 'accepted_cards', 'currency']),
        ]);
    }

    private function headers(): array
    {
        return ['X-App-Key' => $this->tenant->app_key];
    }

    /**
     * Shopify answers prices as "149.0"; the provider formats Money as "149.00". The app
     * doesn't call this endpoint, so the number must match, not its formatting.
     */
    private function normaliseAmounts(array $data): array
    {
        array_walk_recursive($data, function (&$value, $key) {
            if ($key === 'amount') {
                $value = (float) $value;
            }
        });

        return $data;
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
    private function answer(string $query, array $variables): array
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

        if (str_contains($query, 'cartCreate')) {
            $money = fn (string $amount) => ['amount' => $amount, 'currencyCode' => 'AED'];

            return ['data' => ['cartCreate' => ['cart' => [
                'id' => ShopifyFixtures::CART_ID,
                'checkoutUrl' => 'https://acme.myshopify.com/cart/c/Z2NwLXVzLWVhc3QxOjAxSjk?key=abc123',
                'totalQuantity' => 2,
                'estimatedCost' => ['subtotalAmount' => $money('298.0'), 'totalAmount' => $money('312.9')],
                'cost' => ['subtotalAmount' => $money('298.0'), 'totalAmount' => $money('312.9')],
                'lines' => ['edges' => [], 'nodes' => []],
            ], 'userErrors' => []]]];
        }

        if (preg_match('/\bproduct\(/', $query)) {
            if (($variables['id'] ?? null) !== ShopifyFixtures::PRODUCT_ID) {
                return ['data' => ['product' => null]];
            }

            $data = ShopifyFixtures::load('product');
            $variants = $data['data']['product']['variants']['nodes'];
            $data['data']['product']['variants']['edges'] = array_map(fn (array $variant) => ['node' => [
                'id' => $variant['id'],
                'title' => $variant['title'],
                'priceV2' => $variant['price'],
                'availableForSale' => $variant['availableForSale'],
            ]], $variants);

            return $data;
        }

        throw new \RuntimeException('Unexpected store call: '.$query);
    }
}
