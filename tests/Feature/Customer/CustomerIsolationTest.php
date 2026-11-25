<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerToken;
use App\Models\WishlistItem;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Customer\CustomerSessions;
use App\Services\Customer\Wishlist;
use Illuminate\Support\Str;

/**
 * A token, and everything keyed by the shopper, belongs to the client that issued it.
 */
class CustomerIsolationTest extends CustomerApiTestCase
{
    public function test_a_token_from_one_client_is_invalid_at_another(): void
    {
        [$token] = $this->signIn($this->tenant);

        $this->customerApi('GET', 'profile', token: $token)->assertOk();
        $this->assertError($this->customerApi('GET', 'profile', token: $token, tenant: $this->otherTenant), 401, 'token_invalid');
        $this->assertError($this->customerApi('GET', 'wishlist', token: $token, tenant: $this->otherTenant), 401, 'token_invalid');
        $this->assertError($this->customerApi('POST', 'token/renew', token: $token, tenant: $this->otherTenant), 401, 'token_invalid');

        // Not revoked by the attempt: it still works where it was issued.
        $this->assertNull(CustomerToken::sole()->revoked_at);
        $this->customerApi('GET', 'profile', token: $token)->assertOk();
    }

    public function test_logout_at_another_client_does_not_revoke_the_token(): void
    {
        [$token] = $this->signIn($this->tenant);

        $this->customerApi('POST', 'logout', token: $token, tenant: $this->otherTenant)->assertOk();

        $this->customerApi('GET', 'profile', token: $token)->assertOk();
    }

    public function test_cart_and_checkout_reject_another_clients_token(): void
    {
        [$token] = $this->signIn($this->tenant);
        $headers = ['X-App-Key' => $this->otherTenant->app_key, 'X-Device-ID' => 'device-12345', 'X-Customer-Token' => $token];

        $this->assertError($this->getJson('/api/v1/cart', $headers), 401, 'token_invalid');
        $this->assertError($this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers), 401, 'token_invalid');

        $cart = $this->otherStore->createCart([new CartLineInput('fake-product-1-v1')]);
        $this->assertError($this->postJson('/api/v1/checkout/session', [
            'cart_id' => $cart->id,
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'shipping_address' => $this->address(),
            'amount' => '149.00',
            'currency' => 'AED',
        ], $headers + ['Idempotency-Key' => (string) Str::uuid()]), 401, 'token_invalid');

        // Without a token the same shopper is a guest.
        unset($headers['X-Customer-Token']);
        $this->getJson('/api/v1/cart', $headers)->assertOk();
    }

    public function test_the_same_customer_id_at_two_clients_has_two_wishlists(): void
    {
        // Two stores can hand out the same native customer id.
        $customerId = 'gid://shopify/Customer/1';
        $tokens = [];
        foreach ([$this->tenant, $this->otherTenant] as $tenant) {
            $store = $tenant->is($this->tenant) ? $this->store : $this->otherStore;
            $store->accounts[$customerId] = ['email' => 'sara@example.com', 'password' => 'x', 'first_name' => null, 'last_name' => null, 'phone' => null, 'accepts_marketing' => false, 'default_address_id' => null, 'addresses' => []];
            [$tokens[$tenant->id]] = app(CustomerSessions::class)->issue($tenant, $customerId, new CustomerAccess($store->sessionFor($customerId)));
        }

        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $tokens[$this->tenant->id])->assertOk();
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p2']], $tokens[$this->otherTenant->id], $this->otherTenant)->assertOk();

        $this->customerApi('GET', 'wishlist', token: $tokens[$this->tenant->id])->assertJsonPath('product_ids', ['p1']);
        $this->customerApi('GET', 'wishlist', token: $tokens[$this->otherTenant->id], tenant: $this->otherTenant)->assertJsonPath('product_ids', ['p2']);

        $this->customerApi('POST', 'delete', ['current_password' => 'x'], $tokens[$this->tenant->id])->assertOk();

        $this->assertSame([], app(Wishlist::class)->productIds($this->tenant, $customerId));
        $this->assertSame(['p2'], app(Wishlist::class)->productIds($this->otherTenant, $customerId));
        $this->assertSame(1, WishlistItem::count());
        $this->customerApi('GET', 'profile', token: $tokens[$this->otherTenant->id], tenant: $this->otherTenant)->assertOk();
    }

    public function test_a_password_change_revokes_sessions_at_that_client_only(): void
    {
        $customerId = 'gid://shopify/Customer/1';
        $tokens = [];
        foreach ([$this->tenant, $this->otherTenant] as $tenant) {
            $store = $tenant->is($this->tenant) ? $this->store : $this->otherStore;
            $store->accounts[$customerId] = ['email' => 'sara@example.com', 'password' => 'old-password', 'first_name' => null, 'last_name' => null, 'phone' => null, 'accepts_marketing' => false, 'default_address_id' => null, 'addresses' => []];
            [$tokens[$tenant->id]] = app(CustomerSessions::class)->issue($tenant, $customerId, new CustomerAccess($store->sessionFor($customerId)));
        }

        $this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'old-password'], $tokens[$this->tenant->id])->assertOk();

        $this->customerApi('GET', 'profile', token: $tokens[$this->otherTenant->id], tenant: $this->otherTenant)->assertOk();
    }
}
