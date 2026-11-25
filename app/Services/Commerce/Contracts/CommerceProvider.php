<?php

namespace App\Services\Commerce\Contracts;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CartLineUpdate;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\Page;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Exceptions\NotFoundException;

/**
 * One client's store, whatever platform it runs on. An instance is already bound
 * to a client (see CommerceManager), so methods take no Tenant.
 *
 * Ids: every id going in or out is an opaque string in the platform's native form
 * (for Shopify, a GID such as "gid://shopify/Product/123"). Callers store and pass
 * them back unchanged and never parse them; only the provider understands them.
 *
 * Money: amounts are Money DTOs in minor units plus an ISO 4217 currency.
 *
 * Errors: platform failures surface as CommerceException subclasses (NotFound,
 * RateLimited, Unauthorized, Unavailable, UnsupportedFeature). Lookups by id return
 * null when the record doesn't exist.
 *
 * `$customerToken` is an optional platform session token for a signed-in shopper;
 * providers may ignore it. Customer accounts will get their own interface.
 *
 * Context: withContext() returns a copy bound to the shopper's language and country.
 * Catalog and cart calls on it return translated text and that country's prices
 * where the platform supports it; createCart() also sets the buyer's country.
 */
interface CommerceProvider
{
    /**
     * Platform key stored on the client, e.g. "shopify".
     */
    public function platform(): string;

    /**
     * A copy bound to the shopper's language and country. Platforms without
     * localisation return a copy that ignores them.
     */
    public function withContext(CommerceContext $context): static;

    /**
     * List products, optionally within a collection, with filters, sort and cursor paging.
     *
     * @throws NotFoundException when the collection doesn't exist
     */
    public function products(ProductQuery $query = new ProductQuery): ProductPage;

    /**
     * Full-text product search with facets.
     */
    public function search(string $term, ProductQuery $query = new ProductQuery): ProductPage;

    public function product(string $id): ?Product;

    public function productBySlug(string $slug): ?Product;

    /**
     * Products in the order of `$ids`; unknown ids are skipped.
     *
     * @param  list<string>  $ids
     * @return list<Product>
     */
    public function productsByIds(array $ids): array;

    /**
     * @return Page<Collection>
     */
    public function collections(int $first = 50, ?string $after = null): Page;

    public function collection(string $id): ?Collection;

    /**
     * The store's category tree, from its navigation menu.
     *
     * @return list<Category>
     */
    public function categories(): array;

    /**
     * @return list<Brand>
     */
    public function brands(?string $search = null, int $limit = 100): array;

    /**
     * @param  list<CartLineInput>  $lines
     */
    public function createCart(array $lines = [], ?string $customerToken = null): Cart;

    public function cart(string $cartId, ?string $customerToken = null): ?Cart;

    /**
     * @param  list<CartLineInput>  $lines
     *
     * @throws NotFoundException when the cart doesn't exist
     */
    public function addCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart;

    /**
     * @param  list<CartLineUpdate>  $lines
     *
     * @throws NotFoundException when the cart doesn't exist
     */
    public function updateCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart;

    /**
     * @param  list<string>  $lineIds
     *
     * @throws NotFoundException when the cart doesn't exist
     */
    public function removeCartLines(string $cartId, array $lineIds, ?string $customerToken = null): Cart;

    /**
     * Create the store order for a paid native checkout session. The returned
     * Order is guaranteed to carry id, number and total only.
     */
    public function createOrder(CheckoutSession $session): Order;

    public function markOrderPaid(string $orderId, PaymentTransaction $transaction): void;

    public function order(string $id): ?Order;

    /**
     * Resolve a shopper-facing order number ("#1142" or "1142") to an order id.
     */
    public function findOrderId(string $number): ?string;
}
