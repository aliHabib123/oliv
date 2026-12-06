<?php

namespace Tests\Feature\AppAssets;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Card 5.1 item 2: `client:app-assets` writes the client's icon and splash with the `icon` /
 * `splash` entries the app build's client config takes (scripts/build_client.sh, card M4.2).
 */
class AppAssetsExportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->tenant = Tenant::create(['name' => 'Acme Store', 'status' => 'active']);
        $this->out = sys_get_temp_dir().'/yc-app-assets-test-'.Str::random(8).'/acme';
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname($this->out));

        parent::tearDown();
    }

    /**
     * @return array{0: int, 1: string, 2: array<string, mixed>}
     */
    private function export(?string $client = null): array
    {
        $code = Artisan::call('client:app-assets', ['client' => $client ?? (string) $this->tenant->id, 'folder' => $this->out]);
        $output = Artisan::output();
        $config = is_file($this->out.'/app-assets.json') ? json_decode(file_get_contents($this->out.'/app-assets.json'), true) : null;

        return [$code, $output, $config];
    }

    private function withAssets(bool $icon = true, bool $splash = true, ?string $color = '#0f1626'): void
    {
        $fields = ['app_splash_color' => $color];

        if ($icon) {
            Storage::disk('public')->put($fields['app_icon'] = "app-assets/{$this->tenant->id}/01ICON.png", AppAssetsSettingsTest::png(1024, 1024));
        }

        if ($splash) {
            Storage::disk('public')->put($fields['app_splash'] = "app-assets/{$this->tenant->id}/01SPLASH.png", AppAssetsSettingsTest::png(960, 960, 'alpha'));
        }

        $this->tenant->forceFill($fields)->save();
    }

    public function test_the_command_writes_both_images_and_the_client_config_entries(): void
    {
        $this->withAssets();

        [$code, $output, $config] = $this->export();

        $this->assertSame(0, $code, $output);
        $icon = realpath($this->out.'/icon.png');
        $splash = realpath($this->out.'/splash.png');
        $this->assertSame(Storage::disk('public')->get($this->tenant->app_icon), file_get_contents($icon));
        $this->assertSame(Storage::disk('public')->get($this->tenant->app_splash), file_get_contents($splash));

        // Card 6.1: the icon sits on the accent colour (the default theme's, no brand colours set).
        $expected = [
            'icon' => ['image' => $icon, 'background' => '#B98B69'],
            'splash' => ['image' => $splash, 'color' => '#0F1626'],
        ];
        $this->assertSame($expected, $config);
        $this->assertStringContainsString(json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $output);
    }

    public function test_a_client_without_its_own_gets_no_entry_so_the_build_uses_the_default(): void
    {
        [$code, $output, $config] = $this->export($this->tenant->app_key);

        $this->assertSame(0, $code, $output);
        $this->assertSame([], $config);
        $this->assertSame("{}\n", file_get_contents($this->out.'/app-assets.json'));
        $this->assertFileDoesNotExist($this->out.'/icon.png');
        $this->assertFileDoesNotExist($this->out.'/splash.png');
        $this->assertStringContainsString('Acme Store has no app icon of its own: the build uses the YottoCode default.', $output);
        $this->assertStringContainsString('Acme Store has no splash image of its own', $output);
    }

    public function test_only_what_the_client_has_is_exported_and_colours_are_optional(): void
    {
        $this->withAssets(splash: false, color: null);
        File::makeDirectory($this->out, 0755, true);
        file_put_contents($this->out.'/splash.png', 'from an earlier export');

        [$code, , $config] = $this->export();

        $this->assertSame(0, $code);
        $this->assertSame(['icon' => ['image' => realpath($this->out.'/icon.png'), 'background' => '#B98B69']], $config);
        $this->assertFileDoesNotExist($this->out.'/splash.png');
    }

    public function test_a_stored_image_whose_file_is_gone_is_reported_and_left_out(): void
    {
        $this->withAssets();
        Storage::disk('public')->delete($this->tenant->app_icon);

        [$code, $output, $config] = $this->export();

        $this->assertSame(0, $code);
        $this->assertSame(['splash'], array_keys($config));
        $this->assertStringContainsString('Acme Store\'s app icon file is missing. Upload it again on Branding (or the Client form)', $output);
    }

    public function test_the_icon_background_is_the_clients_accent_colour_not_the_splash_colour(): void
    {
        $this->withAssets(color: '#0f1626');
        // Fashion's accent follows its secondary colour, so the client's secondary becomes the accent.
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => ['secondary_color' => '#5bc3f5']]]);

        [$code, $output, $config] = $this->export();

        $this->assertSame(0, $code, $output);
        $this->assertSame('#5BC3F5', $config['icon']['background']);
        $this->assertSame('#0F1626', $config['splash']['color']);
    }

    public function test_an_unknown_client_is_an_error(): void
    {
        $this->assertSame(1, $this->export('999')[0]);
        $this->assertSame(1, $this->export('not-an-app-key')[0]);
        $this->assertDirectoryDoesNotExist($this->out);
    }
}
