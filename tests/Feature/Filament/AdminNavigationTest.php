<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\WelcomeScreens;
use App\Http\Middleware\RequireSetupFirst;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 2.3: the portal uses YottoCode naming on screen (Client, Plans, Home
 * screen, Welcome screens, Presets) and renders for both clients and staff.
 */
class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // These clients are past setup; the Setup lock (card 8.2) is covered by SetupLockTest.
        $this->withoutMiddleware(RequireSetupFirst::class);

        $this->withoutVite();
        Http::preventStrayRequests();
        Http::fake();

        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function staff(): User
    {
        $user = User::create([
            'name' => 'Staff',
            'email' => 'staff@example.com',
            'password' => 'secret',
        ]);
        $user->assignRole('super_admin');

        return $user;
    }

    private function client(): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner@example.com',
            'password' => 'secret',
        ]);
        $user->assignRole('owner');

        return $user;
    }

    /** The sidebar navigation markup only, so page bodies don't affect the checks. */
    private function navigation(TestResponse $response): string
    {
        $html = $response->getContent();

        $this->assertMatchesRegularExpression('/<nav[^>]*class="[^"]*fi-sidebar-nav/', $html);

        preg_match('/<nav[^>]*class="[^"]*fi-sidebar-nav.*?<\/nav>/s', $html, $matches);

        return $matches[0];
    }

    private function assertOldNamesAbsent(string $navigation): void
    {
        foreach (['Tenant', 'Home layout', 'Home Layout', 'Introduction', 'Template', 'Package'] as $old) {
            $this->assertStringNotContainsString($old, $navigation, "Navigation still says \"{$old}\".");
        }
    }

    public function test_client_sees_new_names_in_navigation(): void
    {
        $response = $this->actingAs($this->client())->get('/admin');

        $response->assertOk();

        $navigation = $this->navigation($response);

        $this->assertStringContainsString('Home screen', $navigation);
        $this->assertStringContainsString('Welcome screens', $navigation);
        $this->assertStringNotContainsString('Clients', $navigation, 'Clients list is staff-only.');
        $this->assertStringNotContainsString('Presets', $navigation, 'Presets are staff-only.');
        $this->assertOldNamesAbsent($navigation);
    }

    public function test_staff_sees_new_names_in_navigation(): void
    {
        $response = $this->actingAs($this->staff())->get('/admin');

        $response->assertOk();

        $navigation = $this->navigation($response);

        foreach (['Clients', 'Plans', 'Plan pricing', 'Presets', 'Reset clients'] as $label) {
            $this->assertStringContainsString($label, $navigation);
        }

        $this->assertOldNamesAbsent($navigation);
    }

    public function test_client_pages_render_with_new_titles(): void
    {
        $this->actingAs($this->client());

        $this->get('/admin/home-screen')->assertOk()->assertSee('Home screen');
        $this->get('/admin/welcome-screens')->assertOk()->assertSee('Welcome screens');
        $this->get('/admin/home-screen')->assertSee('Home layout')->assertDontSee('Default tab');
    }

    public function test_staff_pages_render_with_new_titles(): void
    {
        $this->actingAs($this->staff());

        $this->get('/admin/clients')->assertOk()->assertSee('Clients');
        $this->get("/admin/clients/{$this->tenant->id}/edit")->assertOk()->assertSee('Edit Client');
        $this->get('/admin/plans')->assertOk()->assertSee('Plans');
        $this->get('/admin/plan-pricing')->assertOk()->assertSee('Plan pricing');
        $this->get('/admin/presets')->assertOk()->assertSee('Presets');
        $this->get('/admin/reset-clients')->assertOk()->assertSee('Delete all clients');
    }

    public function test_client_cannot_open_staff_pages(): void
    {
        $this->actingAs($this->client());

        $this->get('/admin/plans')->assertForbidden();
        $this->get('/admin/presets')->assertForbidden();
        $this->get('/admin/preset-editor')->assertForbidden();
        $this->get('/admin/reset-clients')->assertForbidden();
    }

    public function test_client_can_save_welcome_screens(): void
    {
        // Card 3.2: the editor works on welcome_screens (welcome/v1); the old intro is migrated.
        $this->tenant->welcome_screens = [
            'version' => 1,
            'enabled' => true,
            'preset' => 'single_hero',
            'screens' => [[
                'image' => ['url' => 'https://cdn.example.com/hero.jpg', 'ratio' => 'welcome'],
                'title' => ['en' => 'Old title'],
                'text' => ['en' => 'Old text'],
                'button_label' => ['en' => 'Get started'],
            ]],
        ];
        $this->tenant->save();

        $this->actingAs($this->client());

        Livewire::test(WelcomeScreens::class)
            ->set('data.screens.0.title.en', 'Welcome to Acme')
            ->call('publish')
            ->assertHasNoErrors()
            ->assertNotified('Welcome screens published');

        $welcome = $this->tenant->fresh()->welcome_screens;
        $this->assertSame('single_hero', $welcome['preset']);
        $this->assertSame(['en' => 'Welcome to Acme'], $welcome['screens'][0]['title']);
        $this->assertSame('https://cdn.example.com/hero.jpg', $welcome['screens'][0]['image']['url']);
    }

    public function test_old_admin_urls_redirect_to_new_ones(): void
    {
        $this->get('/admin/tenants')->assertRedirect('/admin/clients')->assertStatus(301);
        $this->get('/admin/tenants/7/edit')->assertRedirect('/admin/clients/7/edit');
        $this->get('/admin/packages/create')->assertRedirect('/admin/plans/create');
        $this->get('/admin/package-pricings')->assertRedirect('/admin/plan-pricing');
        $this->get('/admin/templates')->assertRedirect('/admin/presets');
        $this->get('/admin/template-builder?template=3')->assertRedirect('/admin/preset-editor?template=3');
        $this->get('/admin/home-layout')->assertRedirect('/admin/home-screen');
        $this->get('/admin/home-layout-assignments')->assertRedirect('/admin/home-screen');
        $this->get('/admin/home-screen-tabs')->assertRedirect('/admin/home-screen');
        $this->get('/admin/introduction')->assertRedirect('/admin/welcome-screens');
        $this->get('/admin/reset-tenants')->assertRedirect('/admin/reset-clients');
    }
}
