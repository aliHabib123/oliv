<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;
use Tests\Support\ChoosesTemplate;
use Tests\Support\StoresAppAssets;
use Tests\TestCase;

/**
 * Card 8.2: the wizard's Branding step takes the app icon and splash (checked and stored as on the
 * Branding page, card 6.1), so finishing it finishes the Setup list's Branding step.
 */
class WizardAppAssetsTest extends TestCase
{
    use ChoosesTemplate;
    use RefreshDatabase;
    use StoresAppAssets;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::fake(['*' => Http::response('', 503)]);
        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
        ]);
        $this->seedConfig($this->tenant);
    }

    private function png(int $width, int $height, string $mode = 'opaque'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('image.png', AppAssetsSettingsTest::png($width, $height, $mode));
    }

    private function save(array $extra = [])
    {
        return $this->post(BrandingController::signedSaveUrl($this->tenant), [
            'app_name' => 'Acme',
            'primary_color' => '#112233',
            'secondary_color' => '#445566',
            'logo' => UploadedFile::fake()->image('logo.png', 200, 200),
            ...$extra,
        ]);
    }

    private function brandingStatus(): SetupStatus
    {
        $steps = array_column(app(SetupChecklist::class)->steps($this->tenant->fresh()), null, 'key');

        return $steps['branding']['status'];
    }

    public function test_the_step_shows_the_icon_and_splash_with_their_requirements(): void
    {
        $this->get(BrandingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('name="app_icon"', false)
            ->assertSee('name="app_splash"', false)
            ->assertSee('Square PNG, at least 1024 × 1024 px, no transparency.')
            ->assertSee('Square PNG, at least 960 × 960 px.');
    }

    public function test_saving_with_icon_and_splash_finishes_branding(): void
    {
        $this->save(['app_icon' => $this->png(1024, 1024), 'app_splash' => $this->png(960, 960, 'alpha')])
            ->assertSessionHasNoErrors()
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/categories');

        $tenant = $this->tenant->fresh();
        $this->assertStringStartsWith($tenant->appAssetsFolder().'/', $tenant->app_icon);
        $this->assertStringStartsWith($tenant->appAssetsFolder().'/', $tenant->app_splash);
        Storage::disk('public')->assertExists([$tenant->app_icon, $tenant->app_splash]);
        $this->assertSame(SetupStatus::Done, $this->brandingStatus());
    }

    public function test_icon_and_splash_are_needed_until_good_ones_are_saved(): void
    {
        $this->save()->assertSessionHasErrors(['app_icon', 'app_splash']);
        $this->assertNull($this->tenant->fresh()->app_icon);

        // Already saved (for example on the Branding page): not asked again.
        $this->appAssets($this->tenant);
        $this->save()->assertSessionHasNoErrors();
        $this->assertSame(SetupStatus::Done, $this->brandingStatus());
    }

    public function test_images_failing_the_branding_page_checks_are_refused(): void
    {
        $this->save([
            'app_icon' => $this->png(1024, 1024, 'alpha'),
            'app_splash' => $this->png(1080, 1920),
        ])->assertSessionHasErrors([
            'app_icon' => 'The app icon can\'t have transparency. Save it as a PNG without an alpha channel: Apple rejects icons with one.',
        ])->assertSessionHasErrors('app_splash');

        $this->save([
            'app_icon' => UploadedFile::fake()->image('icon.jpg', 1024, 1024),
            'app_splash' => $this->png(500, 500),
        ])->assertSessionHasErrors(['app_icon', 'app_splash']);

        $this->assertNull($this->tenant->fresh()->app_icon);
        $this->assertNull($this->tenant->fresh()->app_splash);
    }

    public function test_replacing_the_icon_and_splash_deletes_the_old_files(): void
    {
        $this->appAssets($this->tenant);
        $old = $this->tenant->fresh()->only(['app_icon', 'app_splash']);

        $this->save(self::appAssetUploads())->assertSessionHasNoErrors();

        $tenant = $this->tenant->fresh();
        Storage::disk('public')->assertMissing(array_values($old));
        Storage::disk('public')->assertExists([$tenant->app_icon, $tenant->app_splash]);
    }

    public function test_a_replaced_file_another_field_still_uses_is_kept(): void
    {
        // The same square image serves as icon and splash.
        Storage::disk('public')->put($shared = $this->tenant->appAssetsFolder().'/shared.png', AppAssetsSettingsTest::png(1024, 1024));
        $this->tenant->forceFill(['app_icon' => $shared, 'app_splash' => $shared])->save();

        $this->save(['app_icon' => $this->png(1024, 1024)])->assertSessionHasNoErrors();

        $this->assertNotSame($shared, $this->tenant->fresh()->app_icon);
        Storage::disk('public')->assertExists($shared);
    }
}
