<?php

namespace Tests\Feature;

use App\Enums\AppStatus;
use App\Jobs\ResetClientStore;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppStatusChanger;
use App\Services\ClientStoreReset;
use App\Services\Commerce\CommerceManager;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\MovesAppToStore;
use Tests\TestCase;

/**
 * Card 6.6: "Reset store" deletes everything of one client and nothing of any other, keeps its
 * login, team and plan, and sends it back to step 1 of onboarding.
 */
class ClientStoreResetTest extends TestCase
{
    use MovesAppToStore;
    use RefreshDatabase;

    /**
     * Tables with a tenant_id that a reset keeps: the team's logins, the plan, (card 10.3) the
     * history of app submissions, whose open one the reset closes, and (card 10.4) each platform's
     * status, which the reset puts back to Setting up, with its timeline, and (card 10.6) the
     * client's messages with YottoCode: the conversation outlives a fresh start, and (card 10.5)
     * the stuck notices sent to staff, which belong to that timeline, and (card 10.9) the store
     * listing with its pictures: it belongs to the business, not to the store connection, and
     * (card 10.12) the Setup steps staff reopened, part of the app's history (the reset closes them).
     */
    private const KEPT_TABLES = ['users', 'subscriptions', 'tenant_addons', 'addon_purchases', 'app_submissions', 'app_platform_statuses', 'app_status_events',
        'client_threads', 'client_messages', 'client_message_attachments', 'client_requests', 'app_stuck_notices', 'store_listings', 'store_listing_assets',
        'setup_reopenings'];

    private FakeCommerceProvider $store;

    private Tenant $client;

