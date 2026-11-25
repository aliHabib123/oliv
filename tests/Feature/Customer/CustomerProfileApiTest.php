<?php

namespace Tests\Feature\Customer;

use App\Models\CustomerToken;
use App\Services\Commerce\Data\AddressInput;

class CustomerProfileApiTest extends CustomerApiTestCase
{
    public function test_profile_includes_the_default_address(): void
    {
        [$token, $customerId] = $this->signIn();
        $session = array_search($customerId, $this->store->sessions, true);
        $addressId = $this->store->createCustomerAddress($session, new AddressInput('Sara', 'Ali', 'Al Wasl Road', 'Dubai', 'AE', province: 'Jumeirah 1', provinceCode: 'DU'), true);

        $this->assertContract($this->customerApi('GET', 'profile', token: $token)->assertOk(), 'profile')
            ->assertJsonPath('customer.id', $customerId)
            ->assertJsonPath('customer.default_address.id', $addressId)
            ->assertJsonPath('customer.default_address.is_default', true)
            ->assertJsonPath('customer.default_address.province', 'Jumeirah 1')
            ->assertJsonMissingPath('token');
    }

    public function test_partial_update_changes_only_the_fields_sent(): void
    {
        [$token] = $this->signIn();

        $this->assertContract($this->customerApi('POST', 'profile/update', ['first_name' => 'سارة', 'phone' => '+971501234567', 'accepts_marketing' => true], $token)->assertOk(), 'profile')
            ->assertJsonPath('customer.first_name', 'سارة')
            ->assertJsonPath('customer.last_name', 'Ali')
            ->assertJsonPath('customer.phone', '+971501234567')
            ->assertJsonPath('customer.accepts_marketing', true)
            ->assertJsonMissingPath('token');

        $this->assertContract($this->customerApi('POST', 'profile/update', ['phone' => null], $token)->assertOk(), 'profile')
            ->assertJsonPath('customer.phone', null)
            ->assertJsonPath('customer.first_name', 'سارة');
    }

    public function test_changing_the_email_keeps_the_session(): void
    {
        [$token] = $this->signIn();

        $this->customerApi('POST', 'profile/update', ['email' => 'Sara@New.example'], $token)->assertOk()->assertJsonPath('customer.email', 'sara@new.example');
        $this->customerApi('GET', 'profile', token: $token)->assertOk();
    }

    public function test_an_email_in_use_is_a_field_error(): void
    {
        $this->store->seedCustomer('taken@example.com');
        [$token] = $this->signIn();

        $this->assertError($this->customerApi('POST', 'profile/update', ['email' => 'taken@example.com'], $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['email']]);
    }

    public function test_password_change_needs_the_current_password(): void
    {
        [$token] = $this->signIn(password: 'old-password');

        $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password'], $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['current_password']]);

        $this->assertError($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'wrong'], $token), 422, 'validation_failed')
            ->assertJsonPath('errors.current_password.0', 'The current password is incorrect.');

        $this->customerApi('GET', 'profile', token: $token)->assertOk();
    }

    public function test_password_change_revokes_every_session_and_returns_a_new_token(): void
    {
        [$token, $customerId] = $this->signIn(password: 'old-password');
        $other = $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'old-password'])->json('token');

        $response = $this->assertContract($this->customerApi('POST', 'profile/update', ['password' => 'new-password', 'current_password' => 'old-password'], $token)->assertOk(), 'profile');

        $newToken = $response->json('token');
        $this->assertNotNull($response->json('expires_at'));
        $this->assertError($this->customerApi('GET', 'profile', token: $token), 401, 'token_invalid');
        $this->assertError($this->customerApi('GET', 'profile', token: $other), 401, 'token_invalid');
        $this->customerApi('GET', 'profile', token: $newToken)->assertOk();
        $this->assertSame(1, CustomerToken::where('customer_id', $customerId)->active()->count());

        $this->customerApi('POST', 'login', ['email' => 'sara.ali@example.com', 'password' => 'new-password'])->assertOk();
    }

    public function test_an_empty_update_is_a_validation_error(): void
    {
        [$token] = $this->signIn();

        $this->assertError($this->customerApi('POST', 'profile/update', [], $token), 422, 'validation_failed');
        $this->assertError($this->customerApi('POST', 'profile/update', ['phone' => '050 123 4567'], $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['phone']]);
    }
}
