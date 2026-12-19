<?php

namespace Tests\Feature\Push;

use App\Models\Cart;
use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\Tenant;
use App\Models\User;
use Tests\Feature\Customer\CustomerApiTestCase;

/**
 * Card 3.10: a device registered with a valid X-Customer-Token is linked to that shopper,
 * and ending the session (sign out, password change, account deletion, expiry) unlinks it.
 * Card 3.15: registering without a valid token leaves the link alone.
 */
class CustomerDeviceLinkTest extends CustomerApiTestCase
{
    private function register(string $pushToken = 'player-1', ?string $token = null, ?Tenant $tenant = null)
    {
        $headers = ['X-App-Key' => ($tenant ?? $this->tenant)->app_key] + ($token === null ? [] : ['X-Customer-Token' => $token]);

        return $this->postJson('/api/v1/device-tokens/register', ['push_token' => $pushToken, 'platform' => 'ios'], $headers);
    }

    private function device(string $pushToken = 'player-1'): DeviceToken
    {
        return DeviceToken::where('push_token', $pushToken)->firstOrFail();
    }

    private function signedInDevices(?Tenant $tenant = null): array
    {
        return DeviceToken::where('tenant_id', ($tenant ?? $this->tenant)->id)->signedIn()->orderBy('push_token')->pluck('push_token')->all();
    }

