<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Http\Controllers\Onboarding\TemplateController;
use App\Models\AppConfiguration;
use App\Models\HomeTab;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomePreview;
use App\Services\Home\SectionValidator;
use App\Services\Home\StarterHome;
use App\Services\Shopify\ShopifyAdminService;
use App\Support\Onboarding\OnboardingLink;
use Database\Seeders\StarterPresetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 6.13: the sign-up Template step. The client picks an industry (one per theme) and a
 * template; one is always chosen (the staff-set theme's first template is preselected), and
 * saving fills their Home screen so it is never empty. Replaces card 3.22's "no template step".
 */
class OnboardingTemplateStepTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->tenant = Tenant::create([
            'name' => 'Test Store',
            'status' => 'active',
            'shopify_shop_domain' => 'mystore.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
            'shopify_storefront_token' => 'sft_x',
        ]);
    }

    private function theme(string $key): Theme
    {
        return Theme::where('key', $key)->sole();
    }

    /** @return Preset the Nth template of a theme, in the order clients see them */
    private function template(string $themeKey, int $position = 1): Preset
    {
        return Preset::where('theme_id', $this->theme($themeKey)->id)->orderBy('id')->skip($position - 1)->firstOrFail();
    }

    /** The client's collections, as the store would list them (public id => title). */
    private function storeHasCollections(array $collections): void
    {
        $this->app->instance(StarterHome::class, new class(app(SectionValidator::class), $collections) extends StarterHome
        {
            public function __construct(SectionValidator $validator, private array $fake)
            {
                parent::__construct($validator);
            }

            protected function collections(Tenant $tenant, Preset $preset): array
            {
                return $this->fake;
            }
        });
    }

    private function defaultTab(): ?HomeTab
    {
        return HomeTab::where('tenant_id', $this->tenant->id)->default()->first();
    }

    public function test_every_theme_ships_at_least_two_ready_templates(): void
    {
        foreach (Theme::all() as $theme) {
            $this->assertGreaterThanOrEqual(2, Preset::availableForTheme($theme->id)->count(), $theme->key);
        }
    }

    public function test_the_starter_seeder_only_adds_what_is_missing(): void
    {
        $before = Preset::count();
        $edited = $this->template('fashion');
        $edited->update(['description' => 'Edited by staff']);

        $this->seed(StarterPresetSeeder::class);

        $this->assertSame($before, Preset::count());
        $this->assertSame('Edited by staff', $edited->fresh()->description);

        Preset::where('theme_id', $edited->theme_id)->where('name', $edited->name)->delete();
        $this->seed(StarterPresetSeeder::class);

        $this->assertSame($before, Preset::count());
    }

    public function test_the_template_step_is_second_and_every_step_shows_six_steps(): void
    {
        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn([]));

        foreach ([
            ShopifyOnboardingController::signedShowUrl($this->tenant),
            TemplateController::signedShowUrl($this->tenant),
            BrandingController::signedShowUrl($this->tenant),
            CategoriesController::signedShowUrl($this->tenant),
            StoreInfoController::signedShowUrl($this->tenant),
        ] as $page) {
            $this->get($page)->assertOk()
                ->assertSeeInOrder(['Connect store', 'Template', 'Branding', 'Categories', 'Store info', 'Finish']);
        }
    }

    public function test_steps_lead_to_each_other_in_order(): void
    {
        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Continue to template')
            ->assertSee('/onboarding/'.$this->tenant->id.'/template', false);

        $this->get(TemplateController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('/onboarding/'.$this->tenant->id.'/shopify', false);

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('fashion')->id])
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/branding');

        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);

        $this->get(BrandingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('/onboarding/'.$this->tenant->id.'/template', false);
    }

    public function test_the_page_offers_industries_by_plain_name_and_a_described_template_each(): void
    {
        $page = $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk();

        $page->assertSee('Choose your template')
            ->assertSee('data-step-description', false)
            ->assertSee('Fashion and lifestyle')
            ->assertSee('Food and grocery')
            ->assertSee('Classic')
            ->assertSee('Fresh market')
            ->assertSee($this->template('fashion')->description)
            ->assertSee('data-template-preview', false)
            ->assertDontSee('Template 1')
            ->assertDontSee('Continue to theme');

        // A phone preview per template, drawn with the shared frame.
        $this->assertSame(4, substr_count($page->getContent(), 'name="template"'));
        $this->assertSame(4, preg_match_all('/<div[^>]*class="[^"]*yc-phone[^"]*"[^>]*data-template-preview|<div[^>]*data-template-preview[^>]*class="[^"]*yc-phone/', $page->getContent()));
    }

    public function test_previews_leave_out_sections_the_store_cannot_fill_yet_instead_of_labelling_them(): void
    {
        $this->storeHasCollections([]);

        $page = $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk();

        // The category list has nothing to show before the client picks categories: no grey "not shown" note.
        $page->assertDontSee('yc-app-section-muted', false)
            ->assertDontSee('data-section-type="shop_by_category"', false)
            ->assertSee('data-section-type="announcement_bar"', false)
            ->assertSee('data-section-type="product_rail"', false);
    }

    public function test_a_template_is_always_preselected_the_default_themes_first(): void
    {
        $page = $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk()->getContent();

        $this->assertSame([$this->template('fashion')->id], $this->checkedTemplates($page));
        $this->assertSame([$this->theme('fashion')->id], $this->checkedIndustries($page));
    }

    public function test_the_template_staff_set_on_the_client_form_is_preselected(): void
    {
        $this->tenant->update(['theme_id' => $this->theme('grocery')->id]);

        $page = $this->get(TemplateController::signedShowUrl($this->tenant))->assertOk()->getContent();

        $this->assertSame([$this->template('grocery')->id], $this->checkedTemplates($page));
        $this->assertSame([$this->theme('grocery')->id], $this->checkedIndustries($page));
    }

    public function test_the_saved_choice_is_preselected_when_the_client_comes_back(): void
    {
        $second = $this->template('grocery', 2);
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $second->id])->assertSessionHasNoErrors();

        $page = $this->get(TemplateController::signedShowUrl($this->tenant->fresh()))->assertOk()->getContent();

        $this->assertSame([$second->id], $this->checkedTemplates($page));
        $this->assertSame([$this->theme('grocery')->id], $this->checkedIndustries($page));
    }

    public function test_a_template_is_required_to_continue(): void
    {
        $theme = $this->tenant->theme_id;

        $this->post(TemplateController::signedSaveUrl($this->tenant), [])
            ->assertSessionHasErrors(['template' => 'Pick the template you want to start from.']);
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => 999999])
            ->assertSessionHasErrors('template');
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => 'abc'])
            ->assertSessionHasErrors('template');

        $inactive = $this->template('grocery');
        $inactive->update(['is_active' => false]);
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $inactive->id])
            ->assertSessionHasErrors('template');

        $this->assertSame($theme, $this->tenant->fresh()->theme_id);
        $this->assertNull($this->defaultTab());
        $this->assertNull(AppConfiguration::where('tenant_id', $this->tenant->id)->first());
    }

    public function test_an_unconnected_client_goes_back_to_the_store_step(): void
    {
        $this->tenant->update(['shopify_admin_token' => null]);

        $this->get(TemplateController::signedShowUrl($this->tenant))
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify');
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('fashion')->id])
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify');
    }

    public function test_saving_sets_the_theme_and_the_chosen_template_and_fills_home(): void
    {
        $chosen = $this->template('grocery', 2);

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $chosen->id])->assertSessionHasNoErrors();

        $this->assertSame('grocery', $this->tenant->fresh()->theme->key);
        $this->assertSame($chosen->id, AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['onboarding']['template']['preset_id']);

        $tab = $this->defaultTab();
        $this->assertNotNull($tab);
        $this->assertSame('active', $tab->status);
        $this->assertNotNull($tab->published_at);
        $this->assertNull($tab->draft_sections);
        $this->assertSame(HomeTab::SOURCE_V2, $tab->sections_source);
        $this->assertNotEmpty($tab->sections);
    }

    public static function everyTemplate(): array
    {
        $cases = [];

        foreach (StarterPresetSeeder::templates() as $themeKey => $templates) {
            foreach ($templates as $index => $template) {
                $cases["$themeKey / {$template['name']}"] = [$themeKey, $index + 1];
            }
        }

        return $cases;
    }

    #[DataProvider('everyTemplate')]
    public function test_every_industry_and_template_gives_a_filled_ready_home_with_or_without_collections(string $themeKey, int $position): void
    {
        $preset = $this->template($themeKey, $position);

        foreach ([[], ['gid-1' => 'Summer', 'gid-2' => 'Winter', 'gid-3' => 'Sale']] as $collections) {
            $this->storeHasCollections($collections);
            $tenant = Tenant::create(['name' => 'Fresh '.count($collections), 'status' => 'active', 'shopify_shop_domain' => 'f'.count($collections).'.myshopify.com', 'shopify_admin_token' => 'x']);

            $this->assertTrue(app(StarterHome::class)->apply($tenant, $preset));

            $tab = HomeTab::where('tenant_id', $tenant->id)->default()->sole();
            $sections = $tab->sections;

            $this->assertNotEmpty($sections);
            $this->assertSame([], app(SectionValidator::class)->validate($sections, $preset->theme, $tenant->fresh()), 'valid for the theme and the client');
            $this->assertSame('active', $tab->status);
            $this->assertNotNull($tab->published_at);
            // Never only a thin strip: a text bar plus at least two content sections.
            $this->assertGreaterThanOrEqual(3, count($sections));
            $this->assertContains('announcement_bar', array_column($sections, 'type'));

            // The collections the store has become product rows named after them.
            $rows = array_filter($sections, fn (array $section): bool => ($section['props']['source']['type'] ?? null) === 'collection');
            $this->assertCount(min(count($collections), $this->collectionRows($preset)), $rows);

            foreach ($rows as $row) {
                $this->assertContains($row['props']['title'][$tenant->defaultLanguage()], $collections);
            }

            // It draws in the preview too, with every section on screen.
            $screen = app(HomePreview::class)->build($tenant->fresh(), $sections);
            $this->assertCount(count($sections), $screen['sections']);
        }
    }

    private function collectionRows(Preset $preset): int
    {
        return count(array_filter($preset->sections, fn (array $section): bool => isset($section['collection'])));
    }

    public function test_texts_come_in_the_clients_languages_with_their_default_always_present(): void
    {
        $this->tenant->update(['languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'Arabic']], 'default_language' => 'ar']);
        $preset = $this->template('fashion');

        $sections = app(StarterHome::class)->sectionsFor($this->tenant->fresh(), $preset);
        $text = $sections[0]['props']['messages'][0]['text'];

        $this->assertSame(['ar', 'en'], array_keys($text));
        $this->assertSame('Free delivery on your first order', $text['en']);
        $this->assertNotSame($text['en'], $text['ar']);
        $this->assertSame([], app(SectionValidator::class)->validate($sections, $preset->theme, $this->tenant->fresh()));
    }

    public function test_choosing_again_replaces_the_starter_home_but_never_the_clients_own_edits(): void
    {
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('fashion')->id]);
        $first = $this->defaultTab()->sections;

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('grocery')->id]);
        $second = $this->defaultTab()->fresh()->sections;

        $this->assertNotSame($first, $second);
        $this->assertSame('grocery', $this->tenant->fresh()->theme->key);
        $this->assertSame(1, HomeTab::where('tenant_id', $this->tenant->id)->count());

        // The client edits their Home; a later choice keeps it but still saves the theme and the choice.
        $mine = $second;
        $mine[0]['props']['messages'][0]['text'] = ['en' => 'My own message'];
        $this->defaultTab()->update(['sections' => $mine]);

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('fashion', 2)->id]);

        $this->assertSame($mine, $this->defaultTab()->fresh()->sections);
        $this->assertSame('fashion', $this->tenant->fresh()->theme->key);
        $this->assertSame($this->template('fashion', 2)->id, AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['onboarding']['template']['preset_id']);
    }

    public function test_a_draft_the_client_is_working_on_is_never_replaced(): void
    {
        $tab = HomeTab::create(['tenant_id' => $this->tenant->id, 'is_default' => true, 'name' => 'Default tab', 'status' => 'inactive', 'sections' => [], 'draft_sections' => [['id' => 'a']], 'published_at' => null]);

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('fashion')->id]);

        $this->assertSame([['id' => 'a']], $tab->fresh()->draft_sections);
        $this->assertSame([], $tab->fresh()->sections);
    }

    public function test_finishing_onboarding_keeps_the_saved_template(): void
    {
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('fashion')->id]);
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn([]));

        $this->post(StoreInfoController::signedSaveUrl($this->tenant), [])->assertSessionHasNoErrors();

        $onboarding = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config['onboarding'];
        $this->assertNotNull($onboarding['completed_at']);
        $this->assertSame($this->template('fashion')->id, $onboarding['template']['preset_id']);
    }

    public function test_a_client_who_stopped_resumes_at_the_right_step(): void
    {
        $step = fn () => OnboardingLink::resume($this->tenant->fresh());
        $fashion = $this->template('fashion');

        $this->tenant->update(['shopify_admin_token' => null]);
        $this->assertStringContainsString('/shopify', $step());

        $this->tenant->update(['shopify_admin_token' => 'shpat_x']);
        $this->assertStringContainsString('/template', $step());

        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $fashion->id]);
        $this->assertStringContainsString('/branding', $step());

        $this->post(BrandingController::signedSaveUrl($this->tenant), ['app_name' => 'Acme']);
        $this->assertStringContainsString('/categories', $step());

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole();
        $config->update(['config' => [...$config->config, 'categories' => ['collection_ids' => ['c1']]]]);
        $this->assertStringContainsString('/store-info', $step());

        $config->refresh()->update(['config' => [...$config->config, 'onboarding' => [...$config->config['onboarding'], 'completed_at' => now()->toIso8601String()]]]);
        $this->assertNull($step());
    }

    public function test_a_theme_set_by_staff_alone_is_not_a_chosen_template(): void
    {
        $this->tenant->update(['theme_id' => $this->theme('grocery')->id]);

        $this->assertStringContainsString('/template', OnboardingLink::resume($this->tenant->fresh()));
    }

    public function test_branding_previews_the_chosen_industrys_theme(): void
    {
        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);
        $this->post(TemplateController::signedSaveUrl($this->tenant), ['template' => $this->template('grocery')->id]);

        $this->get(BrandingController::signedShowUrl($this->tenant->fresh()))
            ->assertOk()
            ->assertSee('Nunito Sans', false);
    }

    /** @return list<int> */
    private function checkedTemplates(string $html): array
    {
        preg_match_all('/name="template" value="(\d+)"[^>]*\bchecked\b/s', $html, $matches);

        return array_map('intval', $matches[1]);
    }

    /** @return list<int> */
    private function checkedIndustries(string $html): array
    {
        preg_match_all('/name="industry" value="(\d+)"[^>]*\bchecked\b/s', $html, $matches);

        return array_map('intval', $matches[1]);
    }
}
