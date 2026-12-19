<?php

namespace App\Services\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Data\CustomerSignup;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\CustomerUpdateResult;
use App\Services\Commerce\Data\HostedSignIn;
use App\Services\Commerce\Data\HostedSignInCode;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\Page;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Commerce\Data\VerifiedEmail;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Caches a client's catalog reads. Keys are
 * `commerce:{tenant_id}:v{version}:{method}:{sha1(platform, context, normalised args)}`,
 * so each language and country is cached separately; bumping the
 * client's version (forget()) drops all of them without touching other clients.
 * Store settings are cached like the catalog. Cart, order, customer account, customer search and
 * onboarding calls are never cached.
 */
class CachingCommerceProvider implements CommerceProvider
{
    public const PRODUCT_TTL = 300;

    public const STRUCTURE_TTL = 900;

    public const BRANDS_TTL = 3600;

    public function __construct(
        private CommerceProvider $inner,
        private Tenant $tenant,
        private CommerceContext $context = new CommerceContext,
    ) {}

    public static function forget(Tenant $tenant): void
    {
        Cache::forever(self::versionKey($tenant->id), self::version($tenant->id) + 1);
    }

    public function inner(): CommerceProvider
    {
        return $this->inner;
    }

    public function platform(): string
    {
        return $this->inner->platform();
    }

    public function withContext(CommerceContext $context): static
    {
        $copy = clone $this;
        $copy->inner = $this->inner->withContext($context);
        $copy->context = $context;

        return $copy;
    }

    public function products(ProductQuery $query = new ProductQuery): ProductPage
    {
        return $this->remember('products', [$this->normaliseQuery($query)], self::PRODUCT_TTL, fn () => $this->inner->products($query));
    }

    public function search(string $term, ProductQuery $query = new ProductQuery): ProductPage
    {
        return $this->remember('search', [mb_strtolower(trim($term)), $this->normaliseQuery($query)], self::PRODUCT_TTL, fn () => $this->inner->search($term, $query));
    }

    public function product(string $id): ?Product
    {
        return $this->remember('product', [$id], self::PRODUCT_TTL, fn () => $this->inner->product($id));
    }

    public function productBySlug(string $slug): ?Product
    {
        return $this->remember('product_by_slug', [$slug], self::PRODUCT_TTL, fn () => $this->inner->productBySlug($slug));
    }

    public function productsByIds(array $ids): array
    {
        return $this->remember('products_by_ids', array_values($ids), self::PRODUCT_TTL, fn () => $this->inner->productsByIds($ids));
    }

    public function collections(int $first = 50, ?string $after = null): Page
    {
        return $this->remember('collections', [$first, $after], self::STRUCTURE_TTL, fn () => $this->inner->collections($first, $after));
    }

    public function collection(string $id): ?Collection
    {
        return $this->remember('collection', [$id], self::STRUCTURE_TTL, fn () => $this->inner->collection($id));
    }

    public function categories(): array
    {
        return $this->remember('categories', [], self::STRUCTURE_TTL, fn () => $this->inner->categories());
    }

    /**
     * The full brand list is cached once and searched in memory.
     */
    public function brands(?string $search = null, int $limit = 100): array
    {
        $brands = $this->remember('brands', [], self::BRANDS_TTL, fn () => $this->inner->brands(null, PHP_INT_MAX));
        $search = mb_strtolower(trim((string) $search));

        return array_slice(array_values(array_filter(
            $brands,
            fn ($brand) => $search === '' || str_contains(mb_strtolower($brand->name), $search),
        )), 0, $limit);
    }

    public function storeSettings(): StoreSettings
    {
        return $this->remember('storeSettings', [], self::STRUCTURE_TTL, fn () => $this->inner->storeSettings());
    }

    public function storeBranding(): StoreBranding
    {
        return $this->inner->storeBranding();
    }

    public function storeSignIn(): StoreSignIn
    {
        return $this->inner->storeSignIn();
    }

    public function storeMarkets(): StoreMarkets
    {
        return $this->inner->storeMarkets();
    }

    public function allCollections(int $limit = 100): array
    {
        return $this->inner->allCollections($limit);
    }

    /**
     * Drops the client's cached catalog so the new categories show at once.
     */
    public function replaceCategories(array $collections): void
    {
        $this->inner->replaceCategories($collections);

        self::forget($this->tenant);
    }

    public function createCart(array $lines = [], ?string $customerToken = null): Cart
    {
        return $this->inner->createCart($lines, $customerToken);
    }

    public function cart(string $cartId, ?string $customerToken = null): ?Cart
    {
        return $this->inner->cart($cartId, $customerToken);
    }

    public function addCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart
    {
        return $this->inner->addCartLines($cartId, $lines, $customerToken);
    }

    public function updateCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart
    {
        return $this->inner->updateCartLines($cartId, $lines, $customerToken);
    }

    public function removeCartLines(string $cartId, array $lineIds, ?string $customerToken = null): Cart
    {
        return $this->inner->removeCartLines($cartId, $lineIds, $customerToken);
    }

    public function identifyCartBuyer(string $cartId, ?string $customerToken): Cart
    {
        return $this->inner->identifyCartBuyer($cartId, $customerToken);
    }

    public function createOrder(CheckoutSession $session): Order
    {
        return $this->inner->createOrder($session);
    }

    public function markOrderPaid(string $orderId, PaymentTransaction $transaction): void
    {
        $this->inner->markOrderPaid($orderId, $transaction);
    }

