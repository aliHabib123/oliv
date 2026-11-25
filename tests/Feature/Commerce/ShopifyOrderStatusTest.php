<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\TestCase;

/**
 * `/v1/orders/{id}/status` on a Shopify client returns what the endpoint returned
 * before the commerce layer, for the same recorded Admin payload.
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

    public function test_matches_the_pre_commerce_layer_response(): void
    {
        $legacy = $this->withoutCustomerOrderKeys(app(ShopifyAdminService::class)->getOrderStatus($this->tenant, ShopifyFixtures::ORDER_ID));

        foreach (['#1142', '1142'] as $orderId) {
            $response = $this->getJson('/api/v1/orders/'.rawurlencode($orderId).'/status?phone=%2B971500000000', ['X-App-Key' => $this->tenant->app_key])->assertOk();

            $this->assertSame($this->normaliseAmounts(['ok' => true, ...$legacy]), $this->normaliseAmounts(collect($response->json())->except('data')->all()), $orderId);
        }
    }

    /**
     * Card 2.4 reads more of the order for /v1/customer/order; the legacy response never had these.
     */
    private function withoutCustomerOrderKeys(array $status): array
    {
        unset($status['payment_gateways'], $status['customer_id'], $status['billing_address'], $status['total']['discount']);

        foreach ($status['line_items'] as $i => $line) {
            unset($status['line_items'][$i]['unit_price'], $status['line_items'][$i]['product_id'], $status['line_items'][$i]['variant_id'], $status['line_items'][$i]['options'], $status['line_items'][$i]['image']);
        }

        return $status;
    }

    /**
     * Shopify sends "323.5"; the endpoint now sends "323.50". Same value, so compare as numbers.
     */
    private function normaliseAmounts(array $status): array
    {
        foreach (['subtotal', 'shipping', 'tax', 'total'] as $key) {
            $status['total'][$key] = (float) $status['total'][$key];
        }

        foreach ($status['line_items'] as $i => $line) {
            $status['line_items'][$i]['total'] = (float) $line['total'];
        }

        return $status;
    }
}
