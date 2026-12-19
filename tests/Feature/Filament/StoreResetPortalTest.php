<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Schemas\StoreReset;
use App\Jobs\ResetClientStore;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Onboarding\OnboardingLink;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\MovesAppToStore;
use Tests\TestCase;

/**
 * Card 6.6: "Reset store" in the danger zone of Store details (the client's owner, until the app
 * is Live) and on the Client form (staff, any time). Typed store name to confirm; the owner lands
 * on step 1 of onboarding, which holds while the reset is still running.
 */
class StoreResetPortalTest extends TestCase
{
    use MakesPortalUsers;
    use MovesAppToStore;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Mail::fake();

        $this->tenant = Tenant::create(['name' => 'Acme Store', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => [
            'contact' => ['email' => 'hello@acme.test'],
            'onboarding' => ['completed_at' => now()->toIso8601String()],
        ]]);
    }

    private function teamMember(string $role): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => Str::random(8).'@'.$role.'.test',
            'password' => 'secret',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function sectionAction(): TestAction
    {
        return TestAction::make('resetStore')->schemaComponent('store-reset.store-reset-actions', 'form');
    }

    /** Calling the hidden section action with the right name queues nothing. */
    private function assertOwnerResetRefused(): void
    {
        try {
            Livewire::test(StoreDetails::class)
                ->callAction($this->sectionAction(), data: ['confirmation' => 'Acme Store'])
                ->assertNoRedirect();
        } catch (ActionNotResolvableException) {
            // Hidden actions can't be resolved at all.
        }

        Bus::assertNotDispatched(ResetClientStore::class);
    }

    private function goLive(): void
    {
        $this->moveToStore($this->tenant, AppStatus::Live);
        $this->tenant->refresh();
    }

    public function test_store_details_shows_the_danger_zone_to_the_owner(): void
    {
        $this->actingAs($this->owner)
            ->get(StoreDetails::getUrl())
            ->assertOk()
            ->assertSee('Reset store')
            ->assertSee('yc-danger-zone', false);

        Livewire::test(StoreDetails::class)->assertActionVisible($this->sectionAction());
    }

    public function test_owner_resets_with_the_store_name_and_lands_on_step_one(): void
    {
        Bus::fake();
        $this->actingAs($this->owner);

        $redirect = Livewire::test(StoreDetails::class)
            ->callAction($this->sectionAction(), data: ['confirmation' => 'Acme Store'])
            ->assertHasNoActionErrors()
            ->effects['redirect'] ?? null;

        Bus::assertDispatchedTimes(ResetClientStore::class, 1);
        Bus::assertDispatched(ResetClientStore::class, fn (ResetClientStore $job) => $job->tenantId === $this->tenant->id && $job->requestedById === $this->owner->id);
        $this->assertTrue($this->tenant->refresh()->storeResetPending());

        $this->assertIsString($redirect);
        $this->assertStringContainsString("/onboarding/{$this->tenant->id}/shopify", $redirect);
        $this->assertStringContainsString('signature=', $redirect);

        // The job hasn't run yet: step 1 holds and checks again.
        $this->get($redirect)->assertOk()->assertSee('resetting Acme Store', false)->assertSee('http-equiv="refresh"', false);
    }

    public function test_after_the_reset_has_run_the_link_opens_step_one(): void
    {
        $this->actingAs($this->owner);

        // The test queue runs the job straight away.
        $redirect = Livewire::test(StoreDetails::class)
            ->callAction($this->sectionAction(), data: ['confirmation' => 'Acme Store'])
            ->effects['redirect'];

        $this->assertFalse($this->tenant->refresh()->storeResetPending());
        $this->assertNull(AppConfiguration::where('tenant_id', $this->tenant->id)->first());
        $this->assertSame($this->tenant->id, $this->owner->refresh()->tenant_id, 'The owner keeps their login.');

        $this->get($redirect)->assertOk()->assertDontSee('resetting Acme Store', false)->assertSee('Connect your store');
    }

    public function test_a_wrong_store_name_is_refused(): void
    {
        Bus::fake();
        $this->actingAs($this->owner);

        foreach (['Acme', 'acme store'] as $typed) {
            Livewire::test(StoreDetails::class)
                ->callAction($this->sectionAction(), data: ['confirmation' => $typed])
                ->assertHasActionErrors(['confirmation' => StoreReset::NAME_MISMATCH]);
        }

        Livewire::test(StoreDetails::class)
            ->callAction($this->sectionAction(), data: ['confirmation' => ''])
            ->assertHasActionErrors(['confirmation' => 'required']);

        Bus::assertNotDispatched(ResetClientStore::class);
        $this->assertNull($this->tenant->refresh()->store_reset_requested_at);
    }

    public function test_an_admin_sees_why_but_may_not_reset(): void
    {
        Bus::fake();
        $this->actingAs($this->teamMember('admin'));

        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Only your account owner can reset the store.');

        $this->assertOwnerResetRefused();
    }

    public function test_not_offered_to_the_owner_once_live(): void
    {
        Bus::fake();
        $this->goLive();
        $this->actingAs($this->owner);

        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Your app is live in a store, so the store can');

        $this->assertOwnerResetRefused();
    }

    public function test_staff_reset_from_the_client_form_even_when_live_and_stay_there(): void
    {
        Bus::fake();
        $this->goLive();
        $this->actingAs($staff = $this->makeStaff());

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()->assertSee('Reset store');

        $redirect = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionVisible('resetStore')
            ->callAction('resetStore', data: ['confirmation' => 'Acme Store'])
            ->assertHasNoActionErrors()
            ->effects['redirect'] ?? null;

        Bus::assertDispatched(ResetClientStore::class, fn (ResetClientStore $job) => $job->tenantId === $this->tenant->id && $job->requestedById === $staff->id);
        $this->assertSame(TenantResource::getUrl('edit', ['record' => $this->tenant]), $redirect);
    }

    public function test_staff_also_type_the_store_name(): void
    {
        Bus::fake();
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->callAction('resetStore', data: ['confirmation' => 'Other Store'])
            ->assertHasActionErrors(['confirmation']);

        Bus::assertNotDispatched(ResetClientStore::class);
    }

    public function test_the_client_form_offers_no_reset_to_the_client(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionHidden('resetStore');
    }

    public function test_store_details_has_no_danger_zone_for_staff(): void
    {
        $this->actingAs($this->makeStaff())
            ->get(StoreDetails::getUrl())
            ->assertRedirect(TenantResource::getUrl());
    }

    public function test_while_pending_the_reset_is_not_offered_again_and_nothing_is_saved(): void
    {
        $this->tenant->forceFill(['store_reset_requested_at' => now()])->save();

        Bus::fake();
        $this->actingAs($this->owner);
        $this->get(StoreDetails::getUrl())->assertOk()->assertSee('Your store is being reset.');
        $this->assertOwnerResetRefused();

        Livewire::test(StoreDetails::class)
            ->set('data.contact.email', 'new@acme.test')
            ->call('save');

        $this->assertSame('hello@acme.test', AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config['contact']['email']);

        $this->actingAs($this->makeStaff());
        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionHidden('resetStore')
            ->set('data.name', 'Renamed')
            ->call('save');

        $this->assertSame('Acme Store', $this->tenant->refresh()->name);
    }

    public function test_every_onboarding_step_holds_while_pending(): void
    {
        $this->tenant->forceFill(['store_reset_requested_at' => now()])->save();

        foreach (['onboarding.shopify.show', 'onboarding.branding.show', 'onboarding.categories.show', 'onboarding.store-info.show'] as $route) {
            $this->get(OnboardingLink::to($route, $this->tenant))->assertOk()->assertSee('resetting Acme Store', false);
        }

        $this->post(OnboardingLink::to('onboarding.store-info.save', $this->tenant), ['contact' => ['email' => 'x@acme.test']])
            ->assertStatus(409);
        $this->assertSame('hello@acme.test', AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config['contact']['email']);

        // An unsigned link still gets nothing.
        $this->get(URL::route('onboarding.shopify.show', ['tenant' => $this->tenant->id]))->assertForbidden();
    }
}
