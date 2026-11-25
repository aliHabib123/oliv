<?php

namespace Tests\Support\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLine;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Facet;
use App\Services\Commerce\Data\FacetValue;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\OrderLine;
use App\Services\Commerce\Data\Page;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductOption;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\Data\Variant;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\UnavailableException;
use Closure;

/**
 * In-memory CommerceProvider for tests. Swap it in with
 * `$this->app->instance(CommerceProvider::class, FakeCommerceProvider::withSampleCatalog())`.
 */
class FakeCommerceProvider implements CommerceProvider
{
    /** @var array<string, Cart> */
    public array $carts = [];

    /** @var array<string, Order> */
    public array $orders = [];

    /** @var list<string> */
    public array $paidOrderIds = [];

    /** @var list<string> numbers passed to findOrderId() */
    public array $orderNumberLookups = [];

    /** Runs at the start of createOrder(), e.g. to simulate a concurrent caller. */
    public ?Closure $onCreateOrder = null;

    /** Number of upcoming markOrderPaid() calls that throw UnavailableException. */
    public int $markPaidFailures = 0;

    /** @var list<string> catalog method calls, to assert caching */
    public array $calls = [];

    /** Last context passed to withContext(); the fake applies it to itself. */
    public ?CommerceContext $context = null;

    /**
     * @param  array<string, Product>  $products
     * @param  array<string, Collection>  $collections
     * @param  array<string, list<string>>  $collectionProducts  collection id => product ids
     * @param  list<Category>  $categories
     */
    public function __construct(
        public array $products = [],
        public array $collections = [],
        public array $collectionProducts = [],
        public array $categories = [],
    ) {}

    public static function withSampleCatalog(): self
    {
        $product = fn (string $id, string $title, string $brand, int $price, array $tags, bool $available = true) => new Product(
            id: $id,
            title: $title,
            slug: str($title)->slug()->toString(),
            brand: $brand,
            tags: $tags,
            available: $available,
            minPrice: new Money($price, 'AED'),
            maxPrice: new Money($price, 'AED'),
            options: [new ProductOption('Size', ['S'])],
            variants: [new Variant("{$id}-v1", 'S', new Money($price, 'AED'), $available, options: ['Size' => 'S'], quantityAvailable: $available ? 10 : 0)],
            collectionIds: ['fake-collection-women'],
            brandId: $brand,
            url: 'https://fake.store/products/'.str($title)->slug(),
        );

        $products = [
            'fake-product-1' => $product('fake-product-1', 'Linen Shirt', 'Maison Nour', 14900, ['linen']),
            'fake-product-2' => $product('fake-product-2', 'Silk Scarf', 'Arabian Oud', 8950, ['silk']),
            'fake-product-3' => $product('fake-product-3', 'Abaya', 'Maison Nour', 39900, ['linen'], false),
        ];

        $order = new Order(
            id: 'fake-order-1',
            number: '#1001',
            total: new Money(14900, 'AED'),
            subtotal: new Money(14900, 'AED'),
            shipping: new Money(0, 'AED'),
            tax: new Money(0, 'AED'),
            paymentStatus: PaymentStatus::Paid,
            fulfillmentStatus: FulfillmentStatus::Unfulfilled,
            email: 'sara@example.com',
            lines: [new OrderLine('Linen Shirt', 1, new Money(14900, 'AED'), 'S', variantId: 'fake-product-1-v1')],
        );

        $fake = new self(
            products: $products,
            collections: ['fake-collection-women' => new Collection('fake-collection-women', 'Women', 'women')],
            collectionProducts: ['fake-collection-women' => array_keys($products)],
            categories: [new Category('fake-category-women', 'Women', 'fake-collection-women', 'women', children: [
                new Category('fake-category-all', 'All', 'fake-collection-women', 'women'),
            ])],
        );
        $fake->orders[$order->id] = $order;

        return $fake;
    }

    public function platform(): string
    {
        return 'fake';
    }

    public function withContext(CommerceContext $context): static
    {
        $this->context = $context;

        return $this;
    }

