<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\TestCase;

/**
 * `/v1/orders/{id}/status` on a Shopify client answers the recorded Admin order as the
 * commerce order (`data`).
 */
class ShopifyOrderStatusTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        ShopifyFixtures::fake();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'storefront-token',
            'shopify_admin_token' => 'admin-token',
        ]);
    }

    public function test_answers_the_mapped_order_by_number(): void
    {
        $order = app(ShopifyAdminService::class)->getOrderStatus($this->tenant, ShopifyFixtures::ORDER_ID);

        foreach (['#1142', '1142'] as $orderId) {
            $this->getJson('/api/v1/orders/'.rawurlencode($orderId).'/status?phone=%2B971500000000', ['X-App-Key' => $this->tenant->app_key])
                ->assertOk()
                ->assertJsonMissingPath('order_name')
                ->assertJsonPath('data.number', $order['order_name'])
                ->assertJsonPath('data.total.amount', (int) round((float) $order['total']['total'] * 100))
                ->assertJsonPath('data.tracking_status', $order['tracking_status']);
        }
    }
}
