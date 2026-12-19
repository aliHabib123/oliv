<?php

namespace App\Services\Commerce\Shopify;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CartLineUpdate;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Data\CustomerAddress;
use App\Services\Commerce\Data\CustomerSignup;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\CustomerUpdateResult;
use App\Services\Commerce\Data\HostedSignIn;
use App\Services\Commerce\Data\HostedSignInCode;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\Page;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Commerce\Data\VerifiedEmail;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use App\Services\Shopify\ShopifyAdminService;
use App\Services\Shopify\ShopifyAuthException;
use App\Services\Shopify\ShopifyStorefrontService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class ShopifyProvider implements CommerceProvider
{
    public const PLATFORM = 'shopify';

    /**
     * Menu that holds the client's category tree (maintained by ShopifyAdminService::upsertFlutterMenu).
     */
    public const MENU_HANDLE = 'flutter-menu';

    /**
     * The Storefront API has no vendor list, so brands come from scanning products.
     */
    private const BRAND_SCAN_PAGES = 4;

    /**
     * Search term that matches every product. Root `products` can't take option or
     * facet filters, so filtered listings without a collection go through search.
     */
    public const ALL_PRODUCTS_TERM = '*';

    /**
     * Storefront search can't be limited to a collection, so collection-scoped search
     * scans result pages (ids and collections only) and keeps the products in the
     * collection. It stops after this many pages or once the time budget is spent.
     */
    private const SCOPED_SEARCH_PAGES = 5;

    private const SCOPED_SEARCH_PAGE_SIZE = 50;

    public const SCOPED_SEARCH_BUDGET_SECONDS = 8;

    /**
     * Shapes of the GIDs this adapter accepts. Anything else is treated as unknown
     * instead of reaching Shopify, which rejects it as a GraphQL error.
     */
    private const ID_PATTERNS = [
        'Product' => '~^gid://shopify/Product/\d+$~',
        'ProductVariant' => '~^gid://shopify/ProductVariant/\d+$~',
        'Collection' => '~^gid://shopify/Collection/\d+$~',
        'Order' => '~^gid://shopify/Order/\d+$~',
        'Cart' => '~^gid://shopify/Cart/[^\s?]+(\?[a-z]+=[^\s&]+)?$~',
        'CartLine' => '~^gid://shopify/CartLine/[^\s?]+(\?[a-z]+=[^\s&]+)?$~',
    ];

    /** Card 6.6: the client columns of a Shopify connection (connectionColumns()). */
    public const CONNECTION_COLUMNS = [
        'shopify_shop_domain',
        'shopify_storefront_token',
        'shopify_admin_token',
        'shopify_client_id',
        'shopify_client_secret',
        'shopify_admin_token_expires_at',
        'shopify_admin_refresh_token',
        'shopify_connected_at',
    ];

    /**
     * Webhook topics YottoCode handles => their path under /api/webhooks/shopify/ (routes/api.php).
     * The compliance topics are set in the Partner app config instead; Shopify doesn't let apps
     * subscribe to them through the API.
     */
    public const WEBHOOK_TOPICS = [
        'CHECKOUTS_CREATE' => 'checkouts/create',
        'CHECKOUTS_UPDATE' => 'checkouts/update',
        'ORDERS_CREATE' => 'orders/create',
    ];

    /**
     * Customer error codes meaning the shopper's access token is no longer usable.
     */
    /**
     * Card 8.12: how long a hosted or linked (Google/Apple) session lasts before the app renews it.
     * A hosted session's Shopify access token lasts about an hour and is refreshed on the server as
     * needed (refreshedCustomerToken()).
     */
    public const SESSION_DAYS = 30;

    /** Card 8.12: a store sign-in whose account is this young created it (the shopper signed up). */
    private const NEW_ACCOUNT_MINUTES = 15;

    /** Card 8.12: a Shopify access token this close to expiry is refreshed before use. */
    private const ACCESS_TOKEN_MARGIN_SECONDS = 60;

    private const TOKEN_ERROR_CODES = ['TOKEN_INVALID', 'UNIDENTIFIED_CUSTOMER', 'CUSTOMER_DISABLED'];

    /**
     * Shopify customer and address input fields => neutral request fields. A saved
     * address keeps the free-text area in `company` and the region code in `province`.
     */
    private const INPUT_FIELDS = [
        'firstName' => 'first_name', 'lastName' => 'last_name', 'email' => 'email', 'phone' => 'phone',
        'password' => 'password', 'acceptsMarketing' => 'accepts_marketing',
        'address1' => 'address1', 'address2' => 'address2', 'city' => 'city', 'company' => 'province',
        'province' => 'province_code', 'country' => 'country_code', 'zip' => 'zip',
    ];

    private ShopifyMapper $mapper;

    private CommerceContext $context;

    /** Card 8.12: the store's own sign-in (path 1). */
    private CustomerAccountApi $accountApi;

    /** Card 8.12: accounts of hosted and linked sessions, by customer id. */
    private AdminCustomerAccounts $accounts;

    /** @var array<string, array{namespace: string, key: string}> */
    private array $metafields;

    /** @var array<string, array{namespace: string, key: string}> */
    private array $variantMetafields;

    public function __construct(
        private Tenant $tenant,
        private ShopifyStorefrontService $storefront,
        private ShopifyAdminService $admin,
        ?ShopifyMapper $mapper = null,
    ) {
        $this->metafields = (array) config('commerce.shopify.metafields', []);
        $this->variantMetafields = (array) config('commerce.shopify.variant_metafields', []);
        $this->mapper = $mapper ?? new ShopifyMapper(
            $tenant->shopify_shop_domain ? 'https://'.$tenant->shopify_shop_domain : null,
            $this->metafields,
            $this->variantMetafields,
        );
        $this->context = new CommerceContext;
        $this->accountApi = app(CustomerAccountApi::class);
        $this->accounts = new AdminCustomerAccounts($tenant, $admin, $this->mapper, fn (callable $call) => $this->admin($call));
    }

    public function platform(): string
    {
        return self::PLATFORM;
    }

    /**
     * Applied to every Storefront call as `@inContext(language:, country:)`; values
     * the shopper didn't send are left out so the store's defaults apply.
     */
    public function withContext(CommerceContext $context): static
    {
        $copy = clone $this;
        $copy->context = $context;

        return $copy;
    }

    public function products(ProductQuery $query = new ProductQuery): ProductPage
    {
        if (! $query->inCollection() && count($query->collectionIds) === 1) {
            $query = $query->withCollection($query->collectionIds[0]);
        }

        if (! $query->inCollection()) {
            return $query->collectionIds === [] ? $this->allProducts($query) : $this->productsInCollections($query);
        }

        $collection = $this->collectionArguments($query);

        [$sortKey, $reverse] = match ($query->sort) {
            ProductSort::Default => ['COLLECTION_DEFAULT', false],
            ProductSort::BestSelling => ['BEST_SELLING', false],
            ProductSort::Newest => ['CREATED', true],
            ProductSort::PriceAsc => ['PRICE', false],
            ProductSort::PriceDesc => ['PRICE', true],
            ProductSort::TitleAsc => ['TITLE', false],
            ProductSort::TitleDesc => ['TITLE', true],
        };

        $data = $this->storefront(StorefrontQueries::COLLECTION_PRODUCTS.$this->productFragment(), $collection + [
            'first' => $query->first,
            'after' => $query->after,
            'sortKey' => $sortKey,
            'reverse' => $reverse,
            'filters' => $this->filters($query),
        ]);

        $products = Arr::get($data, 'collection.products');

        if ($products === null) {
            throw new NotFoundException('Collection not found.');
        }

        return $this->productPage($products, $products['filters'] ?? []);
    }

    public function search(string $term, ProductQuery $query = new ProductQuery): ProductPage
    {
        if ($query->inCollection()) {
            return $this->searchInCollection($term, $query);
        }

        [$sortKey, $reverse] = $this->searchSort($query);

        $data = $this->storefront(StorefrontQueries::SEARCH.$this->productFragment(), [
            'query' => trim($term),
            'first' => $query->first,
            'after' => $query->after,
            'sortKey' => $sortKey,
            'reverse' => $reverse,
            'filters' => $this->filters($query),
        ]);

        $search = $data['search'] ?? [];

        return $this->productPage($search, $search['productFilters'] ?? [], $search['totalCount'] ?? null);
    }

    public function product(string $id): ?Product
    {
        $id = $this->gid('Product', $id);

        if (! $this->validId('Product', $id)) {
            return null;
        }

        $node = $this->storefront(StorefrontQueries::PRODUCT.$this->productFragment(), ['id' => $id])['product'] ?? null;

        return $node ? $this->mapper->product($node) : null;
    }

    public function productBySlug(string $slug): ?Product
    {
        $node = $this->storefront(StorefrontQueries::PRODUCT.$this->productFragment(), ['handle' => $slug])['product'] ?? null;

        return $node ? $this->mapper->product($node) : null;
    }

    public function productsByIds(array $ids): array
    {
        $ids = array_map(fn ($id) => is_string($id) ? $this->gid('Product', $id) : '', $ids);
        $ids = array_values(array_unique(array_filter($ids, fn (string $id) => $this->validId('Product', $id))));

        if ($ids === []) {
            return [];
        }

        $nodes = $this->storefront(StorefrontQueries::PRODUCTS_BY_IDS.$this->productFragment(), ['ids' => $ids])['nodes'] ?? [];

        return array_values(array_map(
            fn (array $node) => $this->mapper->product($node),
            array_filter($nodes, fn ($node) => ! empty($node['id'])),
        ));
    }

    public function collections(int $first = 50, ?string $after = null): Page
    {
        $connection = $this->storefront(StorefrontQueries::COLLECTIONS, ['first' => $first, 'after' => $after])['collections'] ?? [];

        return new Page(
            items: array_map(fn (array $node) => $this->mapper->collection($node), $connection['nodes'] ?? []),
            hasNextPage: (bool) Arr::get($connection, 'pageInfo.hasNextPage', false),
            endCursor: Arr::get($connection, 'pageInfo.endCursor'),
        );
    }

    public function collection(string $id): ?Collection
    {
        $id = $this->gid('Collection', $id);

        if (! $this->validId('Collection', $id)) {
            return null;
        }

        $node = $this->storefront(StorefrontQueries::COLLECTION, ['id' => $id])['collection'] ?? null;

        return $node ? $this->mapper->collection($node) : null;
    }

    public function categories(): array
    {
        $items = Arr::get($this->storefront(StorefrontQueries::MENU, ['handle' => self::MENU_HANDLE]), 'menu.items', []);

        return $this->mapper->categories($items);
    }

    public function brands(?string $search = null, int $limit = 100): array
    {
        $vendors = [];
        $after = null;

        for ($page = 0; $page < self::BRAND_SCAN_PAGES; $page++) {
            $connection = $this->storefront(StorefrontQueries::VENDORS, ['first' => 250, 'after' => $after])['products'] ?? [];

            foreach ($connection['nodes'] ?? [] as $node) {
                $vendor = trim($node['vendor'] ?? '');

                if ($vendor !== '') {
                    $vendors[mb_strtolower($vendor)] ??= $vendor;
                }
            }

            $after = Arr::get($connection, 'pageInfo.endCursor');

            if (! Arr::get($connection, 'pageInfo.hasNextPage') || ! $after) {
                break;
            }
        }

        $search = mb_strtolower(trim((string) $search));

        return collect($vendors)
            ->when($search !== '', fn ($vendors) => $vendors->filter(fn (string $vendor) => str_contains(mb_strtolower($vendor), $search)))
            ->sort(fn (string $a, string $b) => strnatcasecmp($a, $b))
            ->take($limit)
            ->map(fn (string $vendor) => new Brand(id: $vendor, name: $vendor))
            ->values()
            ->all();
    }

    public function storeSettings(): StoreSettings
    {
        $country = $this->context->country;
        $data = $this->storefront->query($this->tenant, ShopQueries::storeSettings($country), array_filter(['country' => $country]));

        return $this->mapper->storeSettings($data);
    }

    public function storeBranding(): StoreBranding
    {
        return $this->mapper->storeBranding($this->storefront->query($this->tenant, ShopQueries::STORE_BRANDING));
    }

    /**
     * Shopify Markets as the Storefront API sees them: only the language goes in context, so
     * `localization.country` is the store's default country.
     */
    public function storeMarkets(): StoreMarkets
    {
        $language = $this->context->language ? strtoupper(str_replace('-', '_', $this->context->language)) : null;
        $data = $this->storefront->query($this->tenant, ShopQueries::storeMarkets($language), array_filter(['language' => $language]));

        return $this->mapper->storeMarkets($data);
    }

    /**
     * New customer accounts have Shopify's hosted sign-in (Customer Account API); classic ones sign in
     * with email and password. Shopify doesn't expose which sign-in options the merchant turned on.
     * Mobile callbacks must use the `shop.{shop_id}.*` scheme.
     */
    public function storeSignIn(): StoreSignIn
    {
        $shop = $this->admin(fn () => $this->admin->customerAccountsVersion($this->tenant));

        if ($shop['version'] === null) {
            throw new CommerceException('The store did not say which customer accounts it uses.');
        }

        $shopId = $shop['id'] !== null && preg_match('~^gid://shopify/Shop/(\d+)$~', $shop['id'], $m) === 1 ? $m[1] : null;

        return new StoreSignIn(
            hosted: $shop['version'] === 'NEW_CUSTOMER_ACCOUNTS',
            appCallbackScheme: $shopId !== null ? "shop.{$shopId}.yottocode" : null,
        );
    }

    /**
     * From the Admin API: the Storefront API only sees collections published to the app.
     */
    public function allCollections(int $limit = 100): array
    {
        $collections = $this->admin(fn () => $this->admin->getCollections($this->tenant, $limit));

        return array_map(fn (array $collection) => $this->mapper->collection([
            'id' => $collection['id'],
            'title' => $collection['title'],
            'handle' => $collection['handle'],
            'image' => $collection['image_url'] ? ['url' => $collection['image_url']] : null,
        ]), $collections);
    }

    public function replaceCategories(array $collections): void
    {
        $this->admin(fn () => $this->admin->upsertFlutterMenu(
            $this->tenant,
            array_map(fn (Collection $collection) => ['id' => $collection->id, 'title' => $collection->title], $collections),
            self::MENU_HANDLE,
        ));
    }

    /**
     * The context country becomes the buyer's country, which sets the cart's prices.
     */
    public function createCart(array $lines = [], ?string $customerToken = null): Cart
    {
        $input = array_filter([
            'lines' => $lines === [] ? null : $this->cartLines($lines),
            'buyerIdentity' => $this->buyerIdentity($customerToken) ?: null,
        ]);

        return $this->cartMutation(StorefrontQueries::CART_CREATE, 'cartCreate', ['input' => $input ?: null]);
    }

    public function identifyCartBuyer(string $cartId, ?string $customerToken): Cart
    {
        $this->assertCart($cartId);
        $identity = $customerToken === null ? [] : $this->buyerIdentity($customerToken);

        if ($identity === [] || $identity === ['countryCode' => $this->context->country]) {
            return $this->cart($cartId) ?? throw new NotFoundException('Cart not found.');
        }

        return $this->cartMutation(StorefrontQueries::CART_BUYER_IDENTITY_UPDATE, 'cartBuyerIdentityUpdate', [
            'cartId' => $cartId,
            'buyerIdentity' => $identity,
        ]);
    }

    public function cart(string $cartId, ?string $customerToken = null): ?Cart
    {
        if (! $this->validId('Cart', $cartId)) {
            return null;
        }

        $node = $this->storefront(StorefrontQueries::CART.StorefrontQueries::CART_FRAGMENT, ['id' => $cartId])['cart'] ?? null;

        return $node ? $this->mapper->cart($node) : null;
    }

    public function addCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart
    {
        $this->assertCart($cartId);

        return $this->cartMutation(StorefrontQueries::CART_LINES_ADD, 'cartLinesAdd', [
            'cartId' => $cartId,
            'lines' => $this->cartLines($lines),
        ]);
    }

    public function updateCartLines(string $cartId, array $lines, ?string $customerToken = null): Cart
    {
        $this->assertCart($cartId);
        $this->assertCartLines(array_map(fn (CartLineUpdate $line) => $line->lineId, $lines));

        return $this->cartMutation(StorefrontQueries::CART_LINES_UPDATE, 'cartLinesUpdate', [
            'cartId' => $cartId,
            'lines' => array_map(fn (CartLineUpdate $line) => ['id' => $line->lineId, 'quantity' => $line->quantity], $lines),
        ]);
    }

    public function removeCartLines(string $cartId, array $lineIds, ?string $customerToken = null): Cart
    {
        $this->assertCart($cartId);
        $this->assertCartLines($lineIds);

        return $this->cartMutation(StorefrontQueries::CART_LINES_REMOVE, 'cartLinesRemove', [
            'cartId' => $cartId,
            'lineIds' => array_values($lineIds),
        ]);
    }

    /**
     * Line items may hold bare numeric variant ids from older app builds; they're
     * sent as GIDs without changing the stored session.
     */
    public function createOrder(CheckoutSession $session): Order
    {
        $order = clone $session;
        $order->line_items = array_map(
            fn (array $item) => ['variant_id' => $this->gid('ProductVariant', (string) ($item['variant_id'] ?? ''))] + $item,
            $session->line_items ?? [],
        );

        return $this->mapper->createdOrder($this->admin(fn () => $this->admin->createOrder($order)));
    }

    /**
     * Shopify rejects marking a paid order as paid; a retry after a lost response
     * finds the order already paid and succeeds.
     */
    public function markOrderPaid(string $orderId, PaymentTransaction $transaction): void
    {
        try {
            $this->admin(fn () => $this->admin->markOrderAsPaid($orderId, $transaction));
        } catch (CommerceException $exception) {
            try {
                $paid = $this->order($orderId)?->paymentStatus === PaymentStatus::Paid;
            } catch (CommerceException) {
                $paid = false;
            }

            if (! $paid) {
                throw $exception;
            }
        }
    }

    /**
     * Also accepts the bare numeric order id older app builds send.
     */
    public function order(string $id): ?Order
    {
        $id = $this->gid('Order', $id);

        if (! $this->validId('Order', $id)) {
            return null;
        }

        try {
            return $this->mapper->order($this->admin(fn () => $this->admin->getOrderStatus($this->tenant, $id)));
        } catch (NotFoundException) {
            return null;
        }
    }

    public function findOrderId(string $number): ?string
    {
        if (! preg_match('/^#?[A-Za-z0-9-]{1,20}$/', $number)) {
            return null;
        }

        return $this->admin(fn () => $this->admin->findOrderIdByName($this->tenant, $number));
    }

    /**
     * An existing but disabled (never activated) account is reported as a taken email.
     */
    public function signUp(CustomerSignup $signup): void
    {
        $payload = $this->customerCall(CustomerQueries::CUSTOMER_CREATE, ['input' => array_filter([
            'email' => $signup->email,
            'password' => $signup->password,
            'firstName' => $signup->firstName,
            'lastName' => $signup->lastName,
            'phone' => $signup->phone,
            'acceptsMarketing' => $signup->acceptsMarketing,
        ], fn ($value) => $value !== null)])['customerCreate'] ?? [];

        $this->throwCustomerErrors(array_map(
            fn ($error) => is_array($error) && ($error['code'] ?? null) === 'CUSTOMER_DISABLED' ? ['code' => 'TAKEN', 'field' => ['input', 'email']] : $error,
            $payload['customerUserErrors'] ?? [],
        ), 'email');

        if (empty($payload['customer']['id'])) {
            throw new CommerceException('The store did not create the account.');
        }
    }

    public function logIn(string $email, string $password): ?CustomerAccess
    {
        $token = Arr::get($this->customerCall(CustomerQueries::ACCESS_TOKEN_CREATE, [
            'input' => ['email' => $email, 'password' => $password],
        ]), 'customerAccessTokenCreate.customerAccessToken');

        return $this->access($token);
    }

    /**
     * Card 8.12: discovered from the store (Customer Account API); null when it has none.
     */
    public function hostedSignIn(): ?HostedSignIn
    {
        try {
            $endpoints = $this->accountApi->endpoints($this->tenant);
        } catch (UnsupportedFeatureException) {
            return null;
        }

        return new HostedSignIn($endpoints['authorization_endpoint'], CustomerAccountApi::SCOPE);
    }

    /**
     * The ID token comes straight from Shopify's token endpoint; its audience and nonce must be
     * this sign-in's.
     */
    public function logInWithHostedCode(HostedSignInCode $code): ?CustomerAccess
    {
        try {
            $tokens = $this->accountApi->exchangeCode($this->tenant, $code->clientId, $code->code, $code->codeVerifier, $code->redirectUri);
        } catch (UnsupportedFeatureException) {
            return null;
        }

        if ($tokens === null) {
            return null;
        }

        $claims = CustomerAccountApi::idTokenClaims($tokens['id_token']);
        $audience = (array) ($claims['aud'] ?? []);

        if (($audience !== [] && ! in_array($code->clientId, $audience, true)) || ($claims['nonce'] ?? null) !== $code->nonce) {
            return null;
        }

        return $this->hostedAccess($tokens, $code->clientId);
    }

    /**
     * Shopify can't issue a customer session without the password on every plan (Multipass is
     * Plus only), so the session is ours: the customer, found or created through the Admin API
     * (AdminCustomerAccounts::findOrCreate() refuses accounts with a password).
     */
    public function logInWithVerifiedEmail(VerifiedEmail $identity): CustomerAccess
    {
        [$customerId, $created] = $this->accounts->findOrCreate($identity);

        return new CustomerAccess(
            AccountSession::linked($customerId, $identity->email)->encode(),
            CarbonImmutable::now()->addDays(self::SESSION_DAYS)->startOfSecond(),
            $created,
        );
    }

    /**
     * A hosted session is only extended: its Shopify tokens are refreshed when they expire
     * (refreshedCustomerToken()), so renewing never spends the refresh token.
     */
    public function renewCustomerAccess(string $customerToken): ?CustomerAccess
    {
        $session = AccountSession::decode($customerToken);

        if ($session->kind === AccountSession::HOSTED) {
            return $session->customerId && $session->refreshToken
                ? new CustomerAccess($customerToken, CarbonImmutable::now()->addDays(self::SESSION_DAYS)->startOfSecond())
                : null;
        }

        if ($session->kind === AccountSession::LINKED) {
            return $session->customerId && $this->accounts->customer($session->customerId)
                ? new CustomerAccess($customerToken, CarbonImmutable::now()->addDays(self::SESSION_DAYS))
                : null;
        }

        $token = Arr::get($this->customerCall(CustomerQueries::ACCESS_TOKEN_RENEW, ['token' => $customerToken]), 'customerAccessTokenRenew.customerAccessToken');

        return $this->access($token);
    }

    /**
     * Card 8.12: a hosted session whose Customer Account API access token has (nearly) expired gets a
     * new one from its refresh token. Classic and linked sessions have nothing to refresh.
     */
    public function refreshedCustomerToken(string $customerToken): ?string
    {
        if (! $this->customerTokenRefreshDue($customerToken)) {
            return null;
        }

        $session = AccountSession::decode($customerToken);

        $tokens = $session->refreshToken && $session->customerId
            ? $this->accountApi->refresh($this->tenant, (string) $session->clientId, $session->refreshToken)
            : null;

        if ($tokens === null) {
            throw new InvalidCustomerTokenException('The store no longer accepts this session.');
        }

        $tokens['refresh_token'] ??= $session->refreshToken;
        $tokens['id_token'] ??= $session->idToken;

        return $this->hostedSession($session->customerId, $tokens, (string) $session->clientId)->encode();
    }

    public function customerTokenRefreshDue(string $customerToken): bool
    {
        $session = AccountSession::decode($customerToken);

        return $session->kind === AccountSession::HOSTED
            && ! ($session->expiresAt?->isAfter(now()->addSeconds(self::ACCESS_TOKEN_MARGIN_SECONDS)) ?? false);
    }

    public function logOut(string $customerToken): void
    {
        $session = AccountSession::decode($customerToken);

        match ($session->kind) {
            AccountSession::HOSTED => $session->idToken ? $this->accountApi->logOut($this->tenant, $session->idToken) : null,
            AccountSession::LINKED => null,
            default => $this->customerCall(CustomerQueries::ACCESS_TOKEN_DELETE, ['token' => $customerToken]),
        };
    }

    /**
     * Shopify reports unknown emails as an error; it's ignored so the answer can't reveal accounts.
     */
    public function requestPasswordReset(string $email): void
    {
        $this->customerCall(CustomerQueries::RECOVER, ['email' => $email]);
    }

    public function customer(string $customerToken): ?Customer
    {
        $session = AccountSession::decode($customerToken);

        if (! $session->isClassic()) {
            // A hosted session is only as good as its Customer Account API token.
            if ($session->kind === AccountSession::HOSTED && $this->accountApi->customerId($this->tenant, (string) $session->accessToken) !== $session->customerId) {
                return null;
            }

            return $session->customerId ? $this->accounts->customer($session->customerId) : null;
        }

        $node = $this->customerCall(CustomerQueries::CUSTOMER.CustomerQueries::CUSTOMER_FRAGMENT.CustomerQueries::ADDRESS_FRAGMENT, ['token' => $customerToken])['customer'] ?? null;

        return is_array($node) && ! empty($node['id']) ? $this->mapper->customer($node) : null;
    }

    /**
     * Admin API `customers(query:)` (needs `read_customers`). Each word becomes a prefix
     * term; search syntax characters are dropped so the term can't add filters.
     */
    public function searchCustomers(string $term, int $limit = 20): array
    {
        $words = collect(preg_split('/\s+/u', mb_substr(trim($term), 0, 100)) ?: [])
            ->map(fn (string $word) => ltrim((string) preg_replace('/[^\p{L}\p{N}@._+-]/u', '', $word), '-'))
            ->reject(fn (string $word) => $word === '' || in_array(strtoupper($word), ['AND', 'OR', 'NOT'], true))
            ->map(fn (string $word) => $word.'*');

        if ($words->isEmpty()) {
            return [];
        }

        $nodes = $this->admin(fn () => $this->admin->searchCustomers($this->tenant, $words->implode(' '), max(1, min($limit, 50))));

        return array_values(array_map(
            fn (array $node) => $this->mapper->searchedCustomer($node),
            array_filter($nodes, fn (array $node) => ! empty($node['id'])),
        ));
    }

    /**
     * A password change makes Shopify drop every earlier token and return a new one.
     */
    public function updateCustomer(string $customerToken, CustomerUpdate $update): CustomerUpdateResult
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            return new CustomerUpdateResult($this->accounts->update($customerId, $update));
        }

        $input = array_filter([
            'firstName' => $update->firstName,
            'lastName' => $update->lastName,
            'email' => $update->email,
            'phone' => $update->phone,
            'acceptsMarketing' => $update->acceptsMarketing,
            'password' => $update->password,
        ], fn ($value) => $value !== null);

        if ($update->removePhone) {
            $input['phone'] = null;
        }

        $payload = $this->customerCall(CustomerQueries::CUSTOMER_UPDATE.CustomerQueries::CUSTOMER_FRAGMENT.CustomerQueries::ADDRESS_FRAGMENT, [
            'token' => $customerToken,
            'customer' => $input,
        ])['customerUpdate'] ?? [];

        $this->throwCustomerErrors($payload['customerUserErrors'] ?? [], 'email');

        if (empty($payload['customer']['id'])) {
            throw new InvalidCustomerTokenException('The store no longer accepts this session.');
        }

        return new CustomerUpdateResult(
            $this->mapper->customer($payload['customer']),
            $update->password === null ? null : $this->access($payload['customerAccessToken'] ?? null),
        );
    }

    public function customerAddresses(string $customerToken): array
    {
        $customerId = $this->accountCustomerId($customerToken);

        return array_values($customerId ? $this->accounts->addresses($customerId) : $this->addressBook($customerToken));
    }

    public function createCustomerAddress(string $customerToken, AddressInput $address, bool $makeDefault = false): string
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            return $this->accounts->createAddress($customerId, $address, $makeDefault);
        }

        $payload = $this->customerCall(CustomerQueries::ADDRESS_CREATE, [
            'token' => $customerToken,
            'address' => $this->mailingAddress($address),
        ])['customerAddressCreate'] ?? [];

        $this->throwCustomerErrors($payload['customerUserErrors'] ?? [], 'address1');
        $id = $payload['customerAddress']['id'] ?? throw new CommerceException('The store did not save the address.');

        if ($makeDefault) {
            $this->makeDefaultAddress($customerToken, $id);
        }

        return $this->mapper->addressId($id);
    }

    public function updateCustomerAddress(string $customerToken, string $addressId, AddressInput $address, bool $makeDefault = false): string
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            return $this->accounts->updateAddress($customerId, $addressId, $address, $makeDefault);
        }

        $rawId = $this->rawAddressId($customerToken, $addressId);

        $payload = $this->customerCall(CustomerQueries::ADDRESS_UPDATE, [
            'token' => $customerToken,
            'id' => $rawId,
            'address' => $this->mailingAddress($address),
        ])['customerAddressUpdate'] ?? [];

        $this->throwCustomerErrors($payload['customerUserErrors'] ?? [], 'address1');
        $id = $payload['customerAddress']['id'] ?? $rawId;

        if ($makeDefault) {
            $this->makeDefaultAddress($customerToken, $id);
        }

        return $this->mapper->addressId($id);
    }

    public function deleteCustomerAddress(string $customerToken, string $addressId): void
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            $this->accounts->deleteAddress($customerId, $addressId);

            return;
        }

        $payload = $this->customerCall(CustomerQueries::ADDRESS_DELETE, [
            'token' => $customerToken,
            'id' => $this->rawAddressId($customerToken, $addressId),
        ])['customerAddressDelete'] ?? [];

        $this->throwCustomerErrors($payload['customerUserErrors'] ?? [], 'id');
    }

    public function setDefaultCustomerAddress(string $customerToken, string $addressId): void
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            $this->accounts->setDefaultAddress($customerId, $addressId);

            return;
        }

        $this->makeDefaultAddress($customerToken, $this->rawAddressId($customerToken, $addressId));
    }

    /**
     * The Storefront API knows the shopper's orders but not delivery dates; one Admin
     * call finds which shipped orders on the page were delivered. Without it they
     * read as out for delivery.
     */
    public function customerOrders(string $customerToken, int $first = 20, ?string $after = null): Page
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            return $this->accounts->orders($customerId, $first, $after);
        }

        $customer = $this->customerCall(CustomerQueries::ORDERS, [
            'token' => $customerToken,
            'first' => $first,
            'after' => $after,
        ])['customer'] ?? null;

        if (! is_array($customer)) {
            throw new InvalidCustomerTokenException('The store no longer accepts this session.');
        }

        $nodes = array_values(array_filter(Arr::get($customer, 'orders.nodes', []), fn ($node) => is_array($node) && ! empty($node['id'])));
        $shipped = array_map(
            fn (array $node) => $this->mapper->orderId($node['id']),
            array_filter($nodes, fn (array $node) => ($node['successfulFulfillments'] ?? []) !== []),
        );

        $delivered = [];

        if ($shipped !== []) {
            try {
                $delivered = $this->admin(fn () => $this->admin->deliveredOrderIds($this->tenant, array_values($shipped)));
            } catch (CommerceException) {
                $delivered = [];
            }
        }

        return new Page(
            items: array_map(fn (array $node) => $this->mapper->customerOrder($node, in_array($this->mapper->orderId($node['id']), $delivered, true)), $nodes),
            hasNextPage: (bool) Arr::get($customer, 'orders.pageInfo.hasNextPage', false),
            endCursor: Arr::get($customer, 'orders.pageInfo.endCursor'),
        );
    }

    /**
     * Read through the Admin API (the Storefront order lacks delivery dates, discounts and
     * the payment method), then checked against the shopper's own customer id.
     */
    public function customerOrder(string $customerToken, string $orderId): ?Order
    {
        $id = $this->gid('Order', $this->mapper->orderId($orderId));

        if (! $this->validId('Order', $id)) {
            return null;
        }

        $customerId = $this->customerId($customerToken);

        try {
            $data = $this->admin(fn () => $this->admin->getOrderStatus($this->tenant, $id));
        } catch (NotFoundException) {
            return null;
        }

        return ($data['customer_id'] ?? null) === $customerId ? $this->mapper->order($data) : null;
    }

    public function requestCustomerErasure(string $customerToken): void
    {
        $customerId = $this->customerId($customerToken);

        $this->admin(fn () => $this->admin->requestCustomerDataErasure($this->tenant, $customerId));
    }

    /**
     * Callback URLs are built on app.url, the address Shopify reaches this server at.
     */
    public function registerWebhooks(): array
    {
        $base = rtrim((string) config('app.url'), '/').'/api/webhooks/shopify/';
        $uris = array_map(fn (string $path) => $base.$path, self::WEBHOOK_TOPICS);

        $this->admin(fn () => $this->admin->syncWebhookSubscriptions($this->tenant, $uris));

        return array_values(self::WEBHOOK_TOPICS);
    }

    public function deregisterWebhooks(): array
    {
        $deleted = $this->admin(fn () => $this->admin->deleteWebhookSubscriptions($this->tenant, array_keys(self::WEBHOOK_TOPICS)));

        return array_values(array_intersect_key(self::WEBHOOK_TOPICS, array_flip($deleted)));
    }

    public function connectionColumns(): array
    {
        return self::CONNECTION_COLUMNS;
    }

    /**
     * No collection: Shopify's root product list only takes a search-syntax string,
     * which can't express option or facet filters. Those go through a search for
     * every product instead, which sorts by relevance or price only.
     */
    private function allProducts(ProductQuery $query): ProductPage
    {
        if ($query->options !== [] || $query->facetTokens !== []) {
            return $this->search(self::ALL_PRODUCTS_TERM, $query);
        }

        [$sortKey, $reverse] = $this->rootSort($query);

        $data = $this->storefront(StorefrontQueries::PRODUCTS.$this->productFragment(), [
            'first' => $query->first,
            'after' => $query->after,
            'query' => $this->rootQuery($query),
            'sortKey' => $sortKey,
            'reverse' => $reverse,
        ]);

        return $this->productPage($data['products'] ?? []);
    }

    /**
     * Products in any of several collections. Shopify lists one collection at a time, so the
     * root product list (with its search-syntax filters and sorts) is scanned for ids and
     * collections only, keeping the products in one of them; those are then read with
     * PRODUCTS_BY_IDS. Option and facet filters don't apply. A page can come back short (even
     * empty) with hasNextPage true, as with collection-scoped search.
     *
     * @throws NotFoundException when none of the ids can be a collection
     */
    private function productsInCollections(ProductQuery $query): ProductPage
    {
        $wanted = array_flip(array_filter(
            array_map(fn (string $id) => $this->gid('Collection', $id), $query->collectionIds),
            fn (string $id) => $this->validId('Collection', $id),
        ));

        if ($wanted === []) {
            throw new NotFoundException('Collection not found.');
        }

        [$sortKey, $reverse] = $this->rootSort($query);
        $deadline = now()->addSeconds(self::SCOPED_SEARCH_BUDGET_SECONDS);
        $ids = [];
        $after = $query->after;
        $hasNextPage = false;

        for ($page = 0; $page < self::SCOPED_SEARCH_PAGES; $page++) {
            $products = $this->storefront(StorefrontQueries::PRODUCT_SCAN, [
                'first' => self::SCOPED_SEARCH_PAGE_SIZE,
                'after' => $after,
                'query' => $this->rootQuery($query),
                'sortKey' => $sortKey,
                'reverse' => $reverse,
            ])['products'] ?? [];

            $edges = array_values(array_filter($products['edges'] ?? [], fn ($edge) => is_array($edge) && isset($edge['cursor'])));
            $hasNextPage = (bool) Arr::get($products, 'pageInfo.hasNextPage', false);

            foreach ($edges as $index => $edge) {
                $after = $edge['cursor'];
                $node = $edge['node'] ?? [];

                if (empty($node['id']) || array_intersect_key(array_flip(Arr::pluck(Arr::get($node, 'collections.nodes', []), 'id')), $wanted) === []) {
                    continue;
                }

                $ids[] = $node['id'];

                if (count($ids) === $query->first) {
                    $hasNextPage = $hasNextPage || $index < count($edges) - 1;

                    break 2;
                }
            }

            if (! $hasNextPage || $edges === [] || now()->greaterThanOrEqualTo($deadline)) {
                break;
            }
        }

        return new ProductPage(items: $this->productsByIds($ids), hasNextPage: $hasNextPage, endCursor: $after);
    }

    /**
     * Sort of the root product list (it has no collection order: Default is the store's).
     *
     * @return array{?string, bool}
     */
    private function rootSort(ProductQuery $query): array
    {
        return match ($query->sort) {
            ProductSort::Default => [null, false],
            ProductSort::BestSelling => ['BEST_SELLING', false],
            ProductSort::Newest => ['CREATED_AT', true],
            ProductSort::PriceAsc => ['PRICE', false],
            ProductSort::PriceDesc => ['PRICE', true],
            ProductSort::TitleAsc => ['TITLE', false],
            ProductSort::TitleDesc => ['TITLE', true],
        };
    }

    /**
     * The root product list's search-syntax filter, or null for every product.
     */
    private function rootQuery(ProductQuery $query): ?string
    {
        $clauses = array_filter([
            $this->anyOf('vendor', $query->brands),
            $this->anyOf('product_type', $query->productTypes),
            $this->anyOf('tag', $query->tags),
            $query->available === null ? null : 'available_for_sale:'.($query->available ? 'true' : 'false'),
            $query->minPrice ? 'variants.price:>='.$query->minPrice->toDecimal() : null,
            $query->maxPrice ? 'variants.price:<='.$query->maxPrice->toDecimal() : null,
        ]);

        return $clauses === [] ? null : implode(' AND ', $clauses);
    }

    /**
     * Search results narrowed to one collection. Facets and their counts cover the
     * whole search, and a page can come back short (even empty) with
     * hasNextPage true when the scanned results held few matches.
     */
    private function searchInCollection(string $term, ProductQuery $query): ProductPage
    {
        $collectionId = $this->scopeCollectionId($query);
        [$sortKey, $reverse] = $this->searchSort($query);
        $deadline = now()->addSeconds(self::SCOPED_SEARCH_BUDGET_SECONDS);
        $ids = [];
        $facets = null;
        $after = $query->after;
        $hasNextPage = false;

        for ($page = 0; $page < self::SCOPED_SEARCH_PAGES; $page++) {
            $search = $this->storefront(StorefrontQueries::SEARCH_SCAN, [
                'query' => trim($term),
                'first' => self::SCOPED_SEARCH_PAGE_SIZE,
                'after' => $after,
                'sortKey' => $sortKey,
                'reverse' => $reverse,
                'filters' => $this->filters($query),
            ])['search'] ?? [];

            $facets ??= $search['productFilters'] ?? [];
            $edges = array_values(array_filter($search['edges'] ?? [], fn ($edge) => is_array($edge) && isset($edge['cursor'])));
            $hasNextPage = (bool) Arr::get($search, 'pageInfo.hasNextPage', false);

            foreach ($edges as $index => $edge) {
                $after = $edge['cursor'];
                $node = $edge['node'] ?? [];

                if (empty($node['id']) || ! in_array($collectionId, Arr::pluck(Arr::get($node, 'collections.nodes', []), 'id'), true)) {
                    continue;
                }

                $ids[] = $node['id'];

                if (count($ids) === $query->first) {
                    $hasNextPage = $hasNextPage || $index < count($edges) - 1;

                    break 2;
                }
            }

            if (! $hasNextPage || $edges === [] || now()->greaterThanOrEqualTo($deadline)) {
                break;
            }
        }

        return new ProductPage(
            items: $this->productsByIds($ids),
            hasNextPage: $hasNextPage,
            endCursor: $after,
            facets: array_map(fn (array $filter) => $this->mapper->facet($filter), $facets ?? []),
        );
    }

    /**
     * @throws NotFoundException
     */
    private function scopeCollectionId(ProductQuery $query): string
    {
        $collection = $this->storefront(StorefrontQueries::COLLECTION, $this->collectionArguments($query))['collection'] ?? null;

        return $collection['id'] ?? throw new NotFoundException('Collection not found.');
    }

    /**
     * The query's collection as the `collection(id:, handle:)` arguments: exactly one of
     * them, as Shopify rejects the other even when it is sent as null.
     *
     * @return array{id: string}|array{handle: string}
     *
     * @throws NotFoundException
     */
    private function collectionArguments(ProductQuery $query): array
    {
        if ($query->collectionId === null) {
            return ['handle' => $query->collectionSlug];
        }

        $id = $this->gid('Collection', $query->collectionId);

        if (! $this->validId('Collection', $id)) {
            throw new NotFoundException('Collection not found.');
        }

        return ['id' => $id];
    }

    /**
     * Storefront search sorts by relevance or price only.
     *
     * @return array{string, bool}
     */
    private function searchSort(ProductQuery $query): array
    {
        return match ($query->sort) {
            ProductSort::PriceAsc => ['PRICE', false],
            ProductSort::PriceDesc => ['PRICE', true],
            default => ['RELEVANCE', false],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filters(ProductQuery $query): array
    {
        $filters = [];

        if ($query->available !== null) {
            $filters[] = ['available' => $query->available];
        }

        if ($query->minPrice || $query->maxPrice) {
            $filters[] = ['price' => array_filter([
                'min' => $query->minPrice ? (float) $query->minPrice->toDecimal() : null,
                'max' => $query->maxPrice ? (float) $query->maxPrice->toDecimal() : null,
            ], fn ($value) => $value !== null)];
        }

        foreach ($query->brands as $brand) {
            $filters[] = ['productVendor' => $brand];
        }

        foreach ($query->productTypes as $type) {
            $filters[] = ['productType' => $type];
        }

        foreach ($query->tags as $tag) {
            $filters[] = ['tag' => $tag];
        }

        foreach ($query->options as $name => $values) {
            foreach ((array) $values as $value) {
                $filters[] = ['variantOption' => ['name' => $name, 'value' => $value]];
            }
        }

        foreach ($query->facetTokens as $token) {
            $decoded = json_decode($token, true);

            if (is_array($decoded) && $decoded !== []) {
                $filters[] = $decoded;
            }
        }

        return $filters;
    }

    private function anyOf(string $field, array $values): ?string
    {
        if ($values === []) {
            return null;
        }

        $terms = array_map(fn (string $value) => $field.':"'.addcslashes($value, '"\\').'"', $values);

        return count($terms) === 1 ? $terms[0] : '('.implode(' OR ', $terms).')';
    }

    private function productPage(array $connection, array $filters = [], ?int $totalCount = null): ProductPage
    {
        return new ProductPage(
            items: array_map(
                fn (array $node) => $this->mapper->product($node),
                array_values(array_filter($connection['nodes'] ?? [], fn ($node) => ! empty($node['id']))),
            ),
            hasNextPage: (bool) Arr::get($connection, 'pageInfo.hasNextPage', false),
            endCursor: Arr::get($connection, 'pageInfo.endCursor'),
            facets: array_map(fn (array $filter) => $this->mapper->facet($filter), $filters),
            totalCount: $totalCount,
        );
    }

    /**
     * @param  list<CartLineInput>  $lines
     *
     * @throws NotFoundException for a malformed variant id
     */
    private function cartLines(array $lines): array
    {
        return array_map(function (CartLineInput $line) {
            $variantId = $this->gid('ProductVariant', $line->variantId);

            if (! $this->validId('ProductVariant', $variantId)) {
                throw new NotFoundException('Variant not found.');
            }

            return ['merchandiseId' => $variantId, 'quantity' => $line->quantity];
        }, $lines);
    }

    private function cartMutation(string $mutation, string $root, array $variables): Cart
    {
        $payload = $this->storefront($mutation.StorefrontQueries::CART_FRAGMENT, $variables)[$root] ?? [];
        $errors = $payload['userErrors'] ?? [];

        if (empty($payload['cart'])) {
            $message = implode(', ', Arr::pluck($errors, 'message')) ?: 'Cart not found.';

            throw $root === 'cartCreate' ? new CommerceException($message) : new NotFoundException($message);
        }

        if ($errors !== []) {
            throw new CommerceException(implode(', ', Arr::pluck($errors, 'message')));
        }

        return $this->mapper->cart($payload['cart']);
    }

    private function validId(string $type, string $id): bool
    {
        return preg_match(self::ID_PATTERNS[$type], $id) === 1;
    }

    /**
     * Older app builds, share links, wishlists and stored home layouts use bare
     * numeric ids; Shopify needs the GID.
     */
    private function gid(string $type, string $id): string
    {
        return ctype_digit($id) ? "gid://shopify/{$type}/{$id}" : $id;
    }

    private function assertCart(string $cartId): void
    {
        if (! $this->validId('Cart', $cartId)) {
            throw new NotFoundException('Cart not found.');
        }
    }

    /**
     * @param  list<string>  $lineIds
     */
    private function assertCartLines(array $lineIds): void
    {
        foreach ($lineIds as $lineId) {
            if (! is_string($lineId) || ! $this->validId('CartLine', $lineId)) {
                throw new NotFoundException('Cart line not found.');
            }
        }
    }

    /**
     * The shopper's addresses keyed by Shopify's own id (which carries the access token
     * and is used for mutations), default first, then newest first.
     *
     * @return array<string, CustomerAddress>
     *
     * @throws InvalidCustomerTokenException
     */
    private function addressBook(string $customerToken): array
    {
        $customer = $this->customerCall(CustomerQueries::ADDRESSES.CustomerQueries::ADDRESS_FRAGMENT, ['token' => $customerToken])['customer'] ?? null;

        if (! is_array($customer)) {
            throw new InvalidCustomerTokenException('The store no longer accepts this session.');
        }

        $defaultId = $this->mapper->addressId((string) Arr::get($customer, 'defaultAddress.id', ''));
        $book = [];

        foreach (Arr::get($customer, 'addresses.nodes', []) as $node) {
            if (is_array($node) && ! empty($node['id'])) {
                $book[$node['id']] = $this->mapper->customerAddress($node, $this->mapper->addressId($node['id']) === $defaultId);
            }
        }

        $number = fn (CustomerAddress $address) => preg_match('~/(\d+)~', $address->id, $m) ? (int) $m[1] : 0;
        uasort($book, fn (CustomerAddress $a, CustomerAddress $b) => [$b->isDefault, $number($b)] <=> [$a->isDefault, $number($a)]);

        return $book;
    }

    /**
     * @throws NotFoundException when the address isn't the shopper's
     */
    private function rawAddressId(string $customerToken, string $addressId): string
    {
        $wanted = $this->mapper->addressId($addressId);

        foreach ($this->addressBook($customerToken) as $rawId => $address) {
            if ($address->id === $wanted) {
                return $rawId;
            }
        }

        throw new NotFoundException('Address not found.');
    }

    private function makeDefaultAddress(string $customerToken, string $rawId): void
    {
        $payload = $this->customerCall(CustomerQueries::DEFAULT_ADDRESS_UPDATE, [
            'token' => $customerToken,
            'addressId' => $rawId,
        ])['customerDefaultAddressUpdate'] ?? [];

        $this->throwCustomerErrors($payload['customerUserErrors'] ?? [], 'id');
    }

    /**
     * @throws InvalidCustomerTokenException
     */
    private function customerId(string $customerToken): string
    {
        if ($customerId = $this->accountCustomerId($customerToken)) {
            return $customerId;
        }

        return $this->customerCall(CustomerQueries::CUSTOMER_ID, ['token' => $customerToken])['customer']['id']
            ?? throw new InvalidCustomerTokenException('The store no longer accepts this session.');
    }

    /**
     * Card 8.12: the customer of a hosted or linked session (their account goes through the Admin
     * API); null for a classic session.
     *
     * @throws InvalidCustomerTokenException for an unreadable session
     */
    private function accountCustomerId(string $customerToken): ?string
    {
        $session = AccountSession::decode($customerToken);

        if ($session->isClassic()) {
            return null;
        }

        return $session->customerId ?? throw new InvalidCustomerTokenException('The store no longer accepts this session.');
    }

    /**
     * Card 8.12: a session from Customer Account API tokens, for the customer they belong to. Shopify
     * creates the account on a shopper's first sign-in there, so an account created during this
     * sign-in (within NEW_ACCOUNT_MINUTES) counts as new.
     *
     * @param  array{access_token: string, refresh_token: ?string, id_token: ?string, expires_in: int}  $tokens
     */
    private function hostedAccess(array $tokens, string $clientId): ?CustomerAccess
    {
        $customer = $this->accountApi->customer($this->tenant, $tokens['access_token']);

        if ($customer === null) {
            return null;
        }

        return new CustomerAccess(
            $this->hostedSession($customer['id'], $tokens, $clientId)->encode(),
            CarbonImmutable::now()->addDays(self::SESSION_DAYS)->startOfSecond(),
            $customer['created_at']?->isAfter(now()->subMinutes(self::NEW_ACCOUNT_MINUTES)) ?? false,
        );
    }

    /**
     * @param  array{access_token: string, refresh_token: ?string, id_token: ?string, expires_in: int}  $tokens
     */
    private function hostedSession(string $customerId, array $tokens, string $clientId): AccountSession
    {
        return AccountSession::hosted(
            $customerId,
            $tokens['access_token'],
            $tokens['refresh_token'],
            $tokens['id_token'],
            $clientId,
            CarbonImmutable::now()->addSeconds($tokens['expires_in'])->startOfSecond(),
        );
    }

    /**
     * The cart's buyerIdentity: the shopper's country and, when signed in, who they are (their
     * Shopify token, or their email for a linked session, which has none).
     */
    private function buyerIdentity(?string $customerToken): array
    {
        $session = $customerToken === null ? null : AccountSession::decode($customerToken);
        $token = $session?->cartToken();

        return array_filter([
            'countryCode' => $this->context->country,
            'customerAccessToken' => $token,
            'email' => $token === null ? $session?->email : null,
        ]);
    }

    /**
     * Blank optional fields are sent as empty strings so a replace clears them.
     */
    private function mailingAddress(AddressInput $address): array
    {
        return [
            'firstName' => $address->firstName,
            'lastName' => $address->lastName,
            'address1' => $address->address1,
            'address2' => $address->address2 ?? '',
            'city' => $address->city,
            'company' => $address->province ?? '',
            'province' => $address->provinceCode ?? '',
            'country' => $address->countryCode,
            'zip' => $address->zip ?? '',
            'phone' => $address->phone ?? '',
        ];
    }

    private function access(mixed $token): ?CustomerAccess
    {
        if (! is_array($token) || empty($token['accessToken'])) {
            return null;
        }

        return new CustomerAccess(
            $token['accessToken'],
            empty($token['expiresAt']) ? null : CarbonImmutable::parse($token['expiresAt'])->utc(),
        );
    }

    /**
     * @throws InvalidCustomerTokenException
     * @throws InvalidInputException
     */
    private function throwCustomerErrors(array $errors, string $defaultField): void
    {
        $errors = array_values(array_filter($errors, 'is_array'));

        if ($errors === []) {
            return;
        }

        if (collect($errors)->contains(fn (array $error) => in_array($error['code'] ?? null, self::TOKEN_ERROR_CODES, true))) {
            throw new InvalidCustomerTokenException('The store no longer accepts this session.');
        }

        $fields = [];

        foreach ($errors as $error) {
            $path = (array) ($error['field'] ?? []);
            $field = self::INPUT_FIELDS[(string) end($path)] ?? $defaultField;
            $fields[$field][] = match ($error['code'] ?? null) {
                'TAKEN' => 'taken',
                'BLANK' => 'blank',
                'TOO_LONG' => 'too_long',
                'TOO_SHORT' => 'too_short',
                default => 'invalid',
            };
        }

        throw new InvalidInputException(array_map(fn (array $codes) => array_values(array_unique($codes)), $fields));
    }

    /**
     * Customer calls carry the shopper's token as a variable and no language context.
     */
    private function customerCall(string $query, array $variables): array
    {
        return $this->storefront->query($this->tenant, $query, $variables);
    }

    private function productFragment(): string
    {
        return StorefrontQueries::productFragment($this->metafields, $this->variantMetafields);
    }

    private function storefront(string $query, array $variables = []): array
    {
        $context = array_filter([
            'language' => $this->context->language ? strtoupper($this->context->language) : null,
            'country' => $this->context->country,
        ]);

        return $this->storefront->query(
            $this->tenant,
            StorefrontQueries::withContext($query, array_keys($context)),
            $variables + $context,
        );
    }

    /**
     * Admin calls throw RuntimeException whose messages can hold internal details
     * (tenant ids, raw GraphQL errors); log them and surface a generic CommerceException.
     */
    private function admin(callable $call): mixed
    {
        try {
            return $call();
        } catch (CommerceException $exception) {
            throw $exception;
        } catch (ShopifyAuthException $exception) {
            Log::warning('ShopifyProvider: Admin API refused the connection', ['tenant_id' => $this->tenant->id]);

            throw new UnauthorizedException('The store connection is no longer valid.', 0, $exception);
        } catch (RuntimeException $exception) {
            Log::warning('ShopifyProvider: Admin API call failed', [
                'tenant_id' => $this->tenant->id,
                'error' => $exception->getMessage(),
            ]);

            throw new CommerceException('The store could not complete the request.', 0, $exception);
        }
    }
}
