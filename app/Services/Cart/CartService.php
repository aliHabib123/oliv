<?php

namespace App\Services\Cart;

use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Middleware\ResolveCustomerToken;
use App\Models\Cart;
use App\Models\CartEvent;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Cart as StoreCart;
use App\Services\Commerce\Data\CartLine;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CartLineUpdate;
use App\Services\Commerce\Exceptions\NotFoundException;
use Illuminate\Http\Request;

/**
 * A shopper's cart, kept in the client's store through CommerceProvider. The local
 * Cart row links a device/customer to the store cart id and logs activity.
 */
class CartService
{
    public function __construct(
        private CommerceManager $commerce
    ) {}

    public function addToCart(
        Tenant $tenant,
        array $customerInfo,
        string $productId,
        string $variantId,
        int $quantity = 1,
        ?array $attributes = null
    ): StoreCart {
        $provider = $this->provider($tenant, $customerInfo);
        $token = $customerInfo['shopify_token'] ?? null;
        $lines = [new CartLineInput($variantId, $quantity)];
        $cart = $this->deviceCart($tenant, $customerInfo);

        try {
            $this->identifyBuyer($provider, $cart, $customerInfo);
            $storeCart = $cart ? $provider->addCartLines($cart->shopify_cart_id, $lines, $token) : null;
        } catch (NotFoundException) {
            // The store cart expired; start a new one.
            $storeCart = null;
        }

        $storeCart ??= $provider->createCart($lines, $token);

        $this->saveCart($tenant, $customerInfo, $storeCart, $cart);
        $this->logEvent($tenant, $customerInfo, 'add_to_cart', $productId, $variantId, $quantity, $attributes);

        return $storeCart;
    }

    public function removeFromCart(Tenant $tenant, array $customerInfo, string $lineId): StoreCart
    {
        [$cart, $provider] = $this->requireCart($tenant, $customerInfo);

        $storeCart = $this->call(fn () => $provider->removeCartLines($cart->shopify_cart_id, [$lineId], $customerInfo['shopify_token'] ?? null));

        $this->saveCart($tenant, $customerInfo, $storeCart, $cart);
        $this->logEvent($tenant, $customerInfo, 'remove_from_cart', $lineId, null, 0);

        return $storeCart;
    }

    public function updateCartLine(Tenant $tenant, array $customerInfo, string $lineId, int $quantity): StoreCart
    {
        [$cart, $provider] = $this->requireCart($tenant, $customerInfo);

        $storeCart = $this->call(fn () => $provider->updateCartLines($cart->shopify_cart_id, [new CartLineUpdate($lineId, $quantity)], $customerInfo['shopify_token'] ?? null));

        $this->saveCart($tenant, $customerInfo, $storeCart, $cart);
        $this->logEvent($tenant, $customerInfo, 'update_quantity', $lineId, null, $quantity);

        return $storeCart;
    }

    public function getCart(Tenant $tenant, array $customerInfo): ?StoreCart
    {
        $cart = $this->deviceCart($tenant, $customerInfo);

        if (! $cart) {
            return null;
        }

        $provider = $this->provider($tenant, $customerInfo);

        try {
            $this->identifyBuyer($provider, $cart, $customerInfo);
            $storeCart = $provider->cart($cart->shopify_cart_id, $customerInfo['shopify_token'] ?? null);
        } catch (NotFoundException) {
            $storeCart = null;
        }

        if (! $storeCart) {
            $cart->delete();

            return null;
        }

        $this->saveCart($tenant, $customerInfo, $storeCart, $cart);

        return $storeCart;
    }

    /**
     * Empty the shopper's cart, e.g. after checkout. Returns null when there is no cart.
     */
    public function clearCart(Tenant $tenant, array $customerInfo): ?StoreCart
    {
        $cart = $this->deviceCart($tenant, $customerInfo);

        if (! $cart) {
            return null;
        }

        $storeCart = $this->clearStoreCart($this->provider($tenant, $customerInfo), $cart->shopify_cart_id, $customerInfo['shopify_token'] ?? null);

        if (! $storeCart) {
            $cart->delete();

            return null;
        }

        $this->saveCart($tenant, $customerInfo, $storeCart, $cart);

        return $storeCart;
    }

    /**
     * Remove every line from a store cart. Returns null when the store cart doesn't exist.
     */
    public function clearStoreCart(CommerceProvider $provider, string $cartId, ?string $customerToken = null): ?StoreCart
    {
        $storeCart = $provider->cart($cartId, $customerToken);

        if (! $storeCart || $storeCart->lines === []) {
            return $storeCart;
        }

        return $provider->removeCartLines($cartId, array_map(fn (CartLine $line) => $line->id, $storeCart->lines), $customerToken);
    }

    /**
     * After a checkout through the app: the client's local copy of that cart is emptied too
     * (the store cart was cleared, or is gone), so it no longer reads as an abandoned cart.
     * $storeCart is what clearStoreCart() returned; null stores an empty cart.
     */
    public function markCheckedOut(Tenant $tenant, string $cartId, ?StoreCart $storeCart): void
    {
        Cart::where('tenant_id', $tenant->id)
            ->where('shopify_cart_id', $cartId)
            ->get()
            ->each(fn (Cart $cart) => $cart->update([
                'cart_data' => $storeCart?->toArray() ?? (new StoreCart($cartId))->toArray(),
                'last_activity_at' => now(),
            ]));
    }

