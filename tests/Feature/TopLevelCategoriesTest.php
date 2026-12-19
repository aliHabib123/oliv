<?php

namespace Tests\Feature;

use App\Enums\HomeLayoutMode;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\Setup;
use App\Filament\Resources\Themes\Pages\EditTheme;
use App\Filament\Resources\Themes\ThemeResource;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Branding\BrandingPreview;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Collection;
use App\Services\Home\HomeLayoutChoice;
use App\Services\Onboarding\WizardPreview;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\ChoosesTemplate;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 8.7: the sign-up step and Store details are "Top-level categories", with the industry's examples under
 * the title, the client's collections to tick and order, then one question: one Home screen for everyone, or
 * one for each top-level category. The industry's default is preselected and recommended; the answer is saved
 * on the client (tenants.home_layout_mode) and served by /v1/home; the phone shows the tabs only for a Home
 * per top-level category; the Setup step is done once categories are picked and a layout is set.
 */
class TopLevelCategoriesTest extends TestCase
{
    use ChoosesTemplate;
    use MakesPortalUsers;
    use RefreshDatabase;

    private const COLLECTIONS = [
        ['id' => 'c1', 'title' => 'Women', 'handle' => 'women', 'image_url' => null],
        ['id' => 'c2', 'title' => 'Men', 'handle' => 'men', 'image_url' => null],
        ['id' => 'c3', 'title' => 'Sale', 'handle' => 'sale', 'image_url' => null],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
    }

