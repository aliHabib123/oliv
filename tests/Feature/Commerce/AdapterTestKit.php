<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CartLineUpdate;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CategoryType;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\Variant;
use App\Services\Commerce\Exceptions\NotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shared contract tests every CommerceProvider must pass. An adapter test extends
 * this, builds its provider against faked HTTP and names ids its fake store knows.
 */
abstract class AdapterTestKit extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    abstract protected function provider(): CommerceProvider;

    /**
     * Ids known to the faked store behind provider().
     *
     * @return array{product: string, product_slug: string, other_product: string, missing_product: string, variant: string, collection: string, missing_collection: string, search_term: string, order: string, order_number: string, missing_order: string, missing_cart: string, customer_email: string, customer_password: string}
     */
    abstract protected function knownIds(): array;

    protected function tenantAttributes(): array
    {
        return ['name' => 'Kit Store', 'status' => 'active'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create($this->tenantAttributes());
    }

    protected function known(string $key): string
    {
        return $this->knownIds()[$key];
    }

    public function test_platform_is_named(): void
    {
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $this->provider()->platform());
    }

    public function test_product_lookup_by_id_and_slug(): void
    {
        $product = $this->provider()->product($this->known('product'));

        $this->assertInstanceOf(Product::class, $product);
        $this->assertSame($this->known('product'), $product->id);
        $this->assertNotSame('', $product->title);
        $this->assertNotEmpty($product->variants);
        $this->assertContainsOnlyInstancesOf(Variant::class, $product->variants);
        $this->assertValidMoney($product->variants[0]->price);

        $bySlug = $this->provider()->productBySlug($this->known('product_slug'));
        $this->assertSame($product->id, $bySlug?->id);
    }

    public function test_unknown_product_returns_null(): void
    {
        $this->assertNull($this->provider()->product($this->known('missing_product')));
    }

    public function test_products_by_ids_keep_order_and_skip_unknown(): void
    {
        $products = $this->provider()->productsByIds([
            $this->known('other_product'),
            $this->known('missing_product'),
            $this->known('product'),
        ]);

        $this->assertSame([$this->known('other_product'), $this->known('product')], array_map(fn (Product $p) => $p->id, $products));
    }

    public function test_collection_listing_pages_with_cursor(): void
    {
        $first = $this->provider()->products(new ProductQuery(collectionId: $this->known('collection'), first: 1));

        $this->assertInstanceOf(ProductPage::class, $first);
        $this->assertCount(1, $first->items);
        $this->assertTrue($first->hasNextPage);
        $this->assertNotNull($first->endCursor);

        $second = $this->provider()->products(new ProductQuery(collectionId: $this->known('collection'), first: 1, after: $first->endCursor));

        $this->assertNotEmpty($second->items);
        $this->assertNotSame($first->items[0]->id, $second->items[0]->id);
    }

    public function test_facet_tokens_can_be_applied(): void
    {
        $page = $this->provider()->products(new ProductQuery(collectionId: $this->known('collection')));

        $this->assertNotEmpty($page->facets);
        $value = collect($page->facets)->flatMap(fn ($facet) => $facet->values)->first();
        $this->assertNotNull($value);

        $filtered = $this->provider()->products(new ProductQuery(collectionId: $this->known('collection'), facetTokens: [$value->token]));
        $this->assertInstanceOf(ProductPage::class, $filtered);
    }

    public function test_unknown_collection_throws_not_found(): void
    {
        $this->expectException(NotFoundException::class);

        $this->provider()->products(new ProductQuery(collectionId: $this->known('missing_collection')));
    }

    public function test_search_returns_products(): void
    {
        $page = $this->provider()->search($this->known('search_term'));

        $this->assertNotEmpty($page->items);
        $this->assertContainsOnlyInstancesOf(Product::class, $page->items);
    }

    public function test_collections_and_categories(): void
    {
        $collections = $this->provider()->collections();
        $this->assertContainsOnlyInstancesOf(Collection::class, $collections->items);
        $this->assertSame($this->known('collection'), $this->provider()->collection($this->known('collection'))?->id);
        $this->assertNull($this->provider()->collection($this->known('missing_collection')));

        $categories = $this->provider()->categories();
        $this->assertNotEmpty($categories);
        $this->assertContainsOnlyInstancesOf(Category::class, $categories);

        $category = collect($categories)->first(fn (Category $category) => $category->collectionId !== null);
        $this->assertNotNull($category);
        // Portal Home screen tabs are keyed by a top-level collection category's slug.
        $this->assertSame(CategoryType::Collection, $category->type);
        $this->assertNotEmpty($category->slug);
        $this->assertInstanceOf(ProductPage::class, $this->provider()->products(new ProductQuery(collectionId: $category->collectionId)));
    }

    public function test_brands_are_unique_and_usable_as_filters(): void
    {
        $brands = $this->provider()->brands();

        $this->assertNotEmpty($brands);
        $this->assertContainsOnlyInstancesOf(Brand::class, $brands);
        $names = array_map(fn (Brand $brand) => mb_strtolower($brand->name), $brands);
        $this->assertSame(array_values(array_unique($names)), $names);

        $page = $this->provider()->products(new ProductQuery(brands: [$brands[0]->id]));
        $this->assertInstanceOf(ProductPage::class, $page);
    }

    public function test_cart_lifecycle(): void
    {
        $provider = $this->provider();

        $cart = $provider->createCart();
        $this->assertInstanceOf(Cart::class, $cart);
        $this->assertSame([], $cart->lines);

        $cart = $provider->addCartLines($cart->id, [new CartLineInput($this->known('variant'), 2)]);
        $this->assertCount(1, $cart->lines);
        $this->assertSame($this->known('variant'), $cart->lines[0]->variant->id);
        $this->assertSame(2, $cart->lines[0]->quantity);

        $cart = $provider->updateCartLines($cart->id, [new CartLineUpdate($cart->lines[0]->id, 3)]);
        $this->assertSame(3, $cart->lines[0]->quantity);
        $this->assertSame(3, $cart->totalQuantity);

        $this->assertSame($cart->id, $provider->cart($cart->id)?->id);

        $cart = $provider->removeCartLines($cart->id, [$cart->lines[0]->id]);
        $this->assertSame([], $cart->lines);
    }

    public function test_missing_cart(): void
    {
        $this->assertNull($this->provider()->cart($this->known('missing_cart')));

        $this->expectException(NotFoundException::class);
        $this->provider()->addCartLines($this->known('missing_cart'), [new CartLineInput($this->known('variant'))]);
    }

    public function test_order_lookup(): void
    {
        $order = $this->provider()->order($this->known('order'));

        $this->assertInstanceOf(Order::class, $order);
        $this->assertSame($this->known('order'), $order->id);
        $this->assertValidMoney($order->total);
        $this->assertSame($this->known('order'), $this->provider()->findOrderId($this->known('order_number')));
        $this->assertNull($this->provider()->order($this->known('missing_order')));
    }

    public function test_create_order_and_mark_paid(): void
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_CAPTURED,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Haddad', 'address1' => 'Marina Walk 12', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => $this->known('variant'), 'quantity' => 2]],
        ]);

        $order = $this->provider()->createOrder($session);

        $this->assertNotSame('', $order->id);
        $this->assertNotNull($order->number);
        $this->assertValidMoney($order->total);

        $transaction = PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tabby',
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => '298.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $this->provider()->markOrderPaid($order->id, $transaction);
        // Checkout retries only this step, so it must be safe to repeat.
        $this->provider()->markOrderPaid($order->id, $transaction);
        $this->addToAssertionCount(1);
    }

    public function test_customer_session_lifecycle(): void
    {
        $provider = $this->provider();

        $this->assertNull($provider->logIn($this->known('customer_email'), 'wrong-password'));

        $access = $provider->logIn($this->known('customer_email'), $this->known('customer_password'));
        $this->assertInstanceOf(CustomerAccess::class, $access);
        $this->assertNotSame('', $access->token);

        $customer = $provider->customer($access->token);
        $this->assertNotSame('', $customer->id);
        $this->assertSame(mb_strtolower($this->known('customer_email')), mb_strtolower($customer->email));

        $addresses = $provider->customerAddresses($access->token);
        $this->assertLessThanOrEqual(1, count(array_filter($addresses, fn (CustomerAddress $address) => $address->isDefault)));
        foreach ($addresses as $address) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $address->countryCode);
            $this->assertStringNotContainsString($access->token, $address->id);
        }

        foreach ($provider->customerOrders($access->token, 5)->items as $order) {
            $this->assertInstanceOf(Order::class, $order);
            $this->assertValidMoney($order->total);
        }

        $provider->logOut($access->token);
    }

    public function test_customer_search_finds_store_accounts(): void
    {
        $email = mb_strtolower($this->known('customer_email'));

        $found = $this->provider()->searchCustomers(strstr($email, '@', true), 10);

        $this->assertContainsOnlyInstancesOf(Customer::class, $found);
        $this->assertContains($email, array_map(fn (Customer $customer) => mb_strtolower($customer->email), $found));
        foreach ($found as $customer) {
            $this->assertNotSame('', $customer->id);
        }
        $this->assertSame([], $this->provider()->searchCustomers('  '));
    }

    public function test_store_settings_and_branding(): void
    {
        $settings = $this->provider()->storeSettings();

        $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $settings->currency);
        $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', (string) $settings->country);
        $this->assertContainsOnlyInstancesOf(StoreLanguage::class, $settings->languages);
        foreach ($settings->languages as $language) {
            $this->assertMatchesRegularExpression('/^[a-z]{2,3}(-[A-Z0-9]{2,3})?$/', $language->code);
            $this->assertNotSame('', $language->name);
        }
        $this->assertSame(count($settings->languages), count(array_unique(array_map(fn (StoreLanguage $language) => $language->code, $settings->languages))));

        $this->assertInstanceOf(StoreBranding::class, $this->provider()->storeBranding());
    }

    public function test_all_collections_are_sorted_by_title(): void
    {
        $collections = $this->provider()->allCollections();

        $this->assertNotEmpty($collections);
        $this->assertContainsOnlyInstancesOf(Collection::class, $collections);
        $titles = array_map(fn (Collection $collection) => $collection->title, $collections);
        $sorted = $titles;
        sort($sorted, SORT_NATURAL | SORT_FLAG_CASE);
        $this->assertSame($sorted, $titles);
    }

    protected function assertValidMoney(?Money $money): void
    {
        $this->assertInstanceOf(Money::class, $money);
        $this->assertMatchesRegularExpression('/^[A-Z]{3}$/', $money->currency);
    }
}
