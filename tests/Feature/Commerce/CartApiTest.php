<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\CartEvent;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

class CartApiTest extends TestCase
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
        $this->stores[$this->otherTenant->id] = FakeCommerceProvider::withSampleCatalog();

        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $this->stores[$tenant->id]);
    }

    private function headers(?Tenant $tenant = null, string $device = 'device-1'): array
    {
        return ['X-App-Key' => ($tenant ?? $this->tenant)->app_key, 'X-Device-ID' => $device];
    }

    private function add(int $quantity = 2, ?Tenant $tenant = null)
    {
        return $this->postJson('/api/v1/cart/add', [
            'product_id' => 'fake-product-1',
            'variant_id' => 'fake-product-1-v1',
            'quantity' => $quantity,
        ], $this->headers($tenant));
    }

    public function test_add_keeps_the_legacy_cart_shape_and_adds_neutral_data(): void
    {
        $response = $this->add()->assertOk()->assertJsonPath('ok', true);

        $response->assertJsonStructure([
            'cart' => [
                'id',
                'totalQuantity',
                'lines' => ['edges' => [['node' => [
                    'id', 'quantity',
                    'merchandise' => ['id', 'title', 'priceV2' => ['amount', 'currencyCode'], 'compareAtPriceV2', 'availableForSale', 'quantityAvailable', 'selectedOptions', 'image', 'product' => ['id', 'title', 'description', 'featuredImage']],
                ]]]],
                'estimatedCost' => ['totalAmount' => ['amount', 'currencyCode']],
                'cost' => ['subtotalAmount', 'totalAmount'],
            ],
            'data' => ['id', 'lines', 'total_quantity', 'subtotal', 'total'],
        ]);

        $response
            ->assertJsonPath('cart.lines.edges.0.node.quantity', 2)
            ->assertJsonPath('cart.lines.edges.0.node.merchandise.id', 'fake-product-1-v1')
            ->assertJsonPath('cart.lines.edges.0.node.merchandise.priceV2', ['amount' => '149.00', 'currencyCode' => 'AED'])
            ->assertJsonPath('cart.lines.edges.0.node.merchandise.quantityAvailable', 10)
            ->assertJsonPath('data.lines.0.variant.quantity_available', 10)
            ->assertJsonPath('cart.lines.edges.0.node.merchandise.availableForSale', true)
            ->assertJsonPath('data.lines.0.variant.available', true)
            ->assertJsonPath('cart.lines.edges.0.node.merchandise.selectedOptions', [['name' => 'Size', 'value' => 'S']])
            ->assertJsonPath('cart.lines.edges.0.node.merchandise.product.id', 'fake-product-1')
            ->assertJsonPath('cart.estimatedCost.totalAmount', ['amount' => '298.00', 'currencyCode' => 'AED'])
            ->assertJsonPath('data.lines.0.variant.price', ['amount' => 14900, 'currency' => 'AED'])
            ->assertJsonPath('data.total', ['amount' => 29800, 'currency' => 'AED']);

        $cart = Cart::firstOrFail();
        $this->assertSame($response->json('cart.id'), $cart->shopify_cart_id);
        $this->assertSame('device-1', $cart->device_id);
        $this->assertSame(['add_to_cart'], CartEvent::pluck('event_type')->all());
    }

    public function test_update_remove_get_and_clear(): void
    {
        $this->add();
        $this->add(1);
        $cart = $this->getJson('/api/v1/cart', $this->headers())->assertOk()->assertJsonPath('cart.totalQuantity', 3);
        $this->assertCount(1, $this->stores[$this->tenant->id]->carts);

        $lineId = $cart->json('cart.lines.edges.0.node.id');

        $this->postJson('/api/v1/cart/update', ['line_id' => $lineId, 'quantity' => 4], $this->headers())
            ->assertOk()
            ->assertJsonPath('cart.lines.edges.0.node.quantity', 4);

        $lineId = $cart->json('cart.lines.edges.1.node.id');
        $this->postJson('/api/v1/cart/remove', ['line_id' => $lineId], $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'cart.lines.edges');

        $this->postJson('/api/v1/cart/clear', [], $this->headers())
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonCount(0, 'cart.lines.edges')
            ->assertJsonPath('data.lines', []);
    }

    public function test_routes_without_a_cart(): void
    {
        $this->getJson('/api/v1/cart', $this->headers())->assertOk()->assertJson(['ok' => true, 'cart' => null, 'data' => null]);
        $this->postJson('/api/v1/cart/clear', [], $this->headers())->assertOk()->assertJson(['ok' => true, 'cart' => null]);
        $this->postJson('/api/v1/cart/remove', ['line_id' => 'x'], $this->headers())->assertStatus(400)->assertJson(['ok' => false, 'error' => 'Cart not found']);
        $this->postJson('/api/v1/cart/add', [], $this->headers())->assertStatus(400)->assertJsonPath('ok', false);
        $this->getJson('/api/v1/cart')->assertNotFound();
    }

    public function test_an_expired_store_cart_is_replaced(): void
    {
        Cart::create(['tenant_id' => $this->tenant->id, 'device_id' => 'device-1', 'shopify_cart_id' => 'gone', 'last_activity_at' => now()]);

        $this->getJson('/api/v1/cart', $this->headers())->assertJson(['ok' => true, 'cart' => null]);
        $this->assertSame(0, Cart::count());

        Cart::create(['tenant_id' => $this->tenant->id, 'device_id' => 'device-1', 'shopify_cart_id' => 'gone', 'last_activity_at' => now()]);

        $id = $this->add()->assertOk()->json('cart.id');
        $this->assertNotSame('gone', $id);
        $this->assertSame($id, Cart::sole()->shopify_cart_id);
    }

    public function test_carts_are_isolated_per_client(): void
    {
        $this->add();

        $this->getJson('/api/v1/cart', $this->headers($this->otherTenant))->assertJson(['ok' => true, 'cart' => null]);
        $this->assertSame([], $this->stores[$this->otherTenant->id]->carts);
    }
}
