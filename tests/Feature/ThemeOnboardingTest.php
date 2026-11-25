<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\ThemeController;
use App\Models\Tenant;
use App\Models\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Card 3.2, item 3: onboarding step 2, the client picks Fashion or Grocery. Sets
 * tenants.theme_id; signed links only, so a link only ever changes its own client.
 */
class ThemeOnboardingTest extends TestCase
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

    private function grocery(): Theme
    {
        return Theme::where('key', 'grocery')->sole();
    }

    public function test_show_requires_a_signed_url(): void
    {
        $this->get(route('onboarding.theme.show', $this->tenant))->assertForbidden();
    }

    public function test_show_lists_both_themes_with_colors_fonts_and_a_sample_home(): void
    {
        $response = $this->get(ThemeController::signedShowUrl($this->tenant))->assertOk();

        $response->assertSee(['What does your store sell?', 'Fashion', 'Grocery', 'Fonts', 'Shop by category'])
            ->assertSee('data-theme="fashion"', false)
            ->assertSee('data-theme="grocery"', false)
            ->assertSee('yc-phone-sample', false)
            ->assertSee('--yc-app-primary: '.$this->grocery()->tokens['colors']['primary'], false)
            ->assertSee('value="fashion" class="h-5 w-5" checked', false);

        foreach (['Connect store', 'Theme', 'Branding', 'Categories', 'Store info', 'Finish'] as $step) {
            $response->assertSee($step);
        }
    }

    public function test_show_redirects_to_the_shopify_step_when_not_connected(): void
    {
        $this->tenant->update(['shopify_admin_token' => null]);

        $this->get(ThemeController::signedShowUrl($this->tenant))->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify');
    }

    public function test_save_sets_the_theme_and_continues_to_branding(): void
    {
        $this->post(ThemeController::signedSaveUrl($this->tenant), ['theme' => 'grocery'])
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/branding')
            ->assertSessionHasNoErrors();

        $this->assertSame($this->grocery()->id, $this->tenant->fresh()->theme_id);

        // The step reopens on the saved choice.
        $this->get(ThemeController::signedShowUrl($this->tenant))
            ->assertSee('value="grocery" class="h-5 w-5" checked', false);
    }

    public function test_save_validates_the_theme(): void
    {
        $before = $this->tenant->theme_id;

        $this->from(ThemeController::signedShowUrl($this->tenant))
            ->post(ThemeController::signedSaveUrl($this->tenant), ['theme' => 'electronics'])
            ->assertSessionHasErrors('theme');

        $this->post(ThemeController::signedSaveUrl($this->tenant), [])->assertSessionHasErrors('theme');

        $this->assertSame($before, $this->tenant->fresh()->theme_id);
    }

    public function test_save_needs_the_signed_link_of_that_client(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'shopify_shop_domain' => 'other.myshopify.com', 'shopify_admin_token' => 'shpat_y']);
        $before = $other->theme_id;

        // Unsigned, and a signature from another client's link, are both refused.
        $this->post(route('onboarding.theme.save', $other), ['theme' => 'grocery'])->assertForbidden();

        $signedForMine = ThemeController::signedSaveUrl($this->tenant);
        $this->post(str_replace('/onboarding/'.$this->tenant->id.'/', '/onboarding/'.$other->id.'/', $signedForMine), ['theme' => 'grocery'])->assertForbidden();

        $this->assertSame($before, $other->fresh()->theme_id);
        $this->assertNotSame($this->grocery()->id, $this->tenant->fresh()->theme_id);
    }

    public function test_switching_theme_clears_the_home_cache(): void
    {
        Http::fake();

        $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key]);

        $this->post(ThemeController::signedSaveUrl($this->tenant), ['theme' => 'grocery']);

        $this->assertSame('grocery', $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->json('theme.key'));
    }

    public function test_shopify_step_and_branding_point_at_the_theme_step(): void
    {
        $this->get(URL::signedRoute('onboarding.shopify.show', ['tenant' => $this->tenant->id]))
            ->assertOk()
            ->assertSee('Continue to theme');

        $this->get(BrandingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('/onboarding/'.$this->tenant->id.'/theme', false);
    }
}
