<?php

namespace App\Services\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use App\Services\Commerce\Shopify\ShopifyProvider;
use App\Services\Shopify\ShopifyAdminService;
use App\Services\Shopify\ShopifyStorefrontService;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * Resolves a client's CommerceProvider from `tenants.commerce_platform`.
 * Register more platforms (or a fake in tests) with extend(). Catalog reads are
 * cached per client by CachingCommerceProvider.
 */
class CommerceManager
{
    /**
     * @var array<string, Closure(Tenant, Container): CommerceProvider>
     */
    private array $platforms = [];

    public function __construct(private Container $container)
    {
        $this->extend(ShopifyProvider::PLATFORM, fn (Tenant $tenant, Container $container) => new ShopifyProvider(
            $tenant,
            $container->make(ShopifyStorefrontService::class),
            $container->make(ShopifyAdminService::class),
        ));
    }

    /**
     * @param  Closure(Tenant, Container): CommerceProvider  $factory
     */
    public function extend(string $platform, Closure $factory): static
    {
        $this->platforms[$platform] = $factory;

        return $this;
    }

    public function forTenant(Tenant $tenant, ?CommerceContext $context = null): CommerceProvider
    {
        $platform = $tenant->commercePlatform();

        if (! isset($this->platforms[$platform])) {
            throw new UnsupportedFeatureException("Commerce platform [{$platform}] is not supported.");
        }

        $provider = new CachingCommerceProvider(($this->platforms[$platform])($tenant, $this->container), $tenant);

        return $context ? $provider->withContext($context) : $provider;
    }

    /**
     * @return list<string>
     */
    public function platforms(): array
    {
        return array_keys($this->platforms);
    }
}
