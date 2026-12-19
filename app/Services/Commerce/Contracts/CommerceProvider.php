<?php

namespace App\Services\Commerce\Contracts;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CartLineUpdate;
use App\Services\Commerce\Data\Category;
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
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Data\StoreMarkets;
use App\Services\Commerce\Data\StoreSettings;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Commerce\Data\VerifiedEmail;
use App\Services\Commerce\Exceptions\AccountExistsException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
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
 * `$customerToken` is the platform's own session token for a signed-in shopper (from
 * logIn() or logInWithHostedCode()), never the token YottoCode gives the app. Every customer
 * method accepts any session the provider issued, whichever way the shopper signed in. Cart calls may ignore it; customer
 * account calls need it and throw InvalidCustomerTokenException once the platform no
 * longer accepts it.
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
     * Currency, country, payment brands and catalog languages. Languages follow the
     * context country where the platform has per-country languages.
     */
    public function storeSettings(): StoreSettings;

    /**
     * For the client's onboarding, never for shoppers.
     */
    public function storeBranding(): StoreBranding;

    /**
     * Card 8.12: whether the store has its own sign-in page for shoppers, for the client's
     * portal and the nightly check, never for shoppers. Never cached.
     */
    public function storeSignIn(): StoreSignIn;

    /**
     * Card 9.1: the countries the store sells to (its markets), each with its currency, and the
     * store's default country. Country names are in the context language. For the client's portal
     * and the nightly check, never for shoppers. Never cached.
     */
    public function storeMarkets(): StoreMarkets;

    /**
     * Every collection in the store by title, including ones shoppers can't see yet,
     * for the client's setup screens. Never cached.
     *
     * @return list<Collection>
     */
    public function allCollections(int $limit = 100): array;

    /**
     * Make these collections, in this order, the store's top-level categories
     * (what categories() returns).
     *
     * @param  list<Collection>  $collections
     */
    public function replaceCategories(array $collections): void;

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
     * Card 8.12: put the signed-in shopper on a cart created before they signed in, so the
     * store's checkout opens signed in. Null `$customerToken` is a no-op.
     *
     * @throws NotFoundException when the cart doesn't exist
     */
    public function identifyCartBuyer(string $cartId, ?string $customerToken): Cart;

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

    /**
     * Create a shopper account. Sign in with logIn() afterwards.
     *
     * @throws InvalidInputException e.g. `email: [taken]`
     */
    public function signUp(CustomerSignup $signup): void;

    /**
     * Null for a wrong email or password.
     */
    public function logIn(string $email, string $password): ?CustomerAccess;

    /**
     * Card 8.12 path 1: the store's own sign-in page, or null when the store has none (its
     * shoppers sign in with email and password, logIn()).
     */
    public function hostedSignIn(): ?HostedSignIn;

    /**
     * Card 8.12 path 1: swap the code from the store's sign-in page for the shopper's session.
     * Null when the store refuses the code (wrong, used, expired, or another verifier or nonce).
     */
    public function logInWithHostedCode(HostedSignInCode $code): ?CustomerAccess;

    /**
     * Card 8.12 path 2: sign in a shopper whose email Google or Apple verified, on a store without
     * its own sign-in page. The store's customer with that email (case-insensitive) is used, or one
     * is created with the names given. The session needs no password and works with every customer
     * method; it can't change the email or password. A customer with a password is never used
     * (someone may have signed it up with the shopper's email first).
     *
     * @throws AccountExistsException when only a password sign-in may use that account
     * @throws InvalidInputException when the store refuses to create the customer
     */
    public function logInWithVerifiedEmail(VerifiedEmail $identity): CustomerAccess;

    /**
     * Extend the session. Null when the platform no longer accepts the token.
     */
    public function renewCustomerAccess(string $customerToken): ?CustomerAccess;

    /**
     * Card 8.12: the session with fresh platform credentials when the ones it holds have expired
     * (e.g. the store's short-lived access token), or null when nothing needed refreshing. The
     * caller keeps the returned token instead of the old one. Cheap when nothing is due.
     *
     * @throws InvalidCustomerTokenException when the platform no longer accepts the session
     */
    public function refreshedCustomerToken(string $customerToken): ?string;

    /**
     * Card 8.12: whether refreshedCustomerToken() has something to do, without calling the platform.
     */
    public function customerTokenRefreshDue(string $customerToken): bool;

    /**
     * End the platform session; an already invalid token is not an error.
     */
    public function logOut(string $customerToken): void;

    /**
     * Ask the store to email a password reset link. Unknown emails are not an error.
     */
    public function requestPasswordReset(string $email): void;

    /**
     * Null when the platform no longer accepts the token.
     */
    public function customer(string $customerToken): ?Customer;

    /**
     * The store's customer accounts whose email or name matches `$term`, for the client's
     * portal (picking a shopper to push to), never for shoppers. Not only shoppers who used
     * the app. Items carry at least id and email; defaultAddress may be null. An empty term
     * returns no one. Never cached.
     *
     * @return list<Customer>
     */
    public function searchCustomers(string $term, int $limit = 20): array;

    /**
     * @throws InvalidInputException
     * @throws InvalidCustomerTokenException
     */
    public function updateCustomer(string $customerToken, CustomerUpdate $update): CustomerUpdateResult;

    /**
     * Default first, then newest first.
     *
     * @return list<CustomerAddress>
     *
     * @throws InvalidCustomerTokenException
     */
    public function customerAddresses(string $customerToken): array;

    /**
     * Returns the new address id. The first address always becomes the default.
     *
     * @throws InvalidInputException
     * @throws InvalidCustomerTokenException
     */
    public function createCustomerAddress(string $customerToken, AddressInput $address, bool $makeDefault = false): string;

    /**
     * Replace an address. Returns its id, which can differ from `$addressId`.
     *
     * @throws NotFoundException when the address isn't the shopper's
     * @throws InvalidInputException
     * @throws InvalidCustomerTokenException
     */
    public function updateCustomerAddress(string $customerToken, string $addressId, AddressInput $address, bool $makeDefault = false): string;

    /**
     * Deleting the default makes the newest remaining address the default.
     *
     * @throws NotFoundException when the address isn't the shopper's
     * @throws InvalidCustomerTokenException
     */
    public function deleteCustomerAddress(string $customerToken, string $addressId): void;

    /**
     * @throws NotFoundException when the address isn't the shopper's
     * @throws InvalidCustomerTokenException
     */
    public function setDefaultCustomerAddress(string $customerToken, string $addressId): void;

    /**
     * The shopper's orders, newest first. Items carry at least id, number, createdAt,
     * cancelledAt, statuses, total, subtotal and lines (title and quantity).
     *
     * @return Page<Order>
     *
     * @throws InvalidCustomerTokenException
     */
    public function customerOrders(string $customerToken, int $first = 20, ?string $after = null): Page;

    /**
     * One of the shopper's orders; null when it doesn't exist or isn't theirs.
     *
     * @throws InvalidCustomerTokenException
     */
    public function customerOrder(string $customerToken, string $orderId): ?Order;

    /**
     * Ask the store to erase the shopper's personal data (account deletion). The store
     * may carry it out later, as its privacy rules allow.
     *
     * @throws InvalidCustomerTokenException
     */
    public function requestCustomerErasure(string $customerToken): void;

    /**
     * Subscribe the store to the events YottoCode handles (orders, checkouts), delivered to
     * this server. Called when the client connects the store and again on reconnect, so it
     * is idempotent: a subscription that already exists is kept, one pointing elsewhere is
     * moved here, and none is duplicated. Platforms that push no events do nothing.
     *
     * @return list<string> the platform's event names now subscribed
     */
    public function registerWebhooks(): array;

    /**
     * Card 6.6: remove the subscriptions registerWebhooks() made, when the client resets their
     * store. Only YottoCode's own subscriptions go; anything else on the store is untouched.
     * Platforms that push no events do nothing.
     *
     * @return list<string> the platform's event names unsubscribed
     */
    public function deregisterWebhooks(): array;

    /**
     * Card 6.6: the client (Tenant) columns that hold this platform's store connection: its
     * address, tokens and when it was connected. A store reset empties them.
     *
     * @return list<string>
     */
    public function connectionColumns(): array;
}
