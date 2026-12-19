<?php

namespace Tests\Feature;

use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Jobs\RegisterStoreWebhooks;
use App\Models\ShopperDataRequest;
use App\Models\Tenant;
use App\Services\Shopify\ShopifyOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 3.16: connecting through OAuth (the platform app) clears a leftover custom app's
 * credentials, so the platform-signed webhooks reach the client again; staff entering a custom
 * app's credentials record the connect time, like OAuth, for the repeated shop/redact check.
 */
class ShopifyConnectionStateTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const PLATFORM_SECRET = 'platform-secret';

    private const SHOP = 'mystore.myshopify.com';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.shopify.client_id', 'platform-client-id');
        config()->set('services.shopify.client_secret', self::PLATFORM_SECRET);
        config()->set('services.shopify.api_version', '2025-10');
        config()->set('services.shopify.scopes', 'read_products,write_orders');
    }

    private function webhook(string $secret): TestResponse
    {
        $body = json_encode(['shop_id' => 1, 'shop_domain' => self::SHOP, 'customer' => ['id' => 7, 'email' => 'sara@example.com']]);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => self::SHOP,
            'HTTP_X_SHOPIFY_TOPIC' => 'customers/data_request',
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => (string) Str::uuid(),
        ];

        return $this->call('POST', '/api/webhooks/shopify/customers/data_request', [], [], [], $server, $body);
    }

    private function connectThroughOAuth(Tenant $tenant)
    {
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => ['storefrontAccessToken' => ['accessToken' => 'sft_new'], 'userErrors' => []]]]),
        ]);

        $params = ['shop' => self::SHOP, 'code' => 'auth-code', 'state' => 'state123', 'timestamp' => '1700000000'];
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), self::PLATFORM_SECRET);

        return $this->withSession(['shopify_oauth' => ['state' => 'state123', 'tenant_id' => $tenant->id, 'shop' => self::SHOP]])
            ->get(route('onboarding.shopify.callback', $params));
    }

    public function test_an_oauth_connect_clears_a_leftover_custom_app_secret_so_platform_webhooks_are_accepted(): void
    {
        Queue::fake();
        $tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => self::SHOP,
            'shopify_client_id' => 'custom-client-id',
            'shopify_client_secret' => 'custom-secret',
        ]);

        // The platform app's signature doesn't speak for a client with its own secret: nothing recorded.
        $this->webhook(self::PLATFORM_SECRET);
        $this->assertSame(0, ShopperDataRequest::where('tenant_id', $tenant->id)->count());

        $this->connectThroughOAuth($tenant)->assertRedirect();

        $tenant->refresh();
        $this->assertSame('shpat_new', $tenant->shopify_admin_token);
        $this->assertNull($tenant->shopify_client_secret);
        $this->assertNull($tenant->shopify_client_id);
        $this->assertNotNull($tenant->shopify_connected_at);
        Queue::assertPushed(RegisterStoreWebhooks::class);

        $this->webhook(self::PLATFORM_SECRET)->assertOk();
        $this->webhook('custom-secret')->assertUnauthorized();
        $this->assertSame(1, ShopperDataRequest::where('tenant_id', $tenant->id)->count());
    }

    public function test_custom_app_credentials_entered_by_staff_record_the_connect_time(): void
    {
        $this->setUpPortal();
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->assertNull($tenant->shopify_connected_at);
        $this->actingAs($this->makeStaff());

        $this->travelTo(now()->subDays(2));
        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->fillForm(['shopify_shop_domain' => self::SHOP, 'shopify_client_id' => 'custom-client-id', 'shopify_client_secret' => 'custom-secret'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->travelBack();

        $connectedAt = $tenant->fresh()->shopify_connected_at;
        $this->assertNotNull($connectedAt);
        $this->assertTrue($connectedAt->lessThan(now()->subDay()));

        // Other edits and token refreshes are not a reconnect.
        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->fillForm(['name' => 'Acme Store'])
            ->call('save')
            ->assertHasNoFormErrors();
        app(ShopifyOAuthService::class)->storeCredentials($tenant->fresh(), self::SHOP, ['access_token' => 'shpat_refreshed', 'expires_in' => 3600, 'refresh_token' => 'shprt_2'], null);
        $this->assertEquals($connectedAt, $tenant->fresh()->shopify_connected_at);

        // New custom app credentials: connected again.
        Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()])
            ->fillForm(['shopify_client_secret' => 'rotated-secret'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($tenant->fresh()->shopify_connected_at->greaterThan($connectedAt));
    }

    public function test_a_client_without_its_own_secret_gets_no_connect_time_from_a_staff_edit(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);

        $tenant->update(['shopify_shop_domain' => self::SHOP]);

        $this->assertNull($tenant->fresh()->shopify_connected_at);
    }
}
