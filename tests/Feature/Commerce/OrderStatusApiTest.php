<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Address;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\OrderLine;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\Shipment;
use App\Services\Commerce\Data\ShipmentItem;
use App\Services\Commerce\Data\Tracking;
use App\Services\Commerce\Exceptions\RateLimitedException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

class OrderStatusApiTest extends TestCase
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
        $this->stores[$this->tenant->id]->orders['fake-order-shipped'] = $this->shippedOrder();
        $this->stores[$this->otherTenant->id] = FakeCommerceProvider::withSampleCatalog();

        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $this->stores[$tenant->id]);
    }

    private function shippedOrder(array $shipments = []): Order
    {
        return new Order(
            id: 'fake-order-shipped',
            number: '#1142',
            total: new Money(32350, 'AED'),
            subtotal: new Money(29800, 'AED'),
            shipping: new Money(1500, 'AED'),
            tax: new Money(1050, 'AED'),
            paymentStatus: PaymentStatus::Paid,
            fulfillmentStatus: FulfillmentStatus::PartiallyFulfilled,
            email: 'sara@example.com',
            createdAt: '2026-11-20T10:15:00Z',
            shippingAddress: new Address('Sara', 'Haddad', 'Marina Walk 12', null, 'Dubai', 'Dubai', 'United Arab Emirates', '00000', '+971500000000'),
            lines: [new OrderLine('Linen Shirt', 2, new Money(29800, 'AED'), 'S', 'LS-S', 'fake-product-1-v1')],
            shipments: $shipments ?: [new Shipment(
                id: 'fake-shipment-1',
                status: 'success',
                tracking: [new Tracking('Aramex', 'AX123', 'https://aramex.example/track/AX123')],
                items: [new ShipmentItem('Linen Shirt', 1)],
                createdAt: '2026-11-21T08:00:00Z',
                updatedAt: '2026-11-21T08:00:00Z',
                estimatedDeliveryAt: '2026-11-23T18:00:00Z',
            )],
        );
    }

    private function orderStatus(string $orderId, ?Tenant $tenant = null)
    {
        // Every sample order is the shopper's own: the fake store's orders carry this email.
        return $this->getJson('/api/v1/orders/'.rawurlencode($orderId).'/status?email=sara%40example.com', ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
    }

    public function test_requires_a_client(): void
    {
        $this->getJson('/api/v1/orders/fake-order-1/status')->assertNotFound()->assertJson(['ok' => false, 'error' => 'Tenant not found']);
    }

    public function test_returns_the_commerce_order_only(): void
    {
        $response = $this->orderStatus('fake-order-shipped')->assertOk();

        $this->assertSame(['ok', 'data'], array_keys($response->json()));
        $response->assertJsonPath('data.number', '#1142')
            ->assertJsonPath('data.tracking_status', 'out_for_delivery')
            ->assertJsonPath('data.payment_status', 'paid');
        $response->assertJsonPath('data.id', 'fake-order-shipped')
            ->assertJsonPath('data.total', ['amount' => 32350, 'currency' => 'AED'])
            ->assertJsonPath('data.shipments.0.tracking.0.number', 'AX123');
    }

    public function test_finds_an_order_by_number(): void
    {
        $this->orderStatus('#1142')->assertOk()->assertJsonPath('data.id', 'fake-order-shipped');
        $this->orderStatus('1142')->assertOk()->assertJsonPath('data.id', 'fake-order-shipped');
        $this->orderStatus('#9999')->assertNotFound()->assertJson(['ok' => false, 'error' => 'Order not found']);
    }

    public function test_tracking_status_follows_shipments(): void
    {
        $store = $this->stores[$this->tenant->id];

        $this->orderStatus('fake-order-1')->assertOk()->assertJsonPath('data.tracking_status', 'order_placed');

        $store->orders['fake-order-shipped'] = $this->shippedOrder([
            new Shipment('fake-shipment-1', 'success'),
            new Shipment('fake-shipment-2', 'success', deliveredAt: '2026-11-23T12:00:00Z'),
        ]);

        $this->orderStatus('fake-order-shipped')->assertOk()->assertJsonPath('data.tracking_status', 'delivered');
    }

    public function test_unknown_order_is_not_found(): void
    {
        $this->orderStatus('fake-order-404')->assertNotFound()->assertJson(['ok' => false, 'error' => 'Order not found']);
    }

    public function test_store_errors_map_to_http_status(): void
    {
        $this->stores[$this->tenant->id] = new class extends FakeCommerceProvider
        {
            public function order(string $id): ?Order
            {
                throw new RateLimitedException('Slow down.');
            }
        };

        $this->orderStatus('fake-order-1')->assertStatus(429)->assertJson(['ok' => false]);
    }

    public function test_orders_are_isolated_per_client(): void
    {
        $this->orderStatus('fake-order-shipped')->assertOk();
        $this->orderStatus('fake-order-shipped', $this->otherTenant)->assertNotFound();
        $this->orderStatus('#1142', $this->otherTenant)->assertNotFound();
    }

    public function test_tracking_override_is_scoped_to_the_client(): void
    {
        $this->postJson('/api/v1/orders/%231001/tracking-status', ['tracking_status' => 'delivered'], $this->staffHeaders())
            ->assertOk()
            ->assertJson(['ok' => true, 'order_id' => 'fake-order-1', 'tracking_status' => 'delivered']);

        $this->orderStatus('fake-order-1')->assertJsonPath('data.tracking_status', 'delivered');
        $this->orderStatus('fake-order-1', $this->otherTenant)->assertJsonPath('data.tracking_status', 'order_placed');
    }

    public function test_tracking_override_needs_a_known_order(): void
    {
        $this->postJson('/api/v1/orders/fake-order-404/tracking-status', ['tracking_status' => 'delivered'], $this->staffHeaders())
            ->assertNotFound();
    }

    public function test_order_number_search_rejects_injection(): void
    {
        $store = $this->stores[$this->tenant->id];
        $attempts = ['#x OR email:someone@x.com', '#1142 OR name:*', '#1142"', '#', '#'.str_repeat('1', 21), '#11 42'];

        foreach ($attempts as $attempt) {
            $this->orderStatus($attempt)->assertNotFound()->assertJson(['ok' => false, 'error' => 'Order not found']);
            $this->postJson('/api/v1/orders/'.rawurlencode($attempt).'/tracking-status', ['tracking_status' => 'delivered'], $this->staffHeaders())
                ->assertNotFound();
        }

        $this->assertSame([], $store->orderNumberLookups);

        $this->orderStatus('#A-1142')->assertNotFound();
        $this->assertSame(['A-1142'], $store->orderNumberLookups);
    }

    private function staffHeaders(): array
    {
        config(['commerce.tracking_override_secret' => 'staff-secret']);

        return ['X-App-Key' => $this->tenant->app_key, 'X-Staff-Secret' => 'staff-secret'];
    }

    public function test_order_status_is_rate_limited_per_app_key(): void
    {
        config(['commerce.rate_limits.orders' => 1]);

        $this->orderStatus('fake-order-1')->assertOk();
        $this->orderStatus('fake-order-1')->assertStatus(429);
        $this->orderStatus('fake-order-1', $this->otherTenant)->assertOk();
    }
}
