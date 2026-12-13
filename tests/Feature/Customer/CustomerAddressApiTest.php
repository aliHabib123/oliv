<?php

namespace Tests\Feature\Customer;

use App\Http\Controllers\Api\CustomerController;
use App\Services\Commerce\Data\AddressInput;

class CustomerAddressApiTest extends CustomerApiTestCase
{
    public function test_no_addresses(): void
    {
        [$token] = $this->signIn();

        $this->assertContract($this->customerApi('GET', 'addresses', token: $token)->assertOk(), 'addresses')
            ->assertExactJson(['ok' => true, 'data' => []]);
    }

    public function test_the_first_address_becomes_the_default_and_later_ones_go_after_it_newest_first(): void
    {
        [$token] = $this->signIn();

        $first = $this->assertContract($this->customerApi('POST', 'addresses/create', $this->address(), $token)->assertCreated(), 'addresses');
        $firstId = $first->json('address_id');
        $first->assertJsonPath('data.0.id', $firstId)->assertJsonPath('data.0.is_default', true)->assertJsonPath('data.0.province', 'Jumeirah 1')->assertJsonPath('data.0.zip', null);

        $second = $this->customerApi('POST', 'addresses/create', $this->address(['city' => 'Abu Dhabi', 'province_code' => 'AZ']), $token)->assertCreated();
        $third = $this->assertContract($this->customerApi('POST', 'addresses/create', $this->address(['city' => 'Sharjah', 'province_code' => 'SH']), $token)->assertCreated(), 'addresses');

        $this->assertSame([$firstId, $third->json('address_id'), $second->json('address_id')], array_column($third->json('data'), 'id'));
        $this->assertSame([true, false, false], array_column($third->json('data'), 'is_default'));
    }

    public function test_is_default_on_create_moves_the_default(): void
    {
        [$token] = $this->signIn();
        $this->customerApi('POST', 'addresses/create', $this->address(), $token);

        $response = $this->customerApi('POST', 'addresses/create', $this->address(['city' => 'Riyadh', 'country_code' => 'SA', 'province_code' => null, 'zip' => '12214', 'is_default' => true]), $token)->assertCreated();

        $response->assertJsonPath('data.0.id', $response->json('address_id'))->assertJsonPath('data.0.is_default', true)->assertJsonPath('data.1.is_default', false);
        $this->customerApi('GET', 'profile', token: $token)->assertJsonPath('customer.default_address.city', 'Riyadh');
    }

    public function test_update_replaces_the_address(): void
    {
        [$token] = $this->signIn();
        $id = $this->customerApi('POST', 'addresses/create', $this->address(), $token)->json('address_id');

        $response = $this->assertContract($this->customerApi('POST', 'addresses/update', ['id' => $id] + $this->address(['address1' => 'Villa 7', 'address2' => null, 'province' => null]), $token)->assertOk(), 'addresses');

        $response->assertJsonPath('address_id', $id)
            ->assertJsonPath('data.0.address1', 'Villa 7')
            ->assertJsonPath('data.0.address2', null)
            ->assertJsonPath('data.0.province', null)
            ->assertJsonPath('data.0.is_default', true);
    }

    public function test_deleting_the_default_makes_the_newest_remaining_address_the_default(): void
    {
        [$token] = $this->signIn();
        $default = $this->customerApi('POST', 'addresses/create', $this->address(), $token)->json('address_id');
        $older = $this->customerApi('POST', 'addresses/create', $this->address(['city' => 'Ajman']), $token)->json('address_id');
        $newest = $this->customerApi('POST', 'addresses/create', $this->address(['city' => 'Sharjah']), $token)->json('address_id');

        $response = $this->assertContract($this->customerApi('POST', 'addresses/delete', ['id' => $default], $token)->assertOk(), 'addresses');

        $response->assertJsonMissingPath('address_id');
        $this->assertSame([$newest, $older], array_column($response->json('data'), 'id'));
        $this->assertSame([true, false], array_column($response->json('data'), 'is_default'));

        $this->customerApi('POST', 'addresses/delete', ['id' => $newest], $token);
        $this->customerApi('POST', 'addresses/delete', ['id' => $older], $token)->assertOk()->assertJsonPath('data', []);
    }

    public function test_set_default(): void
    {
        [$token] = $this->signIn();
        $this->customerApi('POST', 'addresses/create', $this->address(), $token);
        $other = $this->customerApi('POST', 'addresses/create', $this->address(['city' => 'Ajman']), $token)->json('address_id');

        $this->assertContract($this->customerApi('POST', 'addresses/set-default', ['id' => $other], $token)->assertOk(), 'addresses')
            ->assertJsonPath('data.0.id', $other)
            ->assertJsonPath('data.0.is_default', true)
            ->assertJsonPath('data.1.is_default', false);
    }

    public function test_an_address_that_is_not_the_shoppers_is_not_found(): void
    {
        [$token] = $this->signIn();
        [$otherToken] = $this->signIn(email: 'layla@example.com');
        $theirs = $this->customerApi('POST', 'addresses/create', $this->address(), $otherToken)->json('address_id');

        $this->assertError($this->customerApi('POST', 'addresses/update', ['id' => $theirs] + $this->address(), $token), 404, 'not_found');
        $this->assertError($this->customerApi('POST', 'addresses/delete', ['id' => $theirs], $token), 404, 'not_found');
        $this->assertError($this->customerApi('POST', 'addresses/set-default', ['id' => 'fake-address-999'], $token), 404, 'not_found');
        $this->customerApi('GET', 'addresses', token: $otherToken)->assertJsonCount(1, 'data');
    }

    public function test_address_validation(): void
    {
        [$token] = $this->signIn();

        $response = $this->assertError($this->customerApi('POST', 'addresses/create', $this->address(['country_code' => 'ae', 'first_name' => '', 'zip' => str_repeat('1', 21)]), $token), 422, 'validation_failed');
        $this->assertEqualsCanonicalizing(['country_code', 'first_name', 'zip'], array_keys($response->json('errors')));

        $this->assertError($this->customerApi('POST', 'addresses/update', $this->address(), $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['id']]);
    }

    public function test_a_region_the_store_rejects_is_a_field_error(): void
    {
        [$token] = $this->signIn();

        $this->assertError($this->customerApi('POST', 'addresses/create', $this->address(['province_code' => 'XX']), $token, headers: ['Accept-Language' => 'ar']), 422, 'validation_failed')
            ->assertJsonPath('errors.province_code.0', 'الإمارة أو المحافظة غير صالحة لهذا البلد.');
    }

    public function test_at_most_100_addresses(): void
    {
        [$token, $customerId] = $this->signIn();
        $session = array_search($customerId, $this->store->sessions, true);

        for ($i = 0; $i < CustomerController::MAX_ADDRESSES; $i++) {
            $this->store->createCustomerAddress($session, new AddressInput('Sara', 'Ali', "Street {$i}", 'Dubai', 'AE'), $i === 0);
        }

        $this->assertError($this->customerApi('POST', 'addresses/create', $this->address(), $token), 422, 'validation_failed')
            ->assertJsonStructure(['errors' => ['addresses']]);
        $this->assertContract($this->customerApi('GET', 'addresses', token: $token), 'addresses')->assertJsonCount(100, 'data');
    }
}
