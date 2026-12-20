<?php

namespace Tests\Feature\Filament;

use App\Enums\ShopifyConnectionState;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Middleware\RequireSetupFirst;
use App\Jobs\RegisterStoreWebhooks;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Shopify\ShopifyConnectFlow;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Feature\Filament\Concerns\SendsAppToYottoCode;
use Tests\TestCase;

/**
 * Card 6.3: clients reconnect Shopify from Store details (staff from the Client form) through the
 * onboarding OAuth flow; Shopify returns them to that page. The attempt is bound to the signed-in
 * user and their client; only the owner or staff may reconnect, and never to another client's shop.
 */
class ShopifyReconnectTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;
    use SendsAppToYottoCode;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // These clients are past setup; the Setup lock (card 8.2) is covered by SetupLockTest.
        $this->withoutMiddleware(RequireSetupFirst::class);

        // Not setUpPortal(): its catch-all Http::fake() would answer before the Shopify fakes below.
        $this->withoutVite();
        Http::preventStrayRequests();
        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        config()->set('services.shopify.client_id', 'platform-client-id');
        config()->set('services.shopify.client_secret', 'platform-secret');
        config()->set('services.shopify.api_version', '2025-10');
        config()->set('services.shopify.scopes', 'read_products,write_orders');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->tenant->forceFill([
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_old',
            'shopify_storefront_token' => 'sft_old',
            'shopify_admin_refresh_token' => 'shprt_old',
            'shopify_admin_token_expires_at' => now()->addHour(),
            'shopify_connected_at' => now()->subMonth(),
        ])->save();
    }

    private function user(string $role, ?Tenant $tenant = null): User
    {
        if ($role === 'super_admin') {
            return $this->makeStaff();
        }

        $user = User::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'name' => ucfirst($role),
            'email' => Str::random(8).'@'.$role.'.test',
            'password' => 'secret',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function action(): TestAction
    {
        return TestAction::make('reconnectShopify')->schemaComponent('shopify-connection.shopify-connection-actions', 'form');
    }

    private function callbackUrl(string $shop, string $state, string $code = 'auth-code'): string
    {
        $params = ['shop' => $shop, 'code' => $code, 'state' => $state, 'timestamp' => '1700000000'];
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), 'platform-secret');

        return route('onboarding.shopify.callback', $params);
    }

    private function fakeShopify(): void
    {
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => [
                'storefrontAccessToken' => ['accessToken' => 'sft_new'],
                'userErrors' => [],
            ]]]),
        ]);
    }

    /** Starts a reconnect from Store details as $user and returns the Shopify consent URL. */
    private function startFromStoreDetails(User $user, string $shop = 'acme'): string
    {
        $this->actingAs($user);

        $redirect = Livewire::test(StoreDetails::class)
            ->callAction($this->action(), data: ['shop_domain' => $shop])
            ->assertHasNoErrors()
            ->effects['redirect'] ?? null;

        $this->assertIsString($redirect);

        return $redirect;
    }

    private function notificationTitles(TestResponse $response): array
    {
        return array_column(session('filament.notifications', []), 'title');
    }

    // ---------- Page per role ----------

    public function test_the_owner_sees_the_connection_and_the_reconnect_button(): void
    {
        $this->actingAs($this->user('owner'))
            ->get(StoreDetails::getUrl())
            ->assertOk()
            ->assertSee('acme.myshopify.com')
            ->assertSee('Connected')
            ->assertSee('Reconnect Shopify')
            ->assertDontSee('Oliv')
            ->assertDontSee('Tenant');
    }

    public function test_an_admin_sees_the_connection_but_cannot_reconnect(): void
    {
        $this->actingAs($this->user('admin'));

        $this->get(StoreDetails::getUrl())
            ->assertOk()
            ->assertSee('acme.myshopify.com')
            ->assertSee('Only your account owner can reconnect Shopify.')
            ->assertDontSee('Reconnect Shopify');

        $this->assertCannotReconnect();
    }

    public function test_editors_cannot_open_store_details(): void
    {
        $this->actingAs($this->user('editor'))->get(StoreDetails::getUrl())->assertForbidden();
    }

    public function test_staff_reconnect_from_the_client_form(): void
    {
        $this->actingAs($this->user('super_admin'));

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertSee('Reconnect Shopify');

        $redirect = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction($this->action(), data: ['shop_domain' => 'acme'])
            ->effects['redirect'] ?? null;

        $this->assertStringStartsWith('https://acme.myshopify.com/admin/oauth/authorize', (string) $redirect);
        $this->assertSame(TenantResource::getUrl('edit', ['record' => $this->tenant]), session(ShopifyConnectFlow::SESSION_KEY)['return_url']);
    }

    public function test_the_client_form_shows_no_reconnect_to_clients(): void
    {
        $this->actingAs($this->user('owner'))
            ->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertDontSee('Reconnect Shopify');
    }

    public function test_connection_states(): void
    {
        $this->assertSame(ShopifyConnectionState::Connected, $this->tenant->shopifyConnectionState());

        $this->tenant->forceFill(['shopify_storefront_token' => null])->save();
        $this->assertSame(ShopifyConnectionState::NeedsReconnect, $this->tenant->fresh()->shopifyConnectionState());

        $this->tenant->forceFill(['shopify_storefront_token' => 'sft', 'shopify_admin_refresh_token' => null, 'shopify_admin_token_expires_at' => now()->subMinute()])->save();
        $this->assertSame(ShopifyConnectionState::NeedsReconnect, $this->tenant->fresh()->shopifyConnectionState());

        $this->tenant->forceFill(['shopify_shop_domain' => null])->save();
        $this->assertSame(ShopifyConnectionState::NotConnected, $this->tenant->fresh()->shopifyConnectionState());

        $this->actingAs($this->user('owner'))
            ->get(StoreDetails::getUrl())
            ->assertSee('Not connected')
            ->assertSee('Connect Shopify');
    }

    // ---------- Starting and finishing a reconnect ----------

    public function test_reconnect_starts_oauth_bound_to_the_user_and_client(): void
    {
        $owner = $this->user('owner');
        $url = $this->startFromStoreDetails($owner, 'https://acme.myshopify.com/admin');

        $this->assertStringStartsWith('https://acme.myshopify.com/admin/oauth/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(route('onboarding.shopify.callback'), $query['redirect_uri']);

        $this->assertSame([
            'state' => $query['state'],
            'tenant_id' => $this->tenant->id,
            'shop' => 'acme.myshopify.com',
            'user_id' => $owner->id,
            'return_url' => StoreDetails::getUrl(),
        ], session(ShopifyConnectFlow::SESSION_KEY));
    }

    public function test_the_callback_returns_to_store_details_and_registers_webhooks(): void
    {
        Queue::fake();
        $this->fakeShopify();
        $this->startFromStoreDetails($this->user('owner'));
        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'];

        $response = $this->get($this->callbackUrl('acme.myshopify.com', $state))
            ->assertRedirect(StoreDetails::getUrl());

        $this->assertContains('Shopify reconnected', $this->notificationTitles($response));
        $tenant = $this->tenant->fresh();
        $this->assertSame('shpat_new', $tenant->shopify_admin_token);
        $this->assertSame('sft_new', $tenant->shopify_storefront_token);
        $this->assertTrue($tenant->shopify_connected_at->isToday());
        Queue::assertPushed(RegisterStoreWebhooks::class, fn ($job) => $job->tenantId === $this->tenant->id);
        $this->assertNull(session(ShopifyConnectFlow::SESSION_KEY));
    }

    public function test_reconnecting_to_a_new_store_moves_the_app_to_it(): void
    {
        Queue::fake();
        $this->fakeShopify();
        $this->startFromStoreDetails($this->user('owner'), 'acme-new');

        $this->get($this->callbackUrl('acme-new.myshopify.com', session(ShopifyConnectFlow::SESSION_KEY)['state']))
            ->assertRedirect(StoreDetails::getUrl());

        $this->assertSame('acme-new.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
    }

    public function test_a_tampered_state_returns_to_store_details_and_changes_nothing(): void
    {
        $this->fakeShopify();
        $this->startFromStoreDetails($this->user('owner'));

        $response = $this->get($this->callbackUrl('acme.myshopify.com', 'forged-state'))
            ->assertRedirect(StoreDetails::getUrl());

        $this->assertContains('Shopify was not reconnected', $this->notificationTitles($response));
        $this->assertSame('shpat_old', $this->tenant->fresh()->shopify_admin_token);
        Http::assertNothingSent();
    }

    public function test_a_different_shop_than_the_one_started_is_rejected(): void
    {
        $this->fakeShopify();
        $this->startFromStoreDetails($this->user('owner'));
        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'];

        $this->get($this->callbackUrl('attacker.myshopify.com', $state))->assertRedirect(StoreDetails::getUrl());

        $this->assertSame('acme.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
        Http::assertNothingSent();
    }

    public function test_another_user_cannot_finish_a_reconnect_someone_else_started(): void
    {
        $this->fakeShopify();
        $this->startFromStoreDetails($this->user('owner'));
        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'];

        // Another client's owner, in the same browser session, finishes the attempt.
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $response = $this->actingAs($this->user('owner', $other))
            ->get($this->callbackUrl('acme.myshopify.com', $state))
            ->assertRedirect(StoreDetails::getUrl());

        $this->assertContains('Shopify was not reconnected', $this->notificationTitles($response));
        $this->assertSame('shpat_old', $this->tenant->fresh()->shopify_admin_token);
        Http::assertNothingSent();
    }

    public function test_the_owner_cannot_reconnect_another_clients_store_bound_session(): void
    {
        // A session forged to name another client is refused: the owner may not reconnect it.
        $this->fakeShopify();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $owner = $this->user('owner');

        $this->actingAs($owner)
            ->withSession([ShopifyConnectFlow::SESSION_KEY => [
                'state' => 'state123', 'tenant_id' => $other->id, 'shop' => 'acme.myshopify.com',
                'user_id' => $owner->id, 'return_url' => StoreDetails::getUrl(),
            ]])
            ->get($this->callbackUrl('acme.myshopify.com', 'state123'))
            ->assertRedirect(StoreDetails::getUrl());

        $this->assertNull($other->fresh()->shopify_admin_token);
        Http::assertNothingSent();
    }

    public function test_a_shop_another_active_client_uses_is_refused_at_start_and_on_callback(): void
    {
        $this->fakeShopify();
        Tenant::create(['name' => 'Rival', 'status' => 'active'])->forceFill(['shopify_shop_domain' => 'Rival.myshopify.com'])->save();
        $owner = $this->user('owner');

        $this->actingAs($owner);
        Livewire::test(StoreDetails::class)
            ->callAction($this->action(), data: ['shop_domain' => 'rival'])
            ->assertNotified('Shopify was not reconnected')
            ->assertNoRedirect();
        $this->assertNull(session(ShopifyConnectFlow::SESSION_KEY));

        // Started before the other client took the shop: the callback checks again.
        $this->withSession([ShopifyConnectFlow::SESSION_KEY => [
            'state' => 'state123', 'tenant_id' => $this->tenant->id, 'shop' => 'rival.myshopify.com',
            'user_id' => $owner->id, 'return_url' => StoreDetails::getUrl(),
        ]])->get($this->callbackUrl('rival.myshopify.com', 'state123'))->assertRedirect(StoreDetails::getUrl());

        $this->assertSame('acme.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
        Http::assertNothingSent();
    }

    public function test_editors_and_admins_cannot_start_a_reconnect(): void
    {
        $this->actingAs($this->user('editor'));
        Livewire::test(StoreDetails::class)->assertForbidden();

        $this->actingAs($this->user('admin'));
        $this->assertCannotReconnect();

        $this->assertNull(session(ShopifyConnectFlow::SESSION_KEY));
    }

    /** The action isn't on the page for the signed-in user: calling it anyway starts nothing. */
    private function assertCannotReconnect(): void
    {
        try {
            Livewire::test(StoreDetails::class)
                ->callAction($this->action(), data: ['shop_domain' => 'attacker'])
                ->assertNoRedirect();
        } catch (ActionNotResolvableException) {
            // Hidden actions can't be resolved at all.
        }

        $this->assertNull(session(ShopifyConnectFlow::SESSION_KEY));
    }

    public function test_an_invalid_address_is_explained(): void
    {
        $this->actingAs($this->user('owner'));

        Livewire::test(StoreDetails::class)
            ->callAction($this->action(), data: ['shop_domain' => 'acme.com'])
            ->assertNotified('Shopify was not reconnected')
            ->assertNoRedirect();
    }

    public function test_onboarding_connect_still_continues_onboarding(): void
    {
        Queue::fake();
        $this->fakeShopify();
        $new = Tenant::create(['name' => 'Newcomer', 'status' => 'active']);

        $this->post(ShopifyOnboardingController::signedConnectUrl($new), ['shop_domain' => 'newcomer'])
            ->assertRedirectContains('https://newcomer.myshopify.com/admin/oauth/authorize');
        $this->assertArrayNotHasKey('return_url', session(ShopifyConnectFlow::SESSION_KEY));

        $this->get($this->callbackUrl('newcomer.myshopify.com', session(ShopifyConnectFlow::SESSION_KEY)['state']))
            ->assertRedirectContains('/onboarding/'.$new->id.'/template');
    }

    // ---------- Card 10.12: after submitting, the same store only ----------

    public function test_after_submitting_the_reconnect_button_shows_only_to_fix_a_broken_connection(): void
    {
        $owner = $this->user('owner');
        $this->sendAppToYottoCode($this->tenant, $owner);
        $this->actingAs($owner);

        $this->get(StoreDetails::getUrl())->assertOk()
            ->assertSee('Sent to YottoCode')
            ->assertDontSee('Reconnect Shopify');

        $this->tenant->forceFill(['shopify_admin_token' => null])->save();
        $owner->unsetRelation('tenant');

        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Reconnect Shopify');
    }

    public function test_after_submitting_a_broken_connection_reconnects_the_same_store_but_never_another(): void
    {
        Queue::fake();
        $this->fakeShopify();
        $owner = $this->user('owner');
        $this->sendAppToYottoCode($this->tenant, $owner);
        $this->tenant->forceFill(['shopify_admin_token' => null])->save();
        $this->actingAs($owner);

        Livewire::test(StoreDetails::class)
            ->callAction($this->action(), data: ['shop_domain' => 'acme-new'])
            ->assertNotified('Shopify was not reconnected')
            ->assertNoRedirect();
        $this->assertNull(session(ShopifyConnectFlow::SESSION_KEY));

        $this->startFromStoreDetails($owner, 'acme');
        $this->get($this->callbackUrl('acme.myshopify.com', session(ShopifyConnectFlow::SESSION_KEY)['state']))
            ->assertRedirect(StoreDetails::getUrl());

        $tenant = $this->tenant->fresh();
        $this->assertSame('acme.myshopify.com', $tenant->shopify_shop_domain);
        $this->assertSame('shpat_new', $tenant->shopify_admin_token);
    }

    public function test_the_callback_refuses_a_different_store_once_the_app_was_sent(): void
    {
        $this->fakeShopify();
        $owner = $this->user('owner');

        // Started before submitting, finished after.
        $this->startFromStoreDetails($owner, 'acme-new');
        $state = session(ShopifyConnectFlow::SESSION_KEY)['state'];
        $this->sendAppToYottoCode($this->tenant, $owner);

        $response = $this->get($this->callbackUrl('acme-new.myshopify.com', $state))->assertRedirect(StoreDetails::getUrl());

        $this->assertContains('Shopify was not reconnected', $this->notificationTitles($response));
        $this->assertSame('acme.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
        Http::assertNothingSent();
    }

    public function test_the_sign_up_connect_refuses_a_different_store_once_the_app_was_sent(): void
    {
        $this->sendAppToYottoCode($this->tenant, $this->user('owner'));
        $this->tenant->forceFill(['shopify_admin_token' => null])->save();

        $this->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'acme-new'])
            ->assertSessionHasErrors(['shop_domain' => sprintf(ShopifyConnectFlow::OTHER_SHOP_CLOSED, 'acme.myshopify.com', 'acme.myshopify.com')]);

        $this->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'acme'])
            ->assertRedirectContains('https://acme.myshopify.com/admin/oauth/authorize');
    }

    /** QA: a domain saved as typed ("https://Acme.myshopify.com", "acme") is still the same store. */
    public function test_a_domain_saved_as_typed_reconnects_to_the_same_store_and_refuses_another(): void
    {
        $owner = $this->user('owner');
        $this->sendAppToYottoCode($this->tenant, $owner);

        foreach (['https://Acme.myshopify.com/', 'acme', ' ACME.myshopify.com '] as $saved) {
            $this->tenant->forceFill(['shopify_shop_domain' => $saved, 'shopify_admin_token' => null])->save();
            $tenant = $this->tenant->fresh();

            $this->assertFalse(ShopifyConnectFlow::otherShopRefused($tenant, 'acme.myshopify.com', $owner), $saved);
            $this->assertTrue(ShopifyConnectFlow::otherShopRefused($tenant, 'acme-new.myshopify.com', $owner), $saved);

            session()->forget(ShopifyConnectFlow::SESSION_KEY);
            $this->assertStringStartsWith(
                'https://acme.myshopify.com/admin/oauth/authorize',
                app(ShopifyConnectFlow::class)->begin(session()->driver(), $tenant, 'acme', $owner, StoreDetails::getUrl()),
            );
        }

        $this->assertSame(
            sprintf(ShopifyConnectFlow::OTHER_SHOP_CLOSED, 'acme.myshopify.com', 'acme.myshopify.com'),
            ShopifyConnectFlow::otherShopMessage($this->tenant->fresh()),
        );
    }

    public function test_staff_save_the_shop_domain_as_the_connect_flow_stores_it(): void
    {
        $this->actingAs($this->user('super_admin'));

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->fillForm(['shopify_shop_domain' => 'https://Acme-Two.myshopify.com/admin'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('acme-two.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
    }

    public function test_staff_may_still_move_a_sent_app_to_another_store(): void
    {
        $this->sendAppToYottoCode($this->tenant, $this->user('owner'));
        $this->actingAs($this->user('super_admin'));

        $redirect = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction($this->action(), data: ['shop_domain' => 'acme-new'])
            ->effects['redirect'] ?? null;

        $this->assertStringStartsWith('https://acme-new.myshopify.com/admin/oauth/authorize', (string) $redirect);
    }
}
