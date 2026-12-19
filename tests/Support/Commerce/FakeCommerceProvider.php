<?php

namespace Tests\Support\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLine;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\CustomerSignup;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\CustomerUpdateResult;
use App\Services\Commerce\Data\Facet;
use App\Services\Commerce\Data\FacetValue;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\HostedSignIn;
use App\Services\Commerce\Data\HostedSignInCode;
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
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Data\StoreCountry;
use App\Services\Commerce\Data\StoreLanguage;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Commerce\Data\Variant;
use App\Services\Commerce\Data\VerifiedEmail;
use App\Services\Commerce\Exceptions\AccountExistsException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Commerce\Shopify\ShopifyProvider;
use Carbon\CarbonImmutable;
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

    /** Runs at the start of cart(), e.g. to change state while confirm clears the cart. */
    public ?Closure $onCart = null;

    /** Number of upcoming markOrderPaid() calls that throw UnavailableException. */
    public int $markPaidFailures = 0;

    /** Number of registerWebhooks() calls. */
    public int $webhookRegistrations = 0;

    /** Number of deregisterWebhooks() calls. */
    public int $webhookDeregistrations = 0;

    /** When true, deregisterWebhooks() fails as if the store refused the request. */
    public bool $webhooksDown = false;

    /** @var list<string> catalog method calls, to assert caching */
    public array $calls = [];

    /** @var list<ProductQuery> queries passed to products() */
    public array $productQueries = [];

    /** Last context passed to withContext(); the fake applies it to itself. */
    public ?CommerceContext $context = null;

    /**
     * Shopper accounts by customer id: email, password, first_name, last_name, phone,
     * accepts_marketing, default_address_id, addresses (id => AddressInput).
     *
     * @var array<string, array<string, mixed>>
     */
    public array $accounts = [];

    /** @var array<string, string> platform session token => customer id */
    public array $sessions = [];

    /** @var array<string, string> order id => customer id */
    public array $orderCustomers = [];

    /** @var list<string> emails passed to requestPasswordReset() */
    public array $passwordResets = [];

    /** @var list<string> customer ids passed to requestCustomerErasure() */
    public array $erasureRequests = [];

    /** @var list<string> terms passed to searchCustomers() */
    public array $customerSearches = [];

    /** Set to make every customer account call throw UnavailableException. */
    public bool $customersDown = false;

    /** Null makes storeSettings() throw UnavailableException. */
    public ?StoreSettings $settings;

    public StoreBranding $branding;

    /** Card 8.12 path 1: the store's sign-in page, or null when the store has none. */
    public ?HostedSignIn $hosted = null;

    /**
     * Card 8.12 path 1: codes the store's sign-in page handed out, each usable once.
     *
     * @var array<string, array{customer_id: string, client_id: string, verifier: string, redirect_uri: string, nonce: ?string, created?: bool}>
     */
    public array $hostedCodes = [];

    /** @var array<string, CarbonImmutable> platform sessions from logInWithHostedCode() => when their access token expires */
    public array $hostedSessions = [];

    /** Calls to refreshedCustomerToken(). */
    public int $refreshCalls = 0;

    /** Runs inside refreshedCustomerToken() before it answers, e.g. to sign out meanwhile. */
    public ?Closure $onRefresh = null;

    /** Runs at the start of customer(), e.g. to change state while a request is under way. */
    public ?Closure $onCustomer = null;

    /** @var list<string> tokens passed to renewCustomerAccess() */
    public array $renewedTokens = [];

    /** @var list<VerifiedEmail> identities passed to logInWithVerifiedEmail() */
    public array $verifiedLogins = [];

    /** @var array<string, ?string> cart id => the customer token put on it (createCart, identifyCartBuyer) */
    public array $cartBuyers = [];

    /** Card 8.12: what storeSignIn() answers; null makes it throw UnavailableException. */
    public ?StoreSignIn $signIn;

    /** Card 9.1: what storeMarkets() answers; null makes it throw UnavailableException. */
    public ?StoreMarkets $markets;

    /**
     * Card 9.1: country names per context language, e.g. ['ar' => ['AE' => 'الإمارات']]; others keep $markets' names.
     *
     * @var array<string, array<string, string>>
     */
    public array $countryNames = [];

    /** @var list<?string> context languages storeMarkets() was asked in */
    public array $marketLanguages = [];

    private int $sequence = 0;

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
    ) {
        $this->settings = new StoreSettings('AED', 'AE', ['VISA', 'MASTERCARD'], ['APPLE_PAY'], [new StoreLanguage('en', 'English'), new StoreLanguage('ar', 'العربية')]);
        $this->branding = new StoreBranding('Fake Store', 'https://fake.store/logo.png', '#112233', '#445566');
        $this->signIn = new StoreSignIn(false);
        $this->markets = new StoreMarkets([new StoreCountry('AE', 'United Arab Emirates', 'AED', 'د.إ'), new StoreCountry('SA', 'Saudi Arabia', 'SAR', 'ر.س')], 'AE');
    }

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

        $this->productQueries[] = $query;

        $ids = array_keys($this->products);

        if ($query->inCollection()) {
            $ids = $this->collectionProductIds($query);
        } elseif ($query->collectionIds !== []) {
            $inAny = array_merge(...array_map(fn (string $id) => $this->collectionProducts[$id] ?? [], $query->collectionIds));
            $ids = array_values(array_intersect($ids, $inAny));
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

    public function storeSettings(): StoreSettings
    {
        $this->calls[] = 'storeSettings';

        return $this->settings ?? throw new UnavailableException('Store unavailable.');
    }

    public function storeBranding(): StoreBranding
    {
        return $this->branding;
    }

    public function storeSignIn(): StoreSignIn
    {
        return $this->signIn ?? throw new UnavailableException('Store unavailable.');
    }

    public function storeMarkets(): StoreMarkets
    {
        $language = $this->context?->language;
        $this->marketLanguages[] = $language;
        $markets = $this->markets ?? throw new UnavailableException('Store unavailable.');
        $names = $this->countryNames[$language] ?? [];

        return new StoreMarkets(array_map(
            fn (StoreCountry $country) => new StoreCountry($country->code, $names[$country->code] ?? $country->name, $country->currency, $country->currencySymbol),
            $markets->countries,
        ), $markets->defaultCountry);
    }

    public function allCollections(int $limit = 100): array
    {
        return collect($this->collections)->sortBy('title')->take($limit)->values()->all();
    }

    public function replaceCategories(array $collections): void
    {
        $this->categories = array_map(fn (Collection $collection) => new Category(
            'fake-category-'.$collection->slug, $collection->title, $collection->id, $collection->slug,
        ), $collections);
    }

    public function createCart(array $lines = [], ?string $customerToken = null): Cart
    {
        $cart = new Cart('fake-cart-'.(count($this->carts) + 1));
        $this->carts[$cart->id] = $cart;
        $this->cartBuyers[$cart->id] = $customerToken;

        return $lines === [] ? $cart : $this->addCartLines($cart->id, $lines);
    }

    public function cart(string $cartId, ?string $customerToken = null): ?Cart
    {
        if ($this->onCart) {
            ($this->onCart)($cartId);
        }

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

    public function identifyCartBuyer(string $cartId, ?string $customerToken): Cart
    {
        $cart = $this->findCart($cartId);

        if ($customerToken !== null) {
            $this->cartBuyers[$cartId] = $customerToken;
        }

        return $cart;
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
     * Add an account directly, returning its customer id.
     */
    public function seedCustomer(string $email, string $password = 'secret-pass', array $attributes = []): string
    {
        $id = 'fake-customer-'.(++$this->sequence);
        $this->accounts[$id] = $attributes + [
            'email' => mb_strtolower($email),
            'password' => $password,
            'first_name' => null,
            'last_name' => null,
            'phone' => null,
            'accepts_marketing' => false,
            'default_address_id' => null,
            'addresses' => [],
        ];

        return $id;
    }

    /**
     * A platform session for an account, as logIn() would return.
     */
    public function sessionFor(string $customerId): string
    {
        $token = 'fake-session-'.(++$this->sequence);
        $this->sessions[$token] = $customerId;

        return $token;
    }

    public function signUp(CustomerSignup $signup): void
    {
        $this->assertUp();

        if ($this->customerIdByEmail($signup->email)) {
            throw new InvalidInputException(['email' => ['taken']]);
        }

        $this->seedCustomer($signup->email, $signup->password, [
            'first_name' => $signup->firstName,
            'last_name' => $signup->lastName,
            'phone' => $signup->phone,
            'accepts_marketing' => $signup->acceptsMarketing,
        ]);
    }

    public function logIn(string $email, string $password): ?CustomerAccess
    {
        $this->assertUp();
        $id = $this->customerIdByEmail($email);

        if (! $id || $this->accounts[$id]['password'] !== $password) {
            return null;
        }

        return new CustomerAccess($this->sessionFor($id), CarbonImmutable::now()->addDays(14)->startOfSecond());
    }

    public function hostedSignIn(): ?HostedSignIn
    {
        $this->assertUp();

        return $this->hosted;
    }

    /** Like Shopify: a code works once, with its own client, verifier, redirect and nonce. */
    public function logInWithHostedCode(HostedSignInCode $code): ?CustomerAccess
    {
        $this->assertUp();
        $issued = $this->hostedCodes[$code->code] ?? null;
        unset($this->hostedCodes[$code->code]);

        if ($issued === null || $this->hosted === null
            || [$issued['client_id'], $issued['verifier'], $issued['redirect_uri']] !== [$code->clientId, $code->codeVerifier, $code->redirectUri]
            || $issued['nonce'] !== $code->nonce) {
            return null;
        }

        $access = $this->hostedAccess($issued['customer_id']);

        // Like Shopify: the store's sign-in page creates the account on a first sign-in.
        return new CustomerAccess($access->token, $access->expiresAt, $issued['created'] ?? false);
    }

    /** Like Shopify: the customer with that email, or a new one without a password. */
    public function logInWithVerifiedEmail(VerifiedEmail $identity): CustomerAccess
    {
        $this->assertUp();
        $this->verifiedLogins[] = $identity;
        $id = $this->customerIdByEmail($identity->email);

        // An account with a password is never handed over.
        if ($id !== null && $this->accounts[$id]['password'] !== '') {
            throw new AccountExistsException('A password account has this email.');
        }

        $created = $id === null;
        $id ??= $this->seedCustomer($identity->email, '', ['first_name' => $identity->firstName, 'last_name' => $identity->lastName]);

        return new CustomerAccess($this->sessionFor($id), CarbonImmutable::now()->addDays(30)->startOfSecond(), $created);
    }

    public function renewCustomerAccess(string $customerToken): ?CustomerAccess
    {
        $this->assertUp();
        $this->renewedTokens[] = $customerToken;

        // Like Shopify: a hosted session is only extended; its access token is refreshed separately.
        if (isset($this->hostedSessions[$customerToken], $this->sessions[$customerToken])) {
            return new CustomerAccess($customerToken, CarbonImmutable::now()->addDays(30)->startOfSecond());
        }

        return isset($this->sessions[$customerToken])
            ? new CustomerAccess($customerToken, CarbonImmutable::now()->addDays(28)->startOfSecond())
            : null;
    }

    public function logOut(string $customerToken): void
    {
        unset($this->sessions[$customerToken]);
    }

    public function requestPasswordReset(string $email): void
    {
        $this->assertUp();
        $this->passwordResets[] = $email;
    }

    public function customer(string $customerToken): ?Customer
    {
        if ($this->onCustomer) {
            ($this->onCustomer)($customerToken);
        }

        $this->assertUp();
        $id = $this->sessions[$customerToken] ?? null;

        return $id ? $this->customerDto($id) : null;
    }

    /**
     * Case-insensitive match on email, first or last name; newest account first.
     */
    public function searchCustomers(string $term, int $limit = 20): array
    {
        $this->assertUp();
        $this->customerSearches[] = $term;
        $term = mb_strtolower(trim($term));

        if ($term === '') {
            return [];
        }

        return collect(array_reverse($this->accounts, true))
            ->filter(fn (array $account) => collect([$account['email'], $account['first_name'], $account['last_name']])
                ->contains(fn (?string $value) => $value !== null && str_contains(mb_strtolower($value), $term)))
            ->keys()
            ->take($limit)
            ->map(fn (string $id) => $this->customerDto($id))
            ->values()
            ->all();
    }

    public function updateCustomer(string $customerToken, CustomerUpdate $update): CustomerUpdateResult
    {
        $id = $this->customerIdFor($customerToken);

        if ($update->email !== null && ($other = $this->customerIdByEmail($update->email)) && $other !== $id) {
            throw new InvalidInputException(['email' => ['taken']]);
        }

        $account = &$this->accounts[$id];
        $account['first_name'] = $update->firstName ?? $account['first_name'];
        $account['last_name'] = $update->lastName ?? $account['last_name'];
        $account['email'] = $update->email !== null ? mb_strtolower($update->email) : $account['email'];
        $account['phone'] = $update->removePhone ? null : ($update->phone ?? $account['phone']);
        $account['accepts_marketing'] = $update->acceptsMarketing ?? $account['accepts_marketing'];
        $access = null;

        if ($update->password !== null) {
            $account['password'] = $update->password;
            $this->sessions = array_filter($this->sessions, fn (string $owner) => $owner !== $id);
            $access = new CustomerAccess($this->sessionFor($id), CarbonImmutable::now()->addDays(14)->startOfSecond());
        }

        return new CustomerUpdateResult($this->customerDto($id), $access);
    }

    public function customerAddresses(string $customerToken): array
    {
        $id = $this->customerIdFor($customerToken);
        $default = $this->accounts[$id]['default_address_id'];
        $addresses = [];

        foreach (array_reverse($this->accounts[$id]['addresses'], true) as $addressId => $input) {
            $addresses[] = $this->addressDto($addressId, $input, $addressId === $default);
        }

        usort($addresses, fn (CustomerAddress $a, CustomerAddress $b) => $b->isDefault <=> $a->isDefault);

        return $addresses;
    }

    public function createCustomerAddress(string $customerToken, AddressInput $address, bool $makeDefault = false): string
    {
        $id = $this->customerIdFor($customerToken);

        if ($address->provinceCode === 'XX') {
            throw new InvalidInputException(['province_code' => ['invalid']]);
        }

        $addressId = 'fake-address-'.(++$this->sequence).'?model_name=CustomerAddress';
        $this->accounts[$id]['addresses'][$addressId] = $address;

        if ($makeDefault) {
            $this->accounts[$id]['default_address_id'] = $addressId;
        }

        return $addressId;
    }

    public function updateCustomerAddress(string $customerToken, string $addressId, AddressInput $address, bool $makeDefault = false): string
    {
        $id = $this->customerIdFor($customerToken);
        $this->assertAddress($id, $addressId);
        $this->accounts[$id]['addresses'][$addressId] = $address;

        if ($makeDefault) {
            $this->accounts[$id]['default_address_id'] = $addressId;
        }

        return $addressId;
    }

    public function deleteCustomerAddress(string $customerToken, string $addressId): void
    {
        $id = $this->customerIdFor($customerToken);
        $this->assertAddress($id, $addressId);
        unset($this->accounts[$id]['addresses'][$addressId]);

        if ($this->accounts[$id]['default_address_id'] === $addressId) {
            $this->accounts[$id]['default_address_id'] = null;
        }
    }

    public function setDefaultCustomerAddress(string $customerToken, string $addressId): void
    {
        $id = $this->customerIdFor($customerToken);
        $this->assertAddress($id, $addressId);
        $this->accounts[$id]['default_address_id'] = $addressId;
    }

    /**
     * Orders in $orderCustomers, newest first (last added first); the cursor is an offset.
     */
    public function customerOrders(string $customerToken, int $first = 20, ?string $after = null): Page
    {
        $id = $this->customerIdFor($customerToken);
        $orders = array_values(array_reverse(array_filter(
            array_map(fn (string $orderId) => $this->orders[$orderId] ?? null, array_keys(array_filter($this->orderCustomers, fn (string $owner) => $owner === $id))),
        )));
        $offset = (int) $after;

        return new Page(array_slice($orders, $offset, $first), $offset + $first < count($orders), $offset + $first < count($orders) ? (string) ($offset + $first) : null);
    }

    public function customerOrder(string $customerToken, string $orderId): ?Order
    {
        $id = $this->customerIdFor($customerToken);

        return ($this->orderCustomers[$orderId] ?? null) === $id ? ($this->orders[$orderId] ?? null) : null;
    }

    public function requestCustomerErasure(string $customerToken): void
    {
        $this->erasureRequests[] = $this->customerIdFor($customerToken);
    }

    public function registerWebhooks(): array
    {
        $this->webhookRegistrations++;

        return ['fake/event'];
    }

    public function deregisterWebhooks(): array
    {
        $this->webhookDeregistrations++;

        if ($this->webhooksDown) {
            throw new UnavailableException('Store unavailable.');
        }

        return ['fake/event'];
    }

    /** The fake reads the same client columns a Shopify connection uses. */
    public function connectionColumns(): array
    {
        return ShopifyProvider::CONNECTION_COLUMNS;
    }

    private function assertUp(): void
    {
        if ($this->customersDown) {
            throw new UnavailableException('Store unavailable.');
        }
    }

    private function customerIdByEmail(string $email): ?string
    {
        return collect($this->accounts)->search(fn (array $account) => $account['email'] === mb_strtolower(trim($email))) ?: null;
    }

    private function customerIdFor(string $customerToken): string
    {
        $this->assertUp();

        return $this->sessions[$customerToken] ?? throw new InvalidCustomerTokenException('Session expired.');
    }

    private function assertAddress(string $customerId, string $addressId): void
    {
        if (! isset($this->accounts[$customerId]['addresses'][$addressId])) {
            throw new NotFoundException('Address not found.');
        }
    }

    /** Like Shopify: an access token for an hour; our session lasts 30 days and refreshes it. */
    private function hostedAccess(string $customerId): CustomerAccess
    {
        $token = $this->sessionFor($customerId);
        $this->hostedSessions[$token] = CarbonImmutable::now()->addHour();

        return new CustomerAccess($token, CarbonImmutable::now()->addDays(30)->startOfSecond());
    }

    public function customerTokenRefreshDue(string $customerToken): bool
    {
        return isset($this->hostedSessions[$customerToken]) && ! $this->hostedSessions[$customerToken]->isFuture();
    }

    public function refreshedCustomerToken(string $customerToken): ?string
    {
        $this->refreshCalls++;

        if ($this->onRefresh) {
            ($this->onRefresh)($customerToken);
        }

        if (! $this->customerTokenRefreshDue($customerToken)) {
            return null;
        }

        $customerId = $this->sessions[$customerToken] ?? throw new InvalidCustomerTokenException('Session expired.');
        unset($this->sessions[$customerToken], $this->hostedSessions[$customerToken]);

        return $this->hostedAccess($customerId)->token;
    }

    private function customerDto(string $id): Customer
    {
        $account = $this->accounts[$id];
        $default = $account['default_address_id'];

        return new Customer(
            id: $id,
            email: $account['email'],
            firstName: $account['first_name'],
            lastName: $account['last_name'],
            phone: $account['phone'],
            acceptsMarketing: $account['accepts_marketing'],
            defaultAddress: $default ? $this->addressDto($default, $account['addresses'][$default], true) : null,
        );
    }

    private function addressDto(string $id, AddressInput $input, bool $isDefault): CustomerAddress
    {
        return new CustomerAddress($id, $isDefault, $input->firstName, $input->lastName, $input->address1, $input->address2, $input->city, $input->province, $input->provinceCode, $input->countryCode, $input->zip, $input->phone);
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
