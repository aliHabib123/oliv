<?php

namespace Tests\Feature\Filament;

use App\Enums\PlanLayout;
use App\Filament\Pages\SignUpPageSettings;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Staff choose how the sign-up page lays out its plans (side by side or one per row), to try both.
 */
class SignUpPageSettingsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->seed(PlansSeeder::class);
    }

    public function test_the_plans_sit_side_by_side_until_staff_choose_otherwise(): void
    {
        $this->assertSame(PlanLayout::Columns, PlanLayout::current());

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('<fieldset data-plan-layout="columns" class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">', false)
            ->assertSee('cursor-pointer border-2 transition flex flex-col"', false);
    }

    public function test_staff_switch_the_plans_to_one_per_row_and_back(): void
    {
        $staff = $this->makeStaff();

        Livewire::actingAs($staff)->test(SignUpPageSettings::class)
            ->assertFormSet(['plan_layout' => 'columns'])
            ->assertSee('Nobody has changed it yet.')
            ->fillForm(['plan_layout' => 'rows'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(PlanLayout::Rows, PlanLayout::current());
        $this->assertSame($staff->id, PlatformSetting::where('key', PlanLayout::SETTING)->sole()->updated_by);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('<fieldset data-plan-layout="rows" class="flex flex-col gap-6 mb-8">', false)
            ->assertSee('md:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)] gap-6"', false);

        Livewire::actingAs($staff)->test(SignUpPageSettings::class)
            ->assertFormSet(['plan_layout' => 'rows'])
            ->assertSee('Last changed by '.$staff->name)
            ->fillForm(['plan_layout' => 'columns'])
            ->call('save');

        $this->assertSame(PlanLayout::Columns, PlanLayout::current());
    }

    public function test_an_unknown_stored_value_falls_back_to_side_by_side(): void
    {
        PlatformSetting::put(PlanLayout::SETTING, 'diagonal', null);

        $this->assertSame(PlanLayout::Columns, PlanLayout::current());
    }

    public function test_an_invalid_choice_is_refused(): void
    {
        Livewire::actingAs($this->makeStaff())->test(SignUpPageSettings::class)
            ->fillForm(['plan_layout' => 'diagonal'])
            ->call('save')
            ->assertHasFormErrors(['plan_layout']);

        $this->assertNull(PlatformSetting::value(PlanLayout::SETTING));
    }

    public function test_clients_cannot_reach_or_save_it(): void
    {
        $client = $this->makeClient(Tenant::create(['name' => 'Acme', 'status' => 'active']));

        $this->actingAs($client)->get(SignUpPageSettings::getUrl())->assertForbidden();
        Livewire::actingAs($client)->test(SignUpPageSettings::class)->assertForbidden();

        $this->assertNull(PlatformSetting::value(PlanLayout::SETTING));
    }
}