    public function products(ProductQuery $query = new ProductQuery): ProductPage
    {
        $this->calls[] = 'products';

        $ids = array_keys($this->products);

        if ($query->inCollection()) {
            $ids = $this->collectionProductIds($query);
        }

        return $this->page(array_map(fn (string $id) => $this->products[$id], $ids), $query);
    }

    public function search(string $term, ProductQuery $query = new ProductQuery): ProductPage
    {
        $this->calls[] = 'search';

        $products = $this->products;

        if ($query->inCollection()) {
            $products = array_intersect_key($products, array_flip($this->collectionProductIds($query)));
        }

        $matches = array_filter($products, fn (Product $product) => trim($term) === '*' || str_contains(mb_strtolower($product->title), mb_strtolower(trim($term))));

        return $this->page(array_values($matches), $query);
    }

    public function product(string $id): ?Product
    {
        $this->calls[] = 'product';

        return $this->products[$id] ?? null;
    }

    public function productBySlug(string $slug): ?Product
    {
        return collect($this->products)->firstWhere('slug', $slug);
    }

    public function productsByIds(array $ids): array
    {
        $this->calls[] = 'productsByIds';

        return array_values(array_filter(array_map(fn (string $id) => $this->products[$id] ?? null, array_unique($ids))));
    }

    public function collections(int $first = 50, ?string $after = null): Page
    {
        $offset = (int) $after;
        $items = array_values($this->collections);

        return new Page(array_slice($items, $offset, $first), $offset + $first < count($items), (string) ($offset + $first));
    }

    public function collection(string $id): ?Collection
    {
        return $this->collections[$id] ?? null;
    }

    public function categories(): array
    {
        $this->calls[] = 'categories';

        return $this->categories;
    }

    public function brands(?string $search = null, int $limit = 100): array
    {
        $this->calls[] = 'brands';

        return collect($this->products)
            ->pluck('brand')
            ->filter()
            ->unique()
            ->filter(fn (string $brand) => ! $search || str_contains(mb_strtolower($brand), mb_strtolower($search)))
            ->sort()
            ->take($limit)
            ->map(fn (string $brand) => new Brand($brand, $brand))
            ->values()
            ->all();
    }

    public function createCart(array $lines = [], ?string $customerToken = null): Cart
    {
        $cart = new Cart('fake-cart-'.(count($this->carts) + 1));
        $this->carts[$cart->id] = $cart;

        return $lines === [] ? $cart : $this->addCartLines($cart->id, $lines);
    }

    public function cart(string $cartId, ?string $customerToken = null): ?Cart
    {
        return $this->carts[$cartId] ?? null;
    }

    public function addCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart
    {
        $cart = $this->findCart($cartId);
        $cartLines = $cart->lines;

        foreach ($lines as $input) {
            [$product, $variant] = $this->findVariant($input->variantId);
            $cartLines[] = new CartLine($cartId.'-line-'.(count($cartLines) + 1), $input->quantity, $variant, $product->id, $product->title, $product->slug);
        }

        return $this->saveCart($cartId, $cartLines);
    }

    public function updateCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart
    {
        $quantities = collect($lines)->mapWithKeys(fn ($line) => [$line->lineId => $line->quantity]);

        $cartLines = array_map(fn (CartLine $line) => $quantities->has($line->id)
            ? new CartLine($line->id, $quantities[$line->id], $line->variant, $line->productId, $line->productTitle, $line->productSlug)
            : $line, $this->findCart($cartId)->lines);

        return $this->saveCart($cartId, array_values(array_filter($cartLines, fn (CartLine $line) => $line->quantity > 0)));
    }

    public function removeCartLines(string $cartId, array $lineIds, ?string $customerToken = null): Cart
    {
        return $this->saveCart($cartId, array_values(array_filter(
            $this->findCart($cartId)->lines,
            fn (CartLine $line) => ! in_array($line->id, $lineIds, true),
        )));
    }

    public function createOrder(CheckoutSession $session): Order
    {
        if ($this->onCreateOrder) {
            ($this->onCreateOrder)($session);
        }

        $order = new Order(
            id: 'fake-order-'.(count($this->orders) + 1),
            number: '#'.(1000 + count($this->orders) + 1),
            total: Money::fromDecimal((string) $session->amount, $session->currency),
            paymentStatus: PaymentStatus::Pending,
            fulfillmentStatus: FulfillmentStatus::Unfulfilled,
        );

        return $this->orders[$order->id] = $order;
    }

