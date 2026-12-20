<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Apps;
use App\Filament\Pages\Setup;
use App\Filament\Pages\SetupRulesPage;
use App\Filament\Widgets\ClientSetupProgress;
use App\Models\AppSubmission;
use App\Models\PaymentGateway;
use App\Models\SetupStepRule;
use App\Models\SetupStepRuleChange;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Apps\SetupProgress;
use App\Services\AppSubmitter;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupRules;
use App\Services\SubmitRefused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 10.10: staff choose which before-publish Setup steps are required (Setup rules page,
 * SetupRules). An optional step doesn't count in progress, steps left or readiness, is never the
 * current step, and keeps its button on the client's Setup list. Critical steps always stay
 * required. A save applies to every client at once, the Apps board included.
 */
class SetupRulesTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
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

    /** Every step but payments: the client has no payment provider yet. */
    private function completeAllButPayments(Tenant $tenant): void
    {
        $this->completeCriticalSetup($tenant);
        $this->connectFirebase($tenant);
        $this->acceptStoreInvites($tenant);
        $this->chooseAnalytics($tenant);
        $this->chooseSignIn($tenant);
        $this->publishHome($tenant);
    }

    /** Saves the rules on the page as staff: step key => 'required' | 'optional'. */
    private function saveRules(array $steps): void
    {
        Livewire::actingAs($this->staff)->test(SetupRulesPage::class)
            ->fillForm(['steps' => $steps])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Setup rules saved');
    }

    // ---- The page ----

    public function test_staff_open_the_page_with_every_step_required_by_default(): void
    {
        $this->actingAs($this->staff)->get(SetupRulesPage::getUrl())
            ->assertOk()
            ->assertSee('Setup rules')
            ->assertSee('Nobody has changed these rules yet.')
            ->assertSee('Always required')
            ->assertSee('Connect your store')
            ->assertSee('Payments')
            ->assertSee('If optional and skipped: shoppers can&#039;t pay in the app until a provider is added', false)
            ->assertSee('YottoCode&#039;s default Firebase files', false);

        Livewire::actingAs($this->staff)->test(SetupRulesPage::class)
            ->assertSchemaStateSet(['steps' => array_fill_keys(SetupChecklist::BEFORE_PUBLISH, 'required')]);
    }

    public function test_clients_never_reach_the_page(): void
    {
        $this->actingAs($this->owner)->get(SetupRulesPage::getUrl())->assertForbidden();
        Livewire::actingAs($this->owner)->test(SetupRulesPage::class)->assertForbidden();

        $this->assertFalse(SetupRulesPage::canAccess());
    }

    public function test_it_sits_after_apps_in_the_staff_sidebar_only(): void
    {
        $this->actingAs($this->staff)->get(Apps::getUrl())->assertOk()->assertSee(SetupRulesPage::getUrl(), false);

        $this->actingAs($this->owner);
        $this->assertFalse(SetupRulesPage::shouldRegisterNavigation());
    }

    public function test_saving_records_who_and_when(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-21 10:30:00'));
        $this->staff->update(['name' => 'Sara']);

        $this->saveRules(['payments' => 'optional']);

        $rule = SetupStepRule::sole();
        $this->assertSame('payments', $rule->step);
        $this->assertFalse($rule->required);
        $this->assertSame($this->staff->id, $rule->updated_by);
        $this->assertSame(['payments'], app(SetupRules::class)->optional());

        $this->actingAs($this->staff)->get(SetupRulesPage::getUrl())->assertOk()->assertSee('Last changed by Sara on 21 Jan 2027, 10:30.');
        Livewire::actingAs($this->staff)->test(SetupRulesPage::class)->assertSchemaStateSet(['steps.payments' => 'optional', 'steps.firebase' => 'required']);

        // Saving without a change keeps the last change as it was.
        Carbon::setTestNow(Carbon::parse('2027-01-22 09:00:00'));
        $this->saveRules(['payments' => 'optional']);
        $this->assertTrue($rule->updated_at->equalTo(SetupStepRule::sole()->updated_at));

        Carbon::setTestNow();
    }

    public function test_every_change_is_kept_and_the_latest_show_under_the_switches(): void
    {
        $this->staff->update(['name' => 'Sara']);
        $other = $this->makeStaff();
        $other->update(['name' => 'Omar']);

        Carbon::setTestNow(Carbon::parse('2027-01-21 10:30:00'));
        $this->saveRules(['payments' => 'optional', 'analytics' => 'optional']);
        Carbon::setTestNow(Carbon::parse('2027-01-22 09:00:00'));
        // Only the step whose rule changes gets an entry.
        Livewire::actingAs($other)->test(SetupRulesPage::class)
            ->fillForm(['steps' => ['payments' => 'required', 'analytics' => 'optional']])
            ->call('save');
        Carbon::setTestNow();

        $this->assertSame(
            [['payments', false, $this->staff->id], ['analytics', false, $this->staff->id], ['payments', true, $other->id]],
            SetupStepRuleChange::orderBy('id')->get()->map(fn (SetupStepRuleChange $change): array => [$change->step, $change->required, $change->changed_by])->all(),
        );

        // A removed staff member's changes stay, without a name.
        $this->staff->delete();
        $this->assertSame(3, SetupStepRuleChange::count());

        $this->actingAs($other)->get(SetupRulesPage::getUrl())->assertOk()
            ->assertSee('Last changed by Omar on 22 Jan 2027, 09:00.')
            ->assertSee('Recent changes')
            ->assertSeeInOrder(['Payments', 'Optional → Required', 'Omar, 22 Jan 2027, 09:00', 'Analytics', 'Required → Optional', 'A former staff member, 21 Jan 2027, 10:30']);
    }

    public function test_the_history_starts_empty(): void
    {
        $this->actingAs($this->staff)->get(SetupRulesPage::getUrl())->assertOk()->assertSee('No changes yet. Every step is required.');
    }

    // ---- Critical steps stay required ----

    public function test_critical_steps_cant_be_made_optional_on_the_server(): void
    {
        foreach (SetupChecklist::CRITICAL as $step) {
            try {
                app(SetupRules::class)->save([$step => false], $this->staff);
                $this->fail("{$step} was made optional.");
            } catch (InvalidArgumentException) {
            }
        }

        $this->expectException(InvalidArgumentException::class);
        app(SetupRules::class)->save(['nonsense' => false], $this->staff);
    }

    public function test_a_tampered_form_cant_make_a_critical_step_optional(): void
    {
        Livewire::actingAs($this->staff)->test(SetupRulesPage::class)
            ->set('data.steps.shopify', 'optional')
            ->set('data.steps.payments', 'optional')
            ->call('save');

        $this->assertSame(['payments'], SetupStepRule::where('required', false)->pluck('step')->all());

        // A row written by hand for a critical step is ignored too.
        SetupStepRule::create(['step' => 'branding', 'required' => false]);
        app(SetupRules::class)->forget();
        $this->assertSame(['payments'], app(SetupRules::class)->optional());
    }

    public function test_an_unknown_choice_is_refused(): void
    {
        Livewire::actingAs($this->staff)->test(SetupRulesPage::class)
            ->fillForm(['steps' => ['payments' => 'sometimes']])
            ->call('save')
            ->assertHasFormErrors(['steps.payments']);

        $this->assertSame(0, SetupStepRule::count());
    }

    // ---- Submit my app ----

    public function test_optional_payments_lets_a_client_without_a_provider_submit_and_required_blocks_it_again(): void
    {
        Notification::fake();
        $this->completeAllButPayments($this->tenant);
        $submitter = app(AppSubmitter::class);

        $this->assertFalse(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));
        $this->assertSame(['Payments'], $submitter->stepsLeft($this->tenant->fresh()));

        $this->saveRules(['payments' => 'optional']);

        $this->assertTrue(app(SetupChecklist::class)->readyToPublish($this->tenant->fresh()));
        $this->assertSame([], $submitter->stepsLeft($this->tenant->fresh()));

        // Back to required: blocked again, with the step left.
        $this->saveRules(['payments' => 'required']);

        try {
            $submitter->submit($this->tenant->fresh(), $this->owner);
            $this->fail('Submitted without payments.');
        } catch (SubmitRefused $refused) {
            $this->assertSame('1 step left: Payments.', $refused->getMessage());
        }
        $this->assertSame(0, AppSubmission::count());

        $this->saveRules(['payments' => 'optional']);
        $this->actingAs($this->owner);
        $this->get(Setup::getUrl())->assertOk()->assertSee('Everything is in place. Submit your app and we start building it.');
        Livewire::test(Setup::class)->assertActionEnabled('submitApp')->callAction('submitApp')->assertNotified('Your app is submitted');

        $this->assertSame(1, AppSubmission::count());
    }

    // ---- The client's Setup list ----

    public function test_progress_counts_only_required_steps(): void
    {
        $this->completeAllButPayments($this->tenant);
        $checklist = app(SetupChecklist::class);

        $this->assertSame(['done' => 10, 'total' => 11], $checklist->progress($this->tenant->fresh()));

        $this->saveRules(['payments' => 'optional', 'analytics' => 'optional']);

        // Analytics is done but optional: neither counts.
        $this->assertSame(['done' => 9, 'total' => 9], $checklist->progress($this->tenant->fresh()));

        // A done optional step still shows as done; a not-done one is never current or locked.
        $steps = collect($checklist->steps($this->tenant->fresh()))->keyBy('key');
        $this->assertTrue($steps['analytics']['optional']);
        $this->assertSame('done', $steps['analytics']['status']->value);
        $this->assertTrue($steps['payments']['optional']);
        $this->assertFalse($steps['payments']['current']);
        $this->assertFalse($steps['payments']['locked']);
        $this->assertFalse($steps['shopify']['optional']);

        $this->actingAs($this->owner);
        Livewire::test(ClientSetupProgress::class)->assertSee('9 of 9 steps done')->assertSee('Everything is in place');
        $this->get(Setup::getUrl())->assertOk()->assertSee('9 of 9 steps done');
    }

    public function test_an_optional_step_shows_its_badge_and_keeps_its_button(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->saveRules(['payments' => 'optional']);

        $this->actingAs($this->owner);
        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('data-step="payments" data-state="to_do" data-optional="true"', false)
            ->assertSee('Not needed to submit your app. You can still do it now or later.')
            ->assertSee('Set up payments')
            ->assertSee('Steps marked Optional aren&#039;t needed to submit your app.', false)
            ->assertDontSee('to the app stores');

        // The next step is the first required one.
        $current = collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('current', true);
        $this->assertSame('firebase', $current['key']);
    }

    public function test_an_optional_step_still_waits_for_the_first_steps_on_first_setup(): void
    {
        $this->saveRules(['payments' => 'optional']);

        // Its page is behind the Setup lock until the critical steps are done, so its button waits too.
        $payments = collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'payments');
        $this->assertTrue($payments['locked']);
        $this->assertFalse($payments['current']);
    }

    // ---- Every client, the Apps board too ----

    public function test_the_apps_board_reflects_a_save_for_every_client(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $this->completeAllButPayments($this->tenant);
        $this->completeAllButPayments($other);

        $before = app(SetupProgress::class)->forTenants([$this->tenant->fresh(), $other->fresh()]);
        $this->assertSame(['Payments'], $before[$this->tenant->id]['missing']);
        $this->assertSame(90, $before[$other->id]['percent']);

        Livewire::actingAs($this->staff)->test(Apps::class)->assertSee('Missing: Payments');

        $this->saveRules(['payments' => 'optional']);

        $after = app(SetupProgress::class)->forTenants([$this->tenant->fresh(), $other->fresh()]);
        foreach ([$this->tenant->id, $other->id] as $id) {
            $this->assertSame([], $after[$id]['missing']);
            $this->assertSame(['done' => 10, 'total' => 10, 'percent' => 100], array_intersect_key($after[$id], array_flip(['done', 'total', 'percent'])));
        }

        Livewire::actingAs($this->staff)->test(Apps::class)->assertSee('Every step done')->assertDontSee('Missing: Payments');
    }

    public function test_the_generation_comes_from_the_database_so_a_cleared_cache_never_brings_back_old_progress(): void
    {
        $this->completeAllButPayments($this->tenant);
        $this->assertSame(0, app(SetupRules::class)->generation());

        $old = app(SetupProgress::class)->forTenants([$this->tenant->fresh()])[$this->tenant->id];
        $this->assertSame(['Payments'], $old['missing']);
        $oldKey = SetupProgress::key($this->tenant->id);

        $this->saveRules(['payments' => 'optional']);
        $this->assertSame(SetupStepRuleChange::max('id'), app(SetupRules::class)->generation());
        $this->assertNotSame($oldKey, SetupProgress::key($this->tenant->id));

        // Whatever the cache loses (here: everything but the old entry), the old rules' progress is never read again.
        cache()->flush();
        cache()->put($oldKey, $old, SetupProgress::TTL);
        app(SetupRules::class)->forget();

        $this->assertSame([], app(SetupProgress::class)->forTenants([$this->tenant->fresh()])[$this->tenant->id]['missing']);
    }

    public function test_progress_is_cached_under_the_generation_of_the_rules_it_was_worked_out_with(): void
    {
        $this->completeAllButPayments($this->tenant);
        // This request has read the rules (all required, generation 0).
        $this->assertSame(0, app(SetupRules::class)->generation());

        // Another request saves while this one is still working: written straight to the tables.
        SetupStepRule::create(['step' => 'payments', 'required' => false]);
        SetupStepRuleChange::create(['step' => 'payments', 'required' => false]);

        // Worked out with the rules this request read, so stored under their generation, not the new one.
        app(SetupProgress::class)->forTenants([$this->tenant->fresh()]);
        $this->assertSame(['Payments'], cache()->get(SetupProgress::key($this->tenant->id, 0))['missing']);

        // The next request reads the new rules and works it out again.
        app(SetupRules::class)->forget();
        $this->assertSame([], app(SetupProgress::class)->forTenants([$this->tenant->fresh()])[$this->tenant->id]['missing']);
    }

    public function test_a_payment_provider_added_later_still_ticks_the_optional_step(): void
    {
        $this->completeAllButPayments($this->tenant);
        $this->saveRules(['payments' => 'optional']);

        $this->gatewayThatPassed($this->tenant);
        $this->assertInstanceOf(PaymentGateway::class, PaymentGateway::first());

        $payments = collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'payments');
        $this->assertSame('done', $payments['status']->value);
        $this->assertTrue($payments['optional']);
    }
}