    /** A client on the sign-up wizard, connected to Shopify (collections read through the admin API). */
    private function wizardClient(string $industry, ?HomeLayoutMode $mode = null): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
            'theme_id' => Theme::where('key', $industry)->value('id'),
            'home_layout_mode' => $mode,
        ]);
        $this->seedConfig($tenant, ['basic' => ['app_name' => 'Acme']]);

        $this->mock(ShopifyAdminService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getCollections')->andReturn(self::COLLECTIONS);
            $mock->shouldReceive('upsertFlutterMenu')->andReturn(['menu_id' => 'gid://shopify/Menu/1']);
        });

        return $tenant;
    }

    /** A client in the portal whose store is read through the fake commerce provider. */
    private function portalClient(string $industry, ?HomeLayoutMode $mode = null): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', $industry)->value('id'),
            'home_layout_mode' => $mode,
        ]);
        $store = FakeCommerceProvider::withSampleCatalog();
        $store->collections = [
            'c-women' => new Collection('c-women', 'Women', 'women'),
            'c-men' => new Collection('c-men', 'Men', 'men'),
        ];
        app(CommerceManager::class)->extend('fake', fn () => $store);
        $this->actingAs($this->makeClient($tenant));

        return $tenant;
    }

    private function wizardPage(Tenant $tenant): string
    {
        return $this->get(CategoriesController::signedShowUrl($tenant))->assertOk()->getContent();
    }

    private function checkedLayout(string $html): ?string
    {
        return preg_match('/name="home_layout_mode"\s+value="([a-z_]+)"\s+checked/', $html, $match) ? $match[1] : null;
    }

    /** The phone's tabs row: whether it shows, and the tab names in order. */
    private function phoneTabs(string $html): array
    {
        $this->assertSame(1, preg_match('/<div class="yc-brand-category-tabs" data-yc-home-tabs( hidden)?>(.*?)<\/div>/s', $html, $row), 'one tabs row on the phone');
        preg_match_all('/<span class="yc-brand-category-tab[^"]*"[^>]*>([^<]*)<\/span>/', $row[2], $tabs);

        return ['shown' => $row[1] === '', 'tabs' => $tabs[1]];
    }

    private function servedLayout(Tenant $tenant): string
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->json('home_layout');
    }

    // ---- Wording and examples ----

    public static function industries(): array
    {
        return [
            'fashion' => ['fashion', 'The first groups shoppers see and browse from, like Men, Women and Kids.'],
            'grocery' => ['grocery', 'The first groups shoppers see and browse from, like Fruit &amp; veg, Dairy and Bakery.'],
        ];
    }

    #[DataProvider('industries')]
    public function test_the_step_and_the_page_are_top_level_categories_with_the_industrys_examples(string $industry, string $description): void
    {
        $html = $this->wizardPage($this->wizardClient($industry));
        $this->assertStringContainsString('<h1 class="text-2xl font-bold text-gray-900">Top-level categories</h1>', $html);
        $this->assertStringContainsString('data-step-description>'.$description.'</p>', $html);

        $this->portalClient($industry);
        Livewire::test(StoreDetails::class)->assertSee('Top-level categories')->assertSee($description, false);
    }

    public function test_examples_come_from_the_industry_and_staff_can_change_them(): void
    {
        $this->assertSame(['Men', 'Women', 'Kids'], Theme::where('key', 'fashion')->value('top_category_examples'));
        $this->assertSame('Fruit & veg, Dairy and Bakery', Theme::where('key', 'grocery')->first()->topCategoryExamples());

        $grocery = Theme::where('key', 'grocery')->first();
        $this->actingAs($this->makeStaff());
        $this->get(ThemeResource::getUrl('edit', ['record' => $grocery]))->assertOk()->assertSee('Top-level category examples')->assertSee('Recommended Home screen');

        Livewire::test(EditTheme::class, ['record' => $grocery->getRouteKey()])
            ->fillForm(['top_category_examples' => ['Fresh', 'Pantry'], 'default_home_layout_mode' => 'per_category'])
            ->call('save')
            ->assertHasNoFormErrors();

        $grocery->refresh();
        $this->assertSame('The first groups shoppers see and browse from, like Fresh and Pantry.', HomeLayoutChoice::description($grocery));
        $this->assertSame(HomeLayoutMode::PerCategory, $grocery->default_home_layout_mode);

        $grocery->update(['top_category_examples' => []]);
        $this->assertSame('The first groups shoppers see and browse from.', HomeLayoutChoice::description($grocery->fresh()));
    }

    public function test_the_old_wording_is_gone(): void
    {
        $wizard = $this->wizardPage($this->wizardClient('fashion'));

        foreach (['main categor', 'Choose your categories', 'Choose your main'] as $old) {
            $this->assertStringNotContainsStringIgnoringCase($old, $wizard);
        }
        $this->assertStringContainsString('Top-level categories', $wizard, 'step indicator');

        $tenant = $this->portalClient('fashion');
        $page = Livewire::test(StoreDetails::class)->call('loadCategoryCollections');
        $page->assertDontSee('main categor')->assertDontSee('Give each category its own home screen tab')->assertDontSee('Show category tabs')
            ->assertSee('Save top-level categories');

        $this->holdOnSetup();
        $setup = $this->get(Setup::getUrl())->assertOk()->getContent();
        $this->assertStringContainsString('Top-level categories', $setup);
        $this->assertStringNotContainsStringIgnoringCase('main categor', $setup);

        $guide = $this->get('/admin/guides?guide=home-screen')->assertOk()->getContent();
        $this->assertStringContainsString('A Home screen for each top-level category', $guide);
        $this->assertStringNotContainsString('Save categories<', $guide);
    }

    // ---- The question ----

    public static function defaults(): array
    {
        return [
            'fashion' => ['fashion', 'per_category', 'Recommended for Fashion and lifestyle'],
            'grocery' => ['grocery', 'single', 'Recommended for Food and grocery'],
        ];
    }

    #[DataProvider('defaults')]
    public function test_the_industrys_default_is_preselected_and_recommended(string $industry, string $default, string $label): void
    {
        $html = $this->wizardPage($this->wizardClient($industry));

        $this->assertStringContainsString('One Home screen for everyone', $html);
        $this->assertStringContainsString('A Home screen for each top-level category', $html);
        $this->assertSame($default, $this->checkedLayout($html));
        $this->assertSame(1, preg_match_all('/data-yc-recommended>([^<]+)</', $html, $badges));
        $this->assertSame([$label], $badges[1]);
        $this->assertMatchesRegularExpression('/data-layout="'.$default.'">(?:(?!<\/label>).)*data-yc-recommended/s', $html, 'the badge is on the default card');

        // Store details offers the same component with the same default.
        $this->portalClient($industry);
        $page = Livewire::test(StoreDetails::class)->call('loadCategoryCollections')->assertSet('homeLayoutMode', $default);
        $this->assertSame($default, preg_match('/value="([a-z_]+)"\s+wire:model\.live="homeLayoutMode"\s+checked/', $page->html(), $m) ? $m[1] : null);
        $page->assertSee($label);
    }

    public function test_a_saved_choice_is_shown_instead_of_the_default(): void
    {
        $html = $this->wizardPage($this->wizardClient('fashion', HomeLayoutMode::Single));

        $this->assertSame('single', $this->checkedLayout($html));
        $this->assertStringContainsString('Recommended for Fashion and lifestyle', $html, 'the recommendation stays on the default card');
    }

    public function test_the_wizard_saves_the_choice_and_home_serves_it(): void
    {
        $tenant = $this->wizardClient('fashion');
        $this->assertSame('per_category', $this->servedLayout($tenant), 'industry default before choosing');

        $this->post(CategoriesController::signedSaveUrl($tenant), ['selected_ids' => ['c2', 'c1'], 'home_layout_mode' => 'single'])
            ->assertRedirectContains('/store-info');

        $this->assertSame(HomeLayoutMode::Single, $tenant->fresh()->home_layout_mode);
        $this->assertSame('single', $this->servedLayout($tenant));
    }

    public function test_the_wizard_refuses_an_unknown_answer_and_saves_nothing(): void
    {
        $tenant = $this->wizardClient('grocery');

        $this->from(CategoriesController::signedShowUrl($tenant))
            ->post(CategoriesController::signedSaveUrl($tenant), ['selected_ids' => ['c1'], 'home_layout_mode' => 'tabs'])
            ->assertSessionHasErrors('home_layout_mode');

        $this->assertNull($tenant->fresh()->home_layout_mode);
    }

    public function test_store_details_saves_the_choice_with_the_categories_and_home_serves_it_once_published(): void
    {
        $tenant = $this->portalClient('grocery');
        $this->assertSame('single', $this->servedLayout($tenant));

        Livewire::test(StoreDetails::class)
            ->call('loadCategoryCollections')
            ->set('categoryIds', ['c-women'])
            ->set('homeLayoutMode', 'per_category')
            ->call('saveCategories')
            ->assertNotified('Top-level categories saved');

        // Card 8.8: the switch goes through HomeLayoutSwitch and is a draft: shoppers keep one Home until
        // the client publishes the new layout in the Home screen editor (HomeLayoutSwitchTest).
        $this->assertSame(HomeLayoutMode::PerCategory, $tenant->fresh()->home_layout_mode);
        $this->assertSame(HomeLayoutMode::Single, $tenant->fresh()->published_home_layout_mode);
        $this->assertSame('single', $this->servedLayout($tenant));

        // Answering back what shoppers see leaves nothing to publish.
        Livewire::test(StoreDetails::class)
            ->call('loadCategoryCollections')
            ->set('categoryIds', ['c-women'])
            ->set('homeLayoutMode', 'single')
            ->call('saveCategories');

        $this->assertNull($tenant->fresh()->home_layout_mode);
        $this->assertNull($tenant->fresh()->published_home_layout_mode);
        $this->assertSame('single', $this->servedLayout($tenant));
    }

    public function test_store_details_keeps_the_choice_when_the_categories_are_refused(): void
    {
        $tenant = $this->portalClient('fashion');

        Livewire::test(StoreDetails::class)
            ->call('loadCategoryCollections')
            ->set('categoryIds', [])
            ->set('homeLayoutMode', 'single')
            ->call('saveCategories')
            ->assertNotified('Top-level categories not saved');

        $this->assertNull($tenant->fresh()->home_layout_mode);
    }

    public function test_the_wizard_stores_the_industry_default_as_null_so_the_client_follows_their_industry(): void
    {
        $tenant = $this->wizardClient('fashion', HomeLayoutMode::Single);

        $this->post(CategoriesController::signedSaveUrl($tenant), ['selected_ids' => ['c1'], 'home_layout_mode' => 'per_category'])
            ->assertRedirectContains('/store-info');

        $this->assertNull($tenant->fresh()->home_layout_mode, 'the default is not stored as a choice');
        $this->assertSame('per_category', $this->servedLayout($tenant));

        // Changing industry: the client follows the new industry's default.
        $tenant->update(['theme_id' => Theme::where('key', 'grocery')->value('id')]);
        $this->assertSame('single', $this->servedLayout($tenant->fresh()));
    }

    public function test_store_details_stores_the_industry_default_as_null_and_a_different_answer_as_itself(): void
    {
        $tenant = $this->portalClient('fashion', HomeLayoutMode::Single);

        Livewire::test(StoreDetails::class)
            ->call('loadCategoryCollections')
            ->set('categoryIds', ['c-women'])
            ->set('homeLayoutMode', 'per_category')
            ->call('saveCategories')
            ->assertNotified('Top-level categories saved');
        $this->assertNull($tenant->fresh()->home_layout_mode);

        auth()->user()->unsetRelation('tenant');
        Livewire::test(StoreDetails::class)
            ->call('loadCategoryCollections')
            ->assertSet('homeLayoutMode', 'per_category')
            ->set('homeLayoutMode', 'single')
            ->call('saveCategories');
        $this->assertSame(HomeLayoutMode::Single, $tenant->fresh()->home_layout_mode);
    }

    public function test_the_tabs_answer_names_the_industrys_examples(): void
    {
        $text = fn (string $industry): string => collect(HomeLayoutChoice::options(Theme::where('key', $industry)->first()))->firstWhere('value', 'per_category')['text'];

        $this->assertSame('Shoppers switch between them with tabs at the top, like Men, Women and Kids.', $text('fashion'));
        $this->assertSame('Shoppers switch between them with tabs at the top, like Fruit & veg, Dairy and Bakery.', $text('grocery'));
        $this->assertSame('Shoppers switch between them with tabs at the top. Suits stores with clearly separate ranges.', HomeLayoutChoice::perCategoryText(new Theme));

        $html = $this->wizardPage($this->wizardClient('grocery'));
        $this->assertStringContainsString('like Fruit &amp; veg, Dairy and Bakery.', $html);
        $this->assertStringNotContainsString('Common in fashion', $html);
    }

    // ---- The phone ----

    public function test_the_wizard_phone_draws_the_ticked_categories_as_tabs_only_for_a_home_per_category(): void
    {
        $tenant = $this->wizardClient('fashion');
        $this->seedConfig($tenant, ['categories' => ['collection_ids' => ['c2', 'c1']]]);

        $html = $this->wizardPage($tenant);
        $this->assertSame(['shown' => true, 'tabs' => ['Men', 'Women']], $this->phoneTabs($html));
        $this->assertStringContainsString('yc-brand-greeting', $html, 'the app\'s Home header, as on the Branding phone');

        $tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $this->assertSame(['shown' => false, 'tabs' => ['Men', 'Women']], $this->phoneTabs($this->wizardPage($tenant)), 'drawn hidden, so the answer can show them');

        // The page script follows the ticks and the answer.
        $script = file_get_contents(public_path('js/onboarding-preview.js'));
        $this->assertStringContainsString('[data-yc-home-tabs]', $script);
        $this->assertStringContainsString('input[name="home_layout_mode"]', $script);
    }

    public function test_the_category_tiles_use_the_apps_words_in_the_clients_language(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id'), 'languages' => [['code' => 'ar', 'name' => 'العربية']], 'default_language' => 'ar']);
        $preview = app(WizardPreview::class)->topCategories($tenant, [['id' => 'a', 'title' => 'Women', 'image_url' => null]], HomeLayoutMode::PerCategory);
        $html = view('onboarding.preview.categories', ['preview' => $preview])->render();

        $this->assertStringContainsString('تسوق حسب الفئة', $html);
        $this->assertStringContainsString('<span class="yc-app-label yc-app-shop">تسوق</span>', $html);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringNotContainsString('lang="en"', $html);
    }

    public function test_the_store_details_phone_follows_the_answer_before_saving(): void
    {
        $this->portalClient('grocery');

        $page = Livewire::test(StoreDetails::class)->call('loadCategoryCollections')->set('categoryIds', ['c-men', 'c-women']);
        $this->assertSame(['c-men', 'c-women'], array_column($page->get('categoryCollections'), 'id'), 'the store lists Men first');
        $this->assertSame(['shown' => false, 'tabs' => ['Men', 'Women']], $this->phoneTabs($page->html()));
        $this->assertStringContainsString('yc-brand-grocery-bar', $page->html(), 'Grocery\'s own Home header');

        $page->set('homeLayoutMode', 'per_category');
        $this->assertSame(['shown' => true, 'tabs' => ['Men', 'Women']], $this->phoneTabs($page->html()));

        $page->call('moveCategory', 'c-women', 'up');
        $this->assertSame(['shown' => true, 'tabs' => ['Women', 'Men']], $this->phoneTabs($page->html()), 'in list order');

        $page->set('homeLayoutMode', 'single');
        $this->assertFalse($this->phoneTabs($page->html())['shown']);
    }

    public function test_both_phones_draw_the_same_home_header(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $categories = [['id' => 'a', 'title' => 'Women', 'image_url' => null], ['id' => 'b', 'title' => 'Men', 'image_url' => null]];

        $preview = app(WizardPreview::class)->topCategories($tenant, $categories, HomeLayoutMode::PerCategory);
        $header = BrandingPreview::homeHeader($tenant, $tenant->theme, 'en', [], [['id' => 'a', 'title' => 'Women'], ['id' => 'b', 'title' => 'Men']], HomeLayoutMode::PerCategory);

        foreach (['words', 'header', 'grocery', 'greeting', 'tabs', 'show_tabs', 'eta', 'parts'] as $key) {
            $this->assertSame($header[$key], $preview[$key], $key);
        }
    }

    public function test_the_branding_phone_follows_the_choice_too(): void
    {
        $tenant = $this->portalClient('fashion');

        $this->assertTrue($this->phoneTabs($this->get('/admin/branding')->getContent())['shown']);

        $tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        auth()->user()->unsetRelation('tenant');
        $this->assertFalse($this->phoneTabs($this->get('/admin/branding')->getContent())['shown']);
    }

    // ---- Setup ----

    public function test_the_setup_step_is_done_once_top_level_categories_are_picked(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'grocery')->value('id')]);
        $status = fn (): array => collect(app(SetupChecklist::class)->steps($tenant->fresh()))->firstWhere('key', 'categories');

        $this->assertSame(SetupStatus::ToDo, $status()['status']);
        $this->assertSame('Pick at least one top-level category.', $status()['missing']);
        $this->assertSame('Top-level categories', $status()['title']);

        // No answer yet: the industry's default is the layout, so picking categories finishes the step.
        $this->seedConfig($tenant, ['categories' => ['collection_ids' => ['c1']]]);
        $this->assertNull($tenant->fresh()->home_layout_mode);
        $this->assertSame(SetupStatus::Done, $status()['status']);

        $tenant->update(['home_layout_mode' => HomeLayoutMode::PerCategory]);
        $this->assertSame(SetupStatus::Done, $status()['status']);
    }
}
