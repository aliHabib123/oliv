<?php

namespace Tests\Feature;

use App\Filament\Guides\Guide;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\SetupGuides;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController as Connect;
use App\Http\Middleware\RequireSetupFirst;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\Shopify\ShopifyGrantedScopes;
use App\Services\Shopify\ShopifyConnectFlow;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 8.3: Connect store says what to check before going to Shopify, and every Shopify return that
 * doesn't connect the store lands back on the step (or the portal page) with a plain message and a
 * Try again button, logged for staff without secrets.
 */
class ShopifyConnectErrorsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const SECRET = 'platform-secret-value';

    private const CODE = 'auth-code-value';

    private Tenant $tenant;

    private string $grantedScope = '';

    private int $tokenStatus = 200;

    private bool $faked = false;

    /** @var list<string>|null what /admin/oauth/access_scopes.json lists; null: that call fails */
    private ?array $accessScopes = [];

    /** @var list<array{level: string, message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(RequireSetupFirst::class);
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        config()->set('services.shopify.client_id', 'platform-client-id');
        config()->set('services.shopify.client_secret', self::SECRET);
        config()->set('services.shopify.api_version', '2025-10');
        config()->set('services.shopify.scopes', 'read_products,write_orders,unauthenticated_read_product_listings');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });
    }

    // ---------- Helpers ----------

    private function owner(): User
    {
        $user = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Owner', 'email' => Str::random(8).'@owner.test', 'password' => 'secret']);
        $user->assignRole('owner');

        return $user;
    }

    /** @param  array<string, string>  $extra */
    private function callbackUrl(string $shop, string $state, array $extra = [], ?string $secret = null): string
    {
        $params = ['shop' => $shop, 'code' => self::CODE, 'state' => $state, 'timestamp' => '1700000000'] + $extra;
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), $secret ?? self::SECRET);

        return route('onboarding.shopify.callback', $params);
    }

    /** Starts the onboarding connect for acme and returns the state Shopify would send back. */
    private function startOnboarding(): string
    {
        $this->post(Connect::signedConnectUrl($this->tenant), ['shop_domain' => 'acme'])
            ->assertRedirectContains('https://acme.myshopify.com/admin/oauth/authorize');

        return session(ShopifyConnectFlow::SESSION_KEY)['state'];
    }

    /**
     * Shopify's token answer and its access-scopes list (by default only the token's scopes);
     * changeable mid-test (Http::fake keeps the first stub that matches).
     *
     * @param  list<string>|null|false  $accessScopes  false: the token's scopes; null: the call fails
     */
    private function fakeShopify(string $scope = 'read_products,write_orders,unauthenticated_read_product_listings', int $status = 200, array|null|false $accessScopes = false): void
    {
        $this->grantedScope = $scope;
        $this->tokenStatus = $status;
        $this->accessScopes = $accessScopes === false ? explode(',', $scope) : $accessScopes;

        if ($this->faked) {
            return;
        }

        $this->faked = true;
        Http::fake([
            '*/admin/oauth/access_token' => fn () => Http::response(
                $this->tokenStatus === 200
                    ? ['access_token' => 'shpat_new', 'scope' => $this->grantedScope, 'expires_in' => 3600, 'refresh_token' => 'shprt_new']
                    : ['error' => 'invalid_request'],
                $this->tokenStatus,
            ),
            '*/admin/oauth/access_scopes.json' => fn () => $this->accessScopes === null
                ? Http::response(['errors' => 'Internal error'], 503)
                : Http::response(['access_scopes' => array_map(fn (string $handle): array => ['handle' => $handle], $this->accessScopes)]),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => [
                'storefrontAccessToken' => ['accessToken' => 'sft_new'],
                'userErrors' => [],
            ]]]),
        ]);
    }

    /** The callback landed back on the Connect store step with $message, the address kept and a Try again button. */
    private function assertBackOnTheStep(string $url, string $message): void
    {
        $response = $this->get($url)->assertRedirect(Connect::signedShowUrl($this->tenant));
        $response->assertSessionHasErrors(['shop_domain' => $message]);

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Your store isn’t connected yet', false)
            ->assertSee(e($message), false)
            ->assertSee('Try again')
            ->assertSee('value="acme"', false)
            ->assertDontSee('Oliv');

        $this->assertNull($this->tenant->fresh()->shopify_admin_token);
    }

    private function assertLoggedReason(string $reason): array
    {
        $entry = collect($this->logged)->first(fn (array $line): bool => $line['message'] === 'Shopify connect did not finish' && ($line['context']['reason'] ?? null) === $reason);
        $this->assertNotNull($entry, "Expected a staff log with reason [{$reason}].");

        return $entry['context'];
    }

    private function assertNoSecretsLogged(): void
    {
        $lines = json_encode($this->logged);

        foreach ([self::SECRET, self::CODE, 'shpat_new', 'shprt_new'] as $secret) {
            $this->assertStringNotContainsString($secret, $lines, "[{$secret}] was logged.");
        }

        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'] ?? null;
        if ($state) {
            $this->assertStringNotContainsString($state, $lines);
        }
    }

    // ---------- Item 1: before the click ----------

    public function test_the_connect_step_says_what_to_check_before_going_to_shopify(): void
    {
        $this->get(Connect::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Before you connect')
            ->assertSee('<strong>store owner</strong>, or as staff allowed to install apps', false)
            ->assertSee('<strong>two-step authentication</strong>, that Shopify account must have it turned on', false)
            ->assertSee('Settings &rsaquo; Users and permissions', false)
            ->assertSee('sign out of other Shopify accounts first')
            ->assertSee('href="#trouble"', false)
            ->assertSee('Having trouble?')
            // The guide on the page covers the exact error Shopify shows.
            ->assertSee('[TFA] Unauthorized Access. This store requires two-factor authentication.')
            ->assertSee('id="trouble"', false)
            ->assertSee('Manage and install apps and channels')
            ->assertSeeInOrder(['Before you connect', 'Connect with Shopify']);
    }

    public function test_a_connected_store_shows_the_same_checks_before_connecting_a_different_one(): void
    {
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_old'])->save();

        $this->actingAs($this->owner())->get(Connect::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Connect a different store')
            ->assertSee('Before you connect');
    }

    public function test_the_portal_reconnect_window_shows_the_checks_and_links_the_guide(): void
    {
        $this->actingAs($this->owner());

        Livewire::test(StoreDetails::class)
            ->mountAction(TestAction::make('reconnectShopify')->schemaComponent('shopify-connection.shopify-connection-actions', 'form'))
            ->assertMountedActionModalSee(['Before you connect', 'two-step authentication', 'Having trouble?'])
            ->assertMountedActionModalSeeHtml([e(Guide::Shopify->url('trouble')), 'target="_blank"']);
    }

    public function test_the_guide_is_connecting_your_shopify_store_and_covers_each_problem(): void
    {
        $this->actingAs($this->owner())
            ->get(SetupGuides::getUrl(['guide' => 'shopify']))
            ->assertOk()
            ->assertSee('Connecting your Shopify store')
            ->assertSee('[TFA] Unauthorized Access. This store requires two-factor authentication.')
            ->assertSee('Manage account &rsaquo; Security', false)
            ->assertSee('Shopify opens the wrong store or account')
            ->assertSee('You don’t have permission to install apps', false)
            ->assertSee('Products or collections don’t show in your app', false);
    }

    // ---------- Item 2: every return that isn't a success ----------

    public function test_declined_on_shopify(): void
    {
        $this->startOnboarding();
        Http::fake();

        $this->assertBackOnTheStep(route('onboarding.shopify.callback', [
            'error' => 'access_denied',
            'error_description' => 'The user declined the installation',
            'shop' => 'acme.myshopify.com',
            'state' => session(ShopifyConnectFlow::SESSION_KEY)['state'],
        ]), Connect::DECLINED);

        $context = $this->assertLoggedReason('declined');
        $this->assertSame('access_denied', $context['error']);
        $this->assertSame($this->tenant->id, $context['tenant_id']);
        Http::assertNothingSent();
        $this->assertNoSecretsLogged();
    }

    public function test_another_shopify_error_is_explained_too(): void
    {
        $this->startOnboarding();
        Http::fake();

        $this->assertBackOnTheStep(route('onboarding.shopify.callback', ['error' => 'invalid_scope', 'shop' => 'acme.myshopify.com']), Connect::SHOPIFY_STOPPED);
        $this->assertSame('invalid_scope', $this->assertLoggedReason('shopify_error')['error']);
    }

    public function test_a_bad_state(): void
    {
        $this->startOnboarding();
        Http::fake();

        $this->assertBackOnTheStep($this->callbackUrl('acme.myshopify.com', 'forged-state'), Connect::EXPIRED);
        $this->assertLoggedReason('bad_state');
        Http::assertNothingSent();
        $this->assertNoSecretsLogged();
    }

    public function test_an_expired_attempt_shows_a_page_saying_how_to_start_again(): void
    {
        // No attempt in this browser's session: it timed out, or came back to another browser.
        $this->get($this->callbackUrl('acme.myshopify.com', 'some-state'))
            ->assertOk()
            ->assertSee('Your store isn’t connected yet', false)
            ->assertSee(e(Connect::EXPIRED), false)
            ->assertSee('Sign in to try again')
            ->assertDontSee('Oliv');

        $this->assertLoggedReason('no_attempt');
        $this->assertNull($this->tenant->fresh()->shopify_admin_token);
    }

    public function test_an_expired_attempt_for_a_signed_in_client_returns_to_their_shopify_connection(): void
    {
        $this->actingAs($this->owner())
            ->get($this->callbackUrl('acme.myshopify.com', 'some-state'))
            ->assertRedirect(StoreDetails::getUrl());

        $this->get(StoreDetails::getUrl())
            ->assertOk()
            ->assertSee('Last try didn’t finish', false)
            ->assertSee('Try again');
    }

    public function test_an_hmac_mismatch(): void
    {
        $state = $this->startOnboarding();
        Http::fake();

        $this->assertBackOnTheStep($this->callbackUrl('acme.myshopify.com', $state, secret: 'not-the-secret'), Connect::UNVERIFIED);
        $this->assertLoggedReason('hmac_mismatch');
        Http::assertNothingSent();
        $this->assertNoSecretsLogged();
    }

    public function test_a_shop_that_is_not_the_one_entered(): void
    {
        $state = $this->startOnboarding();
        Http::fake();

        $message = sprintf(Connect::WRONG_SHOP, 'acme.myshopify.com');
        $this->assertBackOnTheStep($this->callbackUrl('other-store.myshopify.com', $state), $message);
        $this->assertStringContainsString('acme.myshopify.com', $message);

        $context = $this->assertLoggedReason('wrong_shop');
        $this->assertSame('other-store.myshopify.com', $context['returned_shop']);
        $this->assertSame('acme.myshopify.com', $context['shop']);
        Http::assertNothingSent();
    }

    public function test_missing_scopes_after_install(): void
    {
        $state = $this->startOnboarding();
        $this->fakeShopify(scope: 'read_products');

        $this->assertBackOnTheStep($this->callbackUrl('acme.myshopify.com', $state), Connect::MISSING_ACCESS);

        $context = $this->assertLoggedReason('missing_scopes');
        $this->assertSame(['write_orders', 'unauthenticated_read_product_listings'], $context['missing_scopes']);
        // Shopify's own list was asked and agreed; no storefront access was made with the token.
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/admin/oauth/access_scopes.json') && $request->header('X-Shopify-Access-Token') === ['shpat_new']);
        Http::assertSentCount(2);
        $this->assertNoSecretsLogged();
    }

    public function test_the_token_exchange_failing(): void
    {
        $state = $this->startOnboarding();
        $this->fakeShopify(status: 400);

        $this->assertBackOnTheStep($this->callbackUrl('acme.myshopify.com', $state), Connect::TOKEN_FAILED);
        $this->assertLoggedReason('token_exchange_failed');
        $this->assertNoSecretsLogged();
    }

    public function test_try_again_after_a_failure_connects(): void
    {
        $this->startOnboarding();
        $this->get(route('onboarding.shopify.callback', ['error' => 'access_denied', 'shop' => 'acme.myshopify.com']));

        $this->fakeShopify();
        $state = $this->startOnboarding();
        $this->get($this->callbackUrl('acme.myshopify.com', $state))
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/template');

        $this->assertSame('shpat_new', $this->tenant->fresh()->shopify_admin_token);
    }

    public function test_a_signed_non_canonical_shop_is_stored_and_called_in_its_canonical_form(): void
    {
        $this->fakeShopify();
        $state = $this->startOnboarding();

        $this->get($this->callbackUrl('https://ACME.myshopify.com', $state))
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/template');

        $this->assertSame('acme.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
        Http::assertNotSent(fn ($request) => ! str_starts_with($request->url(), 'https://acme.myshopify.com/'));
    }

    // ---------- Portal reconnect ----------

    public function test_a_portal_reconnect_that_fails_returns_to_the_page_with_try_again_until_the_next_try(): void
    {
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_old', 'shopify_storefront_token' => 'sft_old'])->save();
        $this->actingAs($this->owner());
        $action = TestAction::make('reconnectShopify')->schemaComponent('shopify-connection.shopify-connection-actions', 'form');

        Livewire::test(StoreDetails::class)->callAction($action, data: ['shop_domain' => 'acme']);
        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'];
        $this->fakeShopify(scope: 'read_products');

        $response = $this->get($this->callbackUrl('acme.myshopify.com', $state))->assertRedirect(StoreDetails::getUrl());
        $this->assertContains('Shopify was not reconnected', array_column(session('filament.notifications', []), 'title'));
        $this->assertSame('portal', $this->assertLoggedReason('missing_scopes')['from']);
        $this->assertSame('shpat_old', $this->tenant->fresh()->shopify_admin_token);

        $this->get(StoreDetails::getUrl())
            ->assertOk()
            ->assertSee('Last try didn’t finish: '.e(Connect::MISSING_ACCESS), false)
            ->assertSee('Try again')
            ->assertDontSee('Reconnect Shopify</span>', false);

        // The next try clears it, and a success leaves the page as usual.
        $this->fakeShopify();
        Livewire::test(StoreDetails::class)->callAction($action, data: ['shop_domain' => 'acme']);
        $this->assertNull(session(ShopifyConnectFlow::FAILURE_KEY));
        $this->get($this->callbackUrl('acme.myshopify.com', session(ShopifyConnectFlow::SESSION_KEY)['state']))->assertRedirect(StoreDetails::getUrl());

        $this->get(StoreDetails::getUrl())->assertOk()->assertDontSee('Last try didn’t finish', false);
        $this->assertSame('shpat_new', $this->tenant->fresh()->shopify_admin_token);
    }

    public function test_a_declined_portal_reconnect_says_so_on_the_page(): void
    {
        $this->actingAs($this->owner());
        $action = TestAction::make('reconnectShopify')->schemaComponent('shopify-connection.shopify-connection-actions', 'form');

        Livewire::test(StoreDetails::class)->callAction($action, data: ['shop_domain' => 'acme']);

        $this->get(route('onboarding.shopify.callback', ['error' => 'access_denied', 'shop' => 'acme.myshopify.com']))
            ->assertRedirect(StoreDetails::getUrl());

        $this->get(StoreDetails::getUrl())->assertOk()->assertSee(e(Connect::DECLINED), false);
    }

    public function test_staff_see_the_failure_on_the_client_form(): void
    {
        $this->actingAs($this->makeStaff());
        $action = TestAction::make('reconnectShopify')->schemaComponent('shopify-connection.shopify-connection-actions', 'form');

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])->callAction($action, data: ['shop_domain' => 'acme']);
        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'];

        $this->get($this->callbackUrl('acme.myshopify.com', $state, secret: 'wrong'));

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertSee(e(Connect::UNVERIFIED), false)
            ->assertSee('Try again');
    }

    // ---------- Scopes ----------

    public function test_scopes_missing_from_the_token_answer_but_listed_by_shopify_connect(): void
    {
        $state = $this->startOnboarding();
        // The token answer leaves out the storefront scope; Shopify's access list has it.
        $this->fakeShopify(scope: 'read_products,write_orders', accessScopes: ['read_products', 'write_orders', 'unauthenticated_read_product_listings']);

        $this->get($this->callbackUrl('acme.myshopify.com', $state))
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/template');

        $this->assertSame('shpat_new', $this->tenant->fresh()->shopify_admin_token);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/admin/oauth/access_scopes.json'));
    }

    public function test_when_shopify_cannot_confirm_the_access_the_connect_is_kept_and_staff_are_told(): void
    {
        $state = $this->startOnboarding();
        $this->fakeShopify(scope: 'read_products,write_orders', accessScopes: null);

        $this->get($this->callbackUrl('acme.myshopify.com', $state))
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/template');

        $this->assertSame('shpat_new', $this->tenant->fresh()->shopify_admin_token);
        $warning = collect($this->logged)->first(fn (array $line): bool => $line['message'] === 'Shopify connect: access not confirmed, connect kept');
        $this->assertNotNull($warning);
        $this->assertSame('warning', $warning['level']);
        $this->assertSame(['unauthenticated_read_product_listings'], $warning['context']['unconfirmed_scopes']);
        // Staff alert: logged as critical and sent to staff in the admin panel.
        $this->assertTrue(collect($this->logged)->contains(fn (array $line): bool => $line['level'] === 'critical' && $line['message'] === 'Staff alert: Shopify access not confirmed'));
        $this->assertNoSecretsLogged();
    }

    public function test_the_token_answer_listing_everything_needs_no_second_call(): void
    {
        $state = $this->startOnboarding();
        // Write scopes stand in for their read scopes, as Shopify reports them.
        $this->fakeShopify(scope: 'write_products,write_orders,unauthenticated_read_product_listings');

        $this->get($this->callbackUrl('acme.myshopify.com', $state))->assertRedirectContains('/template');

        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/admin/oauth/access_scopes.json'));
    }

    public function test_a_write_scope_covers_its_read_scope(): void
    {
        $requested = ['read_products', 'read_orders', 'write_orders', 'unauthenticated_read_checkouts'];

        $this->assertSame([], ShopifyGrantedScopes::missingFrom($requested, ['write_products', 'write_orders', 'unauthenticated_write_checkouts']));
        $this->assertSame([], ShopifyGrantedScopes::missingFrom($requested, ['read_products', 'read_orders', 'write_orders', 'unauthenticated_read_checkouts']));
        $this->assertSame(['read_orders', 'write_orders', 'unauthenticated_read_checkouts'], ShopifyGrantedScopes::missingFrom($requested, ['read_products']));
        // A read scope never stands in for its write scope.
        $this->assertSame(['write_orders'], ShopifyGrantedScopes::missingFrom($requested, ['read_products', 'read_orders', 'unauthenticated_read_checkouts']));
        $this->assertSame(['read_products', 'unauthenticated_read_product_listings', 'unauthenticated_write_checkouts', 'unauthenticated_read_checkouts'],
            ShopifyGrantedScopes::expand(['read_products', 'unauthenticated_read_product_listings', 'unauthenticated_write_checkouts']));
    }
}
