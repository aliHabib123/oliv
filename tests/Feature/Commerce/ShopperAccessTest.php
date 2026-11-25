<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Address;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card S1, item 3: anyone with a client's app key could read any of its orders, set an
 * order's tracking status, and shoppers without X-Device-ID shared one cart. Order status
 * now needs the phone or email on the order, the override is staff-only, and cart and
 * checkout routes need X-Device-ID.
 */
class ShopperAccessTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Tenant $otherTenant;

    /** @var array<int, FakeCommerceProvider> */
    private array $stores = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->otherTenant = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);

        $this->stores[$this->tenant->id] = FakeCommerceProvider::withSampleCatalog();
        $this->stores[$this->tenant->id]->orders['fake-order-ksa'] = new Order(
            id: 'fake-order-ksa',
            number: '#2001',
            total: new Money(10000, 'SAR'),
            email: 'Layla.Ahmed@Example.com',
            phone: '+966 55 123 4567',
            shippingAddress: new Address('Layla', 'Ahmed', 'King Fahd Rd 1', null, 'Riyadh', null, 'Saudi Arabia', '12211', '+966 50 999 8888'),
        );
        $this->stores[$this->otherTenant->id] = FakeCommerceProvider::withSampleCatalog();

        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $this->stores[$tenant->id]);
    }

    private function orderStatus(string $orderId, array $contact = [], ?Tenant $tenant = null)
    {
        $query = $contact ? '?'.http_build_query($contact) : '';

        return $this->getJson('/api/v1/orders/'.rawurlencode($orderId).'/status'.$query, ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
    }

    // ---------- Order status ----------

    public function test_order_status_needs_a_phone_or_email(): void
    {
        foreach ([[], ['phone' => ''], ['email' => '  '], ['phone' => ['x']]] as $contact) {
            $this->orderStatus('#2001', $contact)
                ->assertStatus(422)
                ->assertJson(['ok' => false, 'error' => 'contact_required']);
        }

        $this->assertSame([], $this->stores[$this->tenant->id]->orderNumberLookups, 'Nothing is looked up without a contact.');
    }

    public static function matchingContacts(): array
    {
        return [
            'email, other case and spaces' => [['email' => '  layla.ahmed@example.COM ']],
            'order phone, e.164' => [['phone' => '+966551234567']],
            'order phone, spaced' => [['phone' => '+966 55 123 4567']],
            'order phone, local with trunk zero' => [['phone' => '0551234567']],
            'order phone, 00 prefix' => [['phone' => '00966551234567']],
            'order phone, dashes' => [['phone' => '966-55-123-4567']],
            'shipping phone' => [['phone' => '0509998888']],
            'wrong phone but right email' => [['phone' => '0500000000', 'email' => 'layla.ahmed@example.com']],
        ];
    }

    #[DataProvider('matchingContacts')]
    public function test_order_status_with_the_shoppers_contact(array $contact): void
    {
        $this->orderStatus('#2001', $contact)
            ->assertOk()
            ->assertJsonPath('order_id', 'fake-order-ksa')
            ->assertJsonPath('phone', '+966 55 123 4567');
    }

    public static function wrongContacts(): array
    {
        return [
            'other email' => [['email' => 'someone@example.com']],
            'email prefix' => [['email' => 'layla.ahmed@example']],
            'other phone' => [['phone' => '+966551234568']],
            'last digits only' => [['phone' => '4567']],
            'too few digits to match a suffix' => [['phone' => '1234567']],
            'zeros' => [['phone' => '00000000000']],
            'email in the phone field' => [['phone' => 'layla.ahmed@example.com']],
        ];
    }

    #[DataProvider('wrongContacts')]
    public function test_wrong_contact_looks_like_an_unknown_order(array $contact): void
    {
        $unknown = $this->orderStatus('#9999', ['email' => 'layla.ahmed@example.com'])->assertNotFound()->json();
        $wrong = $this->orderStatus('#2001', $contact)->assertNotFound()->json();

        $this->assertSame($unknown, $wrong);
        $this->assertSame(['ok' => false, 'error' => 'Order not found'], $wrong);
    }

    public function test_order_without_contact_details_is_never_shown(): void
    {
        $this->stores[$this->tenant->id]->orders['fake-order-bare'] = new Order(id: 'fake-order-bare', number: '#3001');

        $this->orderStatus('#3001', ['email' => ''])->assertStatus(422);
        $this->orderStatus('#3001', ['phone' => '0551234567'])->assertNotFound();
    }

    public function test_orders_of_another_client_stay_hidden(): void
    {
        $this->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'], $this->otherTenant)->assertNotFound();
    }

    public function test_order_status_has_a_tighter_limit(): void
    {
        config(['commerce.rate_limits.order_status' => 10, 'commerce.rate_limits.orders' => 60]);

        for ($i = 0; $i < 10; $i++) {
            $this->orderStatus('#2001', ['phone' => '0500000000'])->assertNotFound();
        }

        $this->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'])->assertStatus(429);
        $this->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'], $this->otherTenant)->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.2'])
            ->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'])
            ->assertOk();
    }

    // ---------- Tracking override ----------

    private function override(array $headers = [])
    {
        return $this->postJson('/api/v1/orders/%232001/tracking-status', ['tracking_status' => 'delivered'], ['X-App-Key' => $this->tenant->app_key] + $headers);
    }

    public function test_tracking_override_is_off_without_a_configured_secret(): void
    {
        config(['commerce.tracking_override_secret' => null]);

        $this->override()->assertNotFound();
        $this->override(['X-Staff-Secret' => ''])->assertNotFound();

        $this->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'])->assertJsonPath('tracking_status', 'order_placed');
    }

    public function test_tracking_override_needs_the_staff_secret(): void
    {
        config(['commerce.tracking_override_secret' => 'staff-secret']);

        $this->override()->assertForbidden();
        $this->override(['X-Staff-Secret' => 'guess'])->assertForbidden();
        $this->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'])->assertJsonPath('tracking_status', 'order_placed');

        $this->override(['X-Staff-Secret' => 'staff-secret'])->assertOk()->assertJsonPath('tracking_status', 'delivered');
        $this->orderStatus('#2001', ['email' => 'layla.ahmed@example.com'])->assertJsonPath('tracking_status', 'delivered');
    }

    // ---------- Device id on cart and checkout ----------

    public static function cartAndCheckoutRoutes(): array
    {
        return [
            'cart' => ['get', '/api/v1/cart'],
            'cart add' => ['post', '/api/v1/cart/add'],
            'cart remove' => ['post', '/api/v1/cart/remove'],
            'cart update' => ['post', '/api/v1/cart/update'],
            'cart clear' => ['post', '/api/v1/cart/clear'],
            'checkout create' => ['post', '/api/v1/checkout/create'],
            'checkout session' => ['post', '/api/v1/checkout/session'],
            'record payment' => ['post', '/api/v1/checkout/record-payment'],
            'confirm' => ['post', '/api/v1/checkout/confirm'],
        ];
    }

    #[DataProvider('cartAndCheckoutRoutes')]
    public function test_cart_and_checkout_need_a_device_id(string $method, string $uri): void
    {
        foreach ([[], ['X-Device-ID' => ''], ['X-Device-ID' => 'short'], ['X-Device-ID' => 'has spaces in it'], ['X-Device-ID' => str_repeat('a', 256)]] as $device) {
            $this->json($method, $uri, [
                'product_id' => 'fake-product-1',
                'variant_id' => 'fake-product-1-v1',
                'quantity' => 1,
            ], ['X-App-Key' => $this->tenant->app_key, 'X-Customer-Token' => 'shopper-token'] + $device)
                ->assertStatus(422)
                ->assertJson(['ok' => false, 'error' => 'device_id_required']);
        }

        $this->assertSame(0, Cart::count());
        $this->assertSame([], $this->stores[$this->tenant->id]->carts);
    }

    public function test_requests_without_a_client_still_get_tenant_not_found(): void
    {
        $this->getJson('/api/v1/cart')->assertNotFound()->assertJson(['error' => 'Tenant not found']);
    }

    public function test_shoppers_keep_their_own_carts(): void
    {
        $add = fn (string $device) => $this->postJson('/api/v1/cart/add', [
            'product_id' => 'fake-product-1',
            'variant_id' => 'fake-product-1-v1',
            'quantity' => 2,
        ], ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => $device])->assertOk();

        $add('3f2b8c1e-0000-4000-8000-000000000001');

        $this->getJson('/api/v1/cart', ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => '3f2b8c1e-0000-4000-8000-000000000002'])
            ->assertOk()
            ->assertJsonPath('cart', null);
        $this->getJson('/api/v1/cart', ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => '3f2b8c1e-0000-4000-8000-000000000001'])
            ->assertOk()
            ->assertJsonPath('cart.totalQuantity', 2);
    }
}