    public function test_user_id_is_ignored_so_it_cannot_probe_portal_users(): void
    {
        $portalUser = User::create(['name' => 'Owner', 'email' => 'owner@client.test', 'password' => 'secret']);
        $headers = ['X-App-Key' => $this->tenant->app_key];

        $existing = $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'player-1', 'user_id' => $portalUser->id], $headers)->assertCreated();
        $missing = $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'player-2', 'user_id' => 999999], $headers)->assertCreated();
        $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'player-3', 'user_id' => 'not-a-number'], $headers)->assertCreated();

        $this->assertSame(array_keys($existing->json('data')), array_keys($missing->json('data')));
        $this->assertSame(0, DeviceToken::whereNotNull('user_id')->count());
    }

    public function test_re_registering_clears_a_stored_portal_user_id(): void
    {
        $portalUser = User::create(['name' => 'Owner', 'email' => 'owner@client.test', 'password' => 'secret']);
        DeviceToken::create(['tenant_id' => $this->tenant->id, 'push_token' => 'player-1', 'user_id' => $portalUser->id]);

        $this->register()->assertCreated();

        $this->assertNull($this->device()->user_id);
    }

    public function test_a_valid_customer_token_links_the_device(): void
    {
        [$token, $customerId] = $this->signIn();

        $this->register(token: $token)->assertCreated()->assertJsonPath('data.customer_linked', true);

        $device = $this->device();
        $this->assertSame($customerId, $device->customer_id);
        $this->assertSame(CustomerToken::where('customer_id', $customerId)->value('id'), $device->customer_token_id);
        $this->assertSame(['player-1'], $this->signedInDevices());
    }

    public function test_registering_without_a_token_keeps_the_link(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register(token: $token)->assertCreated();

        // Card 3.15: anyone holding the push token can send this, so it can't unlink.
        $this->register()->assertCreated()->assertJsonPath('data.customer_linked', false);

        $this->assertSame($customerId, $this->device()->customer_id);
        $this->assertSame(['player-1'], $this->signedInDevices());
        $this->assertSame(1, DeviceToken::count());
    }

    public function test_an_invalid_token_never_fails_registration_and_keeps_the_link(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register(token: $token)->assertCreated();

        $this->register(token: 'not-a-real-token-but-long-enough-0123456789')->assertCreated()->assertJsonPath('data.customer_linked', false);
        $this->assertSame($customerId, $this->device()->customer_id);

        $this->register(token: 'x')->assertCreated()->assertJsonPath('data.customer_linked', false);
        $this->assertSame(['player-1'], $this->signedInDevices());
    }

    public function test_a_revoked_or_expired_token_registers_unlinked(): void
    {
        [$token, $customerId] = $this->signIn();
        CustomerToken::where('customer_id', $customerId)->update(['expires_at' => now()->subMinute()]);

        $this->register(token: $token)->assertCreated()->assertJsonPath('data.customer_linked', false);
    }

    public function test_another_clients_token_does_not_link(): void
    {
        [$foreign] = $this->signIn($this->otherTenant);

        $this->register(token: $foreign)->assertCreated()->assertJsonPath('data.customer_linked', false);

        $this->assertNull($this->device()->customer_id);
        $this->assertSame([], $this->signedInDevices($this->otherTenant));
    }

    public function test_logout_unlinks_the_devices_of_that_session_only(): void
    {
        [$phone] = $this->signIn(password: 'secret-pass');
        $tablet = $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass'])->json('token');
        $this->register('phone', $phone);
        $this->register('tablet', $tablet);

        $this->customerApi('POST', 'logout', token: $phone)->assertOk();

        $this->assertNull($this->device('phone')->customer_id);
        $this->assertNotNull($this->device('tablet')->customer_id);
        $this->assertSame(['tablet'], $this->signedInDevices());
    }

    public function test_renewing_the_token_keeps_the_device_linked(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register(token: $token);

        $newToken = $this->customerApi('POST', 'token/renew', token: $token)->assertOk()->json('token');

        $this->assertSame($customerId, $this->device()->customer_id);
        $this->assertSame(['player-1'], $this->signedInDevices());
        $this->assertSame(CustomerToken::where('customer_id', $customerId)->active()->value('id'), $this->device()->customer_token_id);
        $this->assertNotSame($token, $newToken);
    }

    public function test_a_password_change_unlinks_every_device_of_the_shopper(): void
    {
        [$phone, $customerId] = $this->signIn(password: 'old-password');
        $tablet = $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'old-password'])->json('token');
        $this->register('phone', $phone);
        $this->register('tablet', $tablet);

        $newToken = $this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'old-password'], $phone)->assertOk()->json('token');

        $this->assertSame(0, DeviceToken::where('customer_id', $customerId)->count());
        $this->assertSame([], $this->signedInDevices());

        $this->register('phone', $newToken)->assertJsonPath('data.customer_linked', true);
        $this->assertSame(['phone'], $this->signedInDevices());
    }

    public function test_account_deletion_unlinks_devices_and_forgets_the_shopper(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->customerApi('GET', 'profile', token: $token)->assertOk();
        $this->register(token: $token);
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], [
            'X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-12345', 'X-Customer-Token' => $token,
        ])->assertOk();
        $this->assertSame($customerId, Cart::sole()->customer_id);
        $this->assertSame(1, KnownCustomer::count());

        $this->customerApi('POST', 'delete', ['current_password' => 'secret-pass'], $token)->assertOk();

        $this->assertNull($this->device()->customer_id);
        $this->assertSame(0, KnownCustomer::count());
        // Card 8.12: the shopper's carts go with the account.
        $this->assertSame(0, Cart::count());
    }

    public function test_an_expired_session_stops_counting_as_signed_in(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register(token: $token);

        CustomerToken::where('customer_id', $customerId)->update(['expires_at' => now()->subMinute()]);

        $this->assertSame([], $this->signedInDevices());
    }

    public function test_sign_in_and_profile_remember_the_shopper_for_the_portal(): void
    {
        $this->store->seedCustomer('sara.ali@example.com', 'secret-pass', ['first_name' => 'Sara', 'last_name' => 'Ali']);

        $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'secret-pass'])->assertOk();

        $known = KnownCustomer::sole();
        $this->assertSame($this->tenant->id, $known->tenant_id);
        $this->assertSame('sara.ali@example.com', $known->email);
        $this->assertSame('Sara Ali <sara.ali@example.com>', $known->label());
    }

    public function test_a_signed_in_cart_records_the_shopper(): void
    {
        [$token, $customerId] = $this->signIn();
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-12345'];

        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers)->assertOk();
        $this->assertNull(Cart::sole()->customer_id);

        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers + ['X-Customer-Token' => $token])->assertOk();
        $this->assertSame($customerId, Cart::sole()->customer_id);

        // A shared device (card 8.12): the next guest or shopper never carries on this shopper's cart.
        $first = Cart::sole()->shopify_cart_id;
        $this->getJson('/api/v1/cart', $headers)->assertOk()->assertJsonPath('data', null);
        $this->assertSame(0, Cart::count());

        [$otherToken, $otherId] = $this->signIn(email: 'omar@example.com');
        $this->postJson('/api/v1/cart/add', ['product_id' => 'fake-product-1', 'variant_id' => 'fake-product-1-v1'], $headers + ['X-Customer-Token' => $otherToken])->assertOk();
        $this->assertSame($otherId, Cart::sole()->customer_id);
        $this->assertNotSame($first, Cart::sole()->shopify_cart_id);
    }
}
