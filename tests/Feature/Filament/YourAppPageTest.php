<?php

namespace Tests\Feature\Filament;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Messages;
use App\Filament\Pages\YourApp;
use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\ClientAppStatus;
use App\Models\ClientRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppStatusChanged;
use App\Services\AppStatusChanger;
use App\Services\Messages\ClientRequests;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\MovesAppToStore;
use Tests\TestCase;

/**
 * Card 10.11: the client's "Your app" page (timeline in three phases, one for both platforms or a
 * tab each, the current step's action, side panel, full history), its sidebar dot, the Overview's
 * short summary, and status emails linking to the page.
 */
class YourAppPageTest extends TestCase
{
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

        Notification::fake();
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
        $this->staff = $this->makeStaff();
    }

    private function change(AppStatus $status, ?array $platforms = null, ?string $reason = null, ?string $note = null, ?string $testLink = null): void
    {
        app(AppStatusChanger::class)->change($this->tenant->fresh(), $status, $reason, platforms: $platforms, note: $note, testLink: $testLink, by: $this->staff);
    }

    /** A fresh session per user (AuthenticateSession signs out a session started by someone else). */
    private function signIn(User $user): static
    {
        $this->flushSession();

        return $this->actingAs($user);
    }

    /** The sidebar badge as a new request works it out (it is kept for the rest of a request). */
    private function badge(): ?string
    {
        Once::flush();

        return YourApp::getNavigationBadge();
    }

    private function member(string $role): User
    {
        $user = $this->makeClient($this->tenant);
        $user->syncRoles([$role]);

        return $user;
    }

    // ---- The page ----

    public function test_every_client_role_opens_the_page_and_staff_go_to_the_clients_list(): void
    {
        foreach ([$this->owner, $this->member('admin'), $this->member('editor')] as $user) {
            $this->signIn($user)->get(YourApp::getUrl())
                ->assertOk()
                ->assertSee('Your app')
                ->assertSee('Finish setting up your app, then submit it to us');
        }

        $this->signIn($this->staff);
        $this->get(YourApp::getUrl())->assertRedirect(TenantResource::getUrl());
        $this->assertFalse(YourApp::shouldRegisterNavigation());
    }

    /** Card 10.12: "Progress" in the "Your app" group, between Setup and Store listing. */
    public function test_the_sidebar_lists_the_page_as_progress_in_the_your_app_group_for_clients_only(): void
    {
        $this->actingAs($this->owner);
        $html = $this->get(Dashboard::getUrl())->assertOk()->getContent();

        preg_match_all('~fi-sidebar-item-label[^>]*>\s*([^<]+?)\s*<~', $html, $matches);
        $labels = $matches[1];
        $at = array_search('Progress', $labels, true);
        $this->assertNotFalse($at);
        $this->assertSame('Setup', $labels[$at - 1]);
        $this->assertSame('Store listing', $labels[$at + 1]);
        $this->assertNotContains('Your app', $labels);

        $this->signIn($this->staff);
        $this->get(TenantResource::getUrl())->assertOk()->assertDontSee(YourApp::getUrl());
    }

    public function test_both_platforms_at_the_same_step_show_one_timeline(): void
    {
        $this->change(AppStatus::Building, note: 'Your build is under way.');
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSeeHtml('data-track="both" data-status="building"')
            ->assertSee('iOS and Android')
            ->assertDontSeeHtml('role="tablist"')
            ->assertDontSeeHtml('data-track="ios"');
    }

    public function test_platforms_at_different_steps_show_a_tab_each_with_its_status(): void
    {
        $this->change(AppStatus::Building, platforms: [AppPlatform::Ios]);
        $this->change(AppStatus::Submitted, platforms: [AppPlatform::Android]);
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSeeHtml('role="tablist"')
            ->assertSeeHtml('data-tab="ios"')
            ->assertSeeHtml('data-tab="android"')
            ->assertSeeHtml('data-track="ios" data-status="building"')
            ->assertSeeHtml('data-track="android" data-status="submitted"')
            ->assertSeeHtml('role="tabpanel"')
            ->assertSee('Building')
            ->assertSee('Submitted to YottoCode')
            ->assertDontSee('iOS and Android');
    }

    public function test_the_steps_are_in_three_phases_with_done_current_and_upcoming(): void
    {
        $this->change(AppStatus::Submitted);
        $this->change(AppStatus::Reviewing);
        $this->change(AppStatus::Building, note: 'Your build is under way.');
        $this->actingAs($this->owner);

        $html = Livewire::test(YourApp::class)
            ->assertSee(['Preparing', 'Building and testing', 'Publishing'])
            ->assertSeeHtml('data-step="submitted"')
            ->assertSee('We\'re building your app')
            ->assertSee('With YottoCode')
            ->assertSee('Nothing for you to do. We\'ll email you when it moves on.')
            ->assertSee('Step 4 of 9')
            ->assertSee('Building usually takes 2 to 3 working days.')
            ->assertSee('You get a test version to try on your phone.')
            ->assertSee('Your build is under way.')
            ->assertSee('We send your app to the store for review.')
            ->assertDontSee($this->staff->email)
            ->html();

        $this->assertMatchesRegularExpression('~data-state="done" data-step="setting_up"~', $html);
        $this->assertMatchesRegularExpression('~data-state="done" data-step="reviewing"~', $html);
        $this->assertMatchesRegularExpression('~data-state="current" data-step="building"\s+aria-current="step"~', $html);
        $this->assertMatchesRegularExpression('~data-state="upcoming" data-step="live"~', $html);
        // Done steps say when and who: staff as "YottoCode".
        $this->assertMatchesRegularExpression('~Submitted to YottoCode.*?yc-track-step-meta">\d+ \w+ \d{4} · YottoCode~s', $html);
        // Phases in order.
        $this->assertTrue(strpos($html, 'data-phase="preparing"') < strpos($html, 'data-phase="building"') && strpos($html, 'data-phase="building"') < strpos($html, 'data-phase="publishing"'));
    }

    public function test_the_owner_and_admins_answer_a_test_version_on_the_page_and_others_are_told_who_does(): void
    {
        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: self::TEST_LINK);
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSee('Your turn: try the iOS test version')
            ->assertSee('Your turn')
            ->assertSee('Install the iOS test version')
            ->assertSeeHtml(e(self::TEST_LINK))
            ->assertActionVisible(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']))
            ->assertActionHidden(TestAction::make('approveTestVersion')->arguments(['platform' => 'android']))
            ->callAction(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']))
            ->assertNotified('Test version approved');

        $this->assertSame(AppStatus::Approved, $this->tenant->fresh()->platforms()['ios']->status);

        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Android], testLink: 'https://play.google.com/apps/internaltest/1');
        $this->actingAs($this->member('admin'));
        Livewire::test(YourApp::class)
            ->callAction(TestAction::make('reportTestProblem')->arguments(['platform' => 'android']), ['problem' => 'The cart button does nothing.'])
            ->assertNotified('Problem sent');

        $this->actingAs($this->member('editor'));
        Livewire::test(YourApp::class)
            // Only the owner or an admin can act: an editor isn't told it's their turn.
            ->assertSee('Waiting for your account owner or an admin to try the Android test version')
            ->assertSee('With your account owner')
            ->assertSeeHtml('data-turn="owner"')
            ->assertDontSee('Your turn')
            ->assertSee('Install the Android test version')
            ->assertSee('Your account owner or an admin approves the test version or reports a problem.')
            ->assertActionHidden(TestAction::make('approveTestVersion')->arguments(['platform' => 'android']))
            ->assertActionHidden(TestAction::make('reportTestProblem')->arguments(['platform' => 'android']))
            // Full history: the problem with its words, closed by default.
            ->assertSee('Full history')
            ->assertSeeHtml('<details class="yc-track-history">')
            ->assertSee('Problem reported')
            ->assertSee('The cart button does nothing.');
    }

    public function test_a_test_version_for_both_platforms_is_the_owners_turn_and_waits_on_them_for_an_editor(): void
    {
        $this->change(AppStatus::TestReady, testLink: self::TEST_LINK);

        $this->actingAs($this->owner);
        Livewire::test(YourApp::class)
            ->assertSee('Your turn: try the test version')
            ->assertSeeHtml('data-turn="client"');
        Livewire::test(ClientAppStatus::class)->assertSee('Your turn');

        $this->actingAs($this->member('editor'));
        Livewire::test(YourApp::class)
            ->assertSee('Waiting for your account owner or an admin to try the test version')
            ->assertSeeHtml('data-turn="owner"')
            ->assertDontSee('Your turn');
        Livewire::test(ClientAppStatus::class)
            ->assertSee('With your account owner')
            ->assertDontSee('Your turn');
    }

    public function test_the_test_version_words_are_in_arabic(): void
    {
        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: self::TEST_LINK);
        app()->setLocale('ar');
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSee('دورك: جرّب النسخة التجريبية على iOS')
            ->assertSeeHtml('aria-label="وافق على النسخة التجريبية على iOS"')
            ->callAction(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']))
            ->assertNotified('تمت الموافقة على النسخة التجريبية');
    }

    public function test_needs_your_action_shows_the_reason_a_reply_and_keeps_the_step_reached(): void
    {
        $this->change(AppStatus::Building);
        $this->change(AppStatus::NeedsAction, reason: 'Send us your Apple developer account invite.');
        $this->actingAs($this->owner);

        $html = Livewire::test(YourApp::class)
            ->assertSee('Your turn: we need something from you')
            ->assertSee('What we need from you')
            ->assertSee('Send us your Apple developer account invite.')
            ->assertSee('Reply in Messages')
            ->assertSeeHtml(e(Messages::getUrl()))
            ->assertSee('Step 4 of 9')
            ->html();

        $this->assertMatchesRegularExpression('~data-state="current" data-step="building"\s+aria-current="step"\s+data-side="needs_action"~', $html);
    }

    public function test_rejected_shows_the_stores_reason_and_what_we_do_next(): void
    {
        $this->moveToStore($this->tenant, AppStatus::InReview);
        $this->change(AppStatus::Rejected, platforms: [AppPlatform::Ios], reason: 'Guideline 4.2: add more features.', note: 'We add a store locator and send it again.');
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSee('Apple asked for changes. We\'re on it')
            ->assertSee('Rejected by Apple')
            ->assertSee('What the store said')
            ->assertSee('Guideline 4.2: add more features.')
            ->assertSee('What we do next')
            ->assertSee('We add a store locator and send it again.')
            ->assertSeeHtml('data-side="rejected"')
            ->assertSee('Step 8 of 9');
    }

    public function test_store_review_gives_the_usual_time_per_store(): void
    {
        $this->moveToStore($this->tenant, AppStatus::InReview);
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSee('Apple and Google are reviewing your app')
            ->assertSee('With the store')
            ->assertSee('Apple\'s review usually takes 1 to 3 days, Google\'s 1 to 7 days.');
    }

    public function test_the_side_panel_has_requests_messages_guides_and_the_store_listing(): void
    {
        app(ClientRequests::class)->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Which countries do you ship to?');
        $this->actingAs($this->owner);

        $this->get(YourApp::getUrl())
            ->assertOk()
            ->assertSee('YottoCode needs from you')
            ->assertSee('Which countries do you ship to?')
            ->assertSee('Message us')
            ->assertSee('Before we can publish your app')
            ->assertSee('Store listing');

        // An editor neither reads the account guides nor edits the store listing.
        $this->signIn($this->member('editor'));
        $this->get(YourApp::getUrl())
            ->assertOk()
            ->assertSee('Message us')
            ->assertDontSee('Before we can publish your app')
            ->assertDontSeeHtml('data-card="store-listing"');

        // Live: no more guides.
        $this->tenant->forceFill(['app_status' => 'live'])->save();
        $this->signIn($this->owner);
        $this->get(YourApp::getUrl())->assertOk()->assertDontSee('Before we can publish your app');
    }

    public function test_another_clients_app_is_never_shown(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        app(AppStatusChanger::class)->change($other, AppStatus::NeedsAction, 'Secret reason of the other client.', by: $this->staff);
        $this->change(AppStatus::Building);
        $this->actingAs($this->owner);

        Livewire::test(YourApp::class)
            ->assertSee('We\'re building your app')
            ->assertDontSee('Secret reason of the other client.');
        Livewire::test(ClientAppStatus::class)->assertDontSee('Secret reason of the other client.');
        $this->assertNull($this->badge());
    }

    public function test_staff_get_no_client_actions(): void
    {
        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: self::TEST_LINK);
        $this->actingAs($this->staff);

        Livewire::test(YourApp::class)->assertRedirect(TenantResource::getUrl());
        $this->assertFalse((fn (): bool => $this->mayAnswerTest(['platform' => 'ios']))->call(new YourApp));
        $this->assertFalse((fn (): bool => $this->mayAnswerTest(['platform' => 'ios']))->call(new ClientAppStatus));

        $this->assertNull($this->badge());
        $this->assertSame(AppStatus::TestReady, $this->tenant->fresh()->platforms()['ios']->status);
    }

    // ---- Sidebar dot ----

    public function test_the_sidebar_dot_shows_when_it_is_the_clients_turn(): void
    {
        $this->actingAs($this->owner);
        $this->assertNull($this->badge());

        $this->change(AppStatus::Building);
        $this->assertNull($this->badge());

        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: self::TEST_LINK);
        $this->assertNotNull($this->badge());
        $this->assertSame('Something for you to do', YourApp::getNavigationBadgeTooltip());
        $this->assertNotNull($this->badge());
        $this->get(YourApp::getUrl())->assertOk()->assertSee('Something for you to do');

        // An editor can't answer a test version: no dot for them.
        $this->actingAs($this->member('editor'));
        $this->assertNull($this->badge());

        $this->change(AppStatus::NeedsAction, platforms: [AppPlatform::Android], reason: 'Accept the Google Play invite.');
        $this->assertNotNull($this->badge());
    }

    public function test_the_dot_is_worked_out_once_per_request(): void
    {
        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: self::TEST_LINK);
        $this->actingAs($this->owner);
        Once::flush();

        DB::enableQueryLog();
        $this->assertNotNull(YourApp::getNavigationBadge());
        $first = count(DB::getQueryLog());

        YourApp::getNavigationBadgeTooltip();
        YourApp::getNavigationBadge();
        YourApp::getNavigationBadgeTooltip();
        $this->assertSame($first, count(DB::getQueryLog()), 'The badge and its tooltip are worked out once.');
        // The client the user already has, its two platforms and the open requests.
        $this->assertLessThanOrEqual(4, $first);
        DB::disableQueryLog();

        // Another user in the same process gets their own answer.
        $this->actingAs($this->member('editor'));
        $this->assertNull(YourApp::getNavigationBadge());
    }

    public function test_an_open_request_puts_the_dot_on(): void
    {
        $this->actingAs($this->owner);
        $this->change(AppStatus::Building);
        $request = app(ClientRequests::class)->open($this->tenant->fresh(), $this->staff, ClientRequest::KIND_ANSWER, 'Which countries do you ship to?');
        $this->assertNotNull($this->badge());

        $request->forceFill(['status' => ClientRequest::ANSWERED])->save();
        $this->change(AppStatus::Building);
        $this->assertNull($this->badge());
    }

    // ---- Overview summary ----

    public function test_the_overview_shows_a_short_summary_with_a_link_to_the_page(): void
    {
        $this->change(AppStatus::Building, note: 'Your build is under way.');
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->assertSeeHtml('data-track="both" data-status="building"')
            ->assertSee('iOS and Android')
            ->assertSee('Step 4 of 9')
            ->assertSee('Next: Test version ready')
            ->assertSee('With YottoCode')
            ->assertSee('Track your app')
            ->assertSeeHtml(e(YourApp::getUrl()))
            // The long pill rows and timelines live on the page now.
            ->assertDontSeeHtml('yc-app-status-step')
            ->assertDontSee('Your build is under way.')
            ->assertDontSee('Timeline');

        $this->assertSame(9, substr_count(Livewire::test(ClientAppStatus::class)->html(), 'yc-track-summary-segment'));
    }

    public function test_the_overview_summary_has_a_row_per_platform_once_they_differ_and_keeps_the_test_version_buttons(): void
    {
        $this->change(AppStatus::Building, platforms: [AppPlatform::Android]);
        $this->change(AppStatus::TestReady, platforms: [AppPlatform::Ios], testLink: self::TEST_LINK);
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->assertSeeHtml('data-track="ios" data-status="test_ready"')
            ->assertSeeHtml('data-track="android" data-status="building"')
            ->assertSee('Your turn')
            ->assertSee('Install the iOS test version')
            ->assertSeeHtml('aria-label="Approve the iOS test version"')
            ->callAction(TestAction::make('approveTestVersion')->arguments(['platform' => 'ios']))
            ->assertNotified('Test version approved');
    }

    public function test_the_overview_summary_shows_our_reason_with_a_reply(): void
    {
        $this->change(AppStatus::NeedsAction, reason: 'Send us your Apple developer account invite.');
        $this->actingAs($this->owner);

        Livewire::test(ClientAppStatus::class)
            ->assertSee('Needs your action')
            ->assertSee('What we need from you')
            ->assertSee('Send us your Apple developer account invite.')
            ->assertSee('Reply in Messages');
    }

    // ---- Emails ----

    public function test_status_emails_link_to_the_page(): void
    {
        $this->change(AppStatus::TestReady, testLink: self::TEST_LINK);

        Notification::assertSentTo($this->owner, AppStatusChanged::class, function (AppStatusChanged $mail): bool {
            $message = $mail->toMail($this->owner);
            $html = (string) $message->render();

            $this->assertStringContainsString(e(YourApp::getUrl(panel: 'admin')), $html);
            $this->assertStringContainsString('Track your app', $html);
            $this->assertStringContainsString('on the Your app page', $html);

            return true;
        });
    }

    // ---- Words ----

    public function test_every_word_is_in_english_and_arabic(): void
    {
        $en = Arr::dot(require lang_path('en/app_status.php'));
        $ar = Arr::dot(require lang_path('ar/app_status.php'));

        $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($ar))), 'Arabic is missing words.');
        $this->assertSame([], array_values(array_diff(array_keys($ar), array_keys($en))), 'Arabic has words English lacks.');

        foreach (AppStatus::cases() as $status) {
            foreach (['en', 'ar'] as $locale) {
                $this->assertNotNull($status->text('headline', null, $locale), "{$status->value} headline ({$locale})");
                $this->assertNotNull($status->text('next', null, $locale), "{$status->value} next ({$locale})");
            }
        }

        $this->assertSame('تراجع Apple تطبيقك الآن', AppStatus::InReview->text('headline', AppPlatform::Ios, 'ar'));
        $this->assertNull(AppStatus::TestReady->text('usual'));
    }
}
