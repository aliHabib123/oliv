<?php

namespace Tests\Feature\Filament;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\Messages;
use App\Filament\Pages\Settings\Analytics;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\SignInOptions;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\Setup;
use App\Filament\Pages\WelcomeScreens;
use App\Filament\Pages\YourApp;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\ClientMessages;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Http\Middleware\EnsureSetupStepOpen;
use App\Models\AppConfiguration;
use App\Models\ClientRequest;
use App\Models\PaymentGateway;
use App\Models\SetupReopening;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppStatusChanger;
use App\Services\AppSubmitter;
use App\Services\Messages\ClientRequests;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepAccess;
use App\Services\Setup\SetupStepClosed;
use App\Support\Onboarding\OnboardingLink;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Feature\Filament\Concerns\SendsAppToYottoCode;
use Tests\TestCase;

/**
 * Card 10.12: once the client submits their app, every Setup step is closed (SetupEditing): Setup
 * shows "Sent to YottoCode" with "Ask for a change", the pages behind the steps open read-only with
 * a banner and refuse saves on the server, the sign-up wizard's steps save nothing. Content pages
 * stay editable. After Live the build steps stay closed and categories, store details and payments
 * open. Staff reopen ticked steps for one client with a request or Needs your action; answering the
 * request or "Send changes to YottoCode" closes them with a staff bell; staff close them on the
 * Client page; every reopen and close is in the app's history. Staff are never locked.
 */
class SetupEditingTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use RefreshDatabase;
    use SendsAppToYottoCode;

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
        $this->completeCriticalSetup($this->tenant);
        $this->chooseSignIn($this->tenant);
    }

    private function send(?Tenant $tenant = null, ?User $by = null): void
    {
        $this->sendAppToYottoCode($tenant ?? $this->tenant, $by ?? $this->owner);
    }

    private function access(string $step, ?Tenant $tenant = null): SetupStepAccess
    {
        return app(SetupEditing::class)->access(($tenant ?? $this->tenant)->fresh(), $step);
    }

    private function appName(?Tenant $tenant = null): ?string
    {
        return AppConfiguration::where('tenant_id', ($tenant ?? $this->tenant)->id)->sole()->config['basic']['app_name'] ?? null;
    }

    private function saveBranding(string $name): Testable
    {
        return Livewire::test(Branding::class)->set('data.basic.app_name', $name)->call('save');
    }

    private function live(): void
    {
        foreach (AppStatus::STEPS as $status) {
            if (in_array($status, [AppStatus::SettingUp, AppStatus::Submitted, AppStatus::Approved], true)) {
                continue;
            }

            if ($status === AppStatus::StoreSubmitted) {
                // Ali, card 10.4: to the store only with the client's approval of the test version.
                app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::Approved, by: $this->owner, notifyOwners: false);
            }

            app(AppStatusChanger::class)->change($this->tenant->fresh(), $status, testLink: 'https://testflight.apple.com/join/abc', by: $this->staff, notifyOwners: false);
        }
    }

    /** @return list<string> */
    private function staffBellBodies(): array
    {
        return $this->staff->notifications()->where('data->title', 'like', 'Setup changes from%')->get()->map(fn ($n): string => $n->data['body'])->all();
    }

    // ---- Closed after submitting ----

    public function test_before_submitting_every_step_is_open(): void
    {
        foreach (SetupEditing::LOCKABLE as $step) {
            $this->assertTrue($this->access($step)->open, $step);
        }

        $this->actingAs($this->owner);
        $this->saveBranding('Acme Two')->assertNotified('Branding saved');
        $this->assertSame('Acme Two', $this->appName());
    }

    public function test_after_submitting_setup_shows_every_step_as_sent_with_ask_for_a_change(): void
    {
        $this->send();
        $this->actingAs($this->owner);

        $response = $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Sent to YottoCode')
            ->assertSee('Ask for a change')
            ->assertSee(e(Messages::getUrl(['change' => 'branding'])), false)
            ->assertDontSee('Edit branding')
            ->assertDontSee('Change template')
            ->assertDontSee('Edit store details');

        foreach (SetupEditing::LOCKABLE as $step) {
            $this->assertMatchesRegularExpression('/data-step="'.$step.'"[^>]*data-editing="closed"/', $response->getContent(), $step);
        }

        // The Home screen is content served live: never closed.
        $this->assertDoesNotMatchRegularExpression('/data-step="home_screen"[^>]*data-editing/', $response->getContent());
        $this->assertTrue($this->access('home_screen')->open);
    }

    public function test_ask_for_a_change_opens_messages_with_the_step_named(): void
    {
        $this->send();
        $this->actingAs($this->owner);

        $this->get(Messages::getUrl(['change' => 'branding']))->assertOk();

        Livewire::withQueryParams(['change' => 'branding'])
            ->test(Messages::class)
            ->assertSet('data.body', 'I\'d like to change "Branding" in Setup: ');

        Livewire::withQueryParams(['change' => 'not-a-step'])->test(Messages::class)->assertSet('data.body', null);
    }

    public function test_after_submitting_every_settings_page_opens_read_only_with_a_banner(): void
    {
        $this->send();
        $this->actingAs($this->owner);

        foreach ([Branding::getUrl(), StoreDetails::getUrl(), Analytics::getUrl(), SignInOptions::getUrl(), PaymentGatewayResource::getUrl('index')] as $url) {
            $this->get($url)->assertOk()->assertSee('Sent to YottoCode')->assertSee('Ask for a change');
        }

        Livewire::test(Branding::class)->assertFormFieldIsDisabled('basic.app_name');
        $this->get(Branding::getUrl())->assertDontSee('Change industry or template');
        Livewire::test(StoreDetails::class)->assertFormFieldIsDisabled('contact.email');
        Livewire::test(Analytics::class)->assertFormFieldIsDisabled('analytics.enabled');
        Livewire::test(SignInOptions::class)->assertActionHidden('checkStore');
    }

    public function test_after_submitting_saves_are_refused_on_the_server(): void
    {
        $this->send();
        $this->actingAs($this->owner);

        $this->saveBranding('Changed')->assertNotified(SetupStepClosed::TITLE);
        $this->assertSame('Acme', $this->appName());

        Livewire::test(StoreDetails::class)->set('data.contact.email', 'new@acme.test')->call('save')->assertNotified(SetupStepClosed::TITLE);
        $this->assertSame('hello@acme.test', AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['contact']['email']);

        Livewire::test(StoreDetails::class)->call('saveCategories')->assertNotified(SetupStepClosed::TITLE);
        Livewire::test(StoreDetails::class)->call('syncCategories')->assertNotified(SetupStepClosed::TITLE);

        Livewire::test(Analytics::class)->set('data.analytics.enabled', false)->call('save')->assertNotified(SetupStepClosed::TITLE);
        $this->assertArrayNotHasKey('analytics', AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config);

        $savedAt = $this->tenant->signInSettings?->saved_at ?? SignInSettings::for($this->tenant)->saved_at;
        $this->travel(5)->minutes();
        Livewire::test(SignInOptions::class)->call('save')->assertNotified(SetupStepClosed::TITLE);
        Livewire::test(SignInOptions::class)->call('checkStore')->assertNotified(SetupStepClosed::TITLE);
        $this->assertEquals($savedAt, SignInSettings::for($this->tenant)->saved_at);
    }

    public function test_after_submitting_the_firebase_and_store_account_buttons_save_nothing(): void
    {
        $this->send();
        $this->actingAs($this->owner);

        Livewire::test(Setup::class)
            ->call('markFirebaseInvited')
            ->assertNotified(SetupStepClosed::TITLE)
            ->call('markStoreInvited', 'apple')
            ->assertNotified(SetupStepClosed::TITLE);

        $tenant = $this->tenant->fresh();
        $this->assertNull($tenant->firebase_invited_at);
        $this->assertNull($tenant->apple_invited_at);
        $this->get(Setup::getUrl())->assertDontSee('I\'ve invited YottoCode');
    }

    public function test_after_submitting_payments_open_read_only(): void
    {
        $gateway = $this->gatewayThatPassed($this->tenant);
        $this->send();
        $this->actingAs($this->owner);

        $this->get(PaymentGatewayResource::getUrl('create'))->assertForbidden();
        // The list opens a provider read-only; its Edit page is closed (PaymentGatewayPolicy).
        $this->get(PaymentGatewayResource::getUrl('edit', ['record' => $gateway]))->assertForbidden();
        $this->get(PaymentGatewayResource::getUrl('view', ['record' => $gateway]))->assertOk()->assertSee('Sent to YottoCode')->assertDontSee('sk_live_secret');

        foreach (['create', 'deleteAny'] as $ability) {
            $this->assertFalse(Gate::forUser($this->owner)->allows($ability, PaymentGateway::class), $ability);
        }
        foreach (['update', 'delete'] as $ability) {
            $this->assertFalse(Gate::forUser($this->owner)->allows($ability, $gateway), $ability);
        }
        $this->assertTrue(Gate::forUser($this->owner)->allows('view', $gateway));

        Livewire::test(ListPaymentGateways::class)
            ->assertTableActionHidden('edit', $gateway)
            ->assertTableActionHidden('delete', $gateway)
            ->assertTableActionHidden('testConnection', $gateway)
            ->assertTableActionVisible('view', $gateway);

        $this->assertNotNull(PaymentGateway::find($gateway->id));
    }

    public function test_after_submitting_the_sign_up_steps_save_nothing(): void
    {
        $this->send();

        foreach (['template', 'branding', 'categories', 'store-info'] as $step) {
            $this->get(OnboardingLink::to("onboarding.{$step}.show", $this->tenant))
                ->assertRedirect('/admin')
                ->assertSessionHas('status', EnsureSetupStepOpen::MESSAGE);
        }

        $this->post(OnboardingLink::to('onboarding.template.save', $this->tenant), ['preset_id' => 1])->assertRedirect('/admin');
        $this->post(OnboardingLink::to('onboarding.branding.save', $this->tenant), ['app_name' => 'Changed'])->assertRedirect('/admin');
        $this->assertSame('Acme', $this->appName());
    }

    public function test_content_pages_stay_editable_after_submitting(): void
    {
        $this->send();
        $this->actingAs($this->owner);

        foreach ([HomeScreen::getUrl(), WelcomeScreens::getUrl(), '/admin/landing-pages', '/admin/send-notification', '/admin/notifications', '/admin/checkout-options', '/admin/store-listing'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Sent to YottoCode');
        }
    }

    public function test_staff_are_never_locked(): void
    {
        $gateway = $this->gatewayThatPassed($this->tenant);
        $this->send();

        foreach (SetupEditing::LOCKABLE as $step) {
            $this->assertTrue(app(SetupEditing::class)->mayEdit($this->staff, $this->tenant, $step), $step);
        }

        $this->assertTrue(Gate::forUser($this->staff)->allows('update', $gateway));
        $this->assertTrue(Gate::forUser($this->staff)->allows('delete', $gateway));

        // Staff sign-up links still open the steps.
        $this->actingAs($this->staff)
            ->get(OnboardingLink::to('onboarding.template.show', $this->tenant))
            ->assertOk();
    }

    public function test_back_at_setting_up_on_every_platform_setup_opens_again(): void
    {
        $this->send();
        $this->assertTrue($this->access('branding')->closed());

        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::SettingUp, by: $this->staff, notifyOwners: false);

        $this->assertTrue($this->access('branding')->open);
        $this->actingAs($this->owner);
        $this->saveBranding('Again')->assertNotified('Branding saved');
    }

    public function test_one_platform_back_at_setting_up_keeps_setup_closed(): void
    {
        $this->send();

        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::SettingUp, platforms: [AppPlatform::Ios], by: $this->staff, notifyOwners: false);

        $this->assertTrue($this->access('branding')->closed());
    }

    public function test_a_step_that_breaks_after_submitting_offers_ask_for_a_change_on_the_overview(): void
    {
        $this->send();
        $this->settings($this->tenant, ['basic' => ['logo' => '']]);
        $this->actingAs($this->owner);

        $this->get('/admin')->assertOk()
            ->assertSee('A setup step needs your attention')
            ->assertSee('Ask for a change')
            ->assertSee(e(Messages::getUrl(['change' => 'branding'])), false)
            ->assertDontSee('Finish branding');
    }

    // ---- After Live ----

    public function test_after_live_the_build_steps_stay_closed_and_store_details_categories_and_payments_open(): void
    {
        $gateway = $this->gatewayThatPassed($this->tenant);
        $this->send();
        $this->live();

        foreach (['shopify', 'template', 'branding', 'sign_in', 'analytics', 'firebase', 'app_stores'] as $step) {
            $access = $this->access($step);
            $this->assertTrue($access->closed(), $step);
            $this->assertSame('Locked after your app went live', $access->label());
        }
        foreach (SetupEditing::OPEN_AFTER_LIVE as $step) {
            $this->assertTrue($this->access($step)->open, $step);
        }

        $this->actingAs($this->owner);
        $this->get(Branding::getUrl())->assertOk()->assertSee('Locked after your app went live');
        $this->saveBranding('Changed')->assertNotified(SetupStepClosed::TITLE);

        // Store details and categories open again; the Shopify connection on the same page stays locked.
        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Locked after your app went live');
        Livewire::test(StoreDetails::class)
            ->assertFormFieldEnabled('contact.email')
            ->set('data.contact.email', 'new@acme.test')
            ->call('save')
            ->assertNotified('Store details saved');
        $this->assertTrue(Gate::forUser($this->owner)->allows('update', $gateway));
    }

    // ---- Reopened by YottoCode ----

    public function test_a_request_reopens_only_the_ticked_steps_for_that_client(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $otherOwner = $this->makeClient($other);
        $this->completeCriticalSetup($other);
        $this->send();
        $this->send($other, $otherOwner);

        $this->actingAs($this->staff);
        Livewire::test(ClientMessages::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction('askForInformation', ['kind' => 'answer', 'question' => 'Please use your new logo.', 'reopen_steps' => ['branding']])
            ->assertNotified('Request sent');

        $reopening = SetupReopening::sole();
        $this->assertSame(['branding'], $reopening->steps);
        $this->assertSame(ClientRequest::sole()->id, $reopening->client_request_id);

        $this->assertTrue($this->access('branding')->reopened());
        $this->assertTrue($this->access('analytics')->closed());
        $this->assertTrue($this->access('branding', $other)->closed());

        $this->actingAs($this->owner);
        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('Reopened by YottoCode: Please use your new logo.')
            ->assertSee('Send changes to YottoCode')
            ->assertSee('Edit branding');
        $this->get(Branding::getUrl())->assertOk()->assertSee('Reopened by YottoCode: Please use your new logo.');
        $this->saveBranding('Acme New')->assertNotified('Branding saved');
        $this->assertSame(['branding'], $reopening->fresh()->changed_steps);

        $this->actingAs($otherOwner);
        $this->saveBranding('Other New')->assertNotified(SetupStepClosed::TITLE);
    }

    /** QA: staff closing the steps between the client's check and the write: the write is refused, nothing lands. */
    public function test_a_save_after_staff_closed_the_reopened_step_is_refused(): void
    {
        $this->send();
        $reopening = app(SetupEditing::class)->reopen($this->tenant, ['branding'], 'New logo', $this->staff);
        $editing = app(SetupEditing::class);

        // The client's request already read the step as reopened; staff close it right after (a raw
        // write, so nothing tells this request).
        $this->assertTrue($editing->access($this->tenant, 'branding')->reopened());
        DB::table('setup_reopenings')->where('id', $reopening->id)->update(['closed_at' => now(), 'closed_reason' => SetupReopening::CLOSED_STAFF]);

        $written = false;

        try {
            $editing->saving($this->owner, $this->tenant, 'branding', function () use (&$written): void {
                $written = true;
            });
            $this->fail('The save landed after the step was closed.');
        } catch (SetupStepClosed) {
        }

        $this->assertFalse($written);
        $this->assertNull($reopening->fresh()->changed_steps);
    }

    public function test_the_branding_page_refuses_a_save_once_staff_closed_the_step_after_it_loaded(): void
    {
        $this->send();
        $reopening = app(SetupEditing::class)->reopen($this->tenant, ['branding'], 'New logo', $this->staff);
        $this->actingAs($this->owner);

        $page = Livewire::test(Branding::class)->assertFormFieldEnabled('basic.app_name');

        DB::table('setup_reopenings')->where('id', $reopening->id)->update(['closed_at' => now(), 'closed_reason' => SetupReopening::CLOSED_STAFF]);

        $page->set('data.basic.app_name', 'Too late')->call('save')->assertNotified(SetupStepClosed::TITLE);
        $this->assertSame('Acme', $this->appName());
        $this->assertNull($reopening->fresh()->changed_steps);
    }

    public function test_answering_the_request_closes_the_steps_and_tells_staff_what_changed(): void
    {
        $this->send();
        $request = app(ClientRequests::class)->open($this->tenant, $this->staff, ClientRequest::KIND_ANSWER, 'Change your colours, please.', ['branding', 'analytics']);
        $this->actingAs($this->owner);
        $this->saveBranding('Acme New');

        app(ClientRequests::class)->answer($request, $this->owner, 'Done.');

        $this->assertTrue($this->access('branding')->closed());
        $reopening = SetupReopening::sole();
        $this->assertSame(SetupReopening::CLOSED_ANSWERED, $reopening->closed_reason);
        $this->assertSame([
            'Owner ('.$this->owner->email.') is done with the reopened steps (Branding, Analytics). Changed: Branding. They are closed again.',
        ], $this->staffBellBodies());
    }

    public function test_staff_closing_the_request_closes_its_steps_without_a_bell(): void
    {
        $this->send();
        $request = app(ClientRequests::class)->open($this->tenant, $this->staff, ClientRequest::KIND_ANSWER, 'Change your colours.', ['branding']);

        app(ClientRequests::class)->cancel($request, $this->staff);

        $this->assertTrue($this->access('branding')->closed());
        $this->assertSame(SetupReopening::CLOSED_CANCELLED, SetupReopening::sole()->closed_reason);
        $this->assertSame([], $this->staffBellBodies());
    }

    public function test_needs_your_action_reopens_the_ticked_steps_and_send_changes_closes_them(): void
    {
        $this->send();
        $this->actingAs($this->staff);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction(TestAction::make('changeAppStatus')->schemaComponent('app-status.app-status-actions', 'form'), [
                'platform' => 'both',
                'status' => AppStatus::NeedsAction->value,
                'reason' => 'Your app name is taken in the App Store. Pick another.',
                'reopen_steps' => ['branding'],
            ])
            ->assertHasNoFormErrors()
            ->assertNotified('Status saved');

        $reopening = SetupReopening::sole();
        $this->assertNull($reopening->client_request_id);
        $this->assertSame('Your app name is taken in the App Store. Pick another.', $reopening->reason);
        $this->assertTrue($this->access('branding')->reopened());

        $this->actingAs($this->owner);
        $this->saveBranding('Acme Shop')->assertNotified('Branding saved');

        Livewire::test(Setup::class)->callAction('sendChanges')->assertNotified('Changes sent');

        $this->assertTrue($this->access('branding')->closed());
        $this->assertSame(SetupReopening::CLOSED_SENT, $reopening->fresh()->closed_reason);
        $this->assertCount(1, $this->staffBellBodies());
        $this->assertStringContainsString('Changed: Branding.', $this->staffBellBodies()[0]);

        // Nothing reopened any more: no button.
        Livewire::test(Setup::class)->assertActionHidden('sendChanges');
    }

    public function test_an_editor_cannot_send_the_changes(): void
    {
        $this->send();
        app(SetupEditing::class)->reopen($this->tenant, ['branding'], 'New logo', $this->staff);
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);

        Livewire::test(Setup::class)->assertActionHidden('sendChanges')->assertSee('Your account owner or an admin sends the changes.');
        $this->expectException(InvalidArgumentException::class);
        app(SetupEditing::class)->sendChanges($this->tenant, $this->staff);
    }

    public function test_staff_close_reopened_steps_from_the_client_page(): void
    {
        $this->send();
        app(SetupEditing::class)->reopen($this->tenant, ['branding', 'payments'], 'New logo and keys', $this->staff);

        $this->actingAs($this->staff);
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()
            ->assertSee('Reopened Setup steps')
            ->assertSee('Branding, Payments')
            ->assertSee('Reopened by YottoCode');

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction(TestAction::make('closeReopenedSteps')->schemaComponent('app-status.app-status-actions', 'form'))
            ->assertNotified('Reopened steps closed');

        $this->assertTrue($this->access('branding')->closed());
        $this->assertSame(SetupReopening::CLOSED_STAFF, SetupReopening::sole()->closed_reason);
        $this->assertSame([], $this->staffBellBodies());
    }

    public function test_only_staff_reopen_and_never_the_home_screen(): void
    {
        try {
            app(SetupEditing::class)->reopen($this->tenant, ['branding'], 'x', $this->owner);
            $this->fail('A client reopened a step.');
        } catch (InvalidArgumentException) {
        }

        try {
            app(SetupEditing::class)->reopen($this->tenant, ['home_screen'], 'x', $this->staff);
            $this->fail('The Home screen was reopened.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame(0, SetupReopening::count());
    }

    public function test_reopen_and_close_are_in_the_apps_full_history(): void
    {
        $this->send();
        $request = app(ClientRequests::class)->open($this->tenant, $this->staff, ClientRequest::KIND_ANSWER, 'Send your new logo.', ['branding']);
        $this->actingAs($this->owner);
        $this->saveBranding('Acme New');
        app(ClientRequests::class)->answer($request, $this->owner, 'Done.');

        $this->get(YourApp::getUrl())->assertOk()
            ->assertSeeInOrder(['Closed again: Branding', 'You answered our request. Changed: Branding.', 'Reopened for changes: Branding', 'Send your new logo.'])
            ->assertSee('data-kind="setup_reopened"', false)
            ->assertSee('data-kind="setup_closed"', false);
    }

    public function test_submitting_again_closes_anything_still_reopened(): void
    {
        $this->send();
        app(SetupEditing::class)->reopen($this->tenant, ['branding'], 'New logo', $this->staff);
        app(AppStatusChanger::class)->change($this->tenant->fresh(), AppStatus::SettingUp, by: $this->staff, notifyOwners: false);

        $this->completeSetup($this->tenant);
        app(AppSubmitter::class)->submit($this->tenant->fresh(), $this->owner);

        $this->assertSame(SetupReopening::CLOSED_SUBMITTED, SetupReopening::sole()->closed_reason);
        $this->assertTrue($this->access('branding')->closed());
    }

    public function test_a_store_reset_closes_anything_still_reopened(): void
    {
        $this->send();
        app(SetupEditing::class)->reopen($this->tenant, ['branding'], 'New logo', $this->staff);

        app(AppStatusChanger::class)->restart($this->tenant->fresh(), $this->staff);

        $this->assertSame(SetupReopening::CLOSED_RESET, SetupReopening::sole()->closed_reason);
        $this->assertTrue($this->access('branding')->open);
        $this->assertFalse($this->access('branding')->reopened());
    }
}
