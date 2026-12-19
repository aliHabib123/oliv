<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Models\Tenant;
use App\Services\Branding\BrandingPreview;
use App\Services\Onboarding\WizardPreview;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Mockery\MockInterface;
use Tests\Support\ChoosesTemplate;
use Tests\TestCase;

/** Card 6.11: every sign-up step has a short description and a phone preview that reads the form's own values. */
class WizardStepPreviewTest extends TestCase
{
    use ChoosesTemplate;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Test Store',
            'status' => 'active',
            'shopify_shop_domain' => 'mystore.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
        ]);
        $this->seedConfig($this->tenant);
    }

    private function collections(): array
    {
        return [
            ['id' => 'c1', 'title' => 'Shoes', 'handle' => 'shoes', 'image_url' => null],
            ['id' => 'c2', 'title' => 'Bags', 'handle' => 'bags', 'image_url' => 'https://cdn.example.com/bags.jpg'],
            ['id' => 'c3', 'title' => 'Hats', 'handle' => 'hats', 'image_url' => null],
        ];
    }

    public function test_connect_store_step_has_a_description(): void
    {
        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('data-step-description', false)
            ->assertSee('Your app shows the products, categories and prices from your Shopify store');
    }

    public function test_branding_step_has_a_description_and_a_preview_with_the_forms_values(): void
    {
        $this->seedConfig($this->tenant->id, ['basic' => [
            'app_name' => 'Acme Shop', 'primary_color' => '#112233', 'secondary_color' => '#aabbcc',
        ]]);

        $this->get(BrandingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('data-step-description', false)
            ->assertSee('your logo at the top of the sign-in screen and the account tab', false)
            ->assertSee('data-wizard-preview="branding"', false)
            ->assertSee('data-yc-brand-preview', false)
            ->assertSeeInOrder(['data-yc-brand="name"', 'Acme Shop'], false)
            ->assertSee('--yc-app-primary: #112233', false)
            ->assertSee('--yc-app-secondary: #AABBCC', false)
            ->assertSee('name="app_name"', false)
            ->assertSee('value="#112233"', false);
    }

    public function test_branding_preview_lists_the_variables_that_follow_each_colour(): void
    {
        // Card 8.6: the Branding phone (BrandingPreview) carries them for the sign-up page's script.
        $preview = app(BrandingPreview::class)->build($this->tenant, ['primary_color' => '#112233', 'secondary_color' => '#aabbcc']);

        $this->assertSame('--yc-app-on-primary', $preview['live']['primary']['--yc-app-primary']);
        $this->assertArrayHasKey('--yc-app-secondary', $preview['live']['secondary']);
        $this->assertStringContainsString('--yc-app-primary: #112233', $preview['screen']['style']);
    }

    public function test_categories_step_has_a_description_and_previews_the_selected_collections_in_order(): void
    {
        $this->seedConfig($this->tenant->id, [
            'categories' => ['collection_ids' => ['c3', 'c1']],
        ]);
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn($this->collections()));

        $html = $this->get(CategoriesController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('data-step-description', false)
            ->assertSee('The first groups shoppers see and browse from')
            ->assertSee('data-wizard-preview="categories"', false)
            ->getContent();

        preg_match('/data-wz="tiles"[^>]*>(.*?)<p class="yc-app-empty"/s', $html, $tiles);
        preg_match_all('/yc-app-tile yc-app-tile-category" data-id="([^"]+)"/', $tiles[1], $ids);
        $this->assertSame(['c3', 'c1'], $ids[1]);

        // Without the script the reorder arrows stay hidden; the checkbox order still saves.
        $this->assertSame(3, preg_match_all('/class="shrink-0 gap-1" data-wz-controls hidden/', $html));

        // The form lists the same collections in the same order, saved ones first and ticked.
        preg_match_all('/data-wz-item data-id="([^"]+)"/', $html, $rows);
        $this->assertSame(['c3', 'c1', 'c2'], $rows[1]);
        $this->assertSame(2, preg_match_all('/name="selected_ids\[\]"[^>]*checked/s', $html));
    }

    public function test_preview_categories_match_the_ticked_boxes_in_list_order(): void
    {
        $preview = app(WizardPreview::class);
        $ordered = $preview->orderCollections($this->collections(), ['c2', 'c3']);

        $this->assertSame(['c2', 'c3', 'c1'], array_column($ordered, 'id'));
        $this->assertSame(['Bags', 'Hats'], array_column($preview->categories($ordered, ['c2', 'c3']), 'title'));
        $this->assertSame([], $preview->categories($ordered, []));
    }

    public function test_categories_preview_is_empty_with_a_hint_until_something_is_ticked(): void
    {
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn($this->collections()));

        $this->get(CategoriesController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Tick a collection to see it here.');
    }

    public function test_categories_step_explains_what_to_do_when_the_store_has_no_collections(): void
    {
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn([]));

        $this->get(CategoriesController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee("We didn't find any collections in your store yet.", false)
            ->assertSee('Top-level categories come from your store');
    }

    public function test_categories_step_uses_plain_words_and_no_internal_terms(): void
    {
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn($this->collections()));

        $html = $this->get(CategoriesController::signedShowUrl($this->tenant))->assertOk()->getContent();

        $this->assertStringNotContainsString('flutter-menu', $html);
        $this->assertStringNotContainsString('App Settings', $html);
        $this->assertStringNotContainsStringIgnoringCase('main categor', $html);
        $this->assertStringNotContainsString('Choose your categories', $html);
        $this->assertStringContainsString('Top-level categories', $html);
        $this->assertStringContainsString('in the order of this list', $html);
        $this->assertStringContainsString('Store details', $html);
    }

    public function test_categories_help_icon_is_an_accessible_button_with_a_popover(): void
    {
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn($this->collections()));

        $this->get(CategoriesController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('<button type="button" aria-label="About top-level categories" aria-expanded="false" aria-controls="categories-help"', false)
            ->assertSee('id="categories-help" role="note" tabindex="-1" hidden', false)
            ->assertSee('Escape');
    }

    public function test_info_tip_component_renders_label_id_and_text(): void
    {
        $html = Blade::render('<x-info-tip id="t1" label="About x">Hello help</x-info-tip>');

        $this->assertStringContainsString('aria-label="About x"', $html);
        $this->assertStringContainsString('aria-controls="t1"', $html);
        $this->assertStringContainsString('id="t1"', $html);
        $this->assertStringContainsString('Hello help', $html);
    }

    public function test_store_info_step_has_a_description_and_a_preview_of_the_filled_fields(): void
    {
        $this->seedConfig($this->tenant->id, [
            'contact' => ['email' => 'hi@example.com'],
            'social_media' => ['instagram' => 'https://instagram.com/acme'],
            'static_pages' => ['privacy_policy' => 'https://example.com/privacy', 'return_policy' => 'https://example.com/returns'],
        ]);

        $html = $this->get(StoreInfoController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('data-step-description', false)
            ->assertSee("show on the app's More tab", false)
            ->assertSee('data-wizard-preview="store-info"', false)
            ->assertSee('hi@example.com')
            ->getContent();

        $this->assertMatchesRegularExpression('/data-wz-row="shipping_policy"\s+hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-wz-row="return_policy"\s+hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-wz-row="privacy_policy"\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/data-wz-row="about"\s+hidden/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-wz-social="instagram"\s+hidden/', $html);
        $this->assertMatchesRegularExpression('/data-wz-social="tiktok"\s+hidden/', $html);
    }

    public function test_store_info_preview_data_matches_the_fields(): void
    {
        $info = app(WizardPreview::class)->storeInfo(
            ['email' => 'a@b.co', 'phone' => '', 'address' => '1 Road'],
            ['facebook' => 'https://facebook.com/a', 'tiktok' => ''],
            ['about_us' => 'https://a.co/about', 'shipping_policy' => 'https://a.co/ship'],
        );

        $this->assertSame(['email' => 'a@b.co', 'address' => '1 Road'], $info['contact']);
        $this->assertSame(['shipping_policy'], $info['help']);
        $this->assertTrue($info['about']);
        $this->assertSame(['facebook'], $info['social']);
        $this->assertFalse($info['privacy']);
    }
}
