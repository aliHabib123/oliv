<?php

namespace Tests\Feature;

use App\Models\AppConfiguration;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Address;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Payment\TamaraService;
use App\Services\Shopify\ShopifyAdminService;
use App\Services\Shopify\ShopifyAdminTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.5: the guest checkout email comes from the server (CHECKOUT_GUEST_EMAIL, default
 * info@yottocode.com), is served in /v1/app-config and used when a shopper gives no email.
 * Follow-up: a client's own valid contact email (Store details) takes its place for that client.
 */
class GuestCheckoutEmailTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-Device-ID', 'test-device-1');
        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['name' => 'Shop', 'status' => 'active']);
    }

    private function createSession(array $customer): TestResponse
    {
        return $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'gid://shopify/ProductVariant/1', 'quantity' => 1]],
            'customer' => $customer,
            'shipping_address' => [
                'first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Market St',
                'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000',
            ],
            'amount' => '60.00',
            'currency' => 'AED',
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_default_is_info_at_yottocode(): void
    {
        $this->assertSame('info@yottocode.com', config('commerce.checkout.guest_email'));
    }

    public function test_app_config_serves_the_configured_guest_email(): void
    {
        config(['commerce.checkout.guest_email' => 'orders@client-ops.test']);

        $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('config.checkout.guest_email', 'orders@client-ops.test');
    }

    public function test_session_without_an_email_uses_the_guest_email(): void
    {
        config(['commerce.checkout.guest_email' => 'orders@client-ops.test']);

        foreach ([['phone' => '+971500000000'], ['email' => null, 'phone' => '+971500000000'], ['email' => '', 'phone' => '+971500000000']] as $customer) {
            $this->createSession($customer)->assertCreated();
        }

        $this->assertSame(['orders@client-ops.test'], CheckoutSession::pluck('customer_email')->unique()->values()->all());
    }

    public function test_session_keeps_the_shoppers_own_email_and_rejects_a_malformed_one(): void
    {
        $this->createSession(['email' => 'sara@example.com', 'phone' => '+971500000000'])->assertCreated();
        $this->assertSame('sara@example.com', CheckoutSession::sole()->customer_email);

        $this->createSession(['email' => 'not-an-email', 'phone' => '+971500000000'])->assertUnprocessable()->assertJsonValidationErrors('customer.email');
        $this->createSession(['email' => 'sara@example.com'])->assertUnprocessable()->assertJsonValidationErrors('customer.phone');
    }

    public function test_the_guest_email_never_unlocks_an_order_status(): void
    {
        $this->tenant->update(['commerce_platform' => 'fake']);
        $store = FakeCommerceProvider::withSampleCatalog();
        $store->orders['fake-guest-order'] = new Order(
            id: 'fake-guest-order',
            number: '#3100',
            total: new Money(6000, 'AED'),
            email: 'info@yottocode.com',
            phone: '+971 50 123 4567',
            shippingAddress: new Address('Sara', 'Ali', '1 Market St', null, 'Dubai', null, 'United Arab Emirates', '00000', '+971501234567'),
        );
        app(CommerceManager::class)->extend('fake', fn () => $store);

        foreach (['info@yottocode.com', ' INFO@YottoCode.com '] as $email) {
            $this->getJson('/api/v1/orders/fake-guest-order/status?'.http_build_query(['email' => $email]), ['X-App-Key' => $this->tenant->app_key])
                ->assertNotFound()
                ->assertJson(['ok' => false, 'error' => 'Order not found']);
        }

        $this->getJson('/api/v1/orders/fake-guest-order/status?phone=0501234567', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('order_id', 'fake-guest-order');
    }

    private function setContactEmail(Tenant $tenant, mixed $email): void
    {
        AppConfiguration::updateOrCreate(['tenant_id' => $tenant->id], ['config' => ['contact' => ['email' => $email, 'phone' => '+971500000009']]]);
    }

    public function test_client_contact_email_is_the_guest_email_for_that_client_only(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $this->setContactEmail($this->tenant, ' orders@my-shop.test ');

        $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('config.checkout.guest_email', 'orders@my-shop.test')
            ->assertJsonPath('config.contact.email', ' orders@my-shop.test ');
        $this->getJson('/api/v1/app-config', ['X-App-Key' => $other->app_key])
            ->assertOk()
            ->assertJsonPath('config.checkout.guest_email', 'info@yottocode.com');

        $this->createSession(['phone' => '+971500000000'])->assertCreated();
        $this->assertSame('orders@my-shop.test', CheckoutSession::sole()->customer_email);

        $this->createSession(['email' => 'sara@example.com', 'phone' => '+971500000000'])->assertCreated();
        $this->assertSame('sara@example.com', CheckoutSession::latest('id')->first()->customer_email, "The shopper's own email still wins.");
    }

    public function test_missing_or_invalid_contact_email_falls_back_to_the_global_guest_email(): void
    {
        config(['commerce.checkout.guest_email' => 'orders@client-ops.test']);

        foreach ([null, '', '   ', 'not-an-email', 'shop@', ['x@y.test']] as $email) {
            $this->setContactEmail($this->tenant, $email);

            $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])
                ->assertOk()
                ->assertJsonPath('config.checkout.guest_email', 'orders@client-ops.test');
        }

        $this->createSession(['phone' => '+971500000000'])->assertCreated();
        $this->assertSame('orders@client-ops.test', CheckoutSession::sole()->customer_email);
    }

    public function test_store_order_and_psp_payloads_carry_the_client_guest_email(): void
    {
        $this->setContactEmail($this->tenant, 'orders@my-shop.test');
        $this->createSession(['phone' => '+971500000000'])->assertCreated();
        $session = CheckoutSession::sole();

        Http::fake(['*' => Http::response(['error' => 'no'], 400)]);
        $gateway = PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tamara', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['api_token' => 'tk_test']]);

        try {
            app(TamaraService::class)->initializePayment($session, $gateway);
        } catch (\Throwable) {
        }

        Http::assertSent(fn (Request $request) => ($request->data()['consumer']['email'] ?? null) === 'orders@my-shop.test');

        $shopify = new class(app(ShopifyAdminTokenService::class)) extends ShopifyAdminService
        {
            public array $variables = [];

            protected function adminGraphql(Tenant $tenant, string $query, array $variables = []): array
            {
                $this->variables = $variables;

                return ['orderCreate' => ['order' => ['id' => 'gid://shopify/Order/1', 'name' => '#1001'], 'userErrors' => []]];
            }
        };
        $shopify->createOrder($session);
        $this->assertSame('orders@my-shop.test', $shopify->variables['order']['email']);
    }

    public function test_neither_the_client_contact_email_nor_the_global_one_unlocks_an_order_status(): void
    {
        $this->setContactEmail($this->tenant, 'Orders@My-Shop.test');
        $this->tenant->update(['commerce_platform' => 'fake']);
        $store = FakeCommerceProvider::withSampleCatalog();

        foreach (['contact' => 'orders@my-shop.test', 'global' => 'info@yottocode.com', 'shopper' => 'sara@example.com'] as $id => $email) {
            $store->orders["fake-{$id}"] = new Order(
                id: "fake-{$id}",
                number: '#31'.strlen($id),
                total: new Money(6000, 'AED'),
                email: $email,
                phone: '+971 50 123 4567',
            );
        }
        app(CommerceManager::class)->extend('fake', fn () => $store);

        foreach (['fake-contact' => ' ORDERS@my-shop.test', 'fake-global' => 'info@yottocode.com'] as $order => $email) {
            $this->getJson("/api/v1/orders/{$order}/status?".http_build_query(['email' => $email]), ['X-App-Key' => $this->tenant->app_key])
                ->assertNotFound();
            $this->getJson("/api/v1/orders/{$order}/status?phone=0501234567", ['X-App-Key' => $this->tenant->app_key])
                ->assertOk();
        }

        $this->getJson('/api/v1/orders/fake-shopper/status?email=sara@example.com', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('order_id', 'fake-shopper');
    }

    /** An app order in the fake store for the last checkout session, linked as checkout does. */
    private function placeOrderFor(FakeCommerceProvider $store, string $id): CheckoutSession
    {
        $session = CheckoutSession::latest('id')->first();
        $store->orders[$id] = new Order(
            id: $id,
            number: '#'.(4000 + count($store->orders)),
            total: new Money(6000, 'AED'),
            email: $session->customer_email,
            phone: '+971 50 123 4567',
        );
        $transaction = PaymentTransaction::create([
            'tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'tap', 'psp_transaction_id' => "chg_{$id}",
            'status' => PaymentTransaction::STATUS_CAPTURED, 'amount' => '60.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid(),
        ]);
        ShopifyOrderMapping::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'payment_transaction_id' => $transaction->id, 'shopify_order_id' => $id, 'shopify_order_name' => $store->orders[$id]->number]);

        return $session;
    }

    public function test_an_old_guest_email_never_unlocks_an_order_after_the_client_changes_it(): void
    {
        config(['commerce.checkout.guest_email' => 'info@yottocode.com']);
        $this->tenant->update(['commerce_platform' => 'fake']);
        $store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $store);
        $status = fn (string $order, array $query) => $this->getJson("/api/v1/orders/{$order}/status?".http_build_query($query), ['X-App-Key' => $this->tenant->app_key]);

        // Guest orders with the client's address, then with the global one; and a shopper's own email.
        $this->setContactEmail($this->tenant, 'old@my-shop.test');
        $this->createSession(['phone' => '+971500000000'])->assertCreated();
        $this->assertTrue($this->placeOrderFor($store, 'fake-old-contact')->customer_email_is_guest_fallback);

        $this->setContactEmail($this->tenant, null);
        $this->createSession(['phone' => '+971500000000'])->assertCreated();
        $this->placeOrderFor($store, 'fake-old-global');

        $this->createSession(['email' => 'sara@example.com', 'phone' => '+971500000000'])->assertCreated();
        $this->assertFalse($this->placeOrderFor($store, 'fake-shopper')->customer_email_is_guest_fallback);

        // The client and the server both move to new addresses.
        $this->setContactEmail($this->tenant, 'new@my-shop.test');
        config(['commerce.checkout.guest_email' => 'guest@yottocode.test']);

        $status('fake-old-contact', ['email' => 'old@my-shop.test'])->assertNotFound();
        $status('fake-old-contact', ['email' => ' OLD@my-shop.test'])->assertNotFound();
        $status('fake-old-global', ['email' => 'info@yottocode.com'])->assertNotFound();

        $status('fake-old-contact', ['phone' => '0501234567'])->assertOk()->assertJsonPath('order_id', 'fake-old-contact');
        $status('fake-old-global', ['phone' => '+971501234567'])->assertOk();
        $status('fake-shopper', ['email' => 'Sara@Example.com'])->assertOk()->assertJsonPath('order_id', 'fake-shopper');
    }
}
