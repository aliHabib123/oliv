<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\Branding;
use App\Filament\Resources\Presets\Pages\CreatePreset;
use App\Filament\Resources\Presets\Pages\EditPreset;
use App\Filament\Resources\Themes\Pages\EditTheme;
use App\Filament\Resources\Themes\Pages\ListThemes;
use App\Filament\Resources\Themes\ThemeResource;
use App\Http\Controllers\Onboarding\TemplateController;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomeTabCache;
use App\Services\Home\StarterHome;
use App\Services\Home\StarterTemplates;
use App\Services\Home\TemplateCatalog;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 8.4: the industry and template picker. Industries (themes) with a staff-set name, examples,
 * icon and order; up to 3 templates each with a "Best for" line, shown as phone previews; the same
 * picker (<x-template-picker>) on the sign-up Template step and on Branding, both saving through
 * StarterHome::apply; staff edit industries on Industries and can't have more than 3 active
 * templates per industry.
 */
class TemplatePickerTest extends TestCase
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

        $this->tenant = Tenant::create([
            'name' => 'Test Store',
            'status' => 'active',
            'shopify_shop_domain' => 'mystore.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
            'shopify_storefront_token' => 'sft_x',
        ]);
    }

    private function template(Theme $theme, int $position = 1): Preset
    {
        return Preset::where('theme_id', $theme->id)->orderBy('id')->skip($position - 1)->firstOrFail();
    }

    private function onboardingPage(): string
    {
        return $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk()->getContent();
    }

    /** @return list<int> */
    private function checked(string $html, string $name): array
    {
        preg_match_all('/name="'.$name.'" value="(\d+)"[^>]*\bchecked\b/s', $html, $matches);

        return array_map('intval', $matches[1]);
    }

    private function openPicker(): array
    {
        return [TestAction::make('changeTemplate')->schemaComponent('app-template', 'form')];
    }

    private function useTemplate(Preset $preset): array
    {
        return [...$this->openPicker(), TestAction::make('useTemplate')->arguments(['preset' => $preset->id])];
    }

    // ---- Industries ----

    public function test_the_migration_ships_names_examples_icons_and_order_for_the_built_in_industries(): void
    {
        $this->assertSame(['Fashion and lifestyle', 'Clothing, shoes, accessories, beauty and gifts', 'heroicon-o-shopping-bag', 1], [
            $this->fashion->industry_name, $this->fashion->industry_examples, $this->fashion->industry_icon, $this->fashion->sort_order,
        ]);
        $this->assertSame(['Food and grocery', 'Supermarkets, fresh food, drinks and everyday essentials', 'heroicon-o-shopping-cart', 2], [
            $this->grocery->industry_name, $this->grocery->industry_examples, $this->grocery->industry_icon, $this->grocery->sort_order,
        ]);

        // Every starter template has its "Best for" line.
        $this->assertSame(0, Preset::whereNull('best_for')->count());
        $this->assertSame('stores with many categories and brands', $this->template($this->fashion)->best_for);
    }

    public function test_industries_are_listed_in_staff_order_with_their_name_examples_and_icon(): void
    {
        $this->grocery->update(['sort_order' => 1, 'industry_examples' => 'Fruit, vegetables, bakery']);
        $this->fashion->update(['sort_order' => 5, 'industry_icon' => 'heroicon-o-sparkles']);

        $html = $this->onboardingPage();

        $this->assertSame(
            [$this->grocery->id, $this->fashion->id],
            array_map('intval', preg_match_all('/name="industry" value="(\d+)"/', $html, $m) ? $m[1] : []),
        );
        $this->assertMatchesRegularExpression('/Food and grocery.*Fruit, vegetables, bakery.*Fashion and lifestyle.*Clothing, shoes, accessories/s', $html);
        // Each industry card has its icon (an inline SVG) and a template count.
        $this->assertSame(2, substr_count($html, 'yc-picker-industry-icon'));
        $this->assertStringContainsString('2 templates', $html);

        // The catalog the Branding picker uses has the same order.
        $this->assertSame([$this->grocery->id, $this->fashion->id], app(TemplateCatalog::class)->industries()->pluck('theme.id')->all());
    }

    public function test_an_industry_image_is_shown_instead_of_its_icon(): void
    {
        $this->fashion->update(['industry_image' => 'industries/fashion.png']);

        $html = $this->onboardingPage();

        $this->assertStringContainsString('industries/fashion.png', $html);
        $this->assertSame(1, substr_count($html, 'yc-picker-industry-icon'));
    }

    public function test_an_industry_without_its_own_name_shows_the_theme_name_and_a_default_icon(): void
    {
        $this->fashion->update(['industry_name' => null, 'industry_examples' => null, 'industry_icon' => 'not-an-icon']);

        $this->assertSame('Fashion', $this->fashion->industryLabel());
        $this->assertNull($this->fashion->industryHint());
        $this->assertSame(Theme::DEFAULT_INDUSTRY_ICON, $this->fashion->industryIcon());
    }

    public function test_an_industry_with_no_template_is_hidden_on_both_pickers(): void
    {
        Preset::where('theme_id', $this->grocery->id)->update(['is_active' => false]);

        $html = $this->onboardingPage();
        $this->assertStringNotContainsString('name="industry" value="'.$this->grocery->id.'"', $html);
        $this->assertStringNotContainsString('Food and grocery', $html);

        $this->actingAs($this->makeClient($this->tenant));
        Livewire::test(Branding::class)
            ->mountAction($this->openPicker())
            ->assertMountedActionModalSee('Fashion and lifestyle')
            ->assertMountedActionModalDontSee('Food and grocery');

        // A hidden industry's template can't be used either.
        Livewire::test(Branding::class)
            ->mountAction($this->useTemplate($this->template($this->grocery)))
            ->assertMountedActionModalSee('Pick one of the templates shown');
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template($this->grocery)->id])
            ->assertSessionHasErrors('template');
    }

    // ---- Templates as phone previews ----

    public function test_templates_show_side_by_side_as_phone_previews_with_name_and_best_for(): void
    {
        $html = $this->onboardingPage();

        foreach (Preset::all() as $preset) {
            $this->assertMatchesRegularExpression('/data-template-card="'.$preset->id.'".*?yc-phone-sm.*?'.preg_quote($preset->name, '/').'.*?Best for '.preg_quote($preset->best_for, '/').'.*?data-template-preview-open="'.$preset->id.'"/s', $html);
        }

        // Radio semantics: one group per step, each in a fieldset with a legend; the phones are decorative.
        $this->assertSame(1, substr_count($html, 'What kind of store do you run?'));
        $this->assertStringContainsString('Pick a template for fashion and lifestyle', $html);
        $this->assertSame(4, substr_count($html, 'type="radio" name="template"'));
        $this->assertSame(4, preg_match_all('/class="yc-phone yc-phone-sm"\s+aria-hidden="true"/', $html));
        // One larger-phone dialog for the Preview buttons.
        $this->assertSame(1, substr_count($html, 'data-template-preview-dialog'));
    }

    public function test_only_three_templates_per_industry_are_offered(): void
    {
        foreach (range(1, 3) as $i) {
            Preset::create(['name' => 'Extra '.$i, 'theme_id' => $this->fashion->id, 'sections' => $this->template($this->fashion)->sections, 'is_active' => true]);
        }

        $offered = app(TemplateCatalog::class)->industries()->firstWhere('theme.id', $this->fashion->id)['templates'];

        $this->assertSame(['Classic', 'Showcase', 'Extra 1'], $offered->pluck('name')->all());
    }

    // ---- Without JavaScript ----

    public function test_without_javascript_every_template_is_visible_and_the_server_picks_the_default(): void
    {
        $html = $this->onboardingPage();

        // The server ticks one template and its industry.
        $this->assertSame([$this->template($this->fashion)->id], $this->checked($html, 'template'));
        $this->assertSame([$this->fashion->id], $this->checked($html, 'industry'));

        // Other industries' templates are hidden only by the hidden attribute, which a <noscript> style undoes.
        $this->assertMatchesRegularExpression('/data-industry-panel="'.$this->grocery->id.'"\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/<noscript><style>#template-picker \[data-industry-panel\]\[hidden\] \{ display: block; \}<\/style><\/noscript>/', $html);

        // Preview needs JavaScript: a plain button (never submits) that the stylesheet shows only with the script.
        $this->assertSame(4, substr_count($html, '<button type="button" class="yc-picker-preview-button"'));
        $css = file_get_contents(public_path('css/phone-frame.css'));
        $this->assertMatchesRegularExpression('/\.yc-picker-preview-button \{\s*display: none;/', $css);
        $this->assertStringContainsString('.yc-js .yc-picker-preview-button', $css);

        // Submitting the form as it is saves the default.
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['industry' => $this->fashion->id, 'template' => $this->checked($html, 'template')[0]])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->template($this->fashion)->id, app(StarterHome::class)->chosenPresetId($this->tenant));
    }

    public function test_the_picker_script_switches_industries_and_opens_a_scrollable_preview(): void
    {
        $js = file_get_contents(public_path('js/template-picker.js'));

        $this->assertStringContainsString("classList.add('yc-js')", $js);
        $this->assertStringContainsString('[data-industry-choice]', $js);
        $this->assertStringContainsString('showModal', $js);
        $this->assertStringContainsString('yc-phone-inert', $js);
        // The larger phone's screen is a named, scrollable region.
        $this->assertStringContainsString("setAttribute('role', 'region')", $js);

        // Loaded on the sign-up step and in the portal.
        $this->assertStringContainsString('js/template-picker.js', $this->onboardingPage());
        $this->actingAs($this->makeClient($this->tenant));
        $this->get('/admin/branding')->assertOk()->assertSee('js/template-picker.js', false);
    }

    // ---- The choice is saved ----

    public function test_the_choice_is_saved_on_the_onboarding_step(): void
    {
        $chosen = $this->template($this->grocery, 2);

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['industry' => $this->grocery->id, 'template' => $chosen->id])
            ->assertSessionHasNoErrors();

        $tenant = $this->tenant->fresh();
        $this->assertSame($this->grocery->id, $tenant->theme_id);
        $this->assertSame($chosen->id, app(StarterHome::class)->chosenPresetId($tenant));
        $this->assertNotEmpty(HomeTab::where('tenant_id', $tenant->id)->default()->first()?->sections);

        // Coming back, the picker opens on it.
        $html = $this->onboardingPage();
        $this->assertSame([$chosen->id], $this->checked($html, 'template'));
        $this->assertSame([$this->grocery->id], $this->checked($html, 'industry'));
    }

    public function test_branding_opens_the_same_picker_on_the_template_in_use(): void
    {
        $chosen = $this->template($this->fashion, 2);
        app(StarterHome::class)->apply($this->tenant, $chosen);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->mountAction($this->openPicker())
            ->assertMountedActionModalSee(['What kind of store do you run?', 'Pick a template for fashion and lifestyle', 'Best for '.$chosen->best_for, 'In use', 'Use this template'])
            ->assertMountedActionModalSeeHtml([
                'name="template" value="'.$chosen->id.'" class="yc-picker-input"',
                'data-template-preview-dialog',
                'yc-phone-sm',
                // The client's picks live in the browser: a Livewire round trip (confirm, then Cancel) leaves them alone.
                'wire:ignore',
            ]);
    }

    public function test_the_choice_is_saved_on_branding_through_the_same_rule(): void
    {
        $chosen = $this->template($this->grocery, 2);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->mountAction($this->useTemplate($chosen))
            ->assertMountedActionModalSee(['Use the '.$chosen->name.' template?', 'Your industry changes to', 'Food and grocery', 'Your Home screen starts again from the '.$chosen->name.' template'])
            ->callMountedAction()
            ->assertNotified('Template changed to '.$chosen->name)
            ->assertSet('mountedActions', []);

        $tenant = $this->tenant->fresh();
        $this->assertSame($this->grocery->id, $tenant->theme_id);
        $this->assertSame($chosen->id, app(StarterHome::class)->chosenPresetId($tenant));
        $this->assertSame(app(StarterHome::class)->sectionsFor($tenant, $chosen), HomeTab::where('tenant_id', $tenant->id)->default()->first()->sections);
    }

    // ---- Changing later: the confirm ----

    public function test_changing_later_asks_first_and_nothing_changes_until_confirmed(): void
    {
        app(StarterHome::class)->apply($this->tenant, $this->template($this->fashion));
        $before = HomeTab::where('tenant_id', $this->tenant->id)->default()->first()->sections;
        $this->actingAs($this->makeClient($this->tenant));

        // Same industry, untouched Home: it starts again from the new template.
        $component = Livewire::test(Branding::class)
            ->mountAction($this->useTemplate($this->template($this->fashion, 2)))
            ->assertMountedActionModalSee(['Use the Showcase template?', 'Your Home screen starts again from the Showcase template'])
            ->assertMountedActionModalDontSee(['Your industry changes to', 'The new industry hides']);

        $this->assertSame($before, HomeTab::where('tenant_id', $this->tenant->id)->default()->first()->sections);
        $this->assertSame($this->template($this->fashion)->id, app(StarterHome::class)->chosenPresetId($this->tenant));

        $component->callMountedAction()->assertNotified('Template changed to Showcase');
        $this->assertNotSame($before, HomeTab::where('tenant_id', $this->tenant->id)->default()->first()->sections);
    }

    public function test_changing_later_keeps_an_edited_home_and_lists_the_sections_the_new_industry_would_hide(): void
    {
        app(StarterHome::class)->apply($this->tenant, $this->template($this->fashion));
        $tab = HomeTab::where('tenant_id', $this->tenant->id)->default()->first();
        // The client edits Home: three banner pairs (Grocery shows two per tab).
        $edited = [
            ['id' => 'pair-1', 'type' => 'banner_pair', 'version' => 1, 'visible' => true, 'props' => []],
            ['id' => 'pair-2', 'type' => 'banner_pair', 'version' => 1, 'visible' => true, 'props' => []],
            ['id' => 'pair-3', 'type' => 'banner_pair', 'version' => 1, 'visible' => true, 'props' => ['title' => ['en' => 'Summer']]],
        ];
        $tab->forceFill(['sections' => $edited])->save();
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(Branding::class)
            ->mountAction($this->useTemplate($this->template($this->grocery)))
            ->assertMountedActionModalSee([
                'Use the Fresh market template?',
                'changed your Home screen since you picked a template, so it stays as it is.',
                'The new industry hides 1 section',
                'Banner pair: Summer',
                'Nothing is deleted',
            ])
            ->callMountedAction()
            ->assertNotified('Template changed to Fresh market');

        $this->assertSame($edited, $tab->fresh()->sections);
        $this->assertSame($this->grocery->id, $this->tenant->fresh()->theme_id);
    }

    public function test_an_editor_cannot_change_the_template(): void
    {
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);
        $this->actingAs($editor);

        $this->get('/admin/branding')->assertForbidden();
    }

    // ---- Staff: Industries and the 3-template limit ----

    public function test_staff_list_industries_in_order_and_clients_cannot(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(ThemeResource::getUrl('index'))
            ->assertOk()
            ->assertSeeInOrder(['Fashion and lifestyle', 'Clothing, shoes, accessories', 'Food and grocery'])
            ->assertSee('2 of 3');

        Livewire::test(ListThemes::class)
            ->assertCanSeeTableRecords([$this->fashion, $this->grocery], inOrder: true)
            ->assertActionDoesNotExist('create');
    }

    public function test_clients_cannot_open_industries(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get(ThemeResource::getUrl('index'))->assertForbidden();
        $this->get(ThemeResource::getUrl('edit', ['record' => $this->fashion]))->assertForbidden();
    }

    public function test_staff_set_an_industrys_name_examples_icon_and_order(): void
    {
        $this->actingAs($this->makeStaff());
        $this->get(ThemeResource::getUrl('edit', ['record' => $this->grocery]))->assertOk()->assertSee('How clients see this industry');

        Livewire::test(EditTheme::class, ['record' => $this->grocery->getRouteKey()])
            ->fillForm([
                'industry_name' => 'Supermarket',
                'industry_examples' => 'Fruit, vegetables, bakery',
                'industry_icon' => 'heroicon-o-cake',
                'sort_order' => 0,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $grocery = $this->grocery->fresh();
        $this->assertSame(['Supermarket', 'Fruit, vegetables, bakery', 'heroicon-o-cake', 0], [$grocery->industry_name, $grocery->industry_examples, $grocery->industry_icon, $grocery->sort_order]);
        $this->assertMatchesRegularExpression('/Supermarket.*Fruit, vegetables, bakery.*Fashion and lifestyle/s', $this->onboardingPage());

        Livewire::test(EditTheme::class, ['record' => $this->grocery->getRouteKey()])
            ->fillForm(['industry_name' => '', 'industry_icon' => 'heroicon-o-not-real'])
            ->call('save')
            ->assertHasFormErrors(['industry_name' => 'required', 'industry_icon']);
    }

    public function test_changing_how_an_industry_shows_does_not_clear_clients_cached_home(): void
    {
        $this->tenant->update(['theme_id' => $this->fashion->id]);
        $key = HomeTabCache::key($this->tenant->id, 'home');

        // Portal-only fields: the app's theme is unchanged, so the cached Home stays.
        $this->fashion->update(['industry_examples' => 'Clothing and shoes', 'sort_order' => 3]);
        $this->assertSame($key, HomeTabCache::key($this->tenant->id, 'home'));

        // Changes the app reads still clear it: tokens, allowed sections, version.
        foreach ([
            'tokens' => [...$this->fashion->tokens, 'section_gap' => 'lg'],
            'allowed_sections' => array_slice($this->fashion->allowed_sections, 0, 3),
            'version' => 2,
        ] as $attribute => $value) {
            $this->fashion->update([$attribute => $value]);
            $this->assertNotSame($key, $now = HomeTabCache::key($this->tenant->id, 'home'), "A {$attribute} change kept the cached Home.");
            $key = $now;
        }
    }

    public function test_shipping_starter_templates_never_goes_over_three_active_per_industry(): void
    {
        // Fashion already has 3 active templates; its starter "Showcase" is missing.
        $this->template($this->fashion, 2)->delete();
        foreach (['Own 1', 'Own 2'] as $name) {
            Preset::create(['name' => $name, 'theme_id' => $this->fashion->id, 'sections' => $this->template($this->fashion)->sections, 'is_active' => true]);
        }
        Log::spy();

        StarterTemplates::addMissing();

        $showcase = Preset::where('theme_id', $this->fashion->id)->where('name', 'Showcase')->sole();
        $this->assertFalse($showcase->is_active);
        $this->assertSame('brands that lead with new arrivals', $showcase->best_for);
        $this->assertSame(3, Preset::activeCountForTheme($this->fashion->id));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'switched off') && $context === ['theme' => 'fashion', 'template' => 'Showcase']);

        // With room, a missing starter is added active.
        $this->template($this->grocery, 2)->delete();
        StarterTemplates::addMissing();
        $this->assertTrue(Preset::where('theme_id', $this->grocery->id)->where('name', 'Weekly deals')->sole()->is_active);
    }

    public function test_staff_cannot_have_more_than_three_active_templates_in_an_industry(): void
    {
        $this->actingAs($this->makeStaff());
        Preset::create(['name' => 'Third', 'theme_id' => $this->fashion->id, 'sections' => $this->template($this->fashion)->sections, 'is_active' => true]);

        // A fourth active one is refused, with a clear message.
        Livewire::test(CreatePreset::class)
            ->fillForm(['name' => 'Fourth', 'theme_id' => $this->fashion->id, 'best_for' => 'small shops', 'is_active' => true])
            ->call('create')
            ->assertHasFormErrors(['is_active'])
            ->assertSee('Fashion and lifestyle already has 3 active templates, the most clients can choose from. Turn one of them off first, or save this one as inactive.');
        $this->assertFalse(Preset::where('name', 'Fourth')->exists());

        // Saved as inactive, it's fine; editing one of the three active ones is fine too.
        Livewire::test(CreatePreset::class)
            ->fillForm(['name' => 'Fourth', 'theme_id' => $this->fashion->id, 'best_for' => 'small shops', 'is_active' => false])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame('small shops', Preset::where('name', 'Fourth')->sole()->best_for);

        Livewire::test(EditPreset::class, ['record' => $this->template($this->fashion)->getRouteKey()])
            ->fillForm(['best_for' => 'big catalogues'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('big catalogues', $this->template($this->fashion)->best_for);

        // Turning the fourth on is refused; another industry has room.
        $fourth = Preset::where('name', 'Fourth')->sole();
        Livewire::test(EditPreset::class, ['record' => $fourth->getRouteKey()])
            ->fillForm(['is_active' => true])
            ->call('save')
            ->assertHasFormErrors(['is_active']);
        Livewire::test(EditPreset::class, ['record' => $fourth->getRouteKey()])
            ->fillForm(['is_active' => true, 'theme_id' => $this->grocery->id])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($fourth->fresh()->is_active);
    }

    public function test_the_client_branding_page_loads(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme']]]);
        $this->actingAs($this->makeClient($this->tenant));
        $this->get('/admin/branding')->assertOk()->assertSee('Change industry or template');

    }

    public function test_staff_pages_load(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(ThemeResource::getUrl('index'))->assertOk();
        $this->get(ThemeResource::getUrl('edit', ['record' => $this->fashion]))->assertOk();
        $this->get('/admin/presets/create')->assertOk()->assertSee('Best for');
    }
}
