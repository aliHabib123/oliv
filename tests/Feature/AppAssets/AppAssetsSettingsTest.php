<?php

namespace Tests\Feature\AppAssets;

use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Models\Tenant;
use App\Support\PngImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 5.1 item 1: staff upload a client's app icon and splash on the Client form; each image is
 * checked on upload and stored as a path on the public disk. Clients never see or set them.
 */
class AppAssetsSettingsTest extends TestCase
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

    /** A PNG made with GD: opaque RGB, with an alpha channel, or a palette with a transparent colour. */
    public static function png(int $width, int $height, string $kind = 'opaque'): string
    {
        $image = $kind === 'palette' ? imagecreate($width, $height) : imagecreatetruecolor($width, $height);

        if ($kind === 'palette') {
            imagecolortransparent($image, imagecolorallocate($image, 255, 255, 255));
        } elseif ($kind === 'alpha') {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        } else {
            imagefill($image, 0, 0, imagecolorallocate($image, 0, 126, 193));
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function file(string $name, string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $contents);
    }

    private function asStaff(): Testable
    {
        $this->actingAs($this->makeStaff());

        return Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()]);
    }

    public function test_the_png_reader_sees_size_and_transparency(): void
    {
        $opaque = PngImage::fromBytes(self::png(20, 10));
        $this->assertSame([20, 10, false], [$opaque->width, $opaque->height, $opaque->hasTransparency]);
        $this->assertTrue(PngImage::fromBytes(self::png(8, 8, 'alpha'))->hasTransparency);
        $this->assertTrue(PngImage::fromBytes(self::png(8, 8, 'palette'))->hasTransparency);
        $this->assertNull(PngImage::fromBytes('not a png'));

        ob_start();
        imagejpeg(imagecreatetruecolor(8, 8));
        $this->assertNull(PngImage::fromBytes((string) ob_get_clean()));
    }

    public function test_staff_upload_an_icon_and_splash_and_they_are_stored_as_paths_with_a_preview(): void
    {
        $this->asStaff()
            ->assertSee('App icon and splash')
            ->set('data.app_icon', [$this->file('icon.png', self::png(1024, 1024))])
            ->set('data.app_splash', [$this->file('splash.png', self::png(960, 960, 'alpha'))])
            ->set('data.app_splash_color', '#0f1626')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->tenant->refresh();
        $this->assertStringStartsWith("app-assets/{$this->tenant->id}/", $this->tenant->app_icon);
        $this->assertStringStartsWith("app-assets/{$this->tenant->id}/", $this->tenant->app_splash);
        $this->assertSame('#0F1626', $this->tenant->app_splash_color);
        Storage::disk('public')->assertExists([$this->tenant->app_icon, $this->tenant->app_splash]);

        // Reopened, the form shows the stored images (FilePond previews them).
        $page = $this->asStaff();
        $this->assertSame([$this->tenant->app_icon], array_values($page->get('data.app_icon')));
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertSee('App icon')
            ->assertSee('Splash background colour');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function badIcons(): array
    {
        return [
            'not square' => [self::png(1024, 1000), 'The app icon must be square. This one is 1024 × 1000 px.'],
            'too small' => [self::png(512, 512), 'The app icon must be at least 1024 × 1024 px. This one is 512 × 512 px.'],
            'alpha channel' => [self::png(1024, 1024, 'alpha'), 'The app icon can\'t have transparency.'],
            'transparent colour' => [self::png(1024, 1024, 'palette'), 'The app icon can\'t have transparency.'],
        ];
    }

    #[DataProvider('badIcons')]
    public function test_an_icon_that_the_stores_would_refuse_is_rejected_with_the_reason(string $png, string $message): void
    {
        $this->asStaff()
            ->set('data.app_icon', [$this->file('icon.png', $png)])
            ->call('save')
            ->assertHasFormErrors(['app_icon'])
            ->assertSee($message);

        $this->assertNull($this->tenant->refresh()->app_icon);
    }

    public function test_icon_and_splash_must_be_png(): void
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(1024, 1024));
        $jpeg = (string) ob_get_clean();

        $this->asStaff()
            ->set('data.app_icon', [$this->file('icon.png', $jpeg)])
            ->set('data.app_splash', [$this->file('splash.png', $jpeg)])
            ->call('save')
            ->assertHasFormErrors(['app_icon', 'app_splash'])
            ->assertSee('The splash image must be a PNG file.');

        $this->tenant->refresh();
        $this->assertNull($this->tenant->app_icon);
        $this->assertNull($this->tenant->app_splash);
    }

    public function test_staff_get_the_same_splash_checks(): void
    {
        $this->asStaff()
            ->set('data.app_splash', [$this->file('splash.png', self::png(1242, 2688))])
            ->call('save')
            ->assertHasFormErrors(['app_splash'])
            ->assertSee('The splash image must be square. This one is 1242 × 2688 px.');

        $this->assertNull($this->tenant->refresh()->app_splash);
    }

    public function test_the_splash_colour_must_be_a_hex_colour(): void
    {
        $this->asStaff()
            ->set('data.app_splash_color', 'rgb(0, 0, 0)')
            ->call('save')
            ->assertHasFormErrors(['app_splash_color']);
    }

    public function test_a_replaced_or_removed_image_leaves_no_file_behind(): void
    {
        $this->asStaff()
            ->set('data.app_icon', [$this->file('icon.png', self::png(1024, 1024))])
            ->set('data.app_splash', [$this->file('splash.png', self::png(960, 960))])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->tenant->refresh();
        [$icon, $splash] = [$this->tenant->app_icon, $this->tenant->app_splash];

        $this->asStaff()
            ->set('data.app_icon', [$this->file('icon.png', self::png(1200, 1200))])
            ->set('data.app_splash', null)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->tenant->refresh();
        $this->assertNotSame($icon, $this->tenant->app_icon);
        $this->assertNull($this->tenant->app_splash);
        Storage::disk('public')->assertMissing([$icon, $splash]);
        Storage::disk('public')->assertExists($this->tenant->app_icon);
    }

    public function test_only_files_in_the_clients_own_folder_are_deleted(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $disk = Storage::disk('public');
        $shared = [
            "app-assets/{$other->id}/icon.png",
            "app-assets/{$this->tenant->id}0/icon.png",
            'app-settings/logo.png',
            "app-assets/{$this->tenant->id}/../{$other->id}/splash.png",
        ];

        foreach ($shared as $path) {
            $disk->put($path, 'keep');
            $this->tenant->forceFill(['app_icon' => $path])->save();
            $this->tenant->forceFill(['app_icon' => null])->save();
        }

        $disk->put($own = "app-assets/{$this->tenant->id}/own.png", 'mine');
        $this->tenant->forceFill(['app_splash' => $own])->save();
        $this->tenant->forceFill(['app_splash' => null])->save();

        foreach (array_slice($shared, 0, 3) as $path) {
            $disk->assertExists($path);
        }
        $disk->assertExists("app-assets/{$other->id}/splash.png");
        $disk->assertMissing($own);
    }

    public function test_deleting_a_client_removes_its_app_assets_folder_only(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $disk = Storage::disk('public');
        $disk->put("app-assets/{$this->tenant->id}/icon.png", 'gone');
        $disk->put("app-assets/{$this->tenant->id}/splash.png", 'gone');
        $disk->put("app-assets/{$other->id}/icon.png", 'kept');

        $this->tenant->delete();

        $disk->assertMissing("app-assets/{$this->tenant->id}");
        $this->assertSame([], $disk->allFiles("app-assets/{$this->tenant->id}"));
        $disk->assertExists("app-assets/{$other->id}/icon.png");
    }

    public function test_clients_never_see_or_set_the_icon_and_splash(): void
    {
        Storage::disk('public')->put('app-assets/1/staff-icon.png', self::png(1024, 1024));
        $this->tenant->forceFill(['app_icon' => 'app-assets/1/staff-icon.png', 'app_splash_color' => '#112233'])->save();
        $this->actingAs($this->makeClient($this->tenant));

        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))
            ->assertOk()
            ->assertDontSee('App icon and splash')
            ->assertDontSee('staff-icon.png');

        $page = Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()]);
        $this->assertEmpty($page->get('data.app_icon'), 'The stored path never reaches the client\'s browser.');

        $page->set('data.app_icon', 'app-assets/1/other.png')
            ->set('data.app_splash', 'app-assets/1/other.png')
            ->set('data.app_splash_color', '#FF0000')
            ->call('save');

        $this->tenant->refresh();
        $this->assertSame('app-assets/1/staff-icon.png', $this->tenant->app_icon);
        $this->assertNull($this->tenant->app_splash);
        $this->assertSame('#112233', $this->tenant->app_splash_color);
        $this->assertContains('app_icon', EditTenant::STAFF_ONLY_FIELDS);
    }

    public function test_the_section_is_on_the_edit_form_only(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get(TenantResource::getUrl('create'))->assertOk()->assertDontSee('App icon and splash');
        $this->get(TenantResource::getUrl('edit', ['record' => $this->tenant]))->assertOk()->assertSee('App icon and splash');
    }
}
