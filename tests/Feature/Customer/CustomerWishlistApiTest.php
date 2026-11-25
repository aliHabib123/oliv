<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerToken;
use App\Models\WishlistItem;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Customer\CustomerSessions;
use App\Services\Customer\Wishlist;

class CustomerWishlistApiTest extends CustomerApiTestCase
{
    public function test_empty_wishlist(): void
    {
        [$token] = $this->signIn();

        $this->assertContract($this->customerApi('GET', 'wishlist', token: $token)->assertOk(), 'wishlist')
            ->assertExactJson(['ok' => true, 'product_ids' => []]);
    }

    public function test_add_puts_new_ids_first_in_the_order_sent_and_keeps_saved_ones_in_place(): void
    {
        [$token] = $this->signIn();

        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1', 'p2']], $token)->assertOk()->assertJsonPath('product_ids', ['p1', 'p2']);

        $this->assertContract($this->customerApi('POST', 'wishlist/add', ['product_ids' => ['gid://shopify/Product/3?x=1', 'p2', 'p4']], $token)->assertOk(), 'wishlist')
            ->assertJsonPath('product_ids', ['gid://shopify/Product/3?x=1', 'p4', 'p1', 'p2']);

        $this->customerApi('GET', 'wishlist', token: $token)->assertJsonPath('product_ids', ['gid://shopify/Product/3?x=1', 'p4', 'p1', 'p2']);
    }

    public function test_remove_ignores_ids_that_are_not_saved(): void
    {
        [$token] = $this->signIn();
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1', 'p2', 'p3']], $token);

        $this->assertContract($this->customerApi('POST', 'wishlist/remove', ['product_ids' => ['p2', 'p9']], $token)->assertOk(), 'wishlist')
            ->assertJsonPath('product_ids', ['p1', 'p3']);
    }

    public function test_requests_need_1_to_100_unique_ids(): void
    {
        [$token] = $this->signIn();

        $this->assertError($this->customerApi('POST', 'wishlist/add', ['product_ids' => []], $token), 422, 'validation_failed');
        $this->assertError($this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1', 'p1']], $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['product_ids.0']]);
        $this->assertError($this->customerApi('POST', 'wishlist/add', ['product_ids' => array_map(fn ($i) => "p{$i}", range(1, 101))], $token), 422, 'validation_failed');
    }

    public function test_more_than_500_ids_is_wishlist_full_and_saves_nothing(): void
    {
        [$token] = $this->signIn();

        foreach (array_chunk(array_map(fn ($i) => "p{$i}", range(1, Wishlist::MAX_ITEMS)), 100) as $chunk) {
            $this->customerApi('POST', 'wishlist/add', ['product_ids' => $chunk], $token)->assertOk();
        }

        $this->assertError($this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1', 'new-1']], $token), 422, 'wishlist_full');
        $this->assertSame(Wishlist::MAX_ITEMS, WishlistItem::count());

        // Ids already saved don't count again.
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $token)->assertOk();
        $this->assertContract($this->customerApi('GET', 'wishlist', token: $token), 'wishlist')->assertJsonCount(Wishlist::MAX_ITEMS, 'product_ids');
    }

    public function test_the_wishlist_survives_sign_out_and_follows_the_customer(): void
    {
        [$token] = $this->signIn(password: 'secret-pass');
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $token);
        $this->customerApi('POST', 'logout', token: $token);

        $newToken = $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass'])->json('token');

        $this->customerApi('GET', 'wishlist', token: $newToken)->assertJsonPath('product_ids', ['p1']);
    }

    public function test_delete_account_requests_erasure_clears_the_wishlist_and_signs_out_everywhere(): void
    {
        [$token, $customerId] = $this->signIn();
        $other = app(CustomerSessions::class)->issue($this->tenant, $customerId, new CustomerAccess($this->store->sessionFor($customerId)))[0];
        [$neighbourToken] = $this->signIn(email: 'layla@example.com');
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1', 'p2']], $token);
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $neighbourToken);

        $this->assertContract($this->customerApi('POST', 'delete', ['current_password' => 'secret-pass'], $token)->assertOk(), 'ack')
            ->assertJsonPath('message', 'We\'ve received your request. Your account and personal data will be deleted.');

        $this->assertSame([$customerId], $this->store->erasureRequests);
        $this->assertSame(0, WishlistItem::where('customer_id', $customerId)->count());
        $this->assertSame(0, CustomerToken::where('customer_id', $customerId)->active()->count());
        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');
        $this->assertError($this->customerApi('GET', 'profile', token: $other), 401, 'token_invalid');
        $this->customerApi('GET', 'wishlist', token: $neighbourToken)->assertOk()->assertJsonPath('product_ids', ['p1']);
    }

    public function test_delete_account_needs_the_current_password(): void
    {
        [$token, $customerId] = $this->signIn(password: 'secret-pass');
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $token);

        $this->assertError($this->customerApi('POST', 'delete', token: $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['current_password']]);
        $this->assertError($this->customerApi('POST', 'delete', ['current_password' => 'wrong'], $token, headers: ['Accept-Language' => 'ar']), 422, 'validation_failed')
            ->assertJsonPath('errors.current_password.0', 'كلمة المرور الحالية غير صحيحة.');

        $this->assertSame([], $this->store->erasureRequests);
        $this->customerApi('GET', 'wishlist', token: $token)->assertOk()->assertJsonPath('product_ids', ['p1']);
        $this->assertSame(1, CustomerToken::where('customer_id', $customerId)->active()->count());
    }

    public function test_delete_account_changes_nothing_when_the_store_is_down(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $token);
        $this->store->customersDown = true;

        $this->assertError($this->customerApi('POST', 'delete', ['current_password' => 'secret-pass'], $token), 503, 'store_unavailable');

        $this->store->customersDown = false;
        $this->customerApi('GET', 'wishlist', token: $token)->assertOk()->assertJsonPath('product_ids', ['p1']);
        $this->assertSame(1, CustomerToken::where('customer_id', $customerId)->active()->count());
    }
}
