<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Tenant;
use App\Services\Commerce\Shopify\StorefrontQueries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\TestCase;

class ShopifyCartAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_cart_operation_requests_available_for_sale(): void
    {
        $this->assertMatchesRegularExpression('/merchandise\s*\{\s*\.\.\. on ProductVariant\s*\{[^}]*\bavailableForSale\b/', StorefrontQueries::CART_FRAGMENT);

        foreach (['CART', 'CART_CREATE', 'CART_LINES_ADD', 'CART_LINES_UPDATE', 'CART_LINES_REMOVE'] as $operation) {
            $this->assertStringContainsString('...CartFields', constant(StorefrontQueries::class.'::'.$operation), $operation);
        }
    }

    public function test_line_availability_is_sent_in_both_cart_shapes(): void
    {
        ShopifyFixtures::fake(['Cart' => 'cart_availability']);

        $tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'storefront-token',
            'shopify_admin_token' => 'admin-token',
        ]);
        Cart::create(['tenant_id' => $tenant->id, 'device_id' => 'device-1', 'shopify_cart_id' => ShopifyFixtures::CART_ID]);

        $response = $this->getJson('/api/v1/cart', ['X-App-Key' => $tenant->app_key, 'X-Device-ID' => 'device-1'])->assertOk();

        $this->assertSame([true, false, true], $response->json('cart.lines.edges.*.node.merchandise.availableForSale'));
        $this->assertSame([7, 0, null], $response->json('cart.lines.edges.*.node.merchandise.quantityAvailable'));
        $this->assertSame([true, false, true], $response->json('data.lines.*.variant.available'));
        $this->assertSame([7, 0, null], $response->json('data.lines.*.variant.quantity_available'));
        $this->assertStringContainsString('availableForSale', ShopifyFixtures::documentsFor('Cart')[0]);
    }
}
