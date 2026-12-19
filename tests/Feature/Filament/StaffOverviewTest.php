<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Filament\Widgets\ClientSalesStats;
use App\Filament\Widgets\StaffClientsNeedingAttention;
use App\Filament\Widgets\StaffClientStats;
use App\Filament\Widgets\StaffOnboardingFunnel;
use App\Models\AppConfiguration;
use App\Models\CheckoutSession;
use App\Models\HomeTab;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\AppStatusChanger;
use App\Services\Overview\StaffOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 3.3: the staff Overview. Client tiles, the onboarding funnel (read from what each
 * onboarding step saves) and clients needing attention, each with its reason.
 */
class StaffOverviewTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private ?int $packageId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $this->actingAs($this->makeStaff());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * A client that finished $done onboarding steps (0..5), as the wizard saves them.
     */
    private function client(string $name, int $done, string $status = 'active', ?string $subscription = 'active', int $ageDays = 10, bool $publishedHome = true): Tenant
    {
        $tenant = Tenant::create(['name' => $name, 'status' => $status]);
        DB::table('tenants')->where('id', $tenant->id)->update(['created_at' => now()->subDays($ageDays)]);

        if ($done >= 1) {
            $tenant->forceFill(['shopify_shop_domain' => Str::slug($name).'.myshopify.com', 'shopify_admin_token' => 'token'])->save();
        }

        $config = [];
        if ($done >= 2) {
            $config['onboarding'] = ['template' => ['preset_id' => 1]];
        }
        if ($done >= 3) {
            $config['basic'] = ['app_name' => $name];
        }
        if ($done >= 4) {
            $config['categories'] = ['collection_ids' => ['gid://shopify/Collection/1']];
        }
        if ($done >= 5) {
            $config['onboarding'] = [...$config['onboarding'], 'completed_at' => now()->subDays(1)->toIso8601String()];
        }
        if ($config !== []) {
            AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => $config]);
        }

        if ($subscription !== null) {
            Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $this->packageId(), 'status' => $subscription, 'subscribed_at' => now()]);
        }

        if ($done >= 5 && $publishedHome) {
            HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active', 'sections' => []]);
        }

        return $tenant->fresh();
    }

    private function packageId(): int
    {
        return $this->packageId ??= Package::create(['name' => 'Starter', 'is_active' => true])->id;
    }

    private function failedSession(Tenant $tenant, string $reason, string $at): void
    {
        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_FAILED,
            'failure_reason' => $reason,
            'amount' => 10,
            'currency' => 'AED',
            'customer_email' => 'shopper@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => [],
            'line_items' => [],
        ]);
        DB::table('checkout_sessions')->where('id', $session->id)->update(['updated_at' => Carbon::parse($at)]);
    }

    /** @return array<string, list<string>> client name => reason keys */
    private function attention(): array
    {
        Cache::forget(StaffOverview::ATTENTION_KEY);

        return collect(app(StaffOverview::class)->needingAttention())
            ->mapWithKeys(fn (array $row): array => [$row['name'] => array_column($row['reasons'], 'key')])
            ->all();
    }

    // ---------- Page and access ----------

    public function test_staff_open_the_overview_with_the_staff_widgets(): void
    {
        $this->get('/admin')
            ->assertOk()
            ->assertSeeLivewire(StaffClientStats::class)
            ->assertSeeLivewire(StaffOnboardingFunnel::class)
            ->assertSeeLivewire(StaffClientsNeedingAttention::class)
            ->assertDontSeeLivewire(ClientSalesStats::class)
            ->assertDontSee('Last 30 days');
    }

    /** @return array<string, array{string}> */
    public static function clientRoles(): array
    {
        return ['owner' => ['owner'], 'admin' => ['admin'], 'editor' => ['editor']];
    }

    #[DataProvider('clientRoles')]
    public function test_staff_widgets_are_staff_only(string $role): void
    {
        $user = $this->makeClient();
        $user->syncRoles([$role]);
        $this->actingAs($user);

        $this->get('/admin')
            ->assertOk()
            ->assertDontSeeLivewire(StaffClientStats::class)
            ->assertDontSeeLivewire(StaffOnboardingFunnel::class)
            ->assertDontSeeLivewire(StaffClientsNeedingAttention::class)
            ->assertDontSee('Clients needing attention');

        foreach ([StaffClientStats::class, StaffOnboardingFunnel::class, StaffClientsNeedingAttention::class] as $widget) {
            $this->assertFalse($widget::canView());
            Livewire::test($widget)->assertForbidden();
        }
    }

    // ---------- Client tiles ----------

    public function test_client_tiles(): void
    {
        $this->client('Live one', 5);
        $this->client('Live two', 5);
        $this->client('Done, no subscription', 5, subscription: null);
        $this->client('Done, cancelled plan', 5, status: 'cancelled', subscription: 'cancelled');
        $this->client('Onboarding A', 1);
        $this->client('Onboarding B', 3, subscription: 'pending_payment');
        $this->client('Not paid', 0, status: 'pending_payment', subscription: 'pending_payment');
        $this->client('Suspended live', 5, status: 'suspended');
        $this->client('Suspended new', 0, status: 'suspended');

        $this->assertSame(
            ['total' => 9, 'live' => 2, 'onboarding' => 2, 'suspended' => 2],
            app(StaffOverview::class)->clientCounts(),
        );

        Livewire::test(StaffClientStats::class)
            ->assertSeeInOrder(['All clients', '9', 'Live', '2', 'In onboarding', '2', 'Suspended', '2']);
    }

    public function test_zero_clients_show_zeros_and_empty_states(): void
    {
        $this->assertSame(['total' => 0, 'live' => 0, 'onboarding' => 0, 'suspended' => 0], app(StaffOverview::class)->clientCounts());

        Livewire::test(StaffClientStats::class)->assertOk()->assertSee('All clients');
        Livewire::test(StaffOnboardingFunnel::class)->assertOk()->assertSee('No clients have started onboarding yet.');
        Livewire::test(StaffClientsNeedingAttention::class)->assertOk()->assertSee('All clear: no client needs attention right now.');
    }

    // ---------- Funnel ----------

    public function test_funnel_counts_clients_that_reached_each_step(): void
    {
        $this->client('Signed up', 0);
        $this->client('Signed up too', 0);
        $this->client('Connected', 1);
        $this->client('Template', 2);
        $this->client('Branding', 3);
        $this->client('Categories', 4);
        $this->client('Complete', 5);
        $this->client('Complete too', 5);
        $this->client('Not paid', 0, status: 'pending_payment', subscription: 'pending_payment');

        // Card 6.13: a theme alone (the default, or staff's choice) is not the client's choice; only the saved template counts.
        $kept = $this->client('Default template', 1);
        $kept->update(['theme_id' => Theme::default()->id]);

        $funnel = app(StaffOverview::class)->funnel();

        $this->assertSame(9, $funnel['started']);
        $this->assertSame(
            ['connect_store' => 9, 'template' => 7, 'branding' => 5, 'categories' => 4, 'store_info' => 3, 'complete' => 2],
            array_column($funnel['steps'], 'count', 'key'),
        );

        Livewire::test(StaffOnboardingFunnel::class)
            ->assertSeeInOrder(['1. Connect store', '9', '2. Template', '7', '3. Branding', '5', '4. Top-level categories', '4', '5. Store info', '3', '6. Complete', '2'])
            ->assertDontSee('Pick a theme')
            ->assertSeeHtml('value="22"');
    }

    // ---------- Clients needing attention ----------

    public function test_healthy_and_new_clients_need_no_attention(): void
    {
        $this->client('Healthy', 5);
        $this->client('Just signed up', 1, ageDays: 1);
        $this->client('Not paid', 0, status: 'pending_payment', subscription: 'pending_payment', ageDays: 30);

        $this->assertSame([], $this->attention());
    }

    public function test_stuck_in_onboarding_for_more_than_three_days(): void
    {
        $this->client('Stuck', 3, ageDays: 5);
        $this->client('Three days', 1, ageDays: 3);

        $this->assertSame(['Stuck' => ['stuck']], $this->attention());

        Livewire::test(StaffClientsNeedingAttention::class)
            ->assertSee('Onboarding stuck at Top-level categories, signed up 5 days ago');
    }

    public function test_connected_client_who_has_not_chosen_a_template_is_stuck_at_the_template_step(): void
    {
        $this->client('Connected', 1, ageDays: 5)->update(['theme_id' => Theme::default()->id]);

        Livewire::test(StaffClientsNeedingAttention::class)
            ->assertSee('Onboarding stuck at Template, signed up 5 days ago')
            ->assertDontSee('Pick a theme');
    }

    public function test_shopify_not_connected_or_access_expiring(): void
    {
        $disconnected = $this->client('Disconnected', 5);
        $disconnected->forceFill(['shopify_admin_token' => null])->save();

        $expired = $this->client('Expired', 5);
        $expired->forceFill(['shopify_admin_token_expires_at' => now()->subDay()])->save();

        $expiring = $this->client('Expiring', 5);
        $expiring->forceFill(['shopify_admin_token_expires_at' => now()->addDays(2)])->save();

        // Expiring tokens with a refresh token renew themselves on the next store call.
        $refreshing = $this->client('Refreshing', 5);
        $refreshing->forceFill(['shopify_admin_token_expires_at' => now()->subHours(23), 'shopify_admin_refresh_token' => 'refresh'])->save();

        // Still expired more than a day later: renewing has stopped working.
        $stuck = $this->client('Not renewing', 5);
        $stuck->forceFill(['shopify_admin_token_expires_at' => now()->subDays(2), 'shopify_admin_refresh_token' => 'refresh'])->save();

        $later = $this->client('Later', 5);
        $later->forceFill(['shopify_admin_token_expires_at' => now()->addDays(30)])->save();

        $this->assertSame(['Disconnected' => ['shopify'], 'Expired' => ['shopify'], 'Expiring' => ['shopify'], 'Not renewing' => ['shopify']], $this->attention());

        Livewire::test(StaffClientsNeedingAttention::class)
            ->assertSee('Shopify not connected')
            ->assertSee('Shopify access expired on 9 Dec 2026')
            ->assertSee('Shopify access expires on 12 Dec 2026')
            ->assertSee('Shopify access not renewed since 8 Dec 2026');
    }

    public function test_no_published_home_screen(): void
    {
        $this->client('No home', 5, publishedHome: false);
        $draftOnly = $this->client('Draft home', 5, publishedHome: false);
        HomeTab::create(['tenant_id' => $draftOnly->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'active', 'published_at' => null]);

        $this->assertSame(['Draft home' => ['home'], 'No home' => ['home']], $this->attention());
        Livewire::test(StaffClientsNeedingAttention::class)->assertSee('No published Home screen');
    }

    public function test_checkout_errors_and_failed_orders_in_the_last_day(): void
    {
        $shop = $this->client('Failing', 5);
        $this->failedSession($shop, 'Shopify order creation failed after retries: timeout', '2026-12-10 08:00');
        $this->failedSession($shop, 'Shopify order creation failed after retries: 422', '2026-12-09 13:00');
        foreach (['2026-12-10 11:00', '2026-12-10 10:00', '2026-12-09 12:30'] as $at) {
            $this->failedSession($shop, 'Payment declined', $at);
        }

        // One paid order not created is always flagged; two declined checkouts are below the threshold.
        $single = $this->client('One failed order', 5);
        $this->failedSession($single, 'Shopify order creation failed after retries: timeout', '2026-12-10 09:00');
        $this->failedSession($single, 'Payment declined', '2026-12-10 09:00');
        $this->failedSession($single, 'Payment declined', '2026-12-10 09:30');

        $old = $this->client('Old failure', 5);
        $this->failedSession($old, 'Shopify order creation failed after retries: timeout', '2026-12-09 11:00');
        foreach (['2026-12-09 11:00', '2026-12-09 10:00', '2026-12-08 10:00'] as $at) {
            $this->failedSession($old, 'Payment declined', $at);
        }

        $this->assertSame(['Failing' => ['orders', 'checkout'], 'One failed order' => ['orders']], $this->attention());

        Livewire::test(StaffClientsNeedingAttention::class)
            ->assertSee('2 paid orders not created in the store (last 24 h)')
            ->assertSee('3 failed checkouts (last 24 h)')
            ->assertSee('1 paid order not created in the store (last 24 h)');
    }

    public function test_failed_checkout_threshold_is_configurable(): void
    {
        config(['overview.checkout_failures_threshold' => 1]);

        $shop = $this->client('Declines', 5);
        $this->failedSession($shop, 'Payment declined', '2026-12-10 11:00');

        $this->assertSame(['Declines' => ['checkout']], $this->attention());
    }

    public function test_subscription_past_due(): void
    {
        $this->client('Late payer', 5, status: 'past_due', subscription: 'past_due');
        $this->client('Suspended with problems', 5, status: 'suspended', subscription: 'past_due', publishedHome: false);

        $this->assertSame(['Late payer' => ['past_due']], $this->attention());
        Livewire::test(StaffClientsNeedingAttention::class)->assertSee('Subscription payment past due');
    }

    public function test_past_due_reason_shows_the_days_left_in_the_billing_grace(): void
    {
        config(['yottocode.billing_grace_days' => 7]);
        $this->client('Late payer', 5, status: 'past_due', subscription: 'past_due');

        $text = fn (): string => collect(app(StaffOverview::class)->needingAttention())->firstWhere('name', 'Late payer')['reasons'][0]['text'];

        Cache::forget(StaffOverview::ATTENTION_KEY);
        $this->assertSame('Subscription payment past due, app stops in 7 days', $text());

        Carbon::setTestNow(now()->addDays(6));
        Cache::forget(StaffOverview::ATTENTION_KEY);
        $this->assertSame('Subscription payment past due, app stops in 1 day', $text());

        Carbon::setTestNow(now()->addDays(2));
        Cache::forget(StaffOverview::ATTENTION_KEY);
        $this->assertSame('Subscription payment past due, app stopped on 17 Dec 2026', $text());
    }

    public function test_rows_link_to_the_client_and_put_most_reasons_first(): void
    {
        $one = $this->client('One reason', 5, publishedHome: false);
        $two = $this->client('Two reasons', 5, status: 'past_due', subscription: 'past_due', publishedHome: false);

        $this->assertSame(['Two reasons', 'One reason'], array_keys($this->attention()));

        $html = Livewire::test(StaffClientsNeedingAttention::class)
            ->assertSeeInOrder(['Two reasons', 'One reason'])
            ->html();

        $this->assertStringContainsString('href="'.url("/admin/clients/{$two->id}/edit").'"', $html);
        $this->assertStringContainsString('href="'.url("/admin/clients/{$one->id}/edit").'"', $html);
    }

    public function test_clients_whose_app_needs_their_action_are_listed_with_a_link(): void
    {
        Notification::fake();
        $waiting = $this->client('Waiting', 5);
        $this->client('Building', 5);
        app(AppStatusChanger::class)->change($waiting, AppStatus::NeedsAction, 'Send us your App Store account details.');
        app(AppStatusChanger::class)->change(Tenant::where('name', 'Building')->first(), AppStatus::Building);

        $this->assertSame(['Waiting' => ['needs_action']], $this->attention());

        $html = Livewire::test(StaffClientsNeedingAttention::class)
            ->assertSee('App waiting on the client since 10 Dec 2026: Send us your App Store account details.')
            ->html();

        $this->assertStringContainsString('href="'.url("/admin/clients/{$waiting->id}/edit").'"', $html);
        $this->assertSame('warning', StaffClientsNeedingAttention::reasonColor('needs_action'));
    }

    public function test_a_status_change_refreshes_the_attention_list_at_once(): void
    {
        Notification::fake();
        $client = $this->client('Waiting', 5);
        $overview = app(StaffOverview::class);
        $this->assertSame([], $overview->needingAttention());

        app(AppStatusChanger::class)->change($client, AppStatus::NeedsAction, 'Upload a new app icon.');
        $this->app->forgetScopedInstances();
        $this->assertSame(['needs_action'], array_column(app(StaffOverview::class)->needingAttention()[0]['reasons'], 'key'));

        app(AppStatusChanger::class)->change($client->fresh(), AppStatus::Building);
        $this->app->forgetScopedInstances();
        $this->assertSame([], app(StaffOverview::class)->needingAttention());
    }

    // ---------- Caching ----------

    public function test_staff_numbers_are_cached_for_five_minutes(): void
    {
        $overview = app(StaffOverview::class);
        $this->client('First', 5);

        $this->assertSame(1, $overview->clientCounts()['total']);
        $this->assertSame(1, $overview->funnel()['started']);
        $this->assertSame([], $overview->needingAttention());

        $this->client('Second', 5, publishedHome: false);

        $this->assertSame(1, $overview->clientCounts()['total']);
        $this->assertSame(1, $overview->funnel()['started']);
        $this->assertSame([], $overview->needingAttention());

        $this->travel(StaffOverview::TTL + 1)->seconds();

        // A new request gets a new snapshot of the clients.
        $this->app->forgetScopedInstances();
        $overview = app(StaffOverview::class);

        $this->assertSame(2, $overview->clientCounts()['total']);
        $this->assertSame(2, $overview->funnel()['started']);
        $this->assertCount(1, $overview->needingAttention());
    }

    public function test_clients_are_read_once_per_request_without_their_tokens(): void
    {
        $this->client('Live one', 5);
        $this->client('Stuck', 1, ageDays: 5);

        DB::enableQueryLog();
        $overview = app(StaffOverview::class);
        $overview->clientCounts();
        $overview->funnel();
        $overview->needingAttention();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $tenantReads = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "tenants"')));
        $this->assertCount(1, $tenantReads);
        $this->assertStringNotContainsString('"t"."shopify_admin_token",', $tenantReads[0]);
        $this->assertStringContainsString('as has_token', $tenantReads[0]);
        $this->assertSame(app(StaffOverview::class), $overview, 'one instance per request');
    }
}
