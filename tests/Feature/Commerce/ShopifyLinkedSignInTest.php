<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\VerifiedEmail;
use App\Services\Commerce\Exceptions\AccountExistsException;
use App\Services\Commerce\Shopify\AccountSession;
use App\Services\Commerce\Shopify\AdminCustomerQueries;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Card 8.12 path 2 through Shopify: a shopper whose email Google or Apple verified is found or
 * created through the Admin API, and their session (ours, no Shopify token) reads and writes their
 * account by customer id and identifies them on the cart by email.
 */
class ShopifyLinkedSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = 'gid://shopify/Customer/7712345678901';

    private Tenant $tenant;

    /** @var array<string, array|Closure> operation => body, or fn (array) => body */
    private array $answers = [];

    /** @var list<array{operation: string, variables: array, url: string}> */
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
            preg_match('/(?:query|mutation)\s+(\w+)/', (string) ($request['query'] ?? ''), $m);
            $operation = $m[1] ?? '';
            $this->calls[] = ['operation' => $operation, 'variables' => $request['variables'] ?? [], 'url' => $request->url()];
            $answer = $this->answers[$operation] ?? throw new \RuntimeException("No answer for [{$operation}].");

            return Http::response($answer instanceof Closure ? $answer($request['variables'] ?? []) : $answer);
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

    public function test_an_existing_customer_is_found_by_exact_email(): void
    {
        $this->answers['AdminCustomerByEmail'] = ['data' => ['customers' => ['nodes' => [
            ['id' => 'gid://shopify/Customer/1', 'defaultEmailAddress' => ['emailAddress' => 'sara.ali@example.com.evil']],
            ['id' => self::CUSTOMER, 'state' => 'DISABLED', 'defaultEmailAddress' => ['emailAddress' => 'Sara.Ali@example.com']],
        ]]]];

        $access = $this->provider()->logInWithVerifiedEmail(new VerifiedEmail('sara.ali@example.com', 'Sara'));
        $this->assertFalse($access->created);

        $this->assertSame(['query' => 'email:"sara.ali@example.com"'], $this->calls('AdminCustomerByEmail')[0]['variables']);
        $this->assertStringContainsString('/admin/api/', $this->calls('AdminCustomerByEmail')[0]['url']);
        $this->assertSame([], $this->calls('AdminCustomerCreate'));

        $session = AccountSession::decode($access->token);
        $this->assertSame([AccountSession::LINKED, self::CUSTOMER, 'sara.ali@example.com', null], [$session->kind, $session->customerId, $session->email, $session->cartToken()]);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $access->expiresAt->getTimestamp(), 5);
    }

    public function test_a_password_account_is_refused_verified_or_not_and_accounts_without_one_are_linked(): void
    {
        $answer = fn (string $state, bool $verified = false) => ['data' => ['customers' => ['nodes' => [
            ['id' => self::CUSTOMER, 'state' => $state, 'verifiedEmail' => $verified, 'defaultEmailAddress' => ['emailAddress' => 'sara.ali@example.com']],
        ]]]];

        foreach ([false, true] as $verified) {
            $this->answers['AdminCustomerByEmail'] = $answer('ENABLED', $verified);

            try {
                $this->provider()->logInWithVerifiedEmail(new VerifiedEmail('sara.ali@example.com'));
                $this->fail('Expected AccountExistsException');
            } catch (AccountExistsException) {
            }
        }

        $this->assertStringContainsString('id state defaultEmailAddress', AdminCustomerQueries::FIND_BY_EMAIL);
        $this->assertSame([], $this->calls('AdminCustomerCreate'));

        foreach (['DISABLED', 'INVITED', 'DECLINED'] as $state) {
            $this->answers['AdminCustomerByEmail'] = $answer($state);
            $this->assertSame(self::CUSTOMER, AccountSession::decode($this->provider()->logInWithVerifiedEmail(new VerifiedEmail('sara.ali@example.com'))->token)->customerId, $state);
        }
    }

    public function test_a_new_customer_is_created_with_the_names_given(): void
    {
        $this->answers['AdminCustomerByEmail'] = ['data' => ['customers' => ['nodes' => []]]];
        $this->answers['AdminCustomerCreate'] = ['data' => ['customerCreate' => ['customer' => ['id' => self::CUSTOMER], 'userErrors' => []]]];

        $access = $this->provider()->logInWithVerifiedEmail(new VerifiedEmail('x7k2m9p4q1@privaterelay.appleid.com', 'Sara', 'Ali'));

        $this->assertSame(['input' => ['email' => 'x7k2m9p4q1@privaterelay.appleid.com', 'firstName' => 'Sara', 'lastName' => 'Ali']], $this->calls('AdminCustomerCreate')[0]['variables']);
        $this->assertSame(self::CUSTOMER, AccountSession::decode($access->token)->customerId);
        $this->assertTrue($access->created);
    }

    public function test_the_session_reads_the_account_renews_and_goes_on_the_cart_by_email(): void
    {
        $token = AccountSession::linked(self::CUSTOMER, 'sara.ali@example.com')->encode();
        $this->answers['AdminCustomer'] = ['data' => ['customer' => [
            'id' => self::CUSTOMER, 'firstName' => 'Sara', 'lastName' => null,
            'defaultEmailAddress' => ['emailAddress' => 'sara.ali@example.com', 'marketingState' => 'NOT_SUBSCRIBED'],
            'defaultPhoneNumber' => null, 'defaultAddress' => null,
        ]]];

        $this->assertSame(self::CUSTOMER, $this->provider()->customer($token)->id);
        $this->assertNotNull($this->provider()->renewCustomerAccess($token));

        $cart = ['id' => 'gid://shopify/Cart/c1?key=k', 'checkoutUrl' => 'https://acme.myshopify.com/cart/c/c1', 'totalQuantity' => 0, 'lines' => ['nodes' => []], 'cost' => ['subtotalAmount' => ['amount' => '0', 'currencyCode' => 'AED'], 'totalAmount' => ['amount' => '0', 'currencyCode' => 'AED']]];
        $this->answers['CartCreate'] = ['data' => ['cartCreate' => ['cart' => $cart, 'userErrors' => []]]];
        $this->provider()->createCart([], $token);
        $this->assertSame(['email' => 'sara.ali@example.com'], $this->calls('CartCreate')[0]['variables']['input']['buyerIdentity']);

        // A customer the store deleted ends the session.
        $this->answers['AdminCustomer'] = ['data' => ['customer' => null]];
        $this->assertNull($this->provider()->customer($token));
        $this->assertNull($this->provider()->renewCustomerAccess($token));
    }
}
