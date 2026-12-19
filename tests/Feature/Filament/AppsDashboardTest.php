<?php

namespace Tests\Feature\Filament;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Enums\StoreAccount;
use App\Filament\Pages\Apps;
use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\StaffAppStates;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Apps\AppsBoard;
use App\Services\Apps\SetupProgress;
use App\Services\AppStatusChanger;
use App\Services\StaffAlerts;
use App\Services\TestVersionFeedback;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 10.5: the staff Apps page (tiles per state, the clients list with Setup progress, both
 * platforms' states and days in them, last activity, the stuck and state filters) and the bell:
 * the daily stuck check, once per platform per state, next to the notices cards 10.2-10.4 send.
 */
class AppsDashboardTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00', 'UTC'));
        $this->staff = $this->makeStaff();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * A client whose platforms moved to the given states the given days ago, through AppStatusChanger.
     *
     * @param  array<string, array{0: AppStatus, 1: int}>  $platforms  platform value => [state, days ago]
     */
    private function client(string $name, array $platforms = [], string $status = 'active'): Tenant
    {
        $tenant = Tenant::create(['name' => $name, 'status' => $status]);
        $now = Carbon::now();

        foreach ($platforms as $platform => [$state, $daysAgo]) {
            Carbon::setTestNow($now->copy()->subDays($daysAgo));

            // Card 10.4: the store only after the client approved the test version.
            if (in_array($state, AppStatusChanger::IN_STORE, true)) {
                app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::TestReady, platforms: [AppPlatform::from($platform)], testLink: 'https://testflight.apple.com/join/abc', notifyOwners: false);
                app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::Approved, platforms: [AppPlatform::from($platform)], notifyOwners: false);
            }

            app(AppStatusChanger::class)->change($tenant->fresh(), $state, reason: 'Because', platforms: [AppPlatform::from($platform)],
                testLink: 'https://testflight.apple.com/join/abc', by: $this->staff, notifyOwners: false);
        }

        Carbon::setTestNow($now);

        return $tenant->fresh();
    }

    // ---- Page and access ----

    public function test_staff_open_the_apps_page_with_tiles_and_clients(): void
    {
        $tenant = $this->client('Acme', ['ios' => [AppStatus::Building, 3], 'android' => [AppStatus::Live, 1]]);

        $this->actingAs($this->staff)->get('/admin/apps')
            ->assertOk()
            ->assertSeeLivewire(StaffAppStates::class)
            ->assertSee('Stuck more than 7 days')
            ->assertSee('Acme')
            ->assertSee('Building')
            ->assertSee('3 days')
            ->assertSee(TenantResource::getUrl('edit', ['record' => $tenant]), false);
    }

    public function test_clients_cannot_open_the_apps_page_or_its_tiles(): void
    {
        $this->actingAs($this->makeClient());

        $this->get('/admin/apps')->assertForbidden();
        Livewire::test(StaffAppStates::class)->assertForbidden();
    }

    // ---- Tiles ----

    public function test_tiles_count_each_client_once_per_state_its_platforms_are_in(): void
    {
        $this->client('Both building', ['ios' => [AppStatus::Building, 1], 'android' => [AppStatus::Building, 1]]);
        $this->client('Split', ['ios' => [AppStatus::TestReady, 2], 'android' => [AppStatus::InReview, 2]]);
        $this->client('Approved and live', ['ios' => [AppStatus::Approved, 9], 'android' => [AppStatus::Live, 1]]);
        $this->client('Needs action', ['ios' => [AppStatus::NeedsAction, 10]]);
        $this->client('New');
        $this->client('Never paid', [], 'pending_payment');
        $this->client('Gone', ['ios' => [AppStatus::Live, 1]], 'cancelled');

        $counts = app(AppsBoard::class)->counts();

        $this->assertSame(1, $counts['building']);
        $this->assertSame(2, $counts['testing']);
        $this->assertSame(1, $counts['store_review']);
        $this->assertSame(1, $counts['live']);
        $this->assertSame(1, $counts['needs_action']);
        // "New" and the other platform of "Needs action" (no move yet): Setting up.
        $this->assertSame(2, $counts['setting_up']);
        $this->assertSame(0, $counts['rejected']);
        // Approved for 9 days and Needs action for 10.
        $this->assertSame(2, $counts['stuck']);

        Livewire::actingAs($this->staff)->test(StaffAppStates::class)
            ->assertOk()
            ->assertSee('In review by YottoCode')
            ->assertSee(Apps::getUrl(['filters' => ['state' => ['value' => 'testing']]]), false);
    }

    // ---- The list ----

    public function test_the_list_shows_setup_progress_states_days_and_last_activity(): void
    {
        $tenant = $this->client('Acme', ['ios' => [AppStatus::Building, 12], 'android' => [AppStatus::Reviewing, 2]]);
        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => 1]]]]);
        $record = AppsBoard::query()->whereKey($tenant->id)->sole();

        $ios = AppsBoard::platform($record, AppPlatform::Ios);
        $this->assertSame(AppStatus::Building, $ios['status']);
        $this->assertSame(12, $ios['days']);
        $this->assertTrue($ios['stuck']);
        $this->assertFalse(AppsBoard::platform($record, AppPlatform::Android)['stuck']);
        // Last activity: the app settings saved just now, after the last move.
        $this->assertTrue(AppsBoard::lastActivity($record)->equalTo(Carbon::now()));

        $progress = app(SetupProgress::class)->forTenants([$tenant])[$tenant->id];
        $this->assertSame(1, $progress['done']);
        $this->assertSame(11, $progress['total']);
        $this->assertContains('Connect your store', $progress['missing']);
        $this->assertNotContains('Industry and template', $progress['missing']);

        Livewire::actingAs($this->staff)->test(Apps::class)
            ->assertCanSeeTableRecords([$tenant])
            ->assertSee('9%')
            ->assertSee('Missing: Connect your store')
            ->assertSee('12 days, stuck')
            ->assertSee('In review by YottoCode');
    }

    public function test_a_saved_step_refreshes_the_cached_setup_progress(): void
    {
        $tenant = $this->client('Acme');
        $this->assertSame(0, app(SetupProgress::class)->forTenants([$tenant])[$tenant->id]['done']);

        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => 1]]]]);

        $this->assertSame(1, app(SetupProgress::class)->forTenants([$tenant->fresh()])[$tenant->id]['done']);
    }

    public function test_filters_by_state_and_stuck_more_than_7_days(): void
    {
        $stuck = $this->client('Stuck', ['ios' => [AppStatus::Building, 8]]);
        $fresh = $this->client('Fresh', ['ios' => [AppStatus::Building, 2], 'android' => [AppStatus::Building, 2]]);
        $live = $this->client('Live a while', ['ios' => [AppStatus::Live, 30], 'android' => [AppStatus::Live, 30]]);
        $new = $this->client('Setting up a while');
        DB::table('tenants')->where('id', $new->id)->update(['created_at' => now()->subDays(40)]);

        $this->actingAs($this->staff);

        Livewire::test(Apps::class)
            ->assertCanSeeTableRecords([$stuck, $fresh, $live, $new])
            ->filterTable('stuck')
            ->assertCanSeeTableRecords([$stuck])
            ->assertCanNotSeeTableRecords([$fresh, $live, $new]);

        Livewire::test(Apps::class)
            ->filterTable('state', 'building')
            ->assertCanSeeTableRecords([$stuck, $fresh])
            ->assertCanNotSeeTableRecords([$live, $new]);

        // The tiles' links: ?filters[state][value]=live.
        Livewire::withQueryParams(['filters' => ['state' => ['value' => 'live']]])->test(Apps::class)
            ->assertCanSeeTableRecords([$live])
            ->assertCanNotSeeTableRecords([$stuck, $fresh, $new]);
    }

    public function test_days_come_from_the_latest_move_on_the_timeline(): void
    {
        $tenant = $this->client('Acme', ['ios' => [AppStatus::Building, 20]]);
        // A problem report is not a move; a note-only change neither.
        DB::table('app_status_events')->insert(['tenant_id' => $tenant->id, 'platform' => 'ios', 'kind' => 'problem', 'status' => 'building', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);

        $this->assertSame(20, AppsBoard::platform(AppsBoard::query()->whereKey($tenant->id)->sole(), AppPlatform::Ios)['days']);

        Carbon::setTestNow(now()->subDays(5));
        app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: 'https://testflight.apple.com/join/x', notifyOwners: false);
        Carbon::setTestNow(now()->addDays(5));

        $this->assertSame(5, AppsBoard::platform(AppsBoard::query()->whereKey($tenant->id)->sole(), AppPlatform::Ios)['days']);
    }

    public function test_the_page_runs_the_same_number_of_queries_for_more_clients(): void
    {
        $this->actingAs($this->staff);
        $this->client('One', ['ios' => [AppStatus::Building, 3]]);
        $this->client('Two', ['android' => [AppStatus::Live, 3]]);

        $few = $this->queriesToRender();

        foreach (range(3, 8) as $i) {
            $this->client("Client {$i}", ['ios' => [AppStatus::TestReady, $i], 'android' => [AppStatus::NeedsAction, $i]]);
        }

        $this->assertLessThanOrEqual(5, $few);
        $this->assertSame($few, $this->queriesToRender());
    }

    /** Queries for the list and the tiles once each client's Setup progress is cached (SetupProgress). */
    private function queriesToRender(): int
    {
        Livewire::test(Apps::class);

        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(Apps::class)->assertOk();
        Livewire::test(StaffAppStates::class)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    // ---- Bell: stuck apps ----

    public function test_the_daily_check_tells_staff_once_per_platform_per_state(): void
    {
        $tenant = $this->client('Acme', ['ios' => [AppStatus::Building, 8], 'android' => [AppStatus::Building, 3]]);
        $this->client('Live', ['ios' => [AppStatus::Live, 30]]);

        Artisan::call('apps:check-stuck');

        $notification = $this->staff->notifications()->sole();
        $this->assertSame('App stuck: Acme', $notification->data['title']);
        $this->assertStringContainsString('iOS has been at "Building" for 8 days', $notification->data['body']);
        $this->assertStringNotContainsString('Android', $notification->data['body']);
        $this->assertSame(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'), $notification->data['actions'][0]['url']);

        // The next day: the same state is not reported again.
        Carbon::setTestNow(now()->addDay());
        Artisan::call('apps:check-stuck');
        $this->assertSame(1, $this->staff->notifications()->count());

        // Android passes 7 days: told about Android only.
        Carbon::setTestNow(now()->addDays(4));
        Artisan::call('apps:check-stuck');
        $this->assertSame(2, $this->staff->notifications()->count());
        $latest = $this->latestNotice()->data['body'];
        $this->assertStringContainsString('Android has been at "Building"', $latest);
        $this->assertStringNotContainsString('iOS', $latest);

        // iOS moves on and gets stuck again in its new state: a new notice.
        app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: 'https://testflight.apple.com/join/x', notifyOwners: false);
        Carbon::setTestNow(now()->addDays(8));
        Artisan::call('apps:check-stuck');
        $this->assertSame(3, $this->staff->notifications()->count());
        $this->assertStringContainsString('iOS has been at "Test version ready"', $this->latestNotice()->data['body']);
    }

    public function test_a_new_reason_in_the_same_state_keeps_the_days_and_is_not_reported_again(): void
    {
        $tenant = $this->client('Acme', ['ios' => [AppStatus::NeedsAction, 10]]);

        Artisan::call('apps:check-stuck');
        $this->assertSame(1, $this->staff->notifications()->count());

        // Staff reword what the client must do, and change the note: the same run of Needs your action.
        app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::NeedsAction, reason: 'Upload a 1024 px icon', platforms: [AppPlatform::Ios], note: 'Reminder', by: $this->staff, notifyOwners: false);
        $this->assertSame(2, DB::table('app_status_events')->where('tenant_id', $tenant->id)->where('platform', 'ios')->where('status', 'needs_action')->count());

        $ios = AppsBoard::platform(AppsBoard::query()->whereKey($tenant->id)->sole(), AppPlatform::Ios);
        $this->assertSame(10, $ios['days']);
        $this->assertTrue($ios['stuck']);

        Carbon::setTestNow(now()->addDay());
        Artisan::call('apps:check-stuck');
        $this->assertSame(1, $this->staff->notifications()->count());

        // Out of Needs your action and back: a new run, counted from its own start.
        app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::Building, platforms: [AppPlatform::Ios], notifyOwners: false);
        app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::NeedsAction, reason: 'Again', platforms: [AppPlatform::Ios], notifyOwners: false);
        $this->assertSame(0, AppsBoard::platform(AppsBoard::query()->whereKey($tenant->id)->sole(), AppPlatform::Ios)['days']);

        Carbon::setTestNow(now()->addDays(8));
        Artisan::call('apps:check-stuck');
        $this->assertSame(2, $this->staff->notifications()->count());
    }

    public function test_a_store_reset_starts_a_new_run(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', 'UTC'));
        $tenant = $this->client('Acme', ['ios' => [AppStatus::Submitted, 0]]);

        Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00', 'UTC'));
        Artisan::call('apps:check-stuck');
        $this->assertSame(1, $this->staff->notifications()->count());

        Carbon::setTestNow(Carbon::parse('2026-12-19 09:00:00', 'UTC'));
        app(AppStatusChanger::class)->restart($tenant->fresh(), $this->staff);

        // Submitted again the next day: the same status as before the reset, but a new run.
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00', 'UTC'));
        app(AppStatusChanger::class)->change($tenant->fresh(), AppStatus::Submitted, platforms: [AppPlatform::Ios], notifyOwners: false);

        $ios = AppsBoard::platform(AppsBoard::query()->whereKey($tenant->id)->sole(), AppPlatform::Ios);
        $this->assertSame(AppStatus::Submitted, $ios['status']);
        $this->assertSame(0, $ios['days']);
        $this->assertSame((int) DB::table('app_status_events')->where('tenant_id', $tenant->id)->where('platform', 'ios')->max('id'), $ios['run']);

        Artisan::call('apps:check-stuck');
        $this->assertSame(1, $this->staff->notifications()->count());

        Carbon::setTestNow(Carbon::parse('2026-12-28 09:00:00', 'UTC'));
        Artisan::call('apps:check-stuck');
        $this->assertSame(2, $this->staff->notifications()->count());
        $this->assertStringContainsString('iOS has been at "Submitted to YottoCode" for 8 days', $this->latestNotice()->data['body']);
    }

    public function test_setting_up_and_live_never_count_as_stuck(): void
    {
        $new = $this->client('New');
        DB::table('tenants')->where('id', $new->id)->update(['created_at' => now()->subDays(60)]);
        $this->client('Live', ['ios' => [AppStatus::Live, 60], 'android' => [AppStatus::Live, 60]]);

        Artisan::call('apps:check-stuck');

        $this->assertSame(0, $this->staff->notifications()->count());
    }

    public function test_the_check_is_scheduled_daily_on_one_server(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'apps:check-stuck'));

        $this->assertNotNull($event);
        $this->assertSame('0 7 * * *', $event->expression);
        $this->assertTrue($event->onOneServer);
    }

    /** The newest bell entry (notification ids are UUIDs, so by the order they were made). */
    private function latestNotice(): DatabaseNotification
    {
        return $this->staff->notifications()->reorder()->orderByDesc('created_at')->first();
    }

    // ---- Bell: what cards 10.2-10.4 already send ----

    public function test_store_invites_and_test_feedback_land_in_the_bell(): void
    {
        $tenant = $this->client('Acme', ['ios' => [AppStatus::TestReady, 1], 'android' => [AppStatus::TestReady, 1]]);
        $owner = $this->makeClient($tenant);

        app(StaffAlerts::class)->clientInvitedToStoreAccount($tenant, StoreAccount::Apple);
        app(TestVersionFeedback::class)->approve($tenant->fresh(), AppPlatform::Ios, $owner);
        app(TestVersionFeedback::class)->reportProblem($tenant->fresh(), AppPlatform::Android, $owner, 'The cart is empty');

        $titles = $this->staff->notifications()->get()->map(fn ($notification): string => $notification->data['title'])->all();

        $this->assertEqualsCanonicalizing([
            StoreAccount::Apple->label().' invite from a client',
            'iOS test version approved',
            'Problem with the Android test version',
        ], $titles);
    }
}
