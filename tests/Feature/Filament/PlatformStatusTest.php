<?php

namespace Tests\Feature\Filament;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Pages\Setup;
use App\Filament\Pages\YourApp;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Schemas\StoreReset;
use App\Filament\Widgets\ClientAppStatus;
use App\Filament\Widgets\ClientSetupAttention;
use App\Models\AppPlatformStatus;
use App\Models\AppStatusEvent;
use App\Models\AppSubmission;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppStatusChanged;
use App\Notifications\StaffEmail;
use App\Services\AppStatusChanger;
use App\Services\AppSubmitter;
use App\Services\ClientStoreReset;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupLock;
use App\Services\Setup\SetupStatus;
use App\Services\TestFeedbackRefused;
use App\Services\TestVersionFeedback;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\MovesAppToStore;
use Tests\TestCase;

/**
 * Card 10.4: a status per platform with a timeline. Staff move each platform (or both) on the
 * Client form with a note, a test link or the store's reason, and "Start build"; the overall status
 * is worked out from both; the client sees both timelines (on the "Your app" page since card 10.11)
 * and approves a test version or reports a problem with it.
 */
class PlatformStatusTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use MovesAppToStore;
    use RefreshDatabase;

    private const TEST_LINK = 'https://testflight.apple.com/join/abc123';

    private Tenant $tenant;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
        $this->staff = $this->makeStaff();
    }

    private function changer(): AppStatusChanger
    {
        return app(AppStatusChanger::class);
    }

    private function platformStatus(AppPlatform $platform): AppStatus
    {
        return $this->tenant->fresh()->platforms()[$platform->value]->status;
    }

    private function asStaff(): Testable
    {
        $this->actingAs($this->staff);

        return Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()]);
    }

    private static function staffAction(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('app-status.app-status-actions', 'form');
    }

    private function markTestReady(AppPlatform $platform = AppPlatform::Ios): void
    {
        $this->changer()->change($this->tenant->fresh(), AppStatus::TestReady, platforms: [$platform], testLink: self::TEST_LINK, by: $this->staff);
    }

    // ---- Statuses and the overall rule ----

    public function test_the_overall_status_is_needs_action_then_rejected_then_the_platform_furthest_behind(): void
    {
        $this->assertSame(AppStatus::Building, AppStatus::overall([AppStatus::Live, AppStatus::Building]));
        $this->assertSame(AppStatus::SettingUp, AppStatus::overall([AppStatus::SettingUp, AppStatus::TestReady]));
        $this->assertSame(AppStatus::Rejected, AppStatus::overall([AppStatus::Rejected, AppStatus::Live]));
        $this->assertSame(AppStatus::NeedsAction, AppStatus::overall([AppStatus::Rejected, AppStatus::NeedsAction]));
        $this->assertSame(AppStatus::Live, AppStatus::overall([AppStatus::Live, AppStatus::Live]));
        $this->assertSame(
            ['setting_up', 'submitted', 'reviewing', 'building', 'test_ready', 'approved', 'store_submitted', 'in_review', 'live'],
            array_map(fn (AppStatus $status): string => $status->value, AppStatus::STEPS),
        );
    }

    public function test_platform_words_in_english_and_arabic(): void
    {
        $this->assertSame('Submitted to the App Store', AppStatus::StoreSubmitted->label('en', AppPlatform::Ios));
        $this->assertSame('Submitted to Google Play', AppStatus::StoreSubmitted->label('en', AppPlatform::Android));
        $this->assertSame('Rejected by Apple', AppStatus::Rejected->label('en', AppPlatform::Ios));
        $this->assertSame('Building', AppStatus::Building->label('en', AppPlatform::Ios));
        $this->assertSame('أُرسل إلى Google Play', AppStatus::StoreSubmitted->label('ar', AppPlatform::Android));

        foreach (AppPlatform::cases() as $platform) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertStringNotContainsString('app_status.', $platform->label($locale));
            }
        }
    }

    public function test_one_platform_moves_with_a_timeline_entry_and_the_overall_status_follows(): void
    {
        Notification::fake();

        $this->assertTrue($this->changer()->change($this->tenant, AppStatus::Building, platforms: [AppPlatform::Ios], note: 'Starting with iOS.', by: $this->staff));

        $this->assertSame(AppStatus::Building, $this->platformStatus(AppPlatform::Ios));
        $this->assertSame(AppStatus::SettingUp, $this->platformStatus(AppPlatform::Android));
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus(), 'Android is furthest behind');

        $event = AppStatusEvent::sole();
        $this->assertSame([AppPlatform::Ios, AppStatus::Building, 'Starting with iOS.', $this->staff->id], [$event->platform, $event->status, $event->note, $event->user_id]);

        Notification::assertSentTo($this->owner, AppStatusChanged::class, function (AppStatusChanged $mail): bool {
            $message = $mail->toMail($this->owner);
            $html = (string) $message->render();

            return $mail->platform === AppPlatform::Ios
                && $message->subject === 'Your iOS app is now: Building'
                && str_contains($html, 'Your Acme app for iOS has a new status: Building.')
                && str_contains($html, 'Starting with iOS.');
        });

        // The same status again is no news; a note alone changes nothing.
        $this->assertFalse($this->changer()->change($this->tenant->fresh(), AppStatus::Building, platforms: [AppPlatform::Ios], note: 'Again'));
        $this->assertSame(1, AppStatusEvent::count());
    }

    public function test_needs_action_on_one_platform_is_the_overall_status_with_its_reason(): void
    {
        $this->changer()->change($this->tenant, AppStatus::Building);
        $this->changer()->change($this->tenant->fresh(), AppStatus::NeedsAction, 'Send us a 1024 px icon.', platforms: [AppPlatform::Android]);

        $tenant = $this->tenant->fresh();
        $this->assertSame(AppStatus::NeedsAction, $tenant->appStatus());
        $this->assertSame('Send us a 1024 px icon.', $tenant->app_status_reason);
        $this->assertSame(AppStatus::Building, $this->platformStatus(AppPlatform::Ios));

        $this->changer()->change($tenant, AppStatus::Building, platforms: [AppPlatform::Android]);
        $this->assertSame(AppStatus::Building, $this->tenant->fresh()->appStatus());
        $this->assertNull($this->tenant->fresh()->app_status_reason);
    }

    public function test_test_version_ready_needs_an_https_link_and_rejected_needs_the_stores_reason(): void
    {
        try {
            $this->changer()->change($this->tenant, AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: 'http://example.com');
            $this->fail('An http link was taken.');
        } catch (InvalidArgumentException) {
        }

        try {
            $this->changer()->change($this->tenant, AppStatus::Rejected, platforms: [AppPlatform::Ios]);
            $this->fail('Rejected without a reason was taken.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(0, AppStatusEvent::count());
    }

    public function test_existing_statuses_are_copied_to_both_platforms(): void
    {
        Schema::drop('app_status_events');
        Schema::drop('app_platform_statuses');
        DB::table('tenants')->where('id', $this->tenant->id)->update(['app_status' => 'needs_action', 'app_status_reason' => 'Send us your logo.', 'app_status_changed_at' => '2027-01-02 10:00:00']);
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);

        (require database_path('migrations/2027_01_16_200000_create_app_platform_statuses_and_events.php'))->up();

        foreach (AppPlatform::cases() as $platform) {
            $row = AppPlatformStatus::where('tenant_id', $this->tenant->id)->where('platform', $platform->value)->sole();
            $this->assertSame(AppStatus::NeedsAction, $row->status);
            $this->assertSame('Send us your logo.', $row->reason);
            $this->assertSame('2027-01-02 10:00:00', $row->changed_at->format('Y-m-d H:i:s'));
            $this->assertSame(AppStatus::SettingUp, AppPlatformStatus::where('tenant_id', $other->id)->where('platform', $platform->value)->sole()->status);
        }
    }

    // ---- Staff on the Client form ----

    public function test_staff_move_one_platform_with_a_note(): void
    {
        Notification::fake();

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'android', 'status' => 'reviewing', 'note' => 'We are checking your Play listing.'])
            ->assertHasNoFormErrors()
            ->assertNotified('Status saved');

        $this->assertSame(AppStatus::Reviewing, $this->platformStatus(AppPlatform::Android));
        $this->assertSame(AppStatus::SettingUp, $this->platformStatus(AppPlatform::Ios));
        $this->assertSame('We are checking your Play listing.', AppStatusEvent::sole()->note);
        $this->assertSame($this->staff->id, AppStatusEvent::sole()->user_id);
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertSee('In review by YottoCode')
            ->assertSee('We are checking your Play listing.')
            ->assertSee($this->staff->email);
    }

    public function test_staff_set_a_test_version_with_its_link_and_a_rejection_with_what_we_do_next(): void
    {
        Notification::fake();

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'ios', 'status' => 'test_ready'])
            ->assertHasFormErrors(['test_link' => 'required']);

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'ios', 'status' => 'test_ready', 'test_link' => self::TEST_LINK])
            ->assertHasNoFormErrors();
        $this->assertSame(self::TEST_LINK, $this->tenant->fresh()->platforms()['ios']->test_link);
        Notification::assertSentTo($this->owner, AppStatusChanged::class, fn (AppStatusChanged $mail): bool => $mail->testLink === self::TEST_LINK
            && str_contains((string) $mail->toMail($this->owner)->render(), 'Install the test version'));

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'android', 'status' => 'rejected', 'reason' => 'The privacy policy link is broken.'])
            ->assertHasFormErrors(['note' => 'required']);

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'android', 'status' => 'rejected', 'reason' => 'The privacy policy link is broken.', 'note' => 'We send it again once you fix the link.'])
            ->assertHasNoFormErrors();

        $this->assertSame(AppStatus::Rejected, $this->tenant->fresh()->appStatus());
        $this->assertSame('The privacy policy link is broken.', $this->tenant->fresh()->app_status_reason);
    }

    public function test_staff_cannot_pick_submitted_to_yottocode_unless_it_is_the_current_status(): void
    {
        $this->assertArrayNotHasKey('submitted', AppStatus::staffOptions(AppStatus::Building));
        $this->assertArrayNotHasKey('submitted', AppStatus::staffOptions(null));
        $this->assertArrayHasKey('submitted', AppStatus::staffOptions(AppStatus::Submitted));

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'both', 'status' => 'submitted'])
            ->assertHasFormErrors(['status']);
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
    }

    public function test_start_build_moves_the_submitted_platforms_to_building(): void
    {
        Notification::fake();

        $this->asStaff()->assertActionDoesNotExist(self::staffAction('startBuild'));

        $this->completeSetup($this->tenant);
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);

        $this->asStaff()
            ->assertActionVisible(self::staffAction('startBuild'))
            ->callAction(self::staffAction('startBuild'), ['note' => 'Build 1.0 started.'])
            ->assertNotified('Status saved');

        $this->assertSame(AppStatus::Building, $this->platformStatus(AppPlatform::Ios));
        $this->assertSame(AppStatus::Building, $this->platformStatus(AppPlatform::Android));
        $this->assertSame(AppStatus::Building, $this->tenant->fresh()->appStatus());
        $this->assertSame(2, AppStatusEvent::where('status', 'building')->where('note', 'Build 1.0 started.')->count());
    }

    public function test_run_build_workflow_is_shown_disabled_until_automation_exists(): void
    {
        $this->asStaff()
            ->assertActionVisible(self::staffAction('runBuildWorkflow'))
            ->assertActionDisabled(self::staffAction('runBuildWorkflow'));

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertSee('Available when build automation is set up');
    }

    // ---- The client's Overview ----

    public function test_the_client_sees_both_platforms_and_their_timelines(): void
    {
        $this->changer()->change($this->tenant, AppStatus::Building, platforms: [AppPlatform::Ios], note: 'Your iOS build is under way.', by: $this->staff);
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->assertSeeHtml('data-track="ios" data-status="building"')
            ->assertSeeHtml('data-track="android" data-status="setting_up"');

        // Card 10.11: the timelines are on the "Your app" page.
        Livewire::test(YourApp::class)
            ->assertSeeHtml('data-track="ios" data-status="building"')
            ->assertSeeHtml('data-track="android" data-status="setting_up"')
            ->assertSee('Your iOS build is under way.')
            ->assertSee('YottoCode')
            ->assertDontSee($this->staff->email)
            ->assertActionHidden(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']));
    }

    public function test_the_owner_approves_a_test_version_and_staff_are_told(): void
    {
        Notification::fake();
        $this->markTestReady();
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->assertSee('Install the iOS test version')
            ->assertSeeHtml(e(self::TEST_LINK))
            ->assertActionHidden(TestAction::make('approveTestVersion')->arguments(['platform' => 'android']))
            ->callAction(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']))
            ->assertNotified('Test version approved');

        $this->assertSame(AppStatus::Approved, $this->platformStatus(AppPlatform::Ios));
        $this->assertSame($this->owner->id, AppStatusEvent::latest('id')->first()->user_id);
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
        Notification::assertSentTo($this->staff, StaffEmail::class, fn (StaffEmail $mail): bool => $mail->subject === 'iOS test version approved: Acme');
        // The owner did it: only the earlier Test version ready email.
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);

        // Pressing again (a stale page) is refused.
        $this->expectException(TestFeedbackRefused::class);
        app(TestVersionFeedback::class)->approve($this->tenant->fresh(), AppPlatform::Ios, $this->owner);
    }

    public function test_reporting_a_problem_keeps_the_test_version_and_tells_staff(): void
    {
        Notification::fake();
        $this->markTestReady(AppPlatform::Android);
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->callAction(TestAction::make('reportTestProblem')->arguments(['platform' => 'android']), ['problem' => ''])
            ->assertHasFormErrors(['problem' => 'required']);

        Livewire::test(ClientAppStatus::class)
            ->callAction(TestAction::make('reportTestProblem')->arguments(['platform' => 'android']), ['problem' => 'The cart button does nothing.'])
            ->assertNotified('Problem sent');

        $this->assertSame(AppStatus::TestReady, $this->platformStatus(AppPlatform::Android));
        $event = AppStatusEvent::latest('id')->first();
        $this->assertSame([AppStatusEvent::KIND_PROBLEM, 'The cart button does nothing.', $this->owner->id], [$event->kind, $event->note, $event->user_id]);
        Notification::assertSentTo($this->staff, StaffEmail::class, fn (StaffEmail $mail): bool => str_contains($mail->lines[0], 'The cart button does nothing.'));
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);

        Livewire::test(YourApp::class)->assertSee('Problem reported')->assertSee('The cart button does nothing.');
    }

    public function test_only_the_owner_and_admins_answer_a_test_version(): void
    {
        $this->markTestReady();
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);

        Livewire::test(ClientAppStatus::class)
            ->assertSee('Install the iOS test version')
            ->assertActionHidden(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']))
            ->assertActionHidden(TestAction::make('reportTestProblem')->arguments(['platform' => 'ios']));

        try {
            app(TestVersionFeedback::class)->approve($this->tenant->fresh(), AppPlatform::Ios, $editor);
            $this->fail('An editor approved.');
        } catch (TestFeedbackRefused) {
        }

        $this->assertSame(AppStatus::TestReady, $this->platformStatus(AppPlatform::Ios));

        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        app(TestVersionFeedback::class)->approve($this->tenant->fresh(), AppPlatform::Ios, $admin);
        $this->assertSame(AppStatus::Approved, $this->platformStatus(AppPlatform::Ios));
    }

    // ---- Submissions ----

    public function test_a_submission_closes_when_a_platform_goes_back_to_setting_up_and_only_that_one_is_submitted_again(): void
    {
        $this->completeSetup($this->tenant);
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);
        $this->changer()->change($this->tenant->fresh(), AppStatus::Building);

        $this->changer()->change($this->tenant->fresh(), AppStatus::SettingUp, platforms: [AppPlatform::Android], note: 'Your Android icon needs changing first.');
        $this->assertNull(AppSubmission::openFor($this->tenant->id));
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        $second = app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);
        $this->assertSame(['android'], $second->platforms);
        $this->assertSame(AppStatus::Building, $this->platformStatus(AppPlatform::Ios));
        $this->assertSame(AppStatus::Submitted, $this->platformStatus(AppPlatform::Android));
    }

    public function test_a_submission_closes_when_both_platforms_are_live(): void
    {
        $this->completeSetup($this->tenant);
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);

        $this->moveToStore($this->tenant->fresh(), AppStatus::Live, [AppPlatform::Ios]);
        $this->assertNotNull(AppSubmission::openFor($this->tenant->id), 'Android is still on its way');

        $this->moveToStore($this->tenant->fresh(), AppStatus::Live, [AppPlatform::Android]);
        $this->assertNull(AppSubmission::openFor($this->tenant->id));
        $this->assertSame(AppStatus::Live, $this->tenant->fresh()->appStatus());
    }

    public function test_a_store_reset_puts_both_platforms_back_with_a_timeline_entry(): void
    {
        $this->changer()->change($this->tenant, AppStatus::Building);
        $this->changer()->restart($this->tenant->fresh());

        foreach (AppPlatform::cases() as $platform) {
            $this->assertSame(AppStatus::SettingUp, $this->platformStatus($platform));
        }

        $this->assertSame(2, AppStatusEvent::where('note', 'Store reset')->count());
    }

    // ---- QA follow-ups ----

    public function test_the_owner_cannot_reset_the_store_once_one_platform_is_live(): void
    {
        $this->moveToStore($this->tenant, AppStatus::Live, [AppPlatform::Ios]);
        $this->moveToStore($this->tenant->fresh(), AppStatus::InReview, [AppPlatform::Android]);
        $tenant = $this->tenant->fresh();

        $this->assertSame(AppStatus::InReview, $tenant->appStatus(), 'overall is not Live');
        $this->assertTrue($tenant->hasLivePlatform());
        $this->assertFalse(ClientStoreReset::mayRequest($this->owner, $tenant));
        $this->assertTrue(ClientStoreReset::mayRequest($this->staff, $tenant));

        $this->actingAs($this->owner);
        $this->assertSame('Your app is live in a store, so the store can\'t be reset here. Contact us if you need to start again.', StoreReset::unavailableReason($tenant));
    }

    public function test_rolling_back_maps_the_new_statuses_to_the_old_ones(): void
    {
        $cases = ['reviewing' => 'submitted', 'test_ready' => 'building', 'approved' => 'building', 'store_submitted' => 'in_review', 'rejected' => 'needs_action', 'live' => 'live'];
        $ids = [];

        foreach ($cases as $new => $old) {
            $ids[$new] = Tenant::create(['name' => "Client {$new}", 'status' => 'active'])->id;
            DB::table('tenants')->where('id', $ids[$new])->update(['app_status' => $new, 'app_status_reason' => $new === 'rejected' ? 'Broken link.' : null]);
        }

        (require database_path('migrations/2027_01_16_200000_create_app_platform_statuses_and_events.php'))->down();

        foreach ($cases as $new => $old) {
            $this->assertSame($old, DB::table('tenants')->where('id', $ids[$new])->value('app_status'), $new);
        }

        $this->assertSame('Broken link.', DB::table('tenants')->where('id', $ids['rejected'])->value('app_status_reason'));
        $this->assertFalse(Schema::hasTable('app_platform_statuses'));
    }

    public function test_a_change_from_an_older_copy_of_the_client_works_from_what_is_saved(): void
    {
        $this->completeSetup($this->tenant);
        $stale = $this->tenant->fresh();
        $this->assertSame(AppStatus::SettingUp, $stale->appStatus());

        // Meanwhile the client submits from another request.
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);
        $this->assertSame(AppStatus::Submitted, $this->tenant->fresh()->appStatus());

        // Staff send iOS back from a copy still at Setting up: the saved overall status must follow.
        $this->changer()->change($stale, AppStatus::SettingUp, platforms: [AppPlatform::Ios]);

        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
        $this->assertSame(AppStatus::SettingUp, $stale->appStatus());
        $this->assertNull(AppSubmission::openFor($this->tenant->id));
    }

    public function test_staff_cannot_pick_approved_by_you_and_the_store_needs_the_clients_approval(): void
    {
        $this->assertArrayNotHasKey('approved', AppStatus::staffOptions(AppStatus::TestReady));
        $this->assertArrayHasKey('approved', AppStatus::staffOptions(AppStatus::Approved));

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'ios', 'status' => 'approved'])
            ->assertHasFormErrors(['status']);

        $this->markTestReady();

        try {
            $this->changer()->change($this->tenant->fresh(), AppStatus::StoreSubmitted, platforms: [AppPlatform::Ios]);
            $this->fail('Submitted to the store without the client\'s approval.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('before the client approves its test version', $e->getMessage());
        }

        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'ios', 'status' => 'store_submitted'])
            ->assertNotified('Not saved');
        $this->assertSame(AppStatus::TestReady, $this->platformStatus(AppPlatform::Ios));

        app(TestVersionFeedback::class)->approve($this->tenant->fresh(), AppPlatform::Ios, $this->owner);
        $this->assertTrue($this->changer()->change($this->tenant->fresh(), AppStatus::StoreSubmitted, platforms: [AppPlatform::Ios]));

        // Rejected, then sent again: the same approved version may go back.
        $this->changer()->change($this->tenant->fresh(), AppStatus::Rejected, 'Broken link.', platforms: [AppPlatform::Ios]);
        $this->assertTrue($this->changer()->change($this->tenant->fresh(), AppStatus::StoreSubmitted, platforms: [AppPlatform::Ios]));

        // A new test version needs a new approval.
        $this->markTestReady();
        $this->expectException(InvalidArgumentException::class);
        $this->changer()->change($this->tenant->fresh(), AppStatus::StoreSubmitted, platforms: [AppPlatform::Ios]);
    }

    public function test_a_platform_at_setting_up_can_be_submitted_while_the_other_needs_action(): void
    {
        $this->completeSetup($this->tenant);
        $this->changer()->change($this->tenant, AppStatus::NeedsAction, 'Send us your Play listing text.', platforms: [AppPlatform::Android]);
        $this->assertSame(AppStatus::NeedsAction, $this->tenant->fresh()->appStatus());

        $this->actingAs($this->owner);
        Livewire::test(Setup::class)->assertActionVisible('submitApp')->assertActionEnabled('submitApp');

        $submission = app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);

        $this->assertSame(['ios'], $submission->platforms);
        $this->assertSame(AppStatus::Submitted, $this->platformStatus(AppPlatform::Ios));
        $this->assertSame(AppStatus::NeedsAction, $this->platformStatus(AppPlatform::Android));
    }

    public function test_the_test_version_buttons_name_their_platform(): void
    {
        $this->markTestReady();
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->assertSeeHtml('aria-label="Approve the iOS test version"')
            ->assertSeeHtml('aria-label="Report a problem with the iOS test version"');
    }

    // ---- Re-review follow-ups ----

    public function test_no_platform_skips_the_clients_approval_on_its_way_to_the_store(): void
    {
        $this->changer()->change($this->tenant, AppStatus::Building, platforms: [AppPlatform::Ios]);
        $this->markTestReady(AppPlatform::Android);

        foreach ([[AppPlatform::Ios, AppStatus::Live], [AppPlatform::Ios, AppStatus::InReview], [AppPlatform::Android, AppStatus::InReview], [AppPlatform::Android, AppStatus::Live]] as [$platform, $status]) {
            try {
                $this->changer()->change($this->tenant->fresh(), $status, platforms: [$platform]);
                $this->fail("{$platform->value} jumped to {$status->value} without approval.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('before the client approves its test version', $e->getMessage());
            }
        }

        app(TestVersionFeedback::class)->approve($this->tenant->fresh(), AppPlatform::Android, $this->owner);
        $this->assertTrue($this->changer()->change($this->tenant->fresh(), AppStatus::InReview, platforms: [AppPlatform::Android]));
        // Already in the store: moving on needs nothing more.
        $this->assertTrue($this->changer()->change($this->tenant->fresh(), AppStatus::Live, platforms: [AppPlatform::Android]));
    }

    public function test_back_to_setting_up_or_a_store_reset_needs_a_new_approval(): void
    {
        $this->markTestReady();
        app(TestVersionFeedback::class)->approve($this->tenant->fresh(), AppPlatform::Ios, $this->owner);
        $this->assertTrue(AppStatusChanger::latestTestVersionApproved($this->tenant, AppPlatform::Ios));

        $this->changer()->restart($this->tenant->fresh());
        $this->assertFalse(AppStatusChanger::latestTestVersionApproved($this->tenant, AppPlatform::Ios));

        $this->expectException(InvalidArgumentException::class);
        $this->changer()->change($this->tenant->fresh(), AppStatus::StoreSubmitted, platforms: [AppPlatform::Ios]);
    }

    public function test_a_platform_sent_back_to_setting_up_never_locks_the_portal_again(): void
    {
        $this->completeSetup($this->tenant);
        $this->actingAs($this->owner);
        $this->assertTrue($this->tenant->fresh()->inFirstSetup());

        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);
        $this->moveToStore($this->tenant->fresh(), AppStatus::Live, [AppPlatform::Ios]);
        $this->changer()->change($this->tenant->fresh(), AppStatus::SettingUp, platforms: [AppPlatform::Android]);
        // A critical step breaks: the store is disconnected.
        $this->tenant->update(['shopify_admin_token' => null]);

        $tenant = $this->tenant->fresh();
        $this->assertSame(AppStatus::SettingUp, $tenant->appStatus());
        $this->assertFalse($tenant->inFirstSetup());
        $this->assertFalse(SetupLock::isLocked());

        $shopify = collect(app(SetupChecklist::class)->steps($tenant))->firstWhere('key', 'shopify');
        $this->assertSame(SetupStatus::NeedsAttention, $shopify['status']);
        $this->assertFalse(collect(app(SetupChecklist::class)->steps($tenant))->contains('locked', true), 'steps no longer wait for each other');
        $this->assertSame(['shopify'], array_column(ClientSetupAttention::broken(), 'key'));
    }

    public function test_staff_are_told_both_client_only_statuses_come_from_the_client(): void
    {
        $this->changer()->change($this->tenant, AppStatus::Submitted);

        // Both at Submitted: keeping it is allowed; Approved by you is not.
        $this->asStaff()
            ->callAction(self::staffAction('changeAppStatus'), ['platform' => 'both', 'status' => 'approved'])
            ->assertHasFormErrors(['status']);
    }

    public function test_a_store_reset_puts_a_submitted_client_back_on_its_first_setup(): void
    {
        $this->completeSetup($this->tenant);
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);
        $this->changer()->change($this->tenant->fresh(), AppStatus::Building);
        $this->assertFalse($this->tenant->fresh()->inFirstSetup());

        $this->travel(1)->minutes();
        $this->changer()->restart($this->tenant->fresh());
        // The reset empties the store connection and settings.
        $this->tenant->update(['shopify_admin_token' => null]);

        $tenant = $this->tenant->fresh();
        $this->assertTrue($tenant->inFirstSetup());
        $this->assertSame(1, AppSubmission::count(), 'the submission is kept as history');
        $this->assertNull(AppSubmission::openFor($tenant->id));

        $this->actingAs($this->owner);
        $this->assertTrue(SetupLock::isLocked());
        $this->assertSame([], ClientSetupAttention::broken());
        $this->assertSame('shopify', collect(app(SetupChecklist::class)->steps($tenant))->firstWhere('current', true)['key']);
        $this->assertSame(AppStatusEvent::KIND_RESET, AppStatusEvent::latest('id')->first()->kind);

        // Submitting again after the new setup ends the first setup again.
        $this->connectShopify($tenant);
        $this->travel(1)->minutes();
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);
        $this->assertFalse($this->tenant->fresh()->inFirstSetup());
    }
}
