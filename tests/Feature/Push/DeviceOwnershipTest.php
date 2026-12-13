<?php

namespace Tests\Feature\Push;

use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Feature\Customer\CustomerApiTestCase;

/**
 * Card 3.15: only the linked shopper (their sign-out, password change or account deletion)
 * or another shopper's valid sign-in changes which shopper a device belongs to; a request
 * with just the push token can't. Push tokens are unique per client.
 */
class DeviceOwnershipTest extends CustomerApiTestCase
{
    private function register(string $pushToken = 'player-1', ?string $token = null, ?Tenant $tenant = null)
    {
        $headers = ['X-App-Key' => ($tenant ?? $this->tenant)->app_key] + ($token === null ? [] : ['X-Customer-Token' => $token]);

        return $this->postJson('/api/v1/device-tokens/register', ['push_token' => $pushToken, 'platform' => 'ios', 'app_version' => '2.0.0'], $headers);
    }

    private function unregister(string $pushToken = 'player-1', ?string $token = null)
    {
        $headers = ['X-App-Key' => $this->tenant->app_key] + ($token === null ? [] : ['X-Customer-Token' => $token]);

        return $this->postJson('/api/v1/device-tokens/unregister', ['push_token' => $pushToken], $headers);
    }

    private function device(string $pushToken = 'player-1', ?Tenant $tenant = null): ?DeviceToken
    {
        return DeviceToken::where('tenant_id', ($tenant ?? $this->tenant)->id)->where('push_token', $pushToken)->first();
    }

    public function test_a_guest_registration_refreshes_the_device_but_keeps_its_shopper(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register(token: $token)->assertCreated()->assertJsonPath('data.customer_linked', true);
        $tokenId = $this->device()->customer_token_id;

        $this->postJson('/api/v1/device-tokens/register', ['push_token' => 'player-1', 'platform' => 'android', 'app_version' => '9.9.9'], ['X-App-Key' => $this->tenant->app_key])
            ->assertCreated()
            ->assertJsonPath('data.customer_linked', false);

        $device = $this->device();
        $this->assertSame([$customerId, $tokenId, 'android', '9.9.9'], [$device->customer_id, $device->customer_token_id, $device->platform, $device->app_version]);
    }

    public function test_a_new_device_without_a_token_is_a_guest(): void
    {
        $this->register()->assertCreated()->assertJsonPath('data.customer_linked', false);

        $this->assertNull($this->device()->customer_id);
    }

    public function test_another_shoppers_valid_sign_in_relinks_the_device(): void
    {
        [$sara] = $this->signIn();
        [$omar, $omarId] = $this->signIn(email: 'omar@example.com');
        $this->register(token: $sara);

        $this->register(token: $omar)->assertCreated()->assertJsonPath('data.customer_linked', true);

        $this->assertSame($omarId, $this->device()->customer_id);
    }

    public function test_the_apps_sign_out_still_unlinks(): void
    {
        // The app (UserManager / DeviceRegistrationManager on main) calls the server logout with
        // the session's token, then registers the device again without X-Customer-Token.
        [$token] = $this->signIn();
        $this->register(token: $token);

        $this->customerApi('POST', 'logout', token: $token)->assertOk();
        $this->register()->assertCreated()->assertJsonPath('data.customer_linked', false);

        $this->assertNull($this->device()->customer_id);
        $this->assertSame(0, DeviceToken::signedIn()->count());
    }

    public function test_a_linked_device_is_unregistered_only_with_its_shoppers_token(): void
    {
        [$sara] = $this->signIn();
        [$omar] = $this->signIn(email: 'omar@example.com');
        $this->register(token: $sara);

        $this->unregister()->assertForbidden()->assertJsonPath('success', false);
        $this->unregister(token: $omar)->assertForbidden();
        $this->unregister(token: 'not-a-real-token-but-long-enough-0123456789')->assertForbidden();
        $this->assertNotNull($this->device());

        $this->unregister(token: $sara)->assertOk()->assertJsonPath('success', true);
        $this->assertNull($this->device());
    }

    public function test_a_guest_device_or_one_whose_session_ended_can_be_unregistered(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register('guest');
        $this->register('stale', $token);
        CustomerToken::where('customer_id', $customerId)->update(['expires_at' => now()->subMinute()]);
        $this->assertSame($customerId, $this->device('stale')->customer_id);

        $this->unregister('guest')->assertOk();
        $this->unregister('stale')->assertOk();
        $this->unregister('unknown')->assertOk()->assertJsonPath('message', 'Device token not found');

        $this->assertSame(0, DeviceToken::count());
    }

    public function test_the_same_push_token_can_be_registered_by_two_clients(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->register(token: $token)->assertCreated();

        $this->register(tenant: $this->otherTenant)->assertCreated()->assertJsonPath('data.customer_linked', false);

        $this->assertSame(2, DeviceToken::where('push_token', 'player-1')->count());
        $this->assertSame($customerId, $this->device()->customer_id);
        $this->assertNull($this->device(tenant: $this->otherTenant)->customer_id);
    }

    public function test_a_push_token_is_still_unique_within_one_client(): void
    {
        DeviceToken::create(['tenant_id' => $this->tenant->id, 'push_token' => 'player-1']);

        $this->expectException(UniqueConstraintViolationException::class);
        DeviceToken::create(['tenant_id' => $this->tenant->id, 'push_token' => 'player-1']);
    }
}
