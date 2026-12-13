<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use App\Services\Commerce\Shopify\ShopifyProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

class CommerceManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_clients_default_to_shopify(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active'])->refresh();

        $this->assertSame('shopify', $tenant->commerce_platform);
        $this->assertInstanceOf(ShopifyProvider::class, app(CommerceManager::class)->forTenant($tenant)->inner());
    }

    public function test_provider_is_resolved_from_the_request_client(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        request()->attributes->set('tenant', $tenant);

        $this->assertInstanceOf(ShopifyProvider::class, app(CommerceProvider::class)->inner());
    }

    public function test_resolving_without_a_client_fails(): void
    {
        $this->expectException(CommerceException::class);

        app(CommerceProvider::class);
    }

    public function test_platforms_can_be_registered(): void
    {
        $fake = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $fake);

        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        request()->attributes->set('tenant', $tenant);

        $this->assertSame($fake, app(CommerceProvider::class)->inner());
    }

    public function test_the_binding_can_be_swapped_for_a_fake(): void
    {
        $fake = FakeCommerceProvider::withSampleCatalog();
        $this->app->instance(CommerceProvider::class, $fake);

        $this->assertSame('fake', app(CommerceProvider::class)->platform());
    }

    public function test_unknown_platform_is_unsupported(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'woocommerce']);

        $this->expectException(UnsupportedFeatureException::class);

        app(CommerceManager::class)->forTenant($tenant);
    }
}
