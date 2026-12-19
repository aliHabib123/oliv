<?php

namespace Tests\Feature\SignIn;

use App\Jobs\CheckStoreSignIn;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\ClientStoreReset;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreSignIn;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 8.12: whether the client's store has its own sign-in page (Shopify's new customer accounts)
 * is read through the commerce layer on connect and nightly, and stored on the client.
 */
class StoreSignInDetectionTest extends TestCase
{
    use RefreshDatabase;

    private FakeCommerceProvider $store;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new FakeCommerceProvider;
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
    }

    public function test_the_job_stores_the_store_sign_in_on_the_client(): void
    {
        $this->store->signIn = new StoreSignIn(true, null, 'shop.123.yottocode');

        CheckStoreSignIn::dispatchSync($this->tenant->id);

        $settings = SignInSettings::for($this->tenant);
        $this->assertTrue($settings->exists);
        $this->assertTrue($settings->store_hosted_sign_in);
        $this->assertSame(SignInSettings::PATH_STORE, $settings->path());
        $this->assertSame('shop.123.yottocode', $settings->store_callback_scheme);
        $this->assertNull($settings->store_sign_in_methods);
        $this->assertNotNull($settings->store_checked_at);
    }

    public function test_the_nightly_check_updates_every_connected_client_and_keeps_the_last_answer_on_errors(): void
    {
        $this->artisan('commerce:check-sign-in')->assertSuccessful();
        $this->assertSame(SignInSettings::PATH_OURS, SignInSettings::for($this->tenant)->path());

        // The store moved to new customer accounts.
        $this->store->signIn = new StoreSignIn(true, ['google', 'apple']);
        $this->artisan('commerce:check-sign-in')->assertSuccessful();
        $settings = SignInSettings::for($this->tenant);
        $this->assertSame(SignInSettings::PATH_STORE, $settings->path());
        $this->assertSame(['google', 'apple'], $settings->store_sign_in_methods);

        // The store can't be asked: the last answer stays.
        $this->store->signIn = null;
        $this->artisan('commerce:check-sign-in')->assertFailed();
        $this->assertSame(SignInSettings::PATH_STORE, SignInSettings::for($this->tenant)->path());

        // A client without a store is skipped.
        $other = Tenant::create(['name' => 'No store', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store->signIn = new StoreSignIn(false);
        $this->artisan('commerce:check-sign-in')->assertSuccessful();
        $this->assertFalse(SignInSettings::for($other)->exists);
    }

    public function test_the_check_runs_nightly(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'commerce:check-sign-in'));

        $this->assertNotNull($event);
        $this->assertSame('0 3 * * *', $event->expression);
    }

    public function test_connecting_the_store_queues_the_check(): void
    {
        Bus::fake([CheckStoreSignIn::class]);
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

        Bus::assertDispatched(CheckStoreSignIn::class, fn (CheckStoreSignIn $job) => $job->tenantId === $client->id);
    }

    public function test_shopify_new_customer_accounts_are_the_store_sign_in(): void
    {
        $this->tenant->update(['commerce_platform' => 'shopify']);
        $version = 'NEW_CUSTOMER_ACCOUNTS';
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$version) {
            $this->assertStringContainsString('/admin/api/', $request->url());
            $this->assertStringContainsString('customerAccountsV2', $request['query']);

            return Http::response(['data' => ['shop' => ['id' => 'gid://shopify/Shop/548380009', 'customerAccountsV2' => ['customerAccountsVersion' => $version]]]]);
        });

        $provider = app(CommerceManager::class)->forTenant($this->tenant);

        $this->assertEquals(new StoreSignIn(true, null, 'shop.548380009.yottocode'), $provider->storeSignIn());

        $version = 'CLASSIC';
        $this->assertFalse($provider->storeSignIn()->hosted);

        $version = null;
        $this->expectException(CommerceException::class);
        $provider->storeSignIn();
    }

    public function test_a_store_reset_removes_the_sign_in_settings(): void
    {
        $this->assertContains('sign_in_settings', ClientStoreReset::TABLES);
    }
}
