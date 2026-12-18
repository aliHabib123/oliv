<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\TemplateController;
use App\Models\AppConfiguration;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\StarterTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 8.1: the sign-up Template step is never empty. The starter templates ship with
 * `migrate` (no seeders run in production), and with no template at all the step says templates
 * are being prepared, alerts staff once and can't be submitted.
 */
class OnboardingTemplatesShippedTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_27_100000_add_starter_templates_to_presets.php';

    private Tenant $tenant;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.test', 'password' => 'secret']);
        $this->staff->assignRole('super_admin');

        $this->tenant = Tenant::create([
            'name' => 'Test Store',
            'status' => 'active',
            'shopify_shop_domain' => 'mystore.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
            'shopify_storefront_token' => 'sft_x',
        ]);
    }

    public function test_migrate_alone_offers_every_industry_with_its_starter_templates(): void
    {
        $page = $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk();

        foreach (StarterTemplates::templates() as $themeKey => $templates) {
            $theme = Theme::where('key', $themeKey)->sole();

            $this->assertSame(array_column($templates, 'name'), Preset::availableForTheme($theme->id)->orderBy('id')->pluck('name')->all(), $themeKey);
            $page->assertSee('name="industry" value="'.$theme->id.'"', false)
                ->assertSee($theme->industryLabel());

            foreach ($templates as $template) {
                $page->assertSee($template['name']);
            }
        }

        $this->assertSame(Theme::count(), substr_count($page->getContent(), 'name="industry"'));
        $page->assertSee('What kind of store do you run?')
            ->assertDontSee('data-templates-preparing', false)
            ->assertDontSee("We're preparing your templates", false);
        $this->assertMatchesRegularExpression('/<button type="submit" data-template-submit\s+class=/', $page->getContent());
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    public function test_the_migration_adds_only_missing_templates_and_never_changes_edited_ones(): void
    {
        $fashion = Theme::where('key', 'fashion')->sole();
        $edited = Preset::where('theme_id', $fashion->id)->where('name', 'Classic')->sole();
        $edited->update(['description' => 'Edited by staff', 'sections' => [['type' => 'announcement_bar', 'props' => []]], 'is_active' => false]);
        $removed = Preset::where('theme_id', $fashion->id)->where('name', 'Showcase')->sole();
        $removed->delete();
        $own = Preset::create(['name' => 'Staff own', 'theme_id' => $fashion->id, 'sections' => [], 'is_active' => true]);
        $before = Preset::count();

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($before + 1, Preset::count());
        $this->assertSame('Edited by staff', $edited->fresh()->description);
        $this->assertSame([['type' => 'announcement_bar', 'props' => []]], $edited->fresh()->sections);
        $this->assertFalse($edited->fresh()->is_active);
        $this->assertSame(1, Preset::where('theme_id', $fashion->id)->where('name', 'Showcase')->count());
        $this->assertNotNull($own->fresh());

        (require base_path(self::MIGRATION))->up();

        $this->assertSame($before + 1, Preset::count());
    }

    public function test_with_no_template_the_step_says_templates_are_being_prepared_instead_of_an_empty_form(): void
    {
        Preset::query()->delete();

        $page = $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk();

        $page->assertSee("We're preparing your templates", false)
            ->assertSee('data-templates-preparing', false)
            ->assertSee('mailto:'.config('yottocode.support_email'), false)
            ->assertDontSee('What kind of store do you run?')
            ->assertDontSee('<form', false)
            ->assertDontSee('name="template"', false);
        $this->assertMatchesRegularExpression('/<button type="button" disabled\b/', $page->getContent());
    }

    public function test_with_no_template_staff_are_alerted_once_not_on_every_page_load(): void
    {
        Preset::query()->delete();
        $other = Tenant::create(['name' => 'Other Store', 'status' => 'active', 'shopify_shop_domain' => 'other.myshopify.com', 'shopify_admin_token' => 'shpat_y']);

        $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk();
        $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk();
        $this->get(TemplateController::signedShowUrl($other))->assertOk();

        $notification = $this->staff->notifications()->sole();
        $this->assertSame('Sign-up has no templates', $notification->data['title']);
        $this->assertStringContainsString('Test Store', $notification->data['body']);
    }

    public function test_submitting_with_no_template_picked_is_refused(): void
    {
        $theme = $this->tenant->theme_id;

        $this->post(TemplateController::signedSaveUrl($this->tenant), [])
            ->assertSessionHasErrors(['template' => 'Pick the template you want to start from.']);

        Preset::query()->delete();

        $this->post(TemplateController::signedSaveUrl($this->tenant), [])
            ->assertSessionHasErrors('template');
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => 1])
            ->assertSessionHasErrors('template');

        $this->assertSame($theme, $this->tenant->fresh()->theme_id);
        $this->assertNull(AppConfiguration::where('tenant_id', $this->tenant->id)->first());
    }
}
