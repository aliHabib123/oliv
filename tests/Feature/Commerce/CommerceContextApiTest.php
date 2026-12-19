<?php

namespace Tests\Feature\Commerce;

use App\Http\Middleware\ResolveCommerceContext;
use App\Models\CheckoutSession;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Customer\CustomerSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

class CommerceContextApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    /** @var list<string|null> customer tokens the store saw on cart reads */
    public array $cartTokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Cart and checkout routes need the shopper's device id (card S1).
        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);

        $test = $this;
        $sample = FakeCommerceProvider::withSampleCatalog();
        $this->store = new class($sample->products, $sample->collections, $sample->collectionProducts, $sample->categories, $test) extends FakeCommerceProvider
        {
            public function __construct(array $products, array $collections, array $collectionProducts, array $categories, private CommerceContextApiTest $test)
            {
                parent::__construct($products, $collections, $collectionProducts, $categories);
            }

            public function cart(string $cartId, ?string $customerToken = null): ?Cart
            {
                $this->test->cartTokens[] = $customerToken;

                return parent::cart($cartId, $customerToken);
            }
        };

        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    /**
     * Test requests get Symfony's default Accept-Language ("en-us,en;q=0.5"); blank it
     * so a request without the header looks like current app builds.
     */
    private const NO_LANGUAGE = ['Accept-Language' => ''];

    private function catalog(string $uri, array $headers = [])
    {
        return $this->getJson("/api/v1/catalog/{$uri}", ['X-App-Key' => $this->tenant->app_key] + $headers + self::NO_LANGUAGE);
    }

    public function test_a_request_without_accept_language_has_no_language(): void
    {
        $request = new Request(server: ['HTTP_X_COUNTRY' => 'ae']);
        $this->assertFalse($request->headers->has('Accept-Language'));

        (new ResolveCommerceContext)->handle($request, fn () => response('ok'));

        $this->assertEquals(new CommerceContext(country: 'AE'), $request->attributes->get(ResolveCommerceContext::ATTRIBUTE));
    }

    public function test_language_and_country_reach_the_store(): void
    {
        $this->catalog('products', ['Accept-Language' => 'ar-AE,ar;q=0.9,en;q=0.8', 'X-Country' => 'ae'])->assertOk();

        $this->assertEquals(new CommerceContext('ar', 'AE'), $this->store->context);
    }

    public function test_country_query_param_wins_over_the_header(): void
    {
        $this->catalog('product?id=fake-product-1&country=SA', ['X-Country' => 'AE'])->assertOk();

        $this->assertEquals(new CommerceContext(country: 'SA'), $this->store->context);
    }

    public function test_without_a_supported_language_none_is_set(): void
    {
        $this->catalog('categories')->assertOk();
        $this->assertEquals(new CommerceContext, $this->store->context);

        $this->catalog('brands', ['Accept-Language' => 'pt-BR,de;q=0.5'])->assertOk();
        $this->assertEquals(new CommerceContext, $this->store->context);

        $this->catalog('collections', ['Accept-Language' => 'pt-BR, ar;q=0.5'])->assertOk();
        $this->assertSame('ar', $this->store->context->language);

        $this->catalog('collections', ['Accept-Language' => 'en-GB'])->assertOk();
        $this->assertSame('en', $this->store->context->language);
    }

    /** Card 9.2: the store is asked only in a language the client allows. */
    public function test_the_store_is_asked_only_in_a_language_the_client_allows(): void
    {
        $this->tenant->forceFill(['languages' => [['code' => 'en', 'name' => 'English']], 'default_language' => 'en'])->save();

        $this->catalog('brands', ['Accept-Language' => 'fr'])->assertOk();
        $this->assertSame('en', $this->store->context->language);

        // No header: the client's default language.
        $this->catalog('categories')->assertOk();
        $this->assertSame('en', $this->store->context->language);

        $this->tenant->forceFill(['languages' => [['code' => 'ar', 'name' => 'العربية'], ['code' => 'en-GB', 'name' => 'English (UK)']], 'default_language' => 'ar'])->save();

        // Same base language: ar-AE is ar, en-US is the client's en-GB (asked as en).
        $this->catalog('collections', ['Accept-Language' => 'ar-AE'])->assertOk();
        $this->assertSame('ar', $this->store->context->language);
        $this->catalog('collections', ['Accept-Language' => 'fr-FR, en-US;q=0.8'])->assertOk();
        $this->assertSame('en', $this->store->context->language);
        $this->catalog('brands', ['Accept-Language' => 'it'])->assertOk();
        $this->assertSame('ar', $this->store->context->language);
    }

    public function test_cart_without_a_language_header_has_no_language(): void
    {
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], [
            'X-App-Key' => $this->tenant->app_key,
            'X-Device-ID' => 'device-1',
        ] + self::NO_LANGUAGE)->assertOk();

        $this->assertEquals(new CommerceContext, $this->store->context);
    }

    public function test_invalid_country_is_rejected(): void
    {
        $this->catalog('products', ['X-Country' => 'XX'])->assertUnprocessable()->assertJsonValidationErrors('country');
        $this->catalog('products?country=UAE')->assertUnprocessable()->assertJsonValidationErrors('country');
        $this->catalog('products?country[]=AE')->assertUnprocessable()->assertJsonValidationErrors('country');
        $this->assertSame([], $this->store->calls);
    }

    public function test_cache_is_kept_per_language_and_country(): void
    {
        $this->catalog('products?first=5');
        $this->catalog('products?first=5', ['Accept-Language' => 'pt']);
        $this->assertSame(['products'], $this->store->calls);

        $this->catalog('products?first=5', ['Accept-Language' => 'en']);
        $this->catalog('products?first=5', ['Accept-Language' => 'en-US']);
        $this->assertSame(['products', 'products'], $this->store->calls);

        $this->catalog('products?first=5', ['Accept-Language' => 'ar']);
        $this->catalog('products?first=5', ['Accept-Language' => 'ar', 'X-Country' => 'AE']);
        $this->catalog('products?first=5', ['Accept-Language' => 'ar', 'X-Country' => 'SA']);
        $this->catalog('products?first=5', ['Accept-Language' => 'ar', 'X-Country' => 'AE']);
        $this->assertSame(array_fill(0, 5, 'products'), $this->store->calls);
    }

    public function test_cart_routes_carry_the_context(): void
    {
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], [
            'X-App-Key' => $this->tenant->app_key,
            'X-Device-ID' => 'device-1',
            'Accept-Language' => 'ar',
            'X-Country' => 'KW',
        ])->assertOk();

        $this->assertEquals(new CommerceContext('ar', 'KW'), $this->store->context);

        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], [
            'X-App-Key' => $this->tenant->app_key,
            'X-Device-ID' => 'device-1',
            'X-Country' => 'nope',
        ])->assertUnprocessable();
    }

    public function test_checkout_session_reads_the_cart_with_the_shoppers_store_session(): void
    {
        $cart = $this->store->createCart([new CartLineInput('fake-product-2-v1', 1)]);
        [$token] = app(CustomerSessions::class)->issue($this->tenant, 'fake-customer-1', new CustomerAccess('store-session-1'));

        $checkout = fn (array $headers) => $this->postJson('/api/v1/checkout/session', [
            'cart_id' => $cart->id,
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'H', 'address1' => 'Marina', 'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000'],
            'amount' => '89.50',
            'currency' => 'AED',
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid()] + $headers);

        $checkout(['X-Customer-Token' => $token])->assertCreated();
        // The store's own token is never accepted from the app.
        $checkout(['X-Shopify-Customer-Token' => 'store-session-1'])->assertCreated();

        $this->assertSame(['store-session-1', null], $this->cartTokens);
        $this->assertSame(['fake-customer-1', null], CheckoutSession::orderBy('id')->pluck('customer_id')->all());
    }
}
