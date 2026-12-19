<?php

namespace Tests\Feature\Analytics;

use App\Filament\Pages\Settings\Analytics;
use App\Filament\Pages\Setup;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Analytics\AppAnalytics;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 8.11: the Analytics page (Settings, owners and admins), its Setup step and the switch the
 * app reads in /v1/app-config.
 */
class AnalyticsPageTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Storage::fake('public');
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function user(string $role)
    {
        $user = $this->makeClient($this->tenant);
        $user->syncRoles([$role]);

        return $user;
    }

    private function config(): array
    {
        return AppConfiguration::where('tenant_id', $this->tenant->id)->first()?->config ?? [];
    }

    private function step(): array
    {
        SetupChecklist::forget($this->tenant->id);

        return collect(app(SetupChecklist::class)->steps($this->tenant->fresh()))->firstWhere('key', 'analytics');
    }

    private function served(): array
    {
        return $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('config.analytics');
    }

    // ---- Access ----

    /** @return array<string, array{string}> */
    public static function settingsRoles(): array
    {
        return ['owner' => ['owner'], 'admin' => ['admin']];
    }

    #[DataProvider('settingsRoles')]
    public function test_owners_and_admins_open_the_page(string $role): void
    {
        $this->actingAs($this->user($role))->get('/admin/analytics')->assertOk()
            ->assertSee('Collect analytics in my app')
            ->assertSee('GA4 property ID')
            ->assertSee('Link your Firebase project to Google Analytics')
            ->assertSee('Property details');
    }

    public function test_editors_cannot_open_it(): void
    {
        $this->actingAs($this->user('editor'))->get('/admin/analytics')->assertForbidden();
    }

    public function test_staff_go_to_clients(): void
    {
        $this->actingAs($this->makeStaff())->get('/admin/analytics')->assertRedirect('/admin/clients');
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get('/admin/analytics')->assertRedirect();
        $this->assertFalse(Analytics::canAccess());
    }

    // ---- Saving and serving ----

    public function test_the_switch_starts_on_and_saving_it_is_served_once_firebase_is_connected(): void
    {
        $this->actingAs($this->user('owner'));
        $this->assertSame(['enabled' => false], $this->served(), 'nothing saved: off');

        Livewire::test(Analytics::class)
            ->assertSet('data.analytics.enabled', true)
            ->set('data.analytics.ga4_property_id', ' 123456789 ')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['enabled' => true, 'ga4_property_id' => '123456789'], $this->config()['analytics']);
        $this->assertSame(['enabled' => false], $this->served(), 'no Firebase project yet: nothing to log to');

        $this->connectFirebase($this->tenant);
        $this->assertSame(['enabled' => true], $this->served(), 'the property id stays in the portal');

        Livewire::test(Analytics::class)
            ->assertSet('data.analytics.ga4_property_id', '123456789')
            ->set('data.analytics.enabled', false)
            ->set('data.analytics.ga4_property_id', '')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['enabled' => false], $this->config()['analytics']);
        $this->assertSame(['enabled' => false], $this->served());
    }

    public function test_saving_keeps_the_other_settings(): void
    {
        $this->settings($this->tenant, ['basic' => ['app_name' => 'Acme']]);
        $this->actingAs($this->user('owner'));

        Livewire::test(Analytics::class)->set('data.analytics.enabled', false)->call('save')->assertHasNoFormErrors();

        $this->assertSame('Acme', $this->config()['basic']['app_name']);
    }

    // ---- GA4 property id ----

    /** @return array<string, array{string, ?string}> typed => error part (null: accepted) */
    public static function propertyIds(): array
    {
        return [
            'nine digits' => ['123456789', null],
            'twelve digits' => ['123456789012', null],
            'measurement id' => ['G-AB12CD34EF', 'measurement ID'],
            'letters' => ['abc123456', 'a number like 123456789'],
            'too short' => ['12345', 'a number like 123456789'],
            'with a prefix' => ['properties/123456789', 'a number like 123456789'],
        ];
    }

    #[DataProvider('propertyIds')]
    public function test_the_property_id_is_checked(string $typed, ?string $error): void
    {
        $this->assertSame($error === null, AppAnalytics::propertyIdProblem($typed) === null);
        $this->actingAs($this->user('owner'));

        $page = Livewire::test(Analytics::class)->set('data.analytics.ga4_property_id', $typed)->call('save');

        if ($error === null) {
            $page->assertHasNoFormErrors();
            $this->assertSame($typed, $this->config()['analytics']['ga4_property_id']);
        } else {
            $page->assertHasFormErrors(['analytics.ga4_property_id']);
            $this->assertStringContainsString($error, AppAnalytics::propertyIdProblem($typed));
            $this->assertArrayNotHasKey('analytics', $this->config());
        }
    }

    public function test_on_needs_the_property_id_and_off_does_not(): void
    {
        $this->actingAs($this->user('owner'));

        Livewire::test(Analytics::class)->set('data.analytics.ga4_property_id', '')->call('save')
            ->assertHasFormErrors(['analytics.ga4_property_id' => 'required']);
        $this->assertArrayNotHasKey('analytics', $this->config());

        Livewire::test(Analytics::class)->set('data.analytics.enabled', false)->set('data.analytics.ga4_property_id', '')->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['enabled' => false], $this->config()['analytics']);
    }

    // ---- Setup step ----

    public function test_the_setup_step_needs_firebase_then_the_clients_choice(): void
    {
        $this->completeCriticalSetup($this->tenant);

        $step = $this->step();
        $this->assertSame(SetupStatus::NeedsFirebase, $step['status']);
        $this->assertSame('Needs your Firebase project', $step['status']->label());
        $this->assertFalse($step['locked']);
        $this->assertFalse($step['current'], 'the client can\'t finish it yet');

        // Saved before Firebase is connected: still waits for Firebase.
        $this->chooseAnalytics($this->tenant);
        $this->assertSame(SetupStatus::NeedsFirebase, $this->step()['status']);

        $this->settings($this->tenant, ['analytics' => ['enabled' => null, 'ga4_property_id' => null]]);
        $this->connectFirebase($this->tenant);
        $this->assertSame(SetupStatus::ToDo, $this->step()['status']);

        // On without a property id (saved before the id was required): needs attention.
        $this->settings($this->tenant, ['analytics' => ['enabled' => true]]);
        $this->assertSame(SetupStatus::NeedsAttention, $this->step()['status']);
        $this->assertSame('Add your GA4 property ID, or turn analytics off.', $this->step()['missing']);

        $this->chooseAnalytics($this->tenant);
        $this->assertSame(SetupStatus::Done, $this->step()['status']);

        $this->chooseAnalytics($this->tenant, enabled: false);
        $this->assertSame(SetupStatus::Done, $this->step()['status'], 'off is a choice too');
    }

    public function test_the_step_is_locked_until_the_critical_steps_are_done(): void
    {
        $this->assertTrue($this->step()['locked']);
    }

    public function test_the_setup_page_shows_the_step_and_opens_the_page(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $owner = $this->user('owner');
        $this->actingAs($owner);

        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('data-step="analytics" data-state="needs_firebase"', false)
            ->assertSee('Needs your Firebase project')
            ->assertSee('This step opens when the Firebase step is done');

        $steps = array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key');
        $this->assertSame(['url' => Analytics::getUrl(), 'label' => 'Set up analytics', 'external' => false], $steps['analytics']['action']);

        $this->actingAs($this->user('editor'));
        $this->assertNull(array_column(Setup::stepsFor($this->tenant->fresh()), null, 'key')['analytics']['action']);
    }

    public function test_the_page_says_where_analytics_stands(): void
    {
        $owner = $this->user('owner');
        // A fresh user each time, so its client is read again as in a real request.
        $page = fn () => $this->actingAs($owner->fresh())->get('/admin/analytics')->assertOk();

        $page()->assertOk()
            ->assertSee('data-analytics-status="needs_firebase"', false)
            ->assertSee('Needs your Firebase project');

        $this->connectFirebase($this->tenant);
        $page()
            ->assertSee('data-analytics-status="to_do"', false)
            ->assertSee('acme-app', false);

        $this->chooseAnalytics($this->tenant);
        $page()->assertSee('data-analytics-status="on"', false)->assertSee('Analytics is on');

        $this->chooseAnalytics($this->tenant, enabled: false);
        $page()->assertSee('data-analytics-status="off"', false)->assertSee('Analytics is off');
    }
}
