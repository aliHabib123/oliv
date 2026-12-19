<?php

namespace Tests\Feature\Commerce;

use App\Jobs\RegisterStoreWebhooks;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\UnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.14: a client's store is subscribed, through CommerceProvider, to the webhooks YottoCode
 * handles when the client connects it and again on reconnect, without duplicates.
 */
class StoreWebhookRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://portal.yottocode.test/api/webhooks/shopify/';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://portal.yottocode.test']);
        Http::preventStrayRequests();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
    }

    private static function existing(array $nodes): array
    {
        return ['data' => ['webhookSubscriptions' => ['nodes' => $nodes]]];
    }

    private static function ok(string $root): array
    {
        return ['data' => [$root => ['webhookSubscription' => ['id' => 'gid://shopify/WebhookSubscription/9'], 'userErrors' => []]]];
    }

    /**
     * @return list<array{query: string, variables: array}>
     */
    private function graphqlCalls(): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (HttpRequest $request) => $request->url() === 'https://acme.myshopify.com/admin/api/2025-10/graphql.json')
            ->map(fn (HttpRequest $request) => ['query' => $request['query'], 'variables' => $request['variables'] ?? [], 'token' => $request->header('X-Shopify-Access-Token')[0] ?? null])
            ->values()
            ->all();
    }

    public function test_missing_subscriptions_are_created_moved_or_kept(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::sequence()
            ->push(self::existing([
                ['id' => 'gid://shopify/WebhookSubscription/1', 'topic' => 'ORDERS_CREATE', 'uri' => self::BASE.'orders/create'],
                ['id' => 'gid://shopify/WebhookSubscription/2', 'topic' => 'CHECKOUTS_CREATE', 'uri' => 'https://portal.oldhost.test/api/webhooks/shopify/checkouts/create'],
            ]))
            ->push(self::ok('webhookSubscriptionUpdate'))
            ->push(self::ok('webhookSubscriptionCreate')),
        ]);

        $topics = app(CommerceManager::class)->forTenant($this->tenant)->registerWebhooks();

        $this->assertSame(['checkouts/create', 'checkouts/update', 'orders/create'], $topics);

        $calls = $this->graphqlCalls();
        $this->assertCount(3, $calls);
        $this->assertStringContainsString('webhookSubscriptions(', $calls[0]['query']);
        $this->assertSame(['CHECKOUTS_CREATE', 'CHECKOUTS_UPDATE', 'ORDERS_CREATE'], $calls[0]['variables']['topics']);
        $this->assertSame('shpat_static', $calls[0]['token']);

        $this->assertStringContainsString('webhookSubscriptionUpdate(', $calls[1]['query']);
        $this->assertSame('gid://shopify/WebhookSubscription/2', $calls[1]['variables']['id']);
        $this->assertSame(['uri' => self::BASE.'checkouts/create', 'format' => 'JSON'], $calls[1]['variables']['webhookSubscription']);

        $this->assertStringContainsString('webhookSubscriptionCreate(', $calls[2]['query']);
        $this->assertSame('CHECKOUTS_UPDATE', $calls[2]['variables']['topic']);
        $this->assertSame(['uri' => self::BASE.'checkouts/update', 'format' => 'JSON'], $calls[2]['variables']['webhookSubscription']);
    }

    public function test_registering_again_changes_nothing(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::response(self::existing([
            ['id' => 'gid://shopify/WebhookSubscription/1', 'topic' => 'ORDERS_CREATE', 'uri' => self::BASE.'orders/create'],
            ['id' => 'gid://shopify/WebhookSubscription/2', 'topic' => 'CHECKOUTS_CREATE', 'uri' => self::BASE.'checkouts/create'],
            ['id' => 'gid://shopify/WebhookSubscription/3', 'topic' => 'CHECKOUTS_UPDATE', 'uri' => self::BASE.'checkouts/update'],
        ]))]);

        app(CommerceManager::class)->forTenant($this->tenant)->registerWebhooks();
        app(CommerceManager::class)->forTenant($this->tenant)->registerWebhooks();

        $calls = $this->graphqlCalls();
        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertStringNotContainsString('mutation', $call['query']);
        }
    }

    public function test_a_concurrent_duplicate_counts_as_registered_but_other_errors_fail(): void
    {
        $taken = ['data' => ['webhookSubscriptionCreate' => ['webhookSubscription' => null, 'userErrors' => [['field' => ['webhookSubscription', 'callbackUrl'], 'message' => 'Address for this topic has already been taken']]]]];

        Http::fake(['acme.myshopify.com/*' => Http::sequence()
            ->push(self::existing([]))
            ->push($taken)->push($taken)->push($taken)
            ->push(self::existing([]))
            ->push(['data' => ['webhookSubscriptionCreate' => ['webhookSubscription' => null, 'userErrors' => [['field' => ['webhookSubscription'], 'message' => 'Address is not allowed']]]]]),
        ]);

        $provider = app(CommerceManager::class)->forTenant($this->tenant);
        $provider->registerWebhooks();

        $this->expectException(CommerceException::class);
        $provider->registerWebhooks();
    }

    public function test_connecting_the_store_queues_the_registration(): void
    {
        Bus::fake([RegisterStoreWebhooks::class]);
        config(['services.shopify.client_id' => 'cid', 'services.shopify.client_secret' => 'secret']);
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => ['storefrontAccessToken' => ['accessToken' => 'sft_new'], 'userErrors' => []]]]),
        ]);

        $client = Tenant::create(['name' => 'New', 'status' => 'active']);
        $params = ['code' => 'auth-code', 'shop' => 'new.myshopify.com', 'state' => 'state123', 'timestamp' => '1700000000'];
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), 'secret');

        $this->withSession(['shopify_oauth' => ['state' => 'state123', 'tenant_id' => $client->id, 'shop' => 'new.myshopify.com']])
            ->get(route('onboarding.shopify.callback', $params))
            ->assertRedirect();

        Bus::assertDispatched(RegisterStoreWebhooks::class, fn (RegisterStoreWebhooks $job) => $job->tenantId === $client->id);
    }

    public function test_the_job_registers_through_the_commerce_layer(): void
    {
        $fake = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $fake);
        $this->tenant->update(['commerce_platform' => 'fake']);

        RegisterStoreWebhooks::dispatch($this->tenant->id);
        RegisterStoreWebhooks::dispatch($this->tenant->id);

        $this->assertSame(2, $fake->webhookRegistrations);
    }

    public function test_a_store_error_never_breaks_the_caller_and_staff_hear_when_retries_run_out(): void
    {
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'secret']);
        $staff->assignRole('super_admin');

        $failing = new class extends FakeCommerceProvider
        {
            public function registerWebhooks(): array
            {
                throw new UnavailableException('Store unavailable.');
            }
        };
        app(CommerceManager::class)->extend('fake', fn () => $failing);
        $this->tenant->update(['commerce_platform' => 'fake']);

        // Sync queue: the first attempt is released for a retry, nothing is thrown.
        RegisterStoreWebhooks::dispatch($this->tenant->id);
        $this->assertSame(0, $staff->notifications()->count());

        $job = new RegisterStoreWebhooks($this->tenant->id);
        $job->failed(new UnavailableException('Store unavailable.'));

        $this->assertSame('Store webhooks not registered', $staff->notifications()->sole()->data['title']);
    }

    public function test_the_command_registers_every_connected_client(): void
    {
        $fake = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $fake);
        $this->tenant->update(['commerce_platform' => 'fake']);
        Tenant::create(['name' => 'Not connected', 'status' => 'active', 'commerce_platform' => 'fake']);

        $this->artisan('commerce:register-webhooks')->assertSuccessful();
        $this->artisan('commerce:register-webhooks', ['--client' => $this->tenant->id])->assertSuccessful();

        $this->assertSame(2, $fake->webhookRegistrations);
    }
}