    public function markOrderPaid(string $orderId, PaymentTransaction $transaction): void
    {
        if (! isset($this->orders[$orderId])) {
            throw new NotFoundException('Order not found.');
        }

        if ($this->markPaidFailures > 0) {
            $this->markPaidFailures--;

            throw new UnavailableException('Store unavailable.');
        }

        $this->paidOrderIds[] = $orderId;
    }

    public function order(string $id): ?Order
    {
        return $this->orders[$id] ?? null;
    }

    public function findOrderId(string $number): ?string
    {
        $this->orderNumberLookups[] = $number;

        $number = '#'.ltrim($number, '#');

        return collect($this->orders)->firstWhere('number', $number)?->id;
    }

    /**
     * Facet tokens are "brand:<name>".
     *
     * @param  list<Product>  $products
     */
    private function page(array $products, ProductQuery $query): ProductPage
    {
        $brands = array_merge($query->brands, array_map(
            fn (string $token) => substr($token, strlen('brand:')),
            array_filter($query->facetTokens, fn (string $token) => str_starts_with($token, 'brand:')),
        ));

        $products = array_values(array_filter($products, fn (Product $product) => ($brands === [] || in_array($product->brand, $brands, true))
            && ($query->tags === [] || array_intersect($query->tags, $product->tags) !== [])
            && ($query->available === null || $product->available === $query->available)
            && (! $query->minPrice || $product->minPrice->amount >= $query->minPrice->amount)
            && (! $query->maxPrice || $product->minPrice->amount <= $query->maxPrice->amount)));

        usort($products, fn (Product $a, Product $b) => match ($query->sort) {
            ProductSort::PriceAsc => $a->minPrice->amount <=> $b->minPrice->amount,
            ProductSort::PriceDesc => $b->minPrice->amount <=> $a->minPrice->amount,
            ProductSort::TitleAsc => strcmp($a->title, $b->title),
            ProductSort::TitleDesc => strcmp($b->title, $a->title),
            default => 0,
        });

        $offset = (int) $query->after;
        $facet = new Facet('brand', 'Brand', values: collect($products)->groupBy('brand')->map(
            fn ($group, string $brand) => new FacetValue("brand.{$brand}", $brand, "brand:{$brand}", $group->count()),
        )->values()->all());

        return new ProductPage(
            items: array_slice($products, $offset, $query->first),
            hasNextPage: $offset + $query->first < count($products),
            endCursor: (string) ($offset + $query->first),
            facets: [$facet],
            totalCount: count($products),
        );
    }

    /**
     * @return list<string>
     */
    private function collectionProductIds(ProductQuery $query): array
    {
        $collection = $this->collections[$query->collectionId] ?? collect($this->collections)->firstWhere('slug', $query->collectionSlug);

        if (! $collection) {
            throw new NotFoundException('Collection not found.');
        }

        return $this->collectionProducts[$collection->id] ?? [];
    }

    private function findCart(string $cartId): Cart
    {
        return $this->carts[$cartId] ?? throw new NotFoundException('Cart not found.');
    }

    /**
     * @return array{Product, Variant}
     */
    private function findVariant(string $variantId): array
    {
        foreach ($this->products as $product) {
            foreach ($product->variants as $variant) {
                if ($variant->id === $variantId) {
                    return [$product, $variant];
                }
            }
        }

        throw new NotFoundException('Variant not found.');
    }

    /**
     * @param  list<CartLine>  $lines
     */
    private function saveCart(string $cartId, array $lines): Cart
    {
        $lines = array_map(fn (CartLine $line) => new CartLine(
            $line->id, $line->quantity, $line->variant, $line->productId, $line->productTitle, $line->productSlug,
            new Money($line->variant->price->amount * $line->quantity, $line->variant->price->currency),
        ), $lines);
        $total = new Money(array_sum(array_map(fn (CartLine $line) => $line->total->amount, $lines)), 'AED');

        return $this->carts[$cartId] = new Cart($cartId, $lines, array_sum(array_map(fn (CartLine $line) => $line->quantity, $lines)), $total, $total);
    }
}
