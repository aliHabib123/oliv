<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Shopify\ShopifyAdminService;
use App\Services\Shopify\ShopifyStorefrontService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\TestCase;

class ShopifyProviderErrorsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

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
    }

    private function provider(): CommerceProvider
    {
        return app(CommerceManager::class)->forTenant($this->tenant);
    }

    public static function failures(): array
    {
        return [
            'unauthorized' => [401, '', UnauthorizedException::class],
            'rate limited' => [429, '', RateLimitedException::class],
            'server error' => [503, '', UnavailableException::class],
            'throttled' => [200, ['errors' => [['message' => 'Throttled', 'extensions' => ['code' => 'THROTTLED']]]], RateLimitedException::class],
            'graphql error' => [200, ['errors' => [['message' => 'Field does not exist']]], CommerceException::class],
        ];
    }

    #[DataProvider('failures')]
    public function test_storefront_failures_map_to_commerce_exceptions(int $status, string|array $body, string $exception): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        $this->expectException($exception);

        $this->provider()->product(ShopifyFixtures::PRODUCT_ID);
    }

    public function test_web_checkout_user_errors_are_commerce_exceptions(): void
    {
        ShopifyFixtures::fake(['WebCheckoutCreate' => 'web_checkout_create_error']);

        $this->expectException(CommerceException::class);
        $this->expectExceptionMessage('Checkout creation failed: The merchandise with id');

        $this->provider()->webCheckout([new CartLineInput(ShopifyFixtures::VARIANT_ID)]);
    }

    public function test_store_settings_and_branding_surface_store_failures(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        foreach (['storeSettings', 'storeBranding'] as $method) {
            try {
                $this->provider()->{$method}();
                $this->fail("{$method} did not throw");
            } catch (UnavailableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_admin_failures_while_setting_up_categories_are_generic(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['message' => 'Access denied for menus field. Required access: read_online_store_navigation']]])]);

        try {
            $this->provider()->allCollections();
            $this->fail('allCollections did not throw');
        } catch (CommerceException $exception) {
            $this->assertSame('The store could not complete the request.', $exception->getMessage());
        }
    }

    public function test_missing_credentials_are_unauthorized(): void
    {
        $this->tenant->update(['shopify_storefront_token' => null]);

        $this->expectException(UnauthorizedException::class);

        $this->provider()->categories();
    }

    public function test_legacy_storefront_calls_still_return_empty_on_failure(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertSame([], app(ShopifyStorefrontService::class)->searchProducts($this->tenant, 'shirt'));
    }

    public function test_cart_user_errors_throw(): void
    {
        ShopifyFixtures::fake(['CartLinesAdd' => 'cart_lines_add_missing_cart']);

        $this->expectExceptionMessage('The specified cart does not exist.');

        $this->provider()->addCartLines(ShopifyFixtures::CART_ID, [new CartLineInput(ShopifyFixtures::VARIANT_ID)]);
    }

    public function test_created_order_maps_and_errors_surface(): void
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai'],
            'line_items' => [['variant_id' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]],
        ]);

        ShopifyFixtures::fake();
        $order = $this->provider()->createOrder($session);

        $this->assertSame('gid://shopify/Order/6002', $order->id);
        $this->assertSame('#1143', $order->number);
        $this->assertSame(29800, $order->total->amount);
        $this->assertSame(PaymentStatus::Pending, $order->paymentStatus);
        $this->assertSame([['variantId' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]], ShopifyFixtures::variablesFor('orderCreate')[0]['order']['lineItems']);
        $this->assertSame($session->session_uuid, ShopifyFixtures::variablesFor('orderCreate')[0]['order']['sourceIdentifier']);

        Http::swap(new Factory);
        ShopifyFixtures::fake(['orderCreate' => 'admin_order_create_error']);

        try {
            $this->provider()->createOrder($session);
            $this->fail('Expected a CommerceException.');
        } catch (CommerceException $e) {
            $this->assertSame('The store could not complete the request.', $e->getMessage());
            $this->assertStringContainsString('Variant is out of stock', $e->getPrevious()->getMessage());
        }
    }

    public function test_mark_paid_succeeds_when_the_order_is_already_paid(): void
    {
        $transaction = $this->transaction();

        ShopifyFixtures::fake(['orderMarkAsPaid' => 'admin_mark_paid_error']);
        $this->provider()->markOrderPaid(ShopifyFixtures::ORDER_ID, $transaction);
        $this->addToAssertionCount(1);

        try {
            $this->provider()->markOrderPaid('gid://shopify/Order/6002', $transaction);
            $this->fail('Expected a CommerceException.');
        } catch (CommerceException $e) {
            $this->assertStringContainsString('Order cannot be marked as paid.', $e->getPrevious()->getMessage());
        }
    }

    public function test_order_number_search_is_quoted_and_validated(): void
    {
        ShopifyFixtures::fake();

        $this->assertSame(ShopifyFixtures::ORDER_ID, $this->provider()->findOrderId('#1142'));
        $this->assertNull($this->provider()->findOrderId('x OR email:someone@x.com'));
        $this->assertSame([['query' => 'name:"#1142"']], ShopifyFixtures::variablesFor('findOrder'));

        app(ShopifyAdminService::class)->findOrderIdByName($this->tenant, 'a"b\\');
        $this->assertSame('name:"#a\\"b\\\\"', ShopifyFixtures::variablesFor('findOrder')[1]['query']);
    }

    private function transaction(): PaymentTransaction
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai'],
            'line_items' => [['variant_id' => ShopifyFixtures::VARIANT_ID, 'quantity' => 2]],
        ]);

        return PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tabby',
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => '298.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_malformed_ids_are_unknown_without_calling_shopify(): void
    {
        ShopifyFixtures::fake();
        $provider = $this->provider();

        $this->assertNull($provider->product('not-a-gid'));
        $this->assertNull($provider->collection('gid://shopify/Collection/abc'));
        $this->assertNull($provider->cart('gid://shopify/Cart/bad id'));
        $this->assertNull($provider->order('gid://shopify/Order/1 OR 1'));
        $this->assertSame([], $provider->productsByIds(['nope', 'gid://shopify/Product/x']));

        foreach ([
            fn () => $provider->products(new ProductQuery(collectionId: 'nope')),
            fn () => $provider->addCartLines('nope', [new CartLineInput(ShopifyFixtures::VARIANT_ID)]),
            fn () => $provider->addCartLines(ShopifyFixtures::CART_ID, [new CartLineInput('nope')]),
            fn () => $provider->removeCartLines(ShopifyFixtures::CART_ID, ['nope']),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected NotFoundException.');
            } catch (NotFoundException) {
            }
        }

        Http::assertNothingSent();
    }

    public function test_admin_errors_reach_clients_as_a_generic_message(): void
    {
        $this->tenant->update(['commerce_platform' => 'shopify']);
        Http::fake(['*' => Http::response(['errors' => [['message' => 'Internal detail for tenant '.$this->tenant->id]]])]);

        $this->getJson('/api/v1/orders/%231142/status?email=sara%40example.com', ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(502)
            ->assertExactJson(['ok' => false, 'error' => 'The store could not complete the request.']);
    }

    public function test_malformed_ids_return_not_found_from_the_api(): void
    {
        ShopifyFixtures::fake();
        $headers = ['X-App-Key' => $this->tenant->app_key];

        $this->getJson('/api/v1/catalog/product?id=not-a-gid', $headers)->assertNotFound();
        $this->getJson('/api/v1/catalog/products?collection_id=nope', $headers)->assertNotFound();
        $this->getJson('/api/v1/orders/not-an-order/status?email=sara%40example.com', $headers)->assertNotFound()->assertJson(['error' => 'Order not found']);
    }
}
