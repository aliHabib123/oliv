<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings\Branding;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Schemas\ThemePicker;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\ThemeSwitchPreview;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 2.3 theme picker (staff only since card 3.17): switching shows which sections the new theme hides, saves theme_id,
 * bumps the home cache, and never deletes sections, so switching back restores them.
 *
 * Fashion allows 2 "shop by category" sections, Grocery 1; a test-only "Minimal" theme
 * allows no banner pairs.
 */
class ThemeSwitchTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private Theme $fashion;

    private Theme $grocery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->fashion = Theme::where('key', 'fashion')->sole();
        $this->grocery = Theme::where('key', 'grocery')->sole();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => $this->fashion->id]);

        HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'sections' => [
                $this->section('cats-1', 'shop_by_category', 'Women'),
                $this->section('rail-1', 'product_rail', 'New in'),
                $this->section('cats-2', 'shop_by_category', 'Men'),
                $this->section('pair-1', 'banner_pair'),
                $this->section('pair-2', 'banner_pair'),
                // Grocery shows at most 2 banner pairs per tab; Fashion has no cap.
                $this->section('pair-3', 'banner_pair', 'Summer'),
            ],
        ]);
    }

    private function section(string $id, string $type, ?string $title = null): array
    {
        $props = match ($type) {
            'product_rail' => ['source' => ['type' => 'newest'], 'limit' => 4],
            'shop_by_category' => ['items' => [['link' => ['type' => 'category', 'value' => 'gid://shopify/Collection/1'], 'title' => ['en' => 'Women', 'ar' => null]]]],
            default => [],
        };

        if ($title !== null) {
            $props['title'] = ['en' => $title, 'ar' => null];
        }

        return ['id' => $id, 'type' => $type, 'version' => 1, 'visible' => true, 'props' => $props];
    }

    private function homeSectionIds(): array
    {
        $response = $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk();

        return array_column($response->json('sections'), 'id');
    }

    private function homeThemeKey(): string
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->json('theme.key');
    }

    private function switchAction(Theme $theme, string $schema = 'content'): TestAction
    {
        return TestAction::make('useTheme'.ucfirst($theme->key))->schemaComponent("theme-{$theme->key}", $schema);
    }

    public function test_preview_lists_sections_over_the_new_theme_cap(): void
    {
        $hidden = app(ThemeSwitchPreview::class)->hiddenSections($this->tenant, $this->grocery);

        $this->assertSame([[
            'tab' => 'Default tab',
            'section' => 'Banner pair: Summer',
            'reason' => 'Grocery shows up to 2 Banner pair sections per tab',
        ]], $hidden);

        $this->assertSame([], app(ThemeSwitchPreview::class)->hiddenSections($this->tenant, $this->fashion), 'Current theme hides nothing new.');
    }

    public function test_preview_lists_sections_of_types_the_new_theme_does_not_use(): void
    {
        $minimal = Theme::create([
            ...$this->fashion->only(['tokens', 'image_ratios', 'default_order']),
            'key' => 'minimal',
            'name' => 'Minimal',
            'allowed_sections' => array_values(array_filter($this->fashion->allowed_sections, fn (array $s) => $s['type'] !== 'banner_pair')),
        ]);

        $hidden = app(ThemeSwitchPreview::class)->hiddenSections($this->tenant, $minimal);

        $this->assertSame(array_map(fn (string $section) => [
            'tab' => 'Default tab',
            'section' => $section,
            'reason' => 'Minimal doesn\'t use Banner pair sections',
        ], ['Banner pair', 'Banner pair', 'Banner pair: Summer']), $hidden);
    }

    public function test_client_branding_has_one_section_without_theme_names_or_switches(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/branding')
            ->assertOk()
            ->assertSee(['Branding', 'App name', 'Logo', 'Primary color', 'Secondary color'])
            ->assertDontSee(['Fashion', 'Grocery', 'Current theme', 'Use Grocery', 'Switch to'])
            ->assertDontSee('Your app');

        Livewire::test(Branding::class)
            ->assertSchemaComponentDoesNotExist('theme-grocery', 'content')
            ->assertSchemaComponentDoesNotExist('theme-fashion', 'content');
    }

    public function test_client_cannot_switch_theme_on_branding(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->assertActionDoesNotExist($this->switchAction($this->grocery));

        $this->assertSame($this->fashion->id, $this->tenant->fresh()->theme_id);
    }

    public function test_client_on_own_client_form_sees_no_theme_picker_and_cannot_switch(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get("/admin/clients/{$this->tenant->id}/edit")
            ->assertOk()
            ->assertDontSee(['Fashion', 'Grocery', 'Use Grocery', 'Current theme']);

        // Calling the switch directly over Livewire is refused on the server.
        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->call('mountAction', 'useThemeGrocery', [], ['schemaComponent' => 'form.theme-grocery'])
            ->call('callMountedAction');

        $this->assertSame($this->fashion->id, $this->tenant->fresh()->theme_id);
    }

    public function test_staff_switches_theme_on_the_client_form(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get("/admin/clients/{$this->tenant->id}/edit")->assertOk()->assertSee('Theme')->assertSee('Use Grocery');

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->mountAction($this->switchAction($this->grocery, 'form'))
            ->assertMountedActionModalSee('Banner pair: Summer')
            ->callMountedAction()
            ->assertNotified('Theme switched to Grocery');

        $this->assertSame($this->grocery->id, $this->tenant->fresh()->theme_id);

        // Cache was bumped: /v1/home serves Grocery and hides the third banner pair...
        $this->assertSame('grocery', $this->homeThemeKey());
        $this->assertSame(['cats-1', 'rail-1', 'cats-2', 'pair-1', 'pair-2'], $this->homeSectionIds());

        // ...which is still stored, so switching back restores it.
        $this->assertSame(['cats-1', 'rail-1', 'cats-2', 'pair-1', 'pair-2', 'pair-3'], array_column(HomeTab::where('tenant_id', $this->tenant->id)->sole()->sections, 'id'));

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->mountAction($this->switchAction($this->fashion, 'form'))
            ->assertMountedActionModalSee('Every section shoppers see now stays visible with Fashion')
            ->callMountedAction()
            ->assertNotified('Theme switched to Fashion');

        $this->assertSame('fashion', $this->homeThemeKey());
        $this->assertSame(['cats-1', 'rail-1', 'cats-2', 'pair-1', 'pair-2', 'pair-3'], $this->homeSectionIds());
    }

    public function test_switch_authorisation_rejects_everyone_but_staff(): void
    {
        $authorize = new \ReflectionMethod(ThemePicker::class, 'authorizedTenant');

        foreach (['owner', 'admin', 'editor'] as $role) {
            $user = $this->makeClient($this->tenant);
            $user->syncRoles([$role]);
            $this->actingAs($user);

            try {
                $authorize->invoke(null, $this->tenant);
                $this->fail("A client {$role} was allowed to switch their theme.");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }

        $this->actingAs($this->makeStaff());
        $this->assertSame($this->tenant, $authorize->invoke(null, $this->tenant));
    }
}
