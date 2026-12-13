<?php

namespace Tests\Feature\Customer;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Customer\CustomerSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * /v1/customer/* against two clients, each with its own in-memory store. Responses are
 * checked against contracts/customer/v1.
 */
abstract class CustomerApiTestCase extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Tenant $otherTenant;

    protected FakeCommerceProvider $store;

    protected FakeCommerceProvider $otherStore;

    /** @var array<int, FakeCommerceProvider> */
    private array $stores = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);

        $this->tenant = Tenant::create(['name' => 'Sahara Studio', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->otherTenant = Tenant::create(['name' => 'Other Store', 'status' => 'active', 'commerce_platform' => 'fake']);

        $this->store = $this->stores[$this->tenant->id] = FakeCommerceProvider::withSampleCatalog();
        $this->otherStore = $this->stores[$this->otherTenant->id] = FakeCommerceProvider::withSampleCatalog();

        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $this->stores[$tenant->id]);
    }

    /**
     * An account in the client's store plus one of our tokens for it.
     *
     * @return array{string, string} [token for the app, store customer id]
     */
    protected function signIn(?Tenant $tenant = null, string $email = 'sara.ali@example.com', string $password = 'secret-pass'): array
    {
        $tenant ??= $this->tenant;
        $store = $this->stores[$tenant->id];
        $customerId = $store->seedCustomer($email, $password, ['first_name' => 'Sara', 'last_name' => 'Ali']);
        [$token] = app(CustomerSessions::class)->issue($tenant, $customerId, new CustomerAccess($store->sessionFor($customerId), now()->addDays(14)->toImmutable()));

        return [$token, $customerId];
    }

    protected function customerApi(string $method, string $path, array $data = [], ?string $token = null, ?Tenant $tenant = null, array $headers = []): TestResponse
    {
        $headers = ['X-App-Key' => ($tenant ?? $this->tenant)->app_key] + ($token === null ? [] : ['X-Customer-Token' => $token]) + $headers;

        return $method === 'GET'
            ? $this->getJson('/api/v1/customer/'.$path.($data === [] ? '' : '?'.http_build_query($data)), $headers)
            : $this->json($method, '/api/v1/customer/'.$path, $data, $headers);
    }

    protected function assertContract(TestResponse $response, string $schema): TestResponse
    {
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $errors = $validator->validate(json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR), "https://contracts.yottocode.com/customer/v1/{$schema}.schema.json");

        $this->assertSame([], $errors, "Response matches customer/v1/{$schema}:\n".$response->getContent());

        return $response;
    }

    protected function assertError(TestResponse $response, int $status, string $error): TestResponse
    {
        $response->assertStatus($status)->assertJsonPath('error', $error);

        return $this->assertContract($response, 'error');
    }

    protected function address(array $overrides = []): array
    {
        return $overrides + [
            'first_name' => 'Sara',
            'last_name' => 'Ali',
            'address1' => 'Building 12, Al Wasl Road',
            'address2' => 'Apartment 1404',
            'city' => 'Dubai',
            'province' => 'Jumeirah 1',
            'province_code' => 'DU',
            'country_code' => 'AE',
            'zip' => null,
            'phone' => '+971501234567',
        ];
    }
}
