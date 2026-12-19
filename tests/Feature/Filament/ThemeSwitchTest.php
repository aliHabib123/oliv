<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings\Branding;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Schemas\ThemePicker;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\ThemeSwitchPreview;
use Database\Seeders\StarterPresetSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 2.3 theme picker: staff on the Client form; since card 3.22 also the client's owner or admin on
 * Branding → Industry and template, by industry name ("Fashion and lifestyle", "Food and grocery"; never the technical theme names). Switching shows which sections the new theme hides, saves theme_id,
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
            'shop_by_category' => ['items' => [['link' => ['type' => 'category', 'value' => 'gid://shopify/Collection/1'], 'title' => ['en' => 'Women']]]],
            default => [],
        };

        if ($title !== null) {
            $props['title'] = ['en' => $title];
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
            'reason' => 'The new industry shows up to 2 Banner pair sections per tab',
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
            'reason' => 'The new industry doesn\'t use Banner pair sections',
        ], ['Banner pair', 'Banner pair', 'Banner pair: Summer']), $hidden);
    }

    /**
     * The client's "Change industry or template" picker, then "Use this template" with the industry's
     * first template ticked (card 8.4; the picker sends the ticked template's id).
     */
    private function clientSwitch(Theme $theme): array
    {
        return [
            TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'),
            TestAction::make('useTemplate')->arguments(['preset' => $this->firstTemplate($theme)->id]),
        ];
    }

    private function firstTemplate(Theme $theme): Preset
    {
        return Preset::query()->availableForTheme($theme->id)->orderBy('id')->firstOrFail();
    }

    public function test_client_branding_shows_branding_first_then_a_collapsed_app_template_without_theme_names(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $response = $this->get('/admin/branding')
            ->assertOk()
            ->assertSeeInOrder(['Branding', 'App name', 'Logo', 'Primary color', 'Secondary color', 'Industry and template', 'Fashion and lifestyle', 'In use', 'Fonts', 'Change industry or template'])
            ->assertSee('yc-phone-sample', false)
            ->assertDontSee(['fashion', 'grocery', 'Current theme']);

        // Collapsed by default.
        $this->assertMatchesRegularExpression('/x-data="\{\s*isCollapsed:\s*true/', $response->getContent());

        Livewire::test(Branding::class)
            ->assertSchemaComponentExists('app-template', 'form')
            ->assertSchemaComponentDoesNotExist('theme-grocery', 'form')
            ->assertActionVisible(TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'));
    }

    public function test_collapsed_app_template_header_names_the_current_template(): void
    {
        $this->actingAs($this->makeClient($this->tenant));
        $this->tenant->update(['theme_id' => $this->grocery->id]);

        $html = $this->get('/admin/branding')->assertOk()->getContent();

        // The badge sits in the section header, before the collapsible content.
        $header = substr($html, strpos($html, 'Industry and template'));
        $header = substr($header, 0, strpos($header, '</header>'));
        $this->assertMatchesRegularExpression('/fi-badge-label">\s*Food and grocery\s*</', $header);
        $this->assertStringContainsString('Your brand colors stay the same.', $html);
    }

    public function test_template_previews_use_the_clients_brand_colors(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme', 'primary_color' => '#12ab34']]]);
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/branding')->assertOk()->assertSee('#12AB34', false);

        Livewire::test(Branding::class)
            ->mountAction(TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'))
            ->assertMountedActionModalSee(['Fonts, layout and some accent colors come with the industry; your brand colors stay.'])
            ->assertSeeHtml('--yc-app-primary: #12AB34');
    }

    public function test_clients_see_industry_names_everywhere_and_never_template_numbers(): void
    {
        $this->assertSame('Fashion and lifestyle', $this->fashion->industryLabel());
        $this->assertSame('Food and grocery', $this->grocery->industryLabel());
        $this->assertFalse(method_exists(Theme::class, 'clientLabel'));
    }

    public function test_change_industry_or_template_opens_the_shared_picker_with_industry_names(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $component = Livewire::test(Branding::class)
            ->mountAction(TestAction::make('changeTemplate')->schemaComponent('app-template', 'form'))
            ->assertMountedActionModalSee(['Choose your industry and template', 'What kind of store do you run?', 'Fashion and lifestyle', 'Food and grocery', 'Classic', 'Fresh market', 'Use this template'])
            ->assertMountedActionModalDontSee(['Template 1', 'Template 2', 'Current theme', 'Use Food and grocery'])
            ->assertMountedActionModalSeeHtml(['data-template-picker', 'name="industry"', 'name="template"']);

        $this->assertStringNotContainsString('Template 1', $component->html());
    }

    public function test_branding_names_the_template_chosen_at_sign_up_while_it_fits_the_industry(): void
    {
        $this->seed(StarterPresetSeeder::class);
        $classic = Preset::where('theme_id', $this->fashion->id)->orderBy('id')->firstOrFail();
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => $classic->id]]]]);
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/branding')->assertOk()->assertSee('Started from the Classic template.');
    }

    public function test_branding_does_not_claim_a_template_of_the_industry_the_client_left(): void
    {
        $this->seed(StarterPresetSeeder::class);
        $classic = Preset::where('theme_id', $this->fashion->id)->orderBy('id')->firstOrFail();
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => $classic->id]]]]);
        $this->tenant->update(['theme_id' => $this->grocery->id]);
        $this->actingAs($this->makeClient($this->tenant));

        $this->get('/admin/branding')->assertOk()->assertSee('Food and grocery')->assertDontSee('Started from the Classic template.');
    }

    public function test_changing_industry_later_from_branding_still_asks_for_confirmation_listing_what_hides(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        // The confirmation step: the modal lists the sections that hide; nothing changes until it is confirmed.
        $component = Livewire::test(Branding::class)
            ->mountAction($this->clientSwitch($this->grocery))
            ->assertMountedActionModalSee(['Use the Fresh market template?', 'Your industry changes to', 'Food and grocery', 'The new industry hides 1 section', 'Banner pair: Summer', 'Nothing is deleted']);

        $this->assertSame($this->fashion->id, $this->tenant->fresh()->theme_id);

        $component->callMountedAction()->assertNotified('Template changed to Fresh market');
        $this->assertSame($this->grocery->id, $this->tenant->fresh()->theme_id);
    }

    public function test_client_owner_switches_their_own_template_after_seeing_what_hides(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->mountAction($this->clientSwitch($this->grocery))
            ->assertMountedActionModalSee(['Use the Fresh market template?', 'so it stays as it is', 'The new industry hides 1 section', 'Banner pair: Summer', 'The new industry shows up to 2 Banner pair sections per tab', 'Nothing is deleted'])
            ->assertMountedActionModalDontSee(['Current theme'])
            ->callMountedAction()
            ->assertNotified('Template changed to Fresh market')
            ->assertHasNoErrors()
            // Both modals close, back on the page showing the new template.
            ->assertSet('mountedActions', [])
            ->assertSeeInOrder(['Industry and template', 'Food and grocery', 'In use']);

        $this->assertSame($this->grocery->id, $this->tenant->fresh()->theme_id);
        $this->assertSame('grocery', $this->homeThemeKey());
        $this->assertSame(['cats-1', 'rail-1', 'cats-2', 'pair-1', 'pair-2'], $this->homeSectionIds());

        // Switching back restores the hidden section.
        Livewire::test(Branding::class)
            ->mountAction($this->clientSwitch($this->fashion))
            ->assertMountedActionModalSee('Every section shoppers see now stays visible')
            ->callMountedAction()
            ->assertNotified('Template changed to Classic');

        $this->assertSame(['cats-1', 'rail-1', 'cats-2', 'pair-1', 'pair-2', 'pair-3'], $this->homeSectionIds());
    }

    public function test_client_admin_may_switch_but_an_editor_may_not(): void
    {
        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $this->actingAs($admin);

        Livewire::test(Branding::class)
            ->mountAction($this->clientSwitch($this->grocery))
            ->callMountedAction()
            ->assertNotified('Template changed to Fresh market');

        $this->assertSame($this->grocery->id, $this->tenant->fresh()->theme_id);

        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);

        $this->get('/admin/branding')->assertForbidden();
        $this->assertFalse(ThemePicker::mayChange($editor, $this->tenant));
    }

    public function test_switch_authorisation_on_branding(): void
    {
        $authorize = new \ReflectionMethod(ThemePicker::class, 'authorizedTenant');
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'theme_id' => $this->fashion->id]);

        foreach (['owner', 'admin'] as $role) {
            $user = $this->makeClient($this->tenant);
            $user->syncRoles([$role]);
            $this->actingAs($user);

            $this->assertSame($this->tenant, $authorize->invoke(null, $this->tenant, true), "A client {$role} may switch their own template.");
            $this->assertForbiddenCall(fn () => $authorize->invoke(null, $other, true), "A client {$role} switched another client's template.");
        }

        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);
        $this->assertForbiddenCall(fn () => $authorize->invoke(null, $this->tenant, true), 'A client editor switched their template.');

        $this->actingAs($this->makeStaff());
        $this->assertSame($other, $authorize->invoke(null, $other, true));
    }

    public function test_client_cannot_switch_another_clients_template_through_livewire(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'theme_id' => $this->fashion->id]);
        $this->actingAs($this->makeClient($this->tenant));

        // The page only ever resolves the signed-in user's own client: the other client is untouched.
        Livewire::test(Branding::class)
            ->mountAction($this->clientSwitch($this->grocery))
            ->callMountedAction();

        $this->assertSame($this->fashion->id, $other->fresh()->theme_id);
        $this->assertSame($this->grocery->id, $this->tenant->fresh()->theme_id);
    }

    private function assertForbiddenCall(\Closure $call, string $message): void
    {
        try {
            $call();
            $this->fail($message);
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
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
            ->assertMountedActionModalSee('Every section shoppers see now stays visible')
            ->callMountedAction()
            ->assertNotified('Theme switched to Fashion');

        $this->assertSame('fashion', $this->homeThemeKey());
        $this->assertSame(['cats-1', 'rail-1', 'cats-2', 'pair-1', 'pair-2', 'pair-3'], $this->homeSectionIds());
    }

    public function test_client_form_picker_rejects_everyone_but_staff(): void
    {
        $authorize = new \ReflectionMethod(ThemePicker::class, 'authorizedTenant');

        foreach (['owner', 'admin', 'editor'] as $role) {
            $user = $this->makeClient($this->tenant);
            $user->syncRoles([$role]);
            $this->actingAs($user);

            $this->assertForbiddenCall(fn () => $authorize->invoke(null, $this->tenant, false), "A client {$role} used the staff picker.");
        }

        $this->actingAs($this->makeStaff());
        $this->assertSame($this->tenant, $authorize->invoke(null, $this->tenant, false));
    }
}
