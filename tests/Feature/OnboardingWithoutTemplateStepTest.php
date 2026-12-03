<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Card 3.22, item 1: sign-up has no template step. Shopify leads straight to Branding, the
 * step indicator has five steps, and a new client starts on the template staff set on the
 * Client form, else the default one.
 */
class OnboardingWithoutTemplateStepTest extends TestCase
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

    public function test_the_template_step_is_gone(): void
    {
        $this->assertFalse(Route::has('onboarding.theme.show'));
        $this->assertFalse(Route::has('onboarding.theme.save'));
        $this->get('/onboarding/'.$this->tenant->id.'/theme')->assertNotFound();
    }

    public function test_every_step_shows_five_steps_without_a_template_step(): void
    {
        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn([]));

        foreach ([
            ShopifyOnboardingController::signedShowUrl($this->tenant),
            BrandingController::signedShowUrl($this->tenant),
            CategoriesController::signedShowUrl($this->tenant),
            StoreInfoController::signedShowUrl($this->tenant),
        ] as $page) {
            $response = $this->get($page)->assertOk();

            $response->assertSeeInOrder(['Connect store', 'Branding', 'Categories', 'Store info', 'Finish'])
                ->assertDontSee(['Fashion', 'Grocery', 'Continue to theme', 'What does your store sell?'])
                ->assertDontSee('/onboarding/'.$this->tenant->id.'/theme', false);
        }
    }

    public function test_connected_shopify_step_continues_to_branding_and_branding_goes_back_to_shopify(): void
    {
        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Continue to branding')
            ->assertSee('/onboarding/'.$this->tenant->id.'/branding', false);

        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);

        $this->get(BrandingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('/onboarding/'.$this->tenant->id.'/shopify', false);
    }

    public function test_a_new_client_starts_on_the_default_template(): void
    {
        $this->assertSame(Theme::DEFAULT_KEY, $this->tenant->fresh()->theme->key);
    }

    public function test_a_template_staff_set_is_kept_through_sign_up(): void
    {
        $grocery = Theme::where('key', 'grocery')->sole();
        $client = Tenant::create(['name' => 'Preset', 'status' => 'active', 'theme_id' => $grocery->id]);

        $this->assertSame($grocery->id, $client->fresh()->theme_id);

        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);
        $client->update(['shopify_shop_domain' => 'preset.myshopify.com', 'shopify_admin_token' => 'shpat_p']);

        $this->post(BrandingController::signedSaveUrl($client), ['app_name' => 'Preset App'])
            ->assertSessionHasNoErrors();

        $this->assertSame($grocery->id, $client->fresh()->theme_id);
    }
}
