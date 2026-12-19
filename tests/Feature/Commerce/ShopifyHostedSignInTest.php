<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\AddressInput;
use App\Services\Commerce\Data\CustomerUpdate;
use App\Services\Commerce\Data\HostedSignInCode;
use App\Services\Commerce\Exceptions\InvalidCustomerTokenException;
use App\Services\Commerce\Exceptions\InvalidInputException;
use App\Services\Commerce\Shopify\AccountSession;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Card 8.12 path 1 through Shopify: the Customer Account API (discovery, code exchange with PKCE,
 * refresh, logout), the session's account read and written through the Admin API by customer id,
 * and the shopper put on the Storefront cart as buyerIdentity.
 */
class ShopifyHostedSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 'gid://shopify/Customer/7712345678901';

    private Tenant $tenant;

    /** @var array<string, array|Closure> "<host or operation>" => response body, or fn (Request) => [status, body] */
    private array $answers = [];

    /** @var list<Request> */
    private array $requests = [];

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

        $this->answers = [
            'openid' => ['authorization_endpoint' => 'https://shopify.com/authentication/548380009/oauth/authorize', 'token_endpoint' => 'https://shopify.com/authentication/548380009/oauth/token', 'end_session_endpoint' => 'https://shopify.com/authentication/548380009/logout'],
            'customer-account-api' => ['graphql_api' => 'https://shopify.com/548380009/account/customer/api/2026-10/graphql'],
            'token' => fn (Request $request) => [200, $this->tokens($request['grant_type'] === 'refresh_token' ? 'access-2' : 'access-1')],
            'CustomerId' => fn (Request $request) => $request->header('Authorization')[0] === 'expired' ? [401, []] : [200, ['data' => ['customer' => ['id' => self::CUSTOMER]]]],
            'logout' => [],
            'AdminCustomer' => ['data' => ['customer' => [
                'id' => self::CUSTOMER, 'firstName' => 'Sara', 'lastName' => 'Ali',
                'defaultEmailAddress' => ['emailAddress' => 'sara.ali@example.com', 'marketingState' => 'SUBSCRIBED'],
                'defaultPhoneNumber' => ['phoneNumber' => '+971501234567'],
                'defaultAddress' => null,
            ]]],
        ];

        Http::fake(function (Request $request) {
            $this->requests[] = $request;
            $url = $request->url();
            $key = match (true) {
                str_contains($url, '/.well-known/openid-configuration') => 'openid',
                str_contains($url, '/.well-known/customer-account-api') => 'customer-account-api',
                str_contains($url, '/oauth/token') => 'token',
                str_contains($url, '/logout') => 'logout',
                default => preg_match('/(?:query|mutation)\s+(\w+)/', (string) ($request['query'] ?? ''), $m) ? $m[1] : '',
            };
            $answer = $this->answers[$key] ?? throw new \RuntimeException("No answer for [{$key}] {$url}.");
            [$status, $body] = $answer instanceof Closure ? $answer($request) : [200, $answer];

            return Http::response($body, $status);
        });
    }

    private function tokens(string $access): array
    {
        $claims = rtrim(strtr(base64_encode(json_encode(['aud' => 'shp_client_1', 'nonce' => 'nonce-1', 'sub' => 'x'])), '+/', '-_'), '=');

        return ['access_token' => $access, 'expires_in' => 3600, 'id_token' => "e30.{$claims}.sig", 'refresh_token' => 'refresh-1'];
    }

    private function provider(): CommerceProvider
    {
        return app(CommerceManager::class)->forTenant($this->tenant);
    }

    private function sent(string $part): array
    {
        return array_values(array_filter($this->requests, fn (Request $request) => str_contains($request->url(), $part) || str_contains((string) ($request['query'] ?? ''), $part)));
    }

    private function signIn(string $nonce = 'nonce-1'): string
    {
        return $this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', 'verifier-'.str_repeat('a', 40), 'shop.548380009.yottocode://callback', $nonce))->token;
    }

    public function test_the_sign_in_page_is_discovered_from_the_store_and_cached(): void
    {
        $hosted = $this->provider()->hostedSignIn();

        $this->assertSame('https://shopify.com/authentication/548380009/oauth/authorize', $hosted->authorizationEndpoint);
        $this->assertSame('openid email customer-account-api:full', $hosted->scope);
        $this->provider()->hostedSignIn();
        $this->assertCount(1, $this->sent('/.well-known/openid-configuration'));
        $this->assertSame('https://acme.myshopify.com/.well-known/openid-configuration', $this->sent('openid-configuration')[0]->url());
        $this->assertNotEmpty($this->sent('openid-configuration')[0]->header('User-Agent')[0]);

        // A store without customer accounts sign-in has none.
        Cache::forget("commerce:{$this->tenant->id}:customer-accounts:endpoints");
        $this->answers['openid'] = fn () => [404, []];
        $this->assertNull($this->provider()->hostedSignIn());
    }

    public function test_the_code_is_swapped_with_pkce_and_the_tokens_stay_in_the_session(): void
    {
        $token = $this->signIn();

        $exchange = $this->sent('/oauth/token')[0];
        $this->assertSame(['grant_type' => 'authorization_code', 'client_id' => 'shp_client_1', 'redirect_uri' => 'shop.548380009.yottocode://callback', 'code' => 'code-1', 'code_verifier' => 'verifier-'.str_repeat('a', 40)], $exchange->data());
        $this->assertSame('access-1', $this->sent('CustomerId')[0]->header('Authorization')[0]);

        $session = AccountSession::decode($token);
        $this->assertSame([AccountSession::HOSTED, self::CUSTOMER, 'access-1', 'refresh-1', 'shp_client_1'], [$session->kind, $session->customerId, $session->accessToken, $session->refreshToken, $session->clientId]);
    }

    public function test_an_account_created_during_this_sign_in_is_new(): void
    {
        $this->answers['CustomerId'] = fn () => [200, ['data' => ['customer' => ['id' => self::CUSTOMER, 'creationDate' => now()->subMinutes(3)->toIso8601ZuluString()]]]];
        $this->assertTrue($this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', str_repeat('v', 43), 'shop.1.yottocode://callback', 'nonce-1'))->created);

        $this->answers['CustomerId'] = fn () => [200, ['data' => ['customer' => ['id' => self::CUSTOMER, 'creationDate' => '2025-03-01T10:00:00Z']]]];
        $this->assertFalse($this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', str_repeat('v', 43), 'shop.1.yottocode://callback', 'nonce-1'))->created);
        $this->assertStringContainsString('creationDate', $this->sent('CustomerId')[0]['query']);
    }

    public function test_a_refused_code_or_another_nonce_signs_no_one_in(): void
    {
        $this->assertNull($this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', str_repeat('v', 43), 'shop.1.yottocode://callback', 'another-nonce')));

        // An ID token without the nonce is never accepted.
        $claims = rtrim(strtr(base64_encode(json_encode(['aud' => 'shp_client_1'])), '+/', '-_'), '=');
        $this->answers['token'] = fn () => [200, ['access_token' => 'access-1', 'expires_in' => 3600, 'id_token' => "e30.{$claims}.sig", 'refresh_token' => 'refresh-1']];
        $this->assertNull($this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', str_repeat('v', 43), 'shop.1.yottocode://callback', 'nonce-1')));

        $this->answers['token'] = fn () => [400, ['error' => 'invalid_grant']];
        $this->assertNull($this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', str_repeat('v', 43), 'shop.1.yottocode://callback', 'nonce-1')));
    }

    public function test_the_account_is_read_and_written_through_the_admin_api_by_customer_id(): void
    {
        $token = $this->signIn();
        $provider = $this->provider();

        $customer = $provider->customer($token);
        $this->assertSame([self::CUSTOMER, 'sara.ali@example.com', 'Sara', '+971501234567', true], [$customer->id, $customer->email, $customer->firstName, $customer->phone, $customer->acceptsMarketing]);
        $this->assertSame(['id' => self::CUSTOMER], $this->sent('AdminCustomer(')[0]['variables']);
        $this->assertStringContainsString('/admin/api/', $this->sent('AdminCustomer(')[0]->url());

        $this->answers['AdminCustomerAddresses'] = ['data' => ['customer' => ['id' => self::CUSTOMER, 'defaultAddress' => null, 'addressesV2' => ['nodes' => []]]]];
        $this->answers['AdminAddressCreate'] = ['data' => ['customerAddressCreate' => ['address' => ['id' => 'gid://shopify/MailingAddress/55?model_name=CustomerAddress'], 'userErrors' => []]]];
        $id = $provider->createCustomerAddress($token, new AddressInput('Sara', 'Ali', 'Building 12', 'Dubai', 'AE', province: 'Jumeirah 1', provinceCode: 'DU'));
        $this->assertSame('gid://shopify/MailingAddress/55?model_name=CustomerAddress', $id);
        $create = $this->sent('AdminAddressCreate')[0]['variables'];
        $this->assertSame([self::CUSTOMER, true, 'Jumeirah 1', 'DU', 'AE'], [$create['customerId'], $create['setAsDefault'], $create['address']['company'], $create['address']['provinceCode'], $create['address']['countryCode']]);

        $this->answers['AdminCustomerOrders'] = ['data' => ['customer' => ['id' => self::CUSTOMER, 'orders' => [
            'nodes' => [[
                'id' => 'gid://shopify/Order/5801', 'name' => '#1142', 'processedAt' => '2026-12-01T10:00:00Z', 'cancelledAt' => null, 'cancelReason' => null,
                'displayFinancialStatus' => 'PAID', 'displayFulfillmentStatus' => 'FULFILLED',
                'totalPriceSet' => ['shopMoney' => ['amount' => '120.50', 'currencyCode' => 'AED']],
                'subtotalPriceSet' => ['shopMoney' => ['amount' => '100.00', 'currencyCode' => 'AED']],
                'lineItems' => ['nodes' => [['title' => 'Linen Shirt', 'quantity' => 2]]],
                'fulfillments' => [['status' => 'SUCCESS', 'deliveredAt' => '2026-12-03T10:00:00Z']],
            ]],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'c1'],
        ]]]];
        $order = $provider->customerOrders($token)->items[0];
        $this->assertSame(['gid://shopify/Order/5801', '#1142', 12050, 'paid', 'fulfilled', 'delivered'], [$order->id, $order->number, $order->total->amount, $order->paymentStatus->value, $order->fulfillmentStatus->value, $order->trackingStatus->value]);

        // Email and password belong to the shopper's sign-in.
        try {
            $provider->updateCustomer($token, new CustomerUpdate(email: 'other@example.com'));
            $this->fail('Expected InvalidInputException');
        } catch (InvalidInputException $e) {
            $this->assertSame(['email' => ['not_supported']], $e->errors);
        }

        // No Storefront customer call for this session.
        $this->assertSame([], array_filter($this->requests, fn (Request $request) => str_contains($request->url(), '/api/2025-10/graphql.json') && ! str_contains($request->url(), '/admin/')));
    }

    public function test_an_expired_store_token_ends_the_session(): void
    {
        $session = AccountSession::decode($this->signIn());
        $expired = AccountSession::hosted(self::CUSTOMER, 'expired', 'refresh-1', null, 'shp_client_1', now()->toImmutable())->encode();

        $this->assertNull($this->provider()->customer($expired));
        $this->assertNotNull($this->provider()->customer($session->encode()));
    }

    public function test_renewal_only_extends_the_session_and_logout_ends_the_store_session(): void
    {
        $token = $this->signIn();

        // The refresh token isn't spent: Shopify's tokens are refreshed when they expire.
        $renewed = $this->provider()->renewCustomerAccess($token);
        $this->assertSame($token, $renewed->token);
        $this->assertTrue($renewed->expiresAt->isAfter(now()->addDays(29)));
        $this->assertCount(1, $this->sent('/oauth/token'));

        $this->provider()->logOut($renewed->token);
        $logout = $this->sent('/logout')[0];
        $this->assertStringStartsWith('https://shopify.com/authentication/548380009/logout?id_token_hint=', $logout->url());

        $this->assertNull($this->provider()->renewCustomerAccess(AccountSession::hosted(self::CUSTOMER, 'access-1', null, null, 'shp_client_1', now()->toImmutable())->encode()));
    }

    public function test_an_expired_access_token_is_refreshed_and_the_session_lasts_thirty_days(): void
    {
        $access = $this->provider()->logInWithHostedCode(new HostedSignInCode('shp_client_1', 'code-1', 'verifier-'.str_repeat('a', 40), 'shop.548380009.yottocode://callback', 'nonce-1'));
        $this->assertTrue($access->expiresAt->isAfter(now()->addDays(29)));

        // Fresh: nothing to do and no call.
        $this->assertFalse($this->provider()->customerTokenRefreshDue($access->token));
        $this->assertNull($this->provider()->refreshedCustomerToken($access->token));
        $this->assertCount(1, $this->sent('/oauth/token'));
        $this->assertNull($this->provider()->refreshedCustomerToken('classic-storefront-token'));
        $this->assertNull($this->provider()->refreshedCustomerToken(AccountSession::linked(self::CUSTOMER, 'sara@example.com')->encode()));

        $this->travel(59)->minutes();
        $this->assertTrue($this->provider()->customerTokenRefreshDue($access->token));
        $this->assertFalse($this->provider()->customerTokenRefreshDue('classic-storefront-token'));
        $fresh = AccountSession::decode($this->provider()->refreshedCustomerToken($access->token));
        $this->assertSame(['grant_type' => 'refresh_token', 'client_id' => 'shp_client_1', 'refresh_token' => 'refresh-1'], $this->sent('/oauth/token')[1]->data());
        $this->assertSame(['access-2', self::CUSTOMER, 'refresh-1'], [$fresh->accessToken, $fresh->customerId, $fresh->refreshToken]);
        $this->assertTrue($fresh->expiresAt->isAfter(now()->addMinutes(59)));

        $this->answers['token'] = fn () => [400, ['error' => 'invalid_grant']];
        $this->expectException(InvalidCustomerTokenException::class);
        $this->provider()->refreshedCustomerToken($access->token);
    }

    public function test_the_shopper_goes_on_the_cart_as_buyer_identity(): void
    {
        $cart = ['id' => 'gid://shopify/Cart/c1?key=k', 'checkoutUrl' => 'https://acme.myshopify.com/cart/c/c1', 'totalQuantity' => 0, 'lines' => ['nodes' => []], 'cost' => ['subtotalAmount' => ['amount' => '0', 'currencyCode' => 'AED'], 'totalAmount' => ['amount' => '0', 'currencyCode' => 'AED']]];
        $this->answers['CartCreate'] = ['data' => ['cartCreate' => ['cart' => $cart, 'userErrors' => []]]];
        $this->answers['CartBuyerIdentityUpdate'] = ['data' => ['cartBuyerIdentityUpdate' => ['cart' => $cart, 'userErrors' => []]]];
        $hosted = $this->signIn();

        $this->provider()->createCart([], $hosted);
        $this->assertSame(['customerAccessToken' => 'access-1'], $this->sent('CartCreate')[0]['variables']['input']['buyerIdentity']);

        $this->provider()->createCart([], 'classic-storefront-token');
        $this->assertSame(['customerAccessToken' => 'classic-storefront-token'], $this->sent('CartCreate')[1]['variables']['input']['buyerIdentity']);

        $this->provider()->identifyCartBuyer('gid://shopify/Cart/c1?key=k', $hosted);
        $this->assertSame(['cartId' => 'gid://shopify/Cart/c1?key=k', 'buyerIdentity' => ['customerAccessToken' => 'access-1']], array_intersect_key($this->sent('CartBuyerIdentityUpdate')[0]['variables'], ['cartId' => 1, 'buyerIdentity' => 1]));

        $this->provider()->createCart();
        $this->assertArrayNotHasKey('input', array_filter($this->sent('CartCreate')[2]['variables']));
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('X-Shopify-Customer-Access-Token'));
    }
}
