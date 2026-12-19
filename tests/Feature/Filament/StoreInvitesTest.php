<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Enums\StoreAccount;
use App\Filament\Guides\Guide;
use App\Filament\Pages\Setup;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Schemas\StoreInviteSettings;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Overview\StaffOverview;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 10.2: the App store accounts step. The client invites YottoCode to their Apple Developer and
 * Google Play Console accounts and presses "I've invited YottoCode" per store; staff mark each invite
 * accepted or not received (with a reason the client sees); the step is done when both are accepted
 * and it counts towards ready to publish.
 */
class StoreInvitesTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
    }

    /** @return array<string, mixed> */
    private function step(): array
    {
        SetupChecklist::forget($this->tenant->id);

        return collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'app_stores');
    }

    private function storeStatus(StoreAccount $store): SetupStatus
    {
        return SetupChecklist::storeInvite($this->tenant->fresh(), $store)['status'];
    }

    private function asStaff(?User $staff = null): Testable
    {
        $this->actingAs($staff ?? $this->makeStaff());

        return Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()]);
    }

    private static function staffAction(string $name): TestAction
    {
        return TestAction::make($name)->schemaComponent('store-invites.store-invite-actions', 'form');
    }

    // ---- Step status ----

    public function test_the_step_comes_right_after_firebase_and_is_to_do_until_both_invites_are_sent(): void
    {
        $keys = array_column(app(SetupChecklist::class)->steps($this->tenant), 'key');
        $this->assertSame(array_search('firebase', $keys, true) + 1, array_search('app_stores', $keys, true));
        $this->assertSame('App store accounts', $this->step()['title']);

        $this->assertSame(SetupStatus::ToDo, $this->step()['status']);

        // One store sent: still the client's turn for the other.
        $this->tenant->forceFill(['apple_invited_at' => now()])->save();
        $this->assertSame(SetupStatus::Waiting, $this->storeStatus(StoreAccount::Apple));
        $this->assertSame(SetupStatus::ToDo, $this->storeStatus(StoreAccount::Google));
        $this->assertSame(SetupStatus::ToDo, $this->step()['status']);

        // Both sent: waiting for YottoCode to accept.
        $this->tenant->forceFill(['google_invited_at' => now()])->save();
        $this->assertSame(SetupStatus::Waiting, $this->step()['status']);
        $this->assertStringContainsString('We\'re accepting your invites', $this->step()['missing']);

        // One accepted, the other still waiting.
        $this->tenant->forceFill(['apple_invite_accepted_at' => now()])->save();
        $this->assertSame(SetupStatus::Done, $this->storeStatus(StoreAccount::Apple));
        $this->assertSame(SetupStatus::Waiting, $this->step()['status']);

        $this->tenant->forceFill(['google_invite_accepted_at' => now()])->save();
        $this->assertSame(SetupStatus::Done, $this->step()['status']);
    }

    public function test_an_invite_sent_back_needs_attention_with_the_reason(): void
    {
        $this->tenant->forceFill([
            'apple_invite_accepted_at' => now(),
            'google_invite_problem' => 'Send it to apps@yottocode.com, not our support address.',
        ])->save();

        $this->assertSame(SetupStatus::NeedsAttention, $this->step()['status']);
        $invite = SetupChecklist::storeInvite($this->tenant->fresh(), StoreAccount::Google);
        $this->assertSame('Invite not received', $invite['label']);
        $this->assertSame('Send it to apps@yottocode.com, not our support address.', $invite['note']);
    }

    public function test_readiness_needs_both_invites_accepted(): void
    {
        $this->completeSetup($this->tenant);
        $this->assertTrue(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));

        $this->tenant->forceFill(['google_invite_accepted_at' => null])->save();
        SetupChecklist::forget($this->tenant->id);
        $this->assertFalse(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));
    }

    // ---- The client's buttons ----

    public function test_the_client_presses_ive_invited_yottocode_per_store_and_staff_are_told(): void
    {
        $this->holdOnSetup();
        $this->completeCriticalSetup($this->tenant);
        $staff = $this->makeStaff();
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('data-step="app_stores"', false)
            ->assertSee('Apple Developer')
            ->assertSee('Google Play Console')
            ->assertSee('wire:click="markStoreInvited(&#039;apple&#039;)"', false)
            ->assertSee('wire:click="markStoreInvited(&#039;google&#039;)"', false)
            ->assertSee(e(Guide::DeveloperAccounts->url('apple-invite')), false)
            ->assertSee(e(Guide::DeveloperAccounts->url('google-invite')), false);

        Livewire::test(Setup::class)->call('markStoreInvited', 'apple')->assertNotified('Thanks, we\'ll take it from here');

        $this->assertNotNull($invitedAt = $this->tenant->fresh()->apple_invited_at);
        $this->assertNull($this->tenant->fresh()->google_invited_at);
        $this->assertSame(SetupStatus::Waiting, $this->storeStatus(StoreAccount::Apple));
        $this->assertSame(1, $staff->notifications()->count());
        $this->assertStringContainsString('Apple Developer invite', $staff->notifications()->first()->data['title']);

        // Pressing again (a stale page) changes nothing and tells nobody.
        $this->travel(1)->days();
        Livewire::test(Setup::class)->call('markStoreInvited', 'apple');
        $this->assertEquals($invitedAt, $this->tenant->fresh()->apple_invited_at);
        $this->assertSame(1, $staff->notifications()->count());

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Waiting for YottoCode to accept')
            ->assertDontSee('wire:click="markStoreInvited(&#039;apple&#039;)"', false)
            ->assertSee('wire:click="markStoreInvited(&#039;google&#039;)"', false);

        Livewire::test(Setup::class)->call('markStoreInvited', 'google');
        $this->assertSame(SetupStatus::Waiting, $this->step()['status']);
        $this->assertSame(2, $staff->notifications()->count());
        $this->assertContains('store_invite', array_column(collect(app(StaffOverview::class)->needingAttention())->firstWhere('id', $this->tenant->id)['reasons'], 'key'));
    }

    public function test_two_presses_at_once_record_one_date_and_tell_staff_once(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $staff = $this->makeStaff();
        $this->actingAs($this->owner);

        $page = Livewire::test(Setup::class);
        DB::table('tenants')->where('id', $this->tenant->id)->update(['google_invited_at' => now()->subMinute()]);
        $page->call('markStoreInvited', 'google');

        $this->assertSame(0, $staff->notifications()->count());
        $this->assertTrue($this->tenant->fresh()->google_invited_at->lt(now()));
    }

    public function test_the_buttons_need_the_critical_steps_an_owner_or_admin_and_a_real_store(): void
    {
        $this->actingAs($this->owner);
        Livewire::test(Setup::class)->call('markStoreInvited', 'apple');
        $this->assertNull($this->tenant->fresh()->apple_invited_at, 'locked until the critical steps are done');

        $this->completeCriticalSetup($this->tenant);
        Livewire::test(Setup::class)->call('markStoreInvited', 'windows')->assertNotFound();

        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);
        Livewire::test(Setup::class)->call('markStoreInvited', 'apple')->assertForbidden();
        $this->assertNull($this->tenant->fresh()->apple_invited_at);
    }

    public function test_sending_again_after_a_send_back_clears_the_reason(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->tenant->forceFill(['apple_invite_problem' => 'Wrong role: choose Admin.'])->save();
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Invite not received')
            ->assertSee('Wrong role: choose Admin.')
            ->assertSee('wire:click="markStoreInvited(&#039;apple&#039;)"', false);

        Livewire::test(Setup::class)->call('markStoreInvited', 'apple');

        $this->tenant->refresh();
        $this->assertNotNull($this->tenant->apple_invited_at);
        $this->assertNull($this->tenant->apple_invite_problem);
        $this->assertSame(SetupStatus::Waiting, $this->storeStatus(StoreAccount::Apple));
    }

    // ---- Staff on the Client form ----

    public function test_staff_see_the_invites_on_the_client_form_and_clients_do_not(): void
    {
        $this->tenant->forceFill(['apple_invited_at' => now()])->save();
        $this->actingAs($this->makeStaff());

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertSee('App store accounts')
            ->assertSee('Apple Developer: the client sent the invite on')
            ->assertSee('Google Play Console: not invited yet.');

        $this->actingAs($this->owner);
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertDontSee('Apple Developer: the client sent the invite on');
    }

    public function test_staff_accept_an_invite(): void
    {
        $this->tenant->forceFill(['apple_invited_at' => now()])->save();

        $this->asStaff()
            ->callAction(self::staffAction('appleInviteAccepted'))
            ->assertNotified('Apple Developer invite marked accepted');

        $this->assertNotNull($this->tenant->fresh()->apple_invite_accepted_at);
        $this->assertSame(SetupStatus::Done, $this->storeStatus(StoreAccount::Apple));
        $this->assertSame(SetupStatus::ToDo, $this->step()['status'], 'Google still to do');

        // Accepted: no accept button any more; the summary says when.
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertSee('Apple Developer: invite accepted on');
        $this->asStaff()
            ->assertActionDoesNotExist(self::staffAction('appleInviteAccepted'))
            ->assertActionVisible(self::staffAction('googleInviteAccepted'));
    }

    public function test_staff_send_an_invite_back_with_a_reason_the_client_sees(): void
    {
        $this->tenant->forceFill(['google_invited_at' => now()])->save();

        $this->asStaff()
            ->mountAction(self::staffAction('googleInviteNotReceived'))
            ->assertSchemaStateSet(['reason' => StoreInviteSettings::DEFAULT_REASON]);

        $this->asStaff()
            ->callAction(self::staffAction('googleInviteNotReceived'), ['reason' => 'We got a Viewer invite. Send it again with Admin (all permissions).'])
            ->assertHasNoFormErrors()
            ->assertNotified('Google Play Console invite sent back to the client');

        $this->tenant->refresh();
        $this->assertNull($this->tenant->google_invited_at);
        $this->assertSame('We got a Viewer invite. Send it again with Admin (all permissions).', $this->tenant->google_invite_problem);
        $this->assertSame(SetupStatus::NeedsAttention, $this->step()['status']);

        // Already sent back: only "Invite accepted" is offered; the summary shows what the client sees.
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertSee('Google Play Console: sent back as not received');
        $this->asStaff()
            ->assertActionDoesNotExist(self::staffAction('googleInviteNotReceived'))
            ->assertActionVisible(self::staffAction('googleInviteAccepted'));
    }

    public function test_only_a_sent_invite_waiting_for_us_can_be_sent_back(): void
    {
        // Apple accepted, Google never sent: neither can be sent back.
        $this->tenant->forceFill(['apple_invited_at' => now(), 'apple_invite_accepted_at' => now()])->save();

        $this->asStaff()
            ->assertActionDoesNotExist(self::staffAction('appleInviteNotReceived'))
            ->assertActionDoesNotExist(self::staffAction('googleInviteNotReceived'))
            ->assertActionVisible(self::staffAction('googleInviteAccepted'));

        $this->tenant->forceFill(['google_invited_at' => now()])->save();
        $this->asStaff()->assertActionVisible(self::staffAction('googleInviteNotReceived'));
    }

    public function test_the_store_buttons_and_guide_links_name_their_store(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->actingAs($this->owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('aria-label="I&#039;ve invited YottoCode to Apple Developer"', false)
            ->assertSee('aria-label="I&#039;ve invited YottoCode to Google Play Console"', false)
            ->assertSee('<span class="sr-only"> to Apple Developer (opens in a new tab)</span>', false)
            ->assertSee('<span class="sr-only"> to Google Play Console (opens in a new tab)</span>', false);
    }

    public function test_a_reason_is_required_to_send_an_invite_back(): void
    {
        $this->tenant->forceFill(['google_invited_at' => now()])->save();

        $this->asStaff()
            ->callAction(self::staffAction('googleInviteNotReceived'), ['reason' => ''])
            ->assertHasFormErrors(['reason' => 'required']);

        $this->assertNotNull($this->tenant->fresh()->google_invited_at);
    }

    public function test_clients_cannot_run_the_staff_actions(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionDoesNotExist(self::staffAction('appleInviteAccepted'));

        $this->assertNull($this->tenant->fresh()->apple_invite_accepted_at);
    }

    public function test_accepting_the_last_invite_makes_the_app_ready_to_publish(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->gatewayThatPassed($this->tenant);
        $this->connectFirebase($this->tenant);
        $this->chooseAnalytics($this->tenant);
        $this->chooseSignIn($this->tenant);
        $this->publishHome($this->tenant);
        $this->tenant->forceFill(['apple_invited_at' => now(), 'apple_invite_accepted_at' => now(), 'google_invited_at' => now()])->save();
        $this->assertFalse(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));

        $this->asStaff()->callAction(self::staffAction('googleInviteAccepted'));

        // Card 10.3: the client can submit now; nothing moves until they do.
        $this->assertTrue(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));
        $this->assertSame(AppStatus::SettingUp, $this->tenant->fresh()->appStatus());
    }
}