    /**
     * Customer context from the request. A signed-in shopper's X-Customer-Token was resolved
     * by ResolveCustomerToken to our session record: `shopify_token` is the store platform's
     * session from it, `customer_id` its store customer id (both null for guests). `context`
     * is the shopper's language and country (see ResolveCommerceContext).
     */
    public function customerInfoFromRequest(Request $request): array
    {
        $session = $request->attributes->get(ResolveCustomerToken::ATTRIBUTE);

        return [
            'shopify_customer_id' => null,
            'customer_email' => null,
            'device_id' => $request->header('X-Device-ID'),
            'shopify_token' => $session?->platform_token,
            'customer_id' => $session?->customer_id,
            'context' => $request->attributes->get(ResolveCommerceContext::ATTRIBUTE),
        ];
    }

    private function provider(Tenant $tenant, array $customerInfo): CommerceProvider
    {
        return $this->commerce->forTenant($tenant, $customerInfo['context'] ?? null);
    }

    /**
     * @return array{Cart, CommerceProvider}
     */
    private function requireCart(Tenant $tenant, array $customerInfo): array
    {
        $cart = $this->deviceCart($tenant, $customerInfo);

        if (! $cart) {
            throw new \Exception('Cart not found');
        }

        $provider = $this->provider($tenant, $customerInfo);

        try {
            $this->identifyBuyer($provider, $cart, $customerInfo);
        } catch (NotFoundException) {
            throw new \Exception('Cart not found');
        }

        return [$cart, $provider];
    }

    /**
     * Card 8.12: the device's cart, if this shopper may use it. A cart a signed-in shopper used is
     * never carried on by a guest or another shopper (the store cart holds that shopper's identity
     * for checkout): its link is dropped and the next add starts a new store cart.
     */
    private function deviceCart(Tenant $tenant, array $customerInfo): ?Cart
    {
        $cart = $this->findCart($tenant, $customerInfo);

        if ($cart && $cart->customer_id !== null && $cart->customer_id !== ($customerInfo['customer_id'] ?? null)) {
            $cart->delete();

            return null;
        }

        return $cart;
    }

    /**
     * Card 8.12: the signed-in shopper's current store session goes on the cart: when a guest's cart
     * is adopted at sign-in, and whenever the session changed since it was last put there (e.g. the
     * store's token was refreshed on another request), so the store's checkout opens signed in.
     *
     * @throws NotFoundException when the store cart is gone
     */
    private function identifyBuyer(CommerceProvider $provider, ?Cart $cart, array $customerInfo): void
    {
        $token = $customerInfo['shopify_token'] ?? null;

        if ($cart && ($customerInfo['customer_id'] ?? null) !== null && $cart->buyer_session_hash !== self::sessionHash($token)) {
            $provider->identifyCartBuyer($cart->shopify_cart_id, $token);
        }
    }

    /** Fingerprint of the store session on the cart; the session itself is never stored there. */
    private static function sessionHash(?string $token): ?string
    {
        return $token === null ? null : hash('sha256', $token);
    }

    private function call(callable $callback): StoreCart
    {
        try {
            return $callback();
        } catch (NotFoundException) {
            throw new \Exception('Cart not found');
        }
    }

    private function saveCart(Tenant $tenant, array $customerInfo, StoreCart $storeCart, ?Cart $cart): Cart
    {
        // The shopper using the cart now (null for a guest), so a shared device's cart
        // isn't left tied to whoever signed in last.
        $attributes = [
            'shopify_cart_id' => $storeCart->id,
            'cart_data' => $storeCart->toArray(),
            'customer_id' => $customerInfo['customer_id'] ?? null,
            'buyer_session_hash' => self::sessionHash($customerInfo['shopify_token'] ?? null),
            'last_activity_at' => now(),
        ];

        if ($cart) {
            $cart->update($attributes);

            return $cart;
        }

        return Cart::create($attributes + [
            'tenant_id' => $tenant->id,
            'shopify_customer_id' => $customerInfo['shopify_customer_id'],
            'device_id' => $customerInfo['device_id'],
        ]);
    }

    private function logEvent(Tenant $tenant, array $customerInfo, string $type, string $productId, ?string $variantId, int $quantity, ?array $metadata = null): void
    {
        CartEvent::create([
            'tenant_id' => $tenant->id,
            'shopify_customer_id' => $customerInfo['shopify_customer_id'],
            'customer_email' => $customerInfo['customer_email'],
            'device_id' => $customerInfo['device_id'],
            'event_type' => $type,
            'product_id' => $productId,
            'variant_id' => $variantId,
            'quantity' => $quantity,
            'metadata' => $metadata,
        ]);
    }

    private function findCart(Tenant $tenant, array $customerInfo): ?Cart
    {
        // Never match carts without an owner (RequireDeviceId guards the routes too).
        if (empty($customerInfo['shopify_customer_id']) && blank($customerInfo['device_id'] ?? null)) {
            return null;
        }

        $query = Cart::where('tenant_id', $tenant->id);

        // Priority: shopify_customer_id > device_id
        if (! empty($customerInfo['shopify_customer_id'])) {
            $query->where('shopify_customer_id', $customerInfo['shopify_customer_id']);
        } else {
            $query->where('device_id', $customerInfo['device_id']);
        }

        return $query->latest('last_activity_at')->first();
    }
}
