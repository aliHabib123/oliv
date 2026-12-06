<?php

namespace Tests\Feature\AppAssets;

use App\Filament\Pages\Settings\Branding;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\AppImage;
use App\Support\PngImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 6.1: the client's owner and admins upload the app icon and splash on Branding (staff keep
 * them on the Client form); a splash that is not a square PNG of at least 960 px is refused.
 */
class BrandingAppAssetsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function file(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    private function clientUser(string $role): User
    {
        $user = $this->makeClient($this->tenant);
        $user->syncRoles([$role]);

        return $user;
    }

    /** @return array<string, array{0: string}> */
    public static function managers(): array
    {
        return ['owner' => ['owner'], 'admin' => ['admin']];
    }

    #[DataProvider('managers')]
    public function test_owners_and_admins_upload_the_icon_and_splash_on_branding(string $role): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme', 'primary_color' => '#112233']]]);
        $this->actingAs($this->clientUser($role));

        $this->get(Branding::getUrl())
            ->assertOk()
            ->assertSee('App icon and splash screen')
            ->assertSee('Splash background colour');

        Livewire::test(Branding::class)
            ->set('data.app_icon', [$this->file('icon.png', AppAssetsSettingsTest::png(1024, 1024))])
            ->set('data.app_splash', [$this->file('splash.png', AppAssetsSettingsTest::png(960, 960, 'alpha'))])
            ->set('data.app_splash_color', '#0f1626')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->tenant->refresh();
        $this->assertStringStartsWith("app-assets/{$this->tenant->id}/", $this->tenant->app_icon);
        $this->assertStringStartsWith("app-assets/{$this->tenant->id}/", $this->tenant->app_splash);
        $this->assertSame('#0F1626', $this->tenant->app_splash_color);
        Storage::disk('public')->assertExists([$this->tenant->app_icon, $this->tenant->app_splash]);

        // The app config the app reads is unchanged: the images live on the client.
        $this->assertSame(
            ['basic' => ['app_name' => 'Acme', 'logo' => null, 'primary_color' => '#112233', 'secondary_color' => null]],
            AppConfiguration::where('tenant_id', $this->tenant->id)->first()->config,
        );

        // Reopened, the page shows the stored images.
        $page = Livewire::test(Branding::class);
        $this->assertSame([$this->tenant->app_icon], array_values($page->get('data.app_icon')));
        $this->assertSame([$this->tenant->app_splash], array_values($page->get('data.app_splash')));
    }

    public function test_editors_cannot_open_branding(): void
    {
        $this->actingAs($this->clientUser('editor'));

        $this->get(Branding::getUrl())->assertForbidden();
    }

    public function test_staff_are_sent_to_the_clients_list(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(Branding::getUrl())->assertRedirect();
    }

    public function test_a_client_only_ever_writes_its_own_folder_and_record(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme']]]);
        $this->actingAs($this->clientUser('owner'));

        Livewire::test(Branding::class)
            ->set('data.app_icon', [$this->file('icon.png', AppAssetsSettingsTest::png(1024, 1024))])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertStringStartsWith("app-assets/{$this->tenant->id}/", $this->tenant->refresh()->app_icon);
        $this->assertNull($other->refresh()->app_icon);
    }

    public function test_removing_an_image_on_branding_clears_it_and_deletes_the_file(): void
    {
        $disk = Storage::disk('public');
        $disk->put($icon = $this->tenant->appAssetsFolder().'/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        $this->tenant->forceFill(['app_icon' => $icon])->save();
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['app_name' => 'Acme']]]);
        $this->actingAs($this->clientUser('owner'));

        Livewire::test(Branding::class)
            ->set('data.app_icon', null)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($this->tenant->refresh()->app_icon);
        $disk->assertMissing($icon);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badSplashes(): array
    {
        return [
            'not square' => [AppAssetsSettingsTest::png(1080, 1920), 'The splash image must be square. This one is 1080 × 1920 px.'],
            'too small' => [AppAssetsSettingsTest::png(512, 512), 'The splash image must be at least 960 × 960 px. This one is 512 × 512 px.'],
            'not a png' => ['GIF89a not a png', 'The splash image must be a PNG file.'],
        ];
    }

    #[DataProvider('badSplashes')]
    public function test_a_splash_that_is_too_small_or_not_square_is_refused_on_branding(string $contents, string $message): void
    {
        $this->actingAs($this->clientUser('owner'));

        Livewire::test(Branding::class)
            ->set('data.app_splash', [$this->file('splash.png', $contents)])
            ->call('save')
            ->assertHasFormErrors(['app_splash'])
            ->assertSee($message);

        $this->assertNull($this->tenant->refresh()->app_splash);
    }

    public function test_a_bad_icon_is_refused_on_branding_with_the_reason(): void
    {
        $this->actingAs($this->clientUser('admin'));

        Livewire::test(Branding::class)
            ->set('data.app_icon', [$this->file('icon.png', AppAssetsSettingsTest::png(1024, 1024, 'alpha'))])
            ->call('save')
            ->assertHasFormErrors(['app_icon'])
            ->assertSee('The app icon can\'t have transparency.');

        $this->assertNull($this->tenant->refresh()->app_icon);
    }

    public function test_the_rule_checks_stored_files_too(): void
    {
        $disk = Storage::disk('public');
        $disk->put('app-assets/1/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        $disk->put('app-assets/1/small.png', AppAssetsSettingsTest::png(512, 512));
        $disk->put('app-assets/1/splash.png', AppAssetsSettingsTest::png(960, 960, 'alpha'));

        $this->assertTrue(AppImage::icon()->isValidStored('app-assets/1/icon.png'));
        $this->assertFalse(AppImage::icon()->isValidStored('app-assets/1/small.png'));
        $this->assertFalse(AppImage::icon()->isValidStored('app-assets/1/splash.png'), 'transparent');
        $this->assertFalse(AppImage::icon()->isValidStored('app-assets/1/gone.png'));
        $this->assertFalse(AppImage::icon()->isValidStored('https://example.com/icon.png'));
        $this->assertFalse(AppImage::icon()->isValidStored(null));
        $this->assertTrue(AppImage::splash()->isValidStored('app-assets/1/splash.png'));
        $this->assertTrue(AppImage::splash()->isValidStored('app-assets/1/icon.png'));
        $this->assertFalse(AppImage::splash()->isValidStored('app-assets/1/small.png'));
        $this->assertNull(AppImage::splash()->problem(PngImage::fromBytes(AppAssetsSettingsTest::png(960, 960))));
    }
}
