<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\TenantResource\Pages\CreateTenant;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Resources\TenantResource\Pages\ListTenants;
use App\Models\Country;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 6.9: the Client form shows every client status; billing statuses (waiting for payment,
 * past due, cancelled) are set by Stripe only. Staff suspend a client or resume a suspended one,
 * which returns it to what billing says. Checked on the server, not only by the options shown.
 */
class ClientStatusFormTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
        config(['yottocode.billing_grace_days' => 7]);
        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true]);
        $this->actingAs($this->makeStaff());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function client(string $status, ?string $subscription = null): Tenant
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => $status]);

        if ($subscription !== null) {
            $package = Package::firstOrCreate(['name' => 'YottoCode'], ['description' => 'All in', 'price' => 1299, 'features' => [], 'is_active' => true]);
            Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $package->id, 'billing_period' => 'monthly', 'country_code' => 'AE', 'selected_addons' => '[]', 'status' => $subscription, 'subscribed_at' => now()]);
        }

        return $tenant->fresh();
    }

    private function edit(Tenant $tenant)
    {
        return Livewire::test(EditTenant::class, ['record' => $tenant->getRouteKey()]);
    }

    /** @return array<string, array{string, string|null, array<string, string>}> */
    public static function statuses(): array
    {
        return [
            'active' => ['active', 'active', ['active' => 'Active', 'suspended' => 'Suspended']],
            'waiting for payment' => ['pending_payment', 'pending_payment', ['pending_payment' => 'Waiting for payment', 'suspended' => 'Suspended']],
            'past due in grace' => ['past_due', 'past_due', ['past_due' => 'Past due (grace until 17 Dec 2026 10:00 UTC)', 'suspended' => 'Suspended']],
            'cancelled' => ['cancelled', 'cancelled', ['cancelled' => 'Cancelled', 'suspended' => 'Suspended']],
            'suspended, no subscription' => ['suspended', null, ['suspended' => 'Suspended', 'active' => 'Resume: Active']],
            'suspended, cancelled' => ['suspended', 'cancelled', ['suspended' => 'Suspended', 'cancelled' => 'Resume: Cancelled']],
            'suspended, past due' => ['suspended', 'past_due', ['suspended' => 'Suspended', 'past_due' => 'Resume: Past due (new grace of 7 days)']],
        ];
    }

    #[DataProvider('statuses')]
    public function test_the_form_shows_the_current_status_and_only_suspend_or_resume(string $status, ?string $subscription, array $options): void
    {
        $tenant = $this->client($status, $subscription);

        $this->edit($tenant)
            ->assertFormSet(['status' => $status])
            ->assertFormFieldExists('status', fn ($field): bool => $field->getOptions() === $options);
    }

    public function test_past_due_after_the_grace_says_the_app_stopped(): void
    {
        $tenant = $this->client('past_due', 'past_due');
        Carbon::setTestNow(now()->addDays(8));

        $this->edit($tenant)->assertFormFieldExists('status', fn ($field): bool => $field->getOptions()['past_due'] === 'Past due (app stopped)');
        Livewire::test(ListTenants::class)->assertSee('Past due (app stopped)');
    }

    #[DataProvider('billingStatuses')]
    public function test_saving_without_touching_the_status_keeps_it(string $status): void
    {
        $tenant = $this->client($status, $status);
        $since = $tenant->past_due_since;

        $this->edit($tenant)->fillForm(['name' => 'Acme Renamed'])->call('save')->assertHasNoFormErrors();

        $this->assertSame([$status, 'Acme Renamed'], [$tenant->fresh()->status, $tenant->fresh()->name]);
        $this->assertEquals($since, $tenant->fresh()->past_due_since);
    }

    /** @return array<string, array{string}> */
    public static function billingStatuses(): array
    {
        return ['waiting for payment' => ['pending_payment'], 'past due' => ['past_due'], 'cancelled' => ['cancelled']];
    }

    public function test_an_untouched_status_does_not_undo_a_stripe_change_made_while_the_form_was_open(): void
    {
        $tenant = $this->client('active', 'active');
        $form = $this->edit($tenant);

        $tenant->update(['status' => 'past_due']);
        $form->fillForm(['name' => 'Acme Renamed'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('past_due', $tenant->fresh()->status);
    }

    #[DataProvider('billingStatuses')]
    public function test_staff_cannot_set_a_billing_status(string $status): void
    {
        $tenant = $this->client('active', 'active');

        $this->edit($tenant)->fillForm(['status' => $status])->call('save')->assertHasFormErrors(['status']);

        $this->assertSame('active', $tenant->fresh()->status);
    }

    public function test_staff_cannot_mark_a_past_due_client_active(): void
    {
        $tenant = $this->client('past_due', 'past_due');

        $this->edit($tenant)->fillForm(['status' => 'active'])->call('save')->assertHasFormErrors(['status']);

        $this->assertSame('past_due', $tenant->fresh()->status);
    }

    public function test_staff_suspend_and_resume_to_the_billing_status(): void
    {
        $tenant = $this->client('cancelled', 'cancelled');

        $this->edit($tenant)->fillForm(['status' => 'suspended'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('suspended', $tenant->fresh()->status);

        $this->edit($tenant->fresh())->fillForm(['status' => 'active'])->call('save')->assertHasFormErrors(['status']);
        $this->assertSame('suspended', $tenant->fresh()->status);

        $this->edit($tenant->fresh())->fillForm(['status' => 'cancelled'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('cancelled', $tenant->fresh()->status);
    }

    public function test_resuming_a_past_due_client_starts_a_new_grace(): void
    {
        $tenant = $this->client('suspended', 'past_due');

        $this->edit($tenant)->fillForm(['status' => 'past_due'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('past_due', $tenant->fresh()->status);
        $this->assertTrue($tenant->fresh()->past_due_since->eq(now()));
    }

    public function test_a_resume_checked_against_billing_at_save_time(): void
    {
        $tenant = $this->client('suspended', 'active');
        $form = $this->edit($tenant)->fillForm(['status' => 'active']);

        // Billing moved on while the form was open: the subscription is now cancelled.
        Subscription::where('tenant_id', $tenant->id)->update(['status' => 'cancelled']);
        $form->call('save');

        $this->assertSame('suspended', $tenant->fresh()->status);
    }

    public function test_a_new_client_is_active_or_suspended_only(): void
    {
        Livewire::test(CreateTenant::class)
            ->assertFormFieldExists('status', fn ($field): bool => $field->getOptions() === ['active' => 'Active', 'suspended' => 'Suspended'])
            ->fillForm(['name' => 'New', 'status' => 'past_due'])
            ->call('create')
            ->assertHasFormErrors(['status']);

        $this->assertFalse(Tenant::where('name', 'New')->exists());
    }
}
