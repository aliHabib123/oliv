<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\CustomerAccess;
use App\Services\Commerce\Data\CustomerSignup;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\TrackingStatus;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Customer\CustomerSessions;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Classic customer accounts through the Storefront API (and the Admin API for order
 * details, delivery dates and data erasure), against hand-written GraphQL samples.
 */
class ShopifyCustomerProviderTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'shopify-session-secret';

    private Tenant $tenant;

    /** @var array<string, array|Closure> operation name => response body, or fn (variables) => body */
    private array $answers = [];

    /** @var list<array{operation: string, variables: array, admin: bool}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'storefront-token',
            'shopify_admin_token' => 'admin-token',
        ]);

        Http::fake(function (Request $request) {
            preg_match('/(?:query|mutation)\s+(\w+)/', $request['query'] ?? '', $matches);
            $operation = $matches[1] ?? '';
            $variables = $request['variables'] ?? [];
            $this->calls[] = ['operation' => $operation, 'variables' => $variables, 'admin' => str_contains($request->url(), '/admin/')];
            $answer = $this->answers[$operation] ?? throw new \RuntimeException("No answer for [{$operation}].");

            return Http::response($answer instanceof Closure ? $answer($variables) : $answer);
        });
    }

    private function provider(): CommerceProvider
    {
        return app(CommerceManager::class)->forTenant($this->tenant);
    }

    private function calls(string $operation): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $call['operation'] === $operation));
    }

    private function userErrors(string $root, array $errors, array $extra = []): array
    {
        return ['data' => [$root => $extra + ['customerUserErrors' => $errors]]];
    }

    public function test_sign_up_sends_the_customer_and_maps_errors(): void
    {
        $this->answers['CustomerCreate'] = ['data' => ['customerCreate' => ['customer' => ['id' => 'gid://shopify/Customer/1'], 'customerUserErrors' => []]]];

        $this->provider()->signUp(new CustomerSignup('sara@example.com', 'secret-pass', 'Sara', null, '+971501234567', true));

        $this->assertSame(
            ['email' => 'sara@example.com', 'password' => 'secret-pass', 'firstName' => 'Sara', 'phone' => '+971501234567', 'acceptsMarketing' => true],
            $this->calls('CustomerCreate')[0]['variables']['input'],
        );

        $this->answers['CustomerCreate'] = $this->userErrors('customerCreate', [
            ['code' => 'TAKEN', 'field' => ['input', 'email'], 'message' => 'Email has already been taken'],
            ['code' => 'INVALID', 'field' => ['input', 'phone'], 'message' => 'Phone is invalid'],
        ], ['customer' => null]);

        try {
            $this->provider()->signUp(new CustomerSignup('sara@example.com', 'secret-pass'));
            $this->fail('Expected InvalidInputException');
        } catch (InvalidInputException $e) {
            $this->assertSame(['email' => ['taken'], 'phone' => ['invalid']], $e->errors);
        }

        // An existing account that was never activated is still a taken email.
        $this->answers['CustomerCreate'] = $this->userErrors('customerCreate', [
            ['code' => 'CUSTOMER_DISABLED', 'field' => null, 'message' => 'We have sent an email to sara@example.com'],
        ], ['customer' => null]);

        try {
            $this->provider()->signUp(new CustomerSignup('sara@example.com', 'secret-pass'));
            $this->fail('Expected InvalidInputException');
        } catch (InvalidInputException $e) {
            $this->assertSame(['email' => ['taken']], $e->errors);
        }
    }

    public function test_log_in_renew_and_log_out(): void
    {
        $this->answers['CustomerAccessTokenCreate'] = fn (array $variables) => $variables['input']['password'] === 'secret-pass'
            ? ['data' => ['customerAccessTokenCreate' => ['customerAccessToken' => ['accessToken' => self::SESSION, 'expiresAt' => '2026-12-09T14:30:00+04:00'], 'customerUserErrors' => []]]]
            : $this->userErrors('customerAccessTokenCreate', [['code' => 'UNIDENTIFIED_CUSTOMER', 'field' => ['input'], 'message' => 'Unidentified customer']], ['customerAccessToken' => null]);
        $this->answers['CustomerAccessTokenRenew'] = ['data' => ['customerAccessTokenRenew' => ['customerAccessToken' => ['accessToken' => self::SESSION, 'expiresAt' => '2026-12-23T10:30:00Z'], 'userErrors' => []]]];
        $this->answers['CustomerAccessTokenDelete'] = ['data' => ['customerAccessTokenDelete' => ['deletedAccessToken' => self::SESSION, 'userErrors' => []]]];

        $access = $this->provider()->logIn('sara@example.com', 'secret-pass');

        $this->assertSame(self::SESSION, $access->token);
        $this->assertSame('2026-12-09T10:30:00+00:00', $access->expiresAt->toIso8601String());
        $this->assertNull($this->provider()->logIn('sara@example.com', 'wrong'));

        $this->assertSame('2026-12-23T10:30:00+00:00', $this->provider()->renewCustomerAccess(self::SESSION)->expiresAt->toIso8601String());
        $this->answers['CustomerAccessTokenRenew'] = ['data' => ['customerAccessTokenRenew' => ['customerAccessToken' => null, 'userErrors' => [['field' => ['customerAccessToken'], 'message' => 'access token does not exist']]]]];
        $this->assertNull($this->provider()->renewCustomerAccess(self::SESSION));

        $this->provider()->logOut(self::SESSION);
        $this->assertSame(['token' => self::SESSION], $this->calls('CustomerAccessTokenDelete')[0]['variables']);
    }

    public function test_password_reset_ignores_unknown_emails(): void
    {
        $this->answers['CustomerRecover'] = $this->userErrors('customerRecover', [['code' => 'UNIDENTIFIED_CUSTOMER', 'field' => ['email'], 'message' => 'Could not find customer']]);

        $this->provider()->requestPasswordReset('nobody@example.com');

        $this->assertSame(['email' => 'nobody@example.com'], $this->calls('CustomerRecover')[0]['variables']);
    }

    public function test_customer_maps_the_profile_and_keeps_the_session_out_of_ids(): void
    {
        $this->answers['Customer'] = ShopifyFixtures::load('customer');

        $customer = $this->provider()->customer(self::SESSION);

        $this->assertSame([
            'id' => 'gid://shopify/Customer/7712345678901',
            'email' => 'sara.ali@example.com',
            'first_name' => 'Sara',
            'last_name' => 'Ali',
            'phone' => '+971501234567',
            'accepts_marketing' => true,
            'default_address' => [
                'id' => 'gid://shopify/MailingAddress/9876543210?model_name=CustomerAddress',
                'is_default' => true,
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
            ],
        ], $customer->toArray());
        $this->assertSame(['token' => self::SESSION], $this->calls('Customer')[0]['variables']);

        $this->answers['Customer'] = ['data' => ['customer' => null]];
        $this->assertNull($this->provider()->customer('expired'));
    }

    public function test_addresses_are_default_first_then_newest_without_the_session_in_ids(): void
    {
        $this->answers['CustomerAddresses'] = ShopifyFixtures::load('customer_addresses');

        $addresses = $this->provider()->customerAddresses(self::SESSION);

        $this->assertSame([
            'gid://shopify/MailingAddress/9876543210?model_name=CustomerAddress',
            'gid://shopify/MailingAddress/9876543299?model_name=CustomerAddress',
            'gid://shopify/MailingAddress/9876543100?model_name=CustomerAddress',
        ], array_column(array_map(fn ($a) => $a->toArray(), $addresses), 'id'));
        $this->assertSame([true, false, false], array_column(array_map(fn ($a) => $a->toArray(), $addresses), 'is_default'));
        $this->assertNull($addresses[2]->address2);
        $this->assertNull($addresses[2]->zip);
        $this->assertSame('AZ', $addresses[2]->provinceCode);
        $this->assertStringNotContainsString(self::SESSION, json_encode(array_map(fn ($a) => $a->toArray(), $addresses)));

        $this->answers['CustomerAddresses'] = ['data' => ['customer' => null]];
        $this->expectException(InvalidCustomerTokenException::class);
        $this->provider()->customerAddresses('expired');
    }

    public function test_create_address_sends_a_mailing_address_and_can_make_it_the_default(): void
    {
        $created = 'gid://shopify/MailingAddress/111?model_name=CustomerAddress&customer_access_token='.self::SESSION;
        $this->answers['CustomerAddressCreate'] = ['data' => ['customerAddressCreate' => ['customerAddress' => ['id' => $created], 'customerUserErrors' => []]]];
        $this->answers['CustomerDefaultAddressUpdate'] = ['data' => ['customerDefaultAddressUpdate' => ['customer' => ['id' => 'gid://shopify/Customer/1'], 'customerUserErrors' => []]]];

        $id = $this->provider()->createCustomerAddress(self::SESSION, new AddressInput('Sara', 'Ali', 'Al Wasl Road', 'Dubai', 'AE', province: 'Jumeirah 1', provinceCode: 'DU'), true);

        $this->assertSame('gid://shopify/MailingAddress/111?model_name=CustomerAddress', $id);
        $this->assertSame([
            'token' => self::SESSION,
            'address' => [
                'firstName' => 'Sara', 'lastName' => 'Ali', 'address1' => 'Al Wasl Road', 'address2' => '', 'city' => 'Dubai',
                'company' => 'Jumeirah 1', 'province' => 'DU', 'country' => 'AE', 'zip' => '', 'phone' => '',
            ],
        ], $this->calls('CustomerAddressCreate')[0]['variables']);
        $this->assertSame(['token' => self::SESSION, 'addressId' => $created], $this->calls('CustomerDefaultAddressUpdate')[0]['variables']);
    }

    public function test_address_errors_map_to_request_fields(): void
    {
        $this->answers['CustomerAddressCreate'] = $this->userErrors('customerAddressCreate', [
            ['code' => 'INVALID', 'field' => ['address', 'province'], 'message' => 'Province is not valid'],
            ['code' => 'BLANK', 'field' => ['address', 'zip'], 'message' => 'Zip can\'t be blank'],
            ['code' => 'INVALID', 'field' => null, 'message' => 'Address is invalid'],
        ], ['customerAddress' => null]);

        try {
            $this->provider()->createCustomerAddress(self::SESSION, new AddressInput('Sara', 'Ali', 'Al Wasl Road', 'Dubai', 'AE', provinceCode: 'XX'));
            $this->fail('Expected InvalidInputException');
        } catch (InvalidInputException $e) {
            $this->assertSame(['province_code' => ['invalid'], 'zip' => ['blank'], 'address1' => ['invalid']], $e->errors);
        }

        $this->answers['CustomerAddressCreate'] = $this->userErrors('customerAddressCreate', [['code' => 'TOKEN_INVALID', 'field' => ['customerAccessToken'], 'message' => 'Token invalid']], ['customerAddress' => null]);
        $this->expectException(InvalidCustomerTokenException::class);
        $this->provider()->createCustomerAddress('expired', new AddressInput('Sara', 'Ali', 'Al Wasl Road', 'Dubai', 'AE'));
    }

    public function test_address_writes_use_shopifys_own_id_for_the_shoppers_address_only(): void
    {
        $raw = 'gid://shopify/MailingAddress/9876543299?model_name=CustomerAddress&customer_access_token='.self::SESSION;
        $this->answers['CustomerAddresses'] = ShopifyFixtures::load('customer_addresses');
        $this->answers['CustomerAddressUpdate'] = ['data' => ['customerAddressUpdate' => ['customerAddress' => ['id' => $raw], 'customerUserErrors' => []]]];
        $this->answers['CustomerAddressDelete'] = ['data' => ['customerAddressDelete' => ['deletedCustomerAddressId' => $raw, 'customerUserErrors' => []]]];
        $this->answers['CustomerDefaultAddressUpdate'] = ['data' => ['customerDefaultAddressUpdate' => ['customer' => ['id' => 'gid://shopify/Customer/1'], 'customerUserErrors' => []]]];
        $id = 'gid://shopify/MailingAddress/9876543299?model_name=CustomerAddress';

        $this->assertSame($id, $this->provider()->updateCustomerAddress(self::SESSION, $id, new AddressInput('Sara', 'Ali', 'Olaya', 'Riyadh', 'SA', zip: '12214')));
        $this->provider()->setDefaultCustomerAddress(self::SESSION, $id);
        $this->provider()->deleteCustomerAddress(self::SESSION, $id);

        $this->assertSame($raw, $this->calls('CustomerAddressUpdate')[0]['variables']['id']);
        $this->assertSame($raw, $this->calls('CustomerDefaultAddressUpdate')[0]['variables']['addressId']);
        $this->assertSame($raw, $this->calls('CustomerAddressDelete')[0]['variables']['id']);

        $this->expectException(NotFoundException::class);
        $this->provider()->deleteCustomerAddress(self::SESSION, 'gid://shopify/MailingAddress/1?model_name=CustomerAddress');
    }

    public function test_update_customer_returns_the_new_session_after_a_password_change(): void
    {
        $customer = ShopifyFixtures::load('customer')['data']['customer'];
        $this->answers['CustomerUpdate'] = ['data' => ['customerUpdate' => [
            'customer' => $customer,
            'customerAccessToken' => ['accessToken' => 'new-shopify-session', 'expiresAt' => '2026-12-09T10:30:00Z'],
            'customerUserErrors' => [],
        ]]];

        $result = $this->provider()->updateCustomer(self::SESSION, new CustomerUpdate(firstName: 'Sara', removePhone: true, password: 'new-password'));

        $this->assertSame('new-shopify-session', $result->access->token);
        $this->assertSame(['firstName' => 'Sara', 'password' => 'new-password', 'phone' => null], $this->calls('CustomerUpdate')[0]['variables']['customer']);

        $this->assertNull($this->provider()->updateCustomer(self::SESSION, new CustomerUpdate(lastName: 'Ali'))->access);

        $this->answers['CustomerUpdate'] = $this->userErrors('customerUpdate', [['code' => 'TAKEN', 'field' => ['customer', 'email'], 'message' => 'Email has already been taken']], ['customer' => null, 'customerAccessToken' => null]);
        $this->expectException(InvalidInputException::class);
        $this->provider()->updateCustomer(self::SESSION, new CustomerUpdate(email: 'taken@example.com'));
    }

    public function test_order_history_maps_summaries_and_asks_the_admin_api_which_shipped_orders_were_delivered(): void
    {
        $this->answers['CustomerOrders'] = ShopifyFixtures::load('customer_orders');
        $this->answers['orderDeliveries'] = ['data' => ['nodes' => [
            ['id' => 'gid://shopify/Order/5801234567890', 'fulfillments' => [['deliveredAt' => '2026-11-21T09:45:12Z']]],
            ['id' => 'gid://shopify/Order/5801234567500', 'fulfillments' => [['deliveredAt' => null]]],
        ]]];

        $page = $this->provider()->customerOrders(self::SESSION, 3, 'cursor-1');

        $this->assertSame(['token' => self::SESSION, 'first' => 3, 'after' => 'cursor-1'], $this->calls('CustomerOrders')[0]['variables']);
        $this->assertSame(['ids' => ['gid://shopify/Order/5801234567890', 'gid://shopify/Order/5801234567500']], $this->calls('orderDeliveries')[0]['variables']);
        $this->assertTrue($this->calls('orderDeliveries')[0]['admin']);

        $this->assertSame(['gid://shopify/Order/5801234567890', 'gid://shopify/Order/5801234567500', 'gid://shopify/Order/5801234567001'], array_map(fn ($o) => $o->id, $page->items));
        $this->assertSame([TrackingStatus::Delivered, TrackingStatus::OutForDelivery, TrackingStatus::OrderPlaced], array_map(fn ($o) => $o->trackingStatus, $page->items));
        $this->assertSame(38900, $page->items[0]->total->amount);
        $this->assertSame(PaymentStatus::Voided, $page->items[2]->paymentStatus);
        $this->assertSame(FulfillmentStatus::PartiallyFulfilled, $page->items[1]->fulfillmentStatus);
        $this->assertSame('customer', $page->items[2]->cancelReason);
        $this->assertNull($page->items[2]->subtotal);
        $this->assertSame(3, array_sum(array_map(fn ($line) => $line->quantity, $page->items[0]->lines)));
        $this->assertTrue($page->hasNextPage);
        $this->assertSame('eyJsYXN0X2lkIjo1ODAxMjM0NTY3MDAxfQ==', $page->endCursor);
    }

    public function test_order_history_without_the_admin_api_shows_shipped_orders_as_out_for_delivery(): void
    {
        $this->answers['CustomerOrders'] = ShopifyFixtures::load('customer_orders');
        $this->answers['orderDeliveries'] = ['errors' => [['message' => 'Access denied']]];

        $page = $this->provider()->customerOrders(self::SESSION);

        $this->assertSame(TrackingStatus::OutForDelivery, $page->items[0]->trackingStatus);

        $this->answers['CustomerOrders'] = ['data' => ['customer' => null]];
        $this->expectException(InvalidCustomerTokenException::class);
        $this->provider()->customerOrders('expired');
    }

    public function test_order_detail_comes_from_the_admin_api_for_the_shoppers_own_orders_only(): void
    {
        $this->answers['CustomerId'] = ['data' => ['customer' => ['id' => 'gid://shopify/Customer/7712345678901']]];
        $this->answers['getOrder'] = ShopifyFixtures::load('admin_customer_order');

        // The Storefront form of the id (with its access key) works too.
        $order = $this->provider()->customerOrder(self::SESSION, 'gid://shopify/Order/5801234567890?key=b1946ac92492d2347c6235b4d2611184');

        $this->assertSame(['id' => 'gid://shopify/Order/5801234567890'], $this->calls('getOrder')[0]['variables']);
        $this->assertSame(TrackingStatus::Delivered, $order->trackingStatus);
        $this->assertSame(4000, $order->discount->amount);
        $this->assertSame('Cash on Delivery (COD)', $order->paymentMethod);
        $this->assertSame(['Jumeirah 1', 'DU', 'AE', 'Dubai'], [$order->shippingAddress->area, $order->shippingAddress->provinceCode, $order->shippingAddress->countryCode, $order->shippingAddress->province]);
        $this->assertNull($order->billingAddress);
        $this->assertSame([
            'title' => 'Linen Wrap Abaya',
            'quantity' => 1,
            'total' => ['amount' => 25900, 'currency' => 'AED'],
            'variant_title' => 'Sand / M',
            'sku' => 'ABY-LIN-SND-M',
            'variant_id' => 'gid://shopify/ProductVariant/45123456789012',
            'product_id' => 'gid://shopify/Product/8123456789012',
            'image' => ['url' => 'https://cdn.shopify.com/s/files/abaya-sand.jpg', 'alt' => 'Linen Wrap Abaya in sand', 'width' => 1200, 'height' => 1600],
            'options' => ['Color' => 'Sand', 'Size' => 'M'],
            'unit_price' => ['amount' => 29900, 'currency' => 'AED'],
        ], $order->lines[0]->toArray());
        $this->assertSame([null, null, 5250], [$order->lines[1]->productId, $order->lines[1]->variantId, $order->lines[1]->unitPrice->amount]);

        $this->answers['CustomerId'] = ['data' => ['customer' => ['id' => 'gid://shopify/Customer/1']]];
        $this->assertNull($this->provider()->customerOrder(self::SESSION, 'gid://shopify/Order/5801234567890'));
        $this->assertNull($this->provider()->customerOrder(self::SESSION, 'not-an-order'));

        $this->answers['getOrder'] = ShopifyFixtures::load('admin_order_not_found');
        $this->assertNull($this->provider()->customerOrder(self::SESSION, 'gid://shopify/Order/404'));
    }

    public function test_erasure_is_requested_for_the_signed_in_customer(): void
    {
        $this->answers['CustomerId'] = ['data' => ['customer' => ['id' => 'gid://shopify/Customer/7712345678901']]];
        $this->answers['customerRequestDataErasure'] = ['data' => ['customerRequestDataErasure' => ['customerId' => 'gid://shopify/Customer/7712345678901', 'userErrors' => []]]];

        $this->provider()->requestCustomerErasure(self::SESSION);

        $this->assertSame(['customerId' => 'gid://shopify/Customer/7712345678901'], $this->calls('customerRequestDataErasure')[0]['variables']);
        $this->assertTrue($this->calls('customerRequestDataErasure')[0]['admin']);

        $this->answers['customerRequestDataErasure'] = ['data' => ['customerRequestDataErasure' => ['customerId' => null, 'userErrors' => [['field' => ['customerId'], 'message' => 'Failed', 'code' => 'FAILED_TO_REQUEST']]]]];
        $this->expectException(CommerceException::class);
        $this->provider()->requestCustomerErasure(self::SESSION);
    }

    public function test_customer_search_uses_the_admin_api_with_a_term_that_cannot_add_filters(): void
    {
        $this->answers['searchCustomers'] = ShopifyFixtures::load('admin_search_customers');

        $found = $this->provider()->searchCustomers('  Sara  state:disabled OR (tag:vip) "x" -', 500);

        $call = $this->calls('searchCustomers')[0];
        $this->assertTrue($call['admin']);
        $this->assertSame(['query' => 'Sara* statedisabled* tagvip* x*', 'first' => 50], $call['variables']);
        $this->assertSame(
            [['gid://shopify/Customer/7712345678901', 'sara.ali@example.com', 'Sara', 'Ali', '+971501234567'], ['gid://shopify/Customer/7712345678902', '', null, null, '+971509876543']],
            array_map(fn ($customer) => [$customer->id, $customer->email, $customer->firstName, $customer->lastName, $customer->phone], $found),
        );

        $this->assertSame([], $this->provider()->searchCustomers(' OR () '));
        $this->assertCount(1, $this->calls('searchCustomers'));
    }

    public function test_customer_search_without_the_read_customers_scope_is_a_commerce_error(): void
    {
        $this->answers['searchCustomers'] = ['errors' => [['message' => 'Access denied for customers field. Required access: `read_customers` access scope.', 'extensions' => ['code' => 'ACCESS_DENIED']]]];

        $this->expectException(CommerceException::class);
        $this->provider()->searchCustomers('sara');
    }

    public function test_api_answers_through_shopify_match_the_contract(): void
    {
        $this->answers['Customer'] = ShopifyFixtures::load('customer');
        $this->answers['CustomerAddresses'] = ShopifyFixtures::load('customer_addresses');
        $this->answers['CustomerOrders'] = ShopifyFixtures::load('customer_orders');
        $this->answers['orderDeliveries'] = ['data' => ['nodes' => []]];
        $this->answers['CustomerId'] = ['data' => ['customer' => ['id' => 'gid://shopify/Customer/7712345678901']]];
        $this->answers['getOrder'] = ShopifyFixtures::load('admin_customer_order');
        [$token] = app(CustomerSessions::class)->issue($this->tenant, 'gid://shopify/Customer/7712345678901', new CustomerAccess(self::SESSION));
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Customer-Token' => $token];
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));

        foreach ([
            'profile' => '/api/v1/customer/profile',
            'addresses' => '/api/v1/customer/addresses',
            'orders' => '/api/v1/customer/orders',
            'order' => '/api/v1/customer/order?id='.rawurlencode('gid://shopify/Order/5801234567890'),
        ] as $schema => $uri) {
            $response = $this->getJson($uri, $headers)->assertOk();

            $this->assertSame([], $validator->validate(json_decode($response->getContent()), "https://contracts.yottocode.com/customer/v1/{$schema}.schema.json"), $uri);
            $this->assertStringNotContainsString(self::SESSION, $response->getContent());
        }

        $this->getJson($uri, $headers)->assertJsonPath('data.shipping_address.province', 'Jumeirah 1')->assertJsonPath('data.payment_method', 'Cash on Delivery (COD)');
    }

    public function test_a_signed_in_checkout_links_the_order_to_the_customer_and_keeps_the_area(): void
    {
        $this->answers['orderCreate'] = ShopifyFixtures::load('admin_order_create');
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_CAPTURED,
            'amount' => '389.00',
            'currency' => 'AED',
            'customer_email' => 'sara.ali@example.com',
            'customer_phone' => '+971501234567',
            'customer_id' => 'gid://shopify/Customer/7712345678901',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => 'Al Wasl Road', 'city' => 'Dubai', 'province' => 'Jumeirah 1', 'province_code' => 'DU', 'country_code' => 'AE', 'zip' => null],
            'line_items' => [['variant_id' => ShopifyFixtures::VARIANT_ID, 'quantity' => 1]],
        ]);

        $this->provider()->createOrder($session);

        $order = $this->calls('orderCreate')[0]['variables']['order'];
        $this->assertSame(['toAssociate' => ['id' => 'gid://shopify/Customer/7712345678901']], $order['customer']);
        $this->assertSame(['Jumeirah 1', 'DU', ''], [$order['shippingAddress']['company'], $order['shippingAddress']['provinceCode'], $order['shippingAddress']['zip']]);

        $session->update(['customer_id' => null]);
        $this->provider()->createOrder($session->fresh());
        $this->assertArrayNotHasKey('customer', $this->calls('orderCreate')[1]['variables']['order']);
    }
}
