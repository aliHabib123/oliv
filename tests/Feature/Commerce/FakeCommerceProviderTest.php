<?php

namespace Tests\Feature\Commerce;

use App\Services\Commerce\Contracts\CommerceProvider;
use Tests\Support\Commerce\FakeCommerceProvider;

class FakeCommerceProviderTest extends AdapterTestKit
{
    private ?FakeCommerceProvider $fake = null;

    protected function provider(): CommerceProvider
    {
        if (! $this->fake) {
            $this->fake = FakeCommerceProvider::withSampleCatalog();
            $this->fake->seedCustomer('sara@example.com', 'secret-pass');
        }

        return $this->fake;
    }

    protected function knownIds(): array
    {
        return [
            'product' => 'fake-product-1',
            'product_slug' => 'linen-shirt',
            'other_product' => 'fake-product-2',
            'missing_product' => 'fake-product-404',
            'variant' => 'fake-product-1-v1',
            'collection' => 'fake-collection-women',
            'missing_collection' => 'fake-collection-404',
            'search_term' => 'linen',
            'order' => 'fake-order-1',
            'order_number' => '1001',
            'missing_order' => 'fake-order-404',
            'missing_cart' => 'fake-cart-404',
            'customer_email' => 'Sara@Example.com',
            'customer_password' => 'secret-pass',
        ];
    }
}