    public function order(string $id): ?Order
    {
        return $this->inner->order($id);
    }

    public function findOrderId(string $number): ?string
    {
        return $this->inner->findOrderId($number);
    }

    public function signUp(CustomerSignup $signup): void
    {
        $this->inner->signUp($signup);
    }

    public function logIn(string $email, string $password): ?CustomerAccess
    {
        return $this->inner->logIn($email, $password);
    }

    public function hostedSignIn(): ?HostedSignIn
    {
        return $this->inner->hostedSignIn();
    }

    public function logInWithHostedCode(HostedSignInCode $code): ?CustomerAccess
    {
        return $this->inner->logInWithHostedCode($code);
    }

    public function logInWithVerifiedEmail(VerifiedEmail $identity): CustomerAccess
    {
        return $this->inner->logInWithVerifiedEmail($identity);
    }

    public function refreshedCustomerToken(string $customerToken): ?string
    {
        return $this->inner->refreshedCustomerToken($customerToken);
    }

    public function customerTokenRefreshDue(string $customerToken): bool
    {
        return $this->inner->customerTokenRefreshDue($customerToken);
    }

    public function renewCustomerAccess(string $customerToken): ?CustomerAccess
    {
        return $this->inner->renewCustomerAccess($customerToken);
    }

    public function logOut(string $customerToken): void
    {
        $this->inner->logOut($customerToken);
    }

    public function requestPasswordReset(string $email): void
    {
        $this->inner->requestPasswordReset($email);
    }

    public function customer(string $customerToken): ?Customer
    {
        return $this->inner->customer($customerToken);
    }

    public function searchCustomers(string $term, int $limit = 20): array
    {
        return $this->inner->searchCustomers($term, $limit);
    }

    public function updateCustomer(string $customerToken, CustomerUpdate $update): CustomerUpdateResult
    {
        return $this->inner->updateCustomer($customerToken, $update);
    }

    public function customerAddresses(string $customerToken): array
    {
        return $this->inner->customerAddresses($customerToken);
    }

    public function createCustomerAddress(string $customerToken, AddressInput $address, bool $makeDefault = false): string
    {
        return $this->inner->createCustomerAddress($customerToken, $address, $makeDefault);
    }

    public function updateCustomerAddress(string $customerToken, string $addressId, AddressInput $address, bool $makeDefault = false): string
    {
        return $this->inner->updateCustomerAddress($customerToken, $addressId, $address, $makeDefault);
    }

    public function deleteCustomerAddress(string $customerToken, string $addressId): void
    {
        $this->inner->deleteCustomerAddress($customerToken, $addressId);
    }

    public function setDefaultCustomerAddress(string $customerToken, string $addressId): void
    {
        $this->inner->setDefaultCustomerAddress($customerToken, $addressId);
    }

    public function customerOrders(string $customerToken, int $first = 20, ?string $after = null): Page
    {
        return $this->inner->customerOrders($customerToken, $first, $after);
    }

    public function customerOrder(string $customerToken, string $orderId): ?Order
    {
        return $this->inner->customerOrder($customerToken, $orderId);
    }

    public function requestCustomerErasure(string $customerToken): void
    {
        $this->inner->requestCustomerErasure($customerToken);
    }

    public function registerWebhooks(): array
    {
        return $this->inner->registerWebhooks();
    }

    public function deregisterWebhooks(): array
    {
        return $this->inner->deregisterWebhooks();
    }

    public function connectionColumns(): array
    {
        return $this->inner->connectionColumns();
    }

    public function key(string $method, array $args): string
    {
        return sprintf(
            'commerce:%d:v%d:%s:%s',
            $this->tenant->id,
            self::version($this->tenant->id),
            $method,
            sha1(json_encode([$this->inner->platform(), $this->context->toArray(), $args])),
        );
    }

    private function remember(string $method, array $args, int $ttl, Closure $callback): mixed
    {
        return Cache::remember($this->key($method, $args), $ttl, $callback);
    }

    /**
     * Same filters in any order give the same key.
     */
    private function normaliseQuery(ProductQuery $query): array
    {
        $sorted = function (array $values): array {
            $values = array_values(array_unique(array_map('strval', $values)));
            sort($values);

            return $values;
        };

        // Option names stay as sent: providers pass them to the store unchanged.
        $options = [];
        foreach ($query->options as $name => $values) {
            $options[(string) $name] = $sorted((array) $values);
        }
        ksort($options);

        return [
            'collection_id' => $query->collectionId,
            'collection_slug' => $query->collectionSlug,
            'brands' => $sorted($query->brands),
            'product_types' => $sorted($query->productTypes),
            'tags' => $sorted($query->tags),
            'options' => $options,
            'available' => $query->available,
            'min_price' => $query->minPrice?->toArray(),
            'max_price' => $query->maxPrice?->toArray(),
            'facet_tokens' => $sorted($query->facetTokens),
            'sort' => $query->sort->value,
            'first' => $query->first,
            'after' => $query->after,
        ] + ($query->collectionIds === [] ? [] : ['collection_ids' => $sorted($query->collectionIds)]);
    }

    private static function version(int $tenantId): int
    {
        return (int) Cache::get(self::versionKey($tenantId), 1);
    }

    private static function versionKey(int $tenantId): string
    {
        return "commerce:{$tenantId}:version";
    }
}