    private Tenant $other;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Mail::fake();
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        foreach (['super_admin', 'owner', 'admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->client = $this->seedClient('Acme Store');
        $this->other = $this->seedClient('Other Store');

        $this->owner = User::factory()->create(['tenant_id' => $this->client->id]);
        $this->owner->assignRole('owner');
        $this->staff = User::factory()->create();
        $this->staff->assignRole('super_admin');
    }

    private function seedClient(string $name): Tenant
    {
        $tenant = Tenant::create([
            'name' => $name,
            'status' => 'active',
            'commerce_platform' => 'fake',
            'shopify_shop_domain' => str($name)->slug().'.myshopify.com',
            'shopify_admin_token' => 'shpat_'.$name,
            'home_layout' => ['sections' => []],
            'timezone' => 'Europe/London',
            'languages' => [['code' => 'en', 'name' => 'English']],
            'default_language' => 'en',
        ]);

        $tenant->forceFill([
            'shopify_connected_at' => now(),
            'store_languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'fr', 'name' => 'Français']],
            'welcome_screens' => [['title' => 'Hi']],
            'intro_config' => ['enabled' => true],
            'firebase_service_account' => ['project_id' => 'p-'.$tenant->id],
            'firebase_android_config' => '{"android": true}',
            'firebase_ios_config' => '<plist/>',
            'app_icon' => Tenant::APP_ASSETS_DIRECTORY."/{$tenant->id}/icon.png",
        ])->save();
        app(AppStatusChanger::class)->change($tenant, AppStatus::Submitted);

        $this->seedEveryTable($tenant);

        $disk = Storage::disk('public');
        foreach (ClientStoreReset::CLIENT_FOLDERS as $folder) {
            $disk->put("{$folder}/{$tenant->id}/file.png", 'x');
        }
        $disk->put("app-settings/logo-{$tenant->id}.png", 'x');
        $disk->put("card-brands/visa-{$tenant->id}.png", 'x');

        DB::table('app_configurations')->where('tenant_id', $tenant->id)->update(['config' => json_encode([
            'basic' => ['logo' => "app-settings/logo-{$tenant->id}.png"],
            'onboarding' => ['completed_at' => now()->toIso8601String()],
        ])]);
        DB::table('card_brands')->where('tenant_id', $tenant->id)->update(['image' => "card-brands/visa-{$tenant->id}.png"]);

        return $tenant->refresh();
    }

    /**
     * One row in every client table the reset clears, parents before children, with every
     * required column filled from the schema so a new column or table can't slip through.
     */
    private function seedEveryTable(Tenant $tenant): void
    {
        $ids = [];

        foreach (array_reverse(ClientStoreReset::TABLES) as $table) {
            $foreign = collect(Schema::getForeignKeys($table))
                ->mapWithKeys(fn (array $key) => [$key['columns'][0] => $key['foreign_table']]);
            $row = [];

            foreach (Schema::getColumns($table) as $column) {
                $name = $column['name'];

                if ($column['auto_increment'] || $name === 'id') {
                    continue;
                }

                if ($name === 'tenant_id') {
                    $row[$name] = $tenant->id;
                } elseif ($foreign->has($name)) {
                    $row[$name] = $ids[$foreign[$name]] ?? null;
                } elseif (! $column['nullable'] && $column['default'] === null) {
                    $type = strtolower((string) $column['type_name']);
                    $row[$name] = match (true) {
                        str_contains($type, 'int'), str_contains($type, 'numeric'), str_contains($type, 'decimal'), str_contains($type, 'real'), str_contains($type, 'float') => 1,
                        str_contains($type, 'date'), str_contains($type, 'time') => now()->toDateTimeString(),
                        default => "{$table}-{$name}-{$tenant->id}",
                    };
                }
            }

            $ids[$table] = DB::table($table)->insertGetId($row);
        }
    }

    /** @return array<string, int> rows per client table */
    private function counts(Tenant $tenant): array
    {
        return collect(ClientStoreReset::TABLES)
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->where('tenant_id', $tenant->id)->count()])
            ->all();
    }

    public function test_every_client_table_is_cleared_or_kept_on_purpose(): void
    {
        $withTenant = collect(Schema::getTableListing(schemaQualified: false))
            ->filter(fn (string $table) => Schema::hasColumn($table, 'tenant_id'))
            ->sort()->values()->all();

        $handled = collect([...ClientStoreReset::TABLES, ...self::KEPT_TABLES])->sort()->values()->all();

        $this->assertSame($handled, $withTenant, 'A table with tenant_id must be cleared by ClientStoreReset::TABLES or kept on purpose.');
    }

    public function test_reset_removes_everything_of_the_client_and_nothing_of_another(): void
    {
        $otherBefore = $this->counts($this->other);
        $otherTenant = $this->other->getAttributes();
        $this->assertSame(array_fill_keys(ClientStoreReset::TABLES, 1), $this->counts($this->client));

        $this->assertTrue(app(ClientStoreReset::class)->request($this->client, $this->owner));

        // Every client table is empty for this client.
        $this->assertSame(array_fill_keys(ClientStoreReset::TABLES, 0), $this->counts($this->client));

        $client = $this->client->refresh();
        $this->assertNull($client->shopify_shop_domain);
        $this->assertNull($client->shopify_admin_token);
        $this->assertNull($client->shopify_connected_at);
        $this->assertNull($client->home_layout);
        $this->assertNull($client->welcome_screens);
        $this->assertNull($client->intro_config);
        $this->assertNull($client->languages);
        $this->assertNull($client->store_languages);
        $this->assertNull($client->firebase_service_account);
        $this->assertNull($client->firebase_android_config);
        $this->assertNull($client->firebase_ios_config);
        $this->assertNull($client->app_icon);
        $this->assertSame(Tenant::DEFAULT_TIMEZONE, $client->timezone);
        $this->assertSame(AppStatus::DEFAULT, $client->appStatus());
        $this->assertNull($client->app_status_reason);
        $this->assertNull($client->store_reset_requested_at);
        $this->assertFalse(OnboardingLink::isCompleted($client));
        $this->assertSame(1, $this->store->webhookDeregistrations);

        // The client, its owner and its team stay.
        $this->assertSame('Acme Store', $client->name);
        $this->assertTrue($this->owner->fresh()->hasRole('owner'));
        $this->assertSame($client->id, $this->owner->fresh()->tenant_id);

        // Files: the client's folders and own shared files go; the other client's stay.
        $disk = Storage::disk('public');
        foreach (ClientStoreReset::CLIENT_FOLDERS as $folder) {
            $disk->assertMissing("{$folder}/{$client->id}/file.png");
            $disk->assertExists("{$folder}/{$this->other->id}/file.png");
        }
        $disk->assertMissing("app-settings/logo-{$client->id}.png");
        $disk->assertMissing("card-brands/visa-{$client->id}.png");
        $disk->assertExists("app-settings/logo-{$this->other->id}.png");
        $disk->assertExists("card-brands/visa-{$this->other->id}.png");

        // The other client is untouched.
        $this->assertSame($otherBefore, $this->counts($this->other));
        $this->assertEquals($otherTenant, $this->other->refresh()->getAttributes());
        $this->assertTrue(OnboardingLink::isCompleted($this->other));

        // Staff are told who reset it.
        $notification = $this->staff->notifications()->latest()->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('Acme Store', $notification->data['body']);
        $this->assertStringContainsString($this->owner->email, $notification->data['body']);
    }

    /** Card 8.2: the reset's direct deletes skip model events, so it drops the kept Setup statuses itself. */
    public function test_the_reset_drops_the_setup_statuses_worked_out_earlier(): void
    {
        $status = fn (): SetupStatus => array_column(app(SetupChecklist::class)->steps($this->client->fresh()), 'status', 'key')['store_details'];

        // Wizard finished without store details (seeded with direct queries, so read afresh once).
        SetupChecklist::forget($this->client->id);
        $this->assertSame(SetupStatus::NeedsAttention, $status());

        app(ClientStoreReset::class)->reset($this->client, $this->staff);

        $this->assertSame(SetupStatus::ToDo, $status());
    }

    public function test_a_file_another_client_still_uses_stays(): void
    {
        DB::table('card_brands')->where('tenant_id', $this->other->id)->update(['image' => "card-brands/visa-{$this->client->id}.png"]);

        app(ClientStoreReset::class)->reset($this->client, $this->staff);

        Storage::disk('public')->assertExists("card-brands/visa-{$this->client->id}.png");
    }

    public function test_store_refusing_to_remove_webhooks_does_not_stop_the_reset(): void
    {
        $this->store->webhooksDown = true;

        $result = app(ClientStoreReset::class)->reset($this->client, $this->staff);

        $this->assertSame(array_fill_keys(ClientStoreReset::TABLES, 0), $this->counts($this->client));
        $this->assertNull($this->client->refresh()->shopify_shop_domain);
        $this->assertCount(1, $result['problems']);
        $this->assertStringContainsString('acme-store.myshopify.com', $result['problems'][0]);

        $notification = $this->staff->notifications()->latest()->first();
        $this->assertSame('warning', $notification->data['status']);
        $this->assertStringContainsString('acme-store.myshopify.com', $notification->data['body']);
    }

    public function test_running_twice_is_safe(): void
    {
        app(ClientStoreReset::class)->reset($this->client, $this->staff);
        $result = app(ClientStoreReset::class)->reset($this->client->refresh(), $this->staff);

        $this->assertSame([], $result['removed']);
        $this->assertSame(1, $this->store->webhookDeregistrations, 'No store connected any more: nothing to remove.');
    }

    public function test_reset_runs_as_one_queued_job_and_blocks_a_second_request(): void
    {
        Bus::fake();

        $this->assertTrue(app(ClientStoreReset::class)->request($this->client, $this->owner));
        $this->assertFalse(app(ClientStoreReset::class)->request($this->client, $this->owner));

        Bus::assertDispatchedTimes(ResetClientStore::class, 1);
        Bus::assertDispatched(ResetClientStore::class, fn (ResetClientStore $job) => $job->tenantId === $this->client->id && $job->requestedById === $this->owner->id);
        $this->assertTrue($this->client->refresh()->storeResetPending());
        $this->assertSame(1, $this->counts($this->client)['home_tabs'], 'Nothing is deleted until the job runs.');

        // A request that never ran stops blocking after a while.
        $this->travel(ClientStoreReset::PENDING_MINUTES + 1)->minutes();
        $this->assertFalse($this->client->refresh()->storeResetPending());
    }

    public function test_owner_may_not_reset_a_live_app_but_staff_may(): void
    {
        Bus::fake();
        $this->moveToStore($this->client, AppStatus::Live);

        $this->assertFalse(ClientStoreReset::mayRequest($this->owner, $this->client->refresh()));
        $this->assertFalse(app(ClientStoreReset::class)->request($this->client, $this->owner));
        $this->assertTrue(ClientStoreReset::mayRequest($this->staff, $this->client));
        $this->assertTrue(app(ClientStoreReset::class)->request($this->client, $this->staff));
    }

    public function test_only_the_owner_of_this_client_may_ask(): void
    {
        $admin = User::factory()->create(['tenant_id' => $this->client->id]);
        $admin->assignRole('admin');
        $otherOwner = User::factory()->create(['tenant_id' => $this->other->id]);
        $otherOwner->assignRole('owner');

        $this->assertFalse(ClientStoreReset::mayRequest($admin, $this->client));
        $this->assertFalse(ClientStoreReset::mayRequest($otherOwner, $this->client));
        $this->assertFalse(ClientStoreReset::mayRequest(null, $this->client));
        $this->assertTrue(ClientStoreReset::mayRequest($this->owner, $this->client));
    }

    public function test_a_failed_job_frees_the_client_to_ask_again_and_alerts_staff(): void
    {
        $this->client->forceFill(['store_reset_requested_at' => now()])->save();

        (new ResetClientStore($this->client->id, $this->owner->id))->failed(new \RuntimeException('database went away'));

        $this->assertNull($this->client->refresh()->store_reset_requested_at);
        $notification = $this->staff->notifications()->latest()->first();
        $this->assertStringContainsString('database went away', $notification->data['body']);
    }

    public function test_reset_leaves_a_missing_configuration_alone(): void
    {
        AppConfiguration::where('tenant_id', $this->client->id)->delete();

        $result = app(ClientStoreReset::class)->reset($this->client, null);

        $this->assertArrayNotHasKey('app_configurations', $result['removed']);
    }

    /** Runs the queued job as the worker would. */
    private function runJob(Tenant $tenant, ?User $by = null): void
    {
        app()->call([new ResetClientStore($tenant->id, ($by ?? $this->owner)->id), 'handle']);
    }

    public function test_a_failing_clean_up_step_never_runs_the_reset_again(): void
    {
        $this->client->forceFill(['store_reset_requested_at' => now()])->save();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('deleteDirectory')->andThrow(new \RuntimeException('disk full'));
        Storage::shouldReceive('disk')->andReturn($disk);

        $this->runJob($this->client);

        $this->assertSame(0, array_sum($this->counts($this->client)));
        $this->assertNull($this->client->refresh()->store_reset_requested_at);
        $this->assertStringContainsString('disk full', $this->staff->notifications()->latest()->first()->data['body']);

        // The owner starts again; a repeat of the job (a retry, a duplicate) deletes none of it.
        AppConfiguration::create(['tenant_id' => $this->client->id, 'config' => ['basic' => ['app_name' => 'Fresh start']]]);
        $this->runJob($this->client);

        $this->assertSame('Fresh start', AppConfiguration::where('tenant_id', $this->client->id)->value('config')['basic']['app_name']);
    }

    public function test_the_job_skips_a_reset_that_is_not_pending_and_tells_staff(): void
    {
        $before = $this->counts($this->client);

        // Never asked for.
        $this->runJob($this->client);
        $this->assertSame($before, $this->counts($this->client));
        $this->assertSame('Client store reset skipped', $this->staff->notifications()->latest()->first()->data['title']);

        // Asked for too long ago: the client may be setting up again by now.
        $this->client->forceFill(['store_reset_requested_at' => now()->subMinutes(ClientStoreReset::PENDING_MINUTES + 1)])->save();
        $this->runJob($this->client);
        $this->assertSame($before, $this->counts($this->client));
        $this->assertNotNull($this->client->refresh()->shopify_shop_domain);
        $this->assertSame(0, $this->store->webhookDeregistrations);
    }

    public function test_a_skipped_run_registers_the_webhooks_again_while_the_store_is_connected(): void
    {
        // An earlier attempt removed the webhooks, then the request went stale.
        $this->client->forceFill(['store_reset_requested_at' => now()->subMinutes(ClientStoreReset::PENDING_MINUTES + 1)])->save();

        $this->runJob($this->client);

        $this->assertSame(1, $this->store->webhookRegistrations);
        $body = $this->staff->notifications()->latest()->first()->data['body'];
        $this->assertStringContainsString('may already have run', $body);
        $this->assertStringContainsString('registered again', $body);

        // No store connected: nothing to register.
        $this->other->forceFill(['shopify_shop_domain' => null])->save();
        $this->runJob($this->other);
        $this->assertSame(1, $this->store->webhookRegistrations);
    }

    public function test_an_unsupported_platform_without_a_store_still_resets(): void
    {
        $this->client->forceFill(['commerce_platform' => 'retired-platform', 'shopify_shop_domain' => null, 'store_reset_requested_at' => now()])->save();

        $this->runJob($this->client);

        $this->assertSame(0, array_sum($this->counts($this->client)));
        $this->assertNull($this->client->refresh()->store_reset_requested_at);
        $this->assertSame(0, $this->store->webhookDeregistrations);
        $this->assertSame('Client store reset', $this->staff->notifications()->latest()->first()->data['title']);
    }

    public function test_an_unsupported_platform_with_a_store_resets_and_leaves_the_store_to_staff(): void
    {
        $this->client->forceFill(['commerce_platform' => 'retired-platform', 'store_reset_requested_at' => now()])->save();

        $this->runJob($this->client);

        $this->assertSame(0, array_sum($this->counts($this->client)));
        $this->assertStringContainsString('Disconnect the store acme-store.myshopify.com by hand', $this->staff->notifications()->latest()->first()->data['body']);
    }

    public function test_a_failed_job_registers_the_webhooks_again_while_the_store_is_connected(): void
    {
        $this->client->forceFill(['store_reset_requested_at' => now()])->save();

        (new ResetClientStore($this->client->id, $this->owner->id))->failed(new \RuntimeException('deadlock'));

        $this->assertSame(1, $this->store->webhookRegistrations);
        $this->assertNotNull($this->client->refresh()->shopify_shop_domain);
        $body = $this->staff->notifications()->latest()->first()->data['body'];
        $this->assertStringContainsString('registered again', $body);
        $this->assertStringContainsString('may already have run', $body);
        $this->assertStringNotContainsString('Nothing was deleted', $body);
    }

    public function test_a_failed_job_registers_nothing_for_a_store_no_longer_connected(): void
    {
        $this->client->forceFill(['shopify_shop_domain' => null])->save();

        (new ResetClientStore($this->client->id, $this->owner->id))->failed(new \RuntimeException('deadlock'));

        $this->assertSame(0, $this->store->webhookRegistrations);
        $this->assertStringNotContainsString('registered again', $this->staff->notifications()->latest()->first()->data['body']);
    }

    public function test_the_job_stays_unique_while_the_request_is_pending(): void
    {
        $this->assertSame(ClientStoreReset::PENDING_MINUTES * 60, (new ResetClientStore($this->client->id))->uniqueFor);
    }

    public function test_the_store_connection_columns_come_from_the_commerce_platform(): void
    {
        app(ClientStoreReset::class)->reset($this->client, $this->staff);

        foreach (app(CommerceManager::class)->forTenant($this->client)->connectionColumns() as $column) {
            $this->assertNull($this->client->refresh()->getAttribute($column), $column);
        }
        $this->assertNotNull($this->other->refresh()->shopify_shop_domain);
    }
}
