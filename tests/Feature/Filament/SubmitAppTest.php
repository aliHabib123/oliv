<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\SignInOptions;
use App\Filament\Pages\Setup;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\NewBuildNotice;
use App\Filament\Widgets\ClientSetupProgress;
use App\Models\AppSubmission;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppStatusChanged;
use App\Notifications\StaffEmail;
use App\Services\AppStatusChanger;
use App\Services\AppSubmitter;
use App\Services\Overview\StaffOverview;
use App\Services\SubmitRefused;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\MovesAppToStore;
use Tests\TestCase;

/**
 * Card 10.3: "Submit my app". The button on Setup and the Overview, disabled with the steps left
 * until Setup is done; the server checks again; a submission record, status Submitted, the owner's
 * status email, staff's bell notification and email; one open submission at a time; owner and
 * admins only; and the "needs a new app version" notice once the app is submitted.
 */
class SubmitAppTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use MovesAppToStore;
    use RefreshDatabase;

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

    private function submit(?User $user = null): AppSubmission
    {
        return app(AppSubmitter::class)->submit($this->tenant->fresh(), $user ?? $this->owner);
    }

    // ---- The button ----

    public function test_the_button_is_disabled_with_the_steps_left_until_setup_is_done(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Submit my app')
            ->assertSee('6 steps left: Payments, Add YottoCode to your Firebase project, App store accounts, Analytics, Google and Apple sign-in, Publish your Home screen.');

        Livewire::test(Setup::class)->assertActionVisible('submitApp')->assertActionDisabled('submitApp');
        Livewire::test(ClientSetupProgress::class)->assertSee('6 steps left: Payments')->assertActionDisabled('submitApp');

        // Calling it anyway does nothing.
        Livewire::test(Setup::class)->callAction('submitApp');
        $this->assertSame(0, AppSubmission::count());
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
    }

    public function test_the_owner_submits_from_setup_and_everyone_is_told(): void
    {
        Notification::fake();
        $this->completeSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()->assertSee('Everything is in place. Submit your app and we start building it.');

        Livewire::test(Setup::class)
            ->assertActionEnabled('submitApp')
            ->mountAction('submitApp')
            ->assertMountedActionModalSee(['Submit your app to YottoCode?', 'they reach your shoppers after the next update'])
            ->callMountedAction()
            ->assertNotified('Your app is submitted');

        $submission = AppSubmission::sole();
        $this->assertSame($this->tenant->id, $submission->tenant_id);
        $this->assertSame($this->owner->id, $submission->submitted_by);
        $this->assertSame(['ios', 'android'], $submission->platforms);
        $this->assertSame(AppSubmission::STATUS_OPEN, $submission->status);
        $this->assertNotNull($submission->submitted_at);
        $this->assertSame(AppStatus::Submitted, $this->tenant->fresh()->appStatus());

        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);
        Notification::assertSentTo($this->owner, AppStatusChanged::class, fn (AppStatusChanged $mail): bool => $mail->status === AppStatus::Submitted);
        Notification::assertSentToTimes($this->staff, DatabaseNotification::class, 1);
        Notification::assertSentTo($this->staff, DatabaseNotification::class, fn (DatabaseNotification $notification): bool => $notification->data['title'] === 'App submitted'
            && str_contains($notification->data['body'], 'Acme'));
        Notification::assertSentTo($this->staff, StaffEmail::class, function (StaffEmail $mail): bool {
            $message = $mail->toMail($this->staff);

            return $message->subject === 'App submitted: Acme' && str_contains($message->introLines[0], 'iOS and Android');
        });
        Notification::assertNotSentTo($this->owner, DatabaseNotification::class);

        // Afterwards the button is gone and Setup says when it was submitted.
        $this->get(Setup::getUrl())->assertOk()->assertSee('You submitted your app on');
        Livewire::test(Setup::class)->assertActionHidden('submitApp');
    }

    public function test_a_real_staff_notification_lands_in_the_bell(): void
    {
        $this->completeSetup($this->tenant);
        $this->submit();

        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertSame('App submitted', $this->staff->notifications()->first()->data['title']);
        $this->assertSame(0, $this->owner->notifications()->count());
    }

    public function test_the_overview_widget_submits_too(): void
    {
        Notification::fake();
        $this->completeSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get('/admin')->assertOk()->assertSee('Submit my app');

        Livewire::test(ClientSetupProgress::class)->callAction('submitApp')->assertNotified('Your app is submitted');

        $this->assertSame(1, AppSubmission::count());
        $this->assertSame(AppStatus::Submitted, $this->tenant->fresh()->appStatus());
    }

    public function test_finishing_setup_moves_nothing_on_its_own(): void
    {
        Notification::fake();
        $this->completeSetup($this->tenant);

        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
        $this->assertSame(0, AppSubmission::count());
        Notification::assertNothingSent();
    }

    // ---- Server checks ----

    public function test_the_server_checks_the_steps_again(): void
    {
        $this->completeSetup($this->tenant);
        $this->actingAs($this->owner);
        $page = Livewire::test(Setup::class)->assertActionEnabled('submitApp');

        // A step broke after the page was opened.
        $this->tenant->update(['shopify_admin_token' => null]);

        $page->callAction('submitApp');
        $this->assertSame(0, AppSubmission::count());
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());

        $this->expectException(SubmitRefused::class);
        $this->expectExceptionMessage('1 step left: Connect your store.');
        $this->submit();
    }

    public function test_a_second_submit_while_one_is_open_is_refused(): void
    {
        $this->completeSetup($this->tenant);
        $this->submit();

        try {
            $this->submit();
            $this->fail('A second submission went through.');
        } catch (SubmitRefused $e) {
            $this->assertStringContainsString('already submitted', $e->getMessage());
        }

        // Even with the status moved back by hand, the open submission still blocks a second one.
        $this->tenant->forceFill(['app_status' => AppStatus::SettingUp])->save();
        $this->expectException(SubmitRefused::class);
        $this->submit();
    }

    public function test_a_stale_page_pressing_again_makes_no_second_submission(): void
    {
        $this->completeSetup($this->tenant);
        Notification::fake();
        $this->actingAs($this->owner);

        // The confirmation is open on this page while another tab submits.
        $page = Livewire::test(Setup::class)->mountAction('submitApp');
        $this->submit();

        $page->callMountedAction();
        $this->assertSame(1, AppSubmission::count());
        Notification::assertSentToTimes($this->owner, AppStatusChanged::class, 1);
        Notification::assertSentToTimes($this->staff, StaffEmail::class, 1);
    }

    public function test_only_the_owner_and_admins_submit(): void
    {
        $this->completeSetup($this->tenant);
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);

        $this->get(Setup::getUrl())->assertOk()->assertSee('Your account owner or an admin submits the app.');
        Livewire::test(Setup::class)->assertActionHidden('submitApp');

        try {
            $this->submit($editor);
            $this->fail('An editor submitted.');
        } catch (SubmitRefused) {
        }

        // Another client's owner can't submit this client's app.
        $other = $this->makeClient();
        try {
            $this->submit($other);
            $this->fail('Another client submitted.');
        } catch (SubmitRefused) {
        }

        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $this->submit($admin);
        $this->assertSame($admin->id, AppSubmission::sole()->submitted_by);
    }

    public function test_staff_never_see_the_button(): void
    {
        $this->completeSetup($this->tenant);
        $this->actingAs($this->staff);

        $this->get('/admin')->assertOk()->assertDontSee('Submit my app');
    }

    // ---- Closing ----

    public function test_back_to_setting_up_or_live_closes_the_submission_and_the_client_can_submit_again(): void
    {
        $this->completeSetup($this->tenant);
        $this->submit();

        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::Building);
        $this->assertNotNull(AppSubmission::openFor($this->tenant->id), 'still being worked on');

        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::SettingUp);
        $this->assertNull(AppSubmission::openFor($this->tenant->id));
        $this->assertNotNull(AppSubmission::sole()->closed_at);

        $this->submit();
        $this->assertSame(2, AppSubmission::count());

        $this->moveToStore($this->tenant->fresh(), AppStatus::Live);
        $this->assertNull(AppSubmission::openFor($this->tenant->id));
    }

    public function test_staff_see_a_submitted_client_in_clients_needing_attention(): void
    {
        $this->completeSetup($this->tenant);
        $this->submit();

        $reasons = collect(app(StaffOverview::class)->needingAttention())->firstWhere('id', $this->tenant->id)['reasons'] ?? [];

        $this->assertContains('submitted', array_column($reasons, 'key'));
    }

    // ---- Pages whose changes need a new app version ----

    public function test_build_pages_say_changes_need_a_new_app_version_once_submitted(): void
    {
        $this->completeSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get(Branding::getUrl())->assertOk()->assertDontSee(NewBuildNotice::TEXT);
        $this->get(SignInOptions::getUrl())->assertOk()->assertDontSee(NewBuildNotice::TEXT);

        $this->submit();

        // A new request, as in the browser: the signed-in user's client is read again.
        $this->actingAs($this->owner->fresh());
        $this->get(Branding::getUrl())->assertOk()->assertSee(NewBuildNotice::TEXT);
        $this->get(SignInOptions::getUrl())->assertOk()->assertSee(NewBuildNotice::TEXT);
    }

    public function test_staff_see_the_notice_next_to_firebase_and_the_app_icon_once_submitted(): void
    {
        $this->completeSetup($this->tenant);
        $this->submit();
        $this->actingAs($this->staff);

        $html = $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, e(NewBuildNotice::STAFF_TEXT)));
    }

    public function test_needs_your_action_before_any_submission_shows_no_notice(): void
    {
        $this->completeSetup($this->tenant);
        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::NeedsAction, 'Send us your logo as a PNG.');
        $this->assertFalse(NewBuildNotice::applies($this->tenant->fresh()));

        $this->actingAs($this->owner->fresh());
        $this->get(Branding::getUrl())->assertOk()->assertDontSee(NewBuildNotice::TEXT);
        $this->get(SignInOptions::getUrl())->assertOk()->assertDontSee(NewBuildNotice::TEXT);
    }

    public function test_staff_see_no_notice_for_needs_your_action_before_any_submission(): void
    {
        app(AppStatusChanger::class)->change($this->tenant, AppStatus::NeedsAction, 'Send us your logo as a PNG.');
        $this->actingAs($this->staff);

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertDontSee(e(NewBuildNotice::STAFF_TEXT), false)
            ->assertDontSee('submitted for building');
    }

    public function test_a_submission_still_counts_after_the_app_moves_on(): void
    {
        $this->completeSetup($this->tenant);
        $this->submit();
        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::NeedsAction, 'Send us your logo as a PNG.');

        $this->assertTrue(NewBuildNotice::applies($this->tenant->fresh()));
    }

    public function test_the_migration_turns_ready_to_publish_clients_into_submitted_ones(): void
    {
        Schema::drop('app_submissions');
        DB::table('tenants')->where('id', $this->tenant->id)->update(['app_status' => 'ready_to_publish', 'app_status_changed_at' => '2027-01-02 10:00:00']);
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);

        (require database_path('migrations/2027_01_15_200000_create_app_submissions_table.php'))->up();

        $this->assertSame(AppStatus::Submitted, $this->tenant->fresh()->appStatus());
        $this->assertSame(AppStatus::SettingUp, $other->fresh()->appStatus());
        $submission = AppSubmission::sole();
        $this->assertSame($this->tenant->id, $submission->tenant_id);
        $this->assertNull($submission->submitted_by);
        $this->assertSame('2027-01-02 10:00:00', $submission->submitted_at->format('Y-m-d H:i:s'));
        $this->assertSame(AppSubmission::STATUS_OPEN, $submission->status);

        $this->actingAs($this->owner->fresh());
        $this->get(Setup::getUrl())->assertOk()->assertSee('You submitted your app on 2 Jan 2027');
    }

    public function test_the_client_form_has_no_notice_while_setting_up(): void
    {
        $this->actingAs($this->staff);

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertDontSee(e(NewBuildNotice::STAFF_TEXT), false);
    }

    public function test_the_submit_action_is_found_on_the_setup_page(): void
    {
        // Guards the action name both pages render ({{ $this->submitAppAction }}).
        $this->actingAs($this->owner);
        Livewire::test(Setup::class)->assertActionExists(TestAction::make('submitApp'));
    }
}
