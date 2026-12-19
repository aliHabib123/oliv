<?php

namespace Tests\Feature\AppAssets;

use App\Models\AppConfiguration;
use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Models\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesFirebase;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Cards 5.1 and 6.1: `client:app-assets` writes the client's icon and splash with the `icon` /
 * `splash` entries the app build's client config takes (scripts/build_client.sh, card M4.2):
 * always both images and both colours, or an error when the client has no valid icon or splash.
 */
class AppAssetsExportTest extends TestCase
{
    use FakesFirebase;
    use RefreshDatabase;

    public Tenant $tenant;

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

    public function withAssets(bool $icon = true, bool $splash = true, ?string $color = '#0f1626'): void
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

    public function test_colours_are_always_written_white_splash_when_none_is_set(): void
    {
        $this->withAssets(color: null);

        [$code, $output, $config] = $this->export($this->tenant->app_key);

        $this->assertSame(0, $code, $output);
        $this->assertSame('#B98B69', $config['icon']['background']);
        $this->assertSame('#FFFFFF', $config['splash']['color']);
        $this->assertStringContainsString('they replace any "icon" or "splash" in clients/<client>.json', $output);
    }

    /**
     * @return array<string, array{0: \Closure(self): void, 1: list<string>}>
     */
    public static function unbuildable(): array
    {
        return [
            'neither uploaded' => [fn (self $test) => null, ['The app icon hasn\'t been uploaded.', 'The splash image hasn\'t been uploaded.']],
            'no splash' => [fn (self $test) => $test->withAssets(splash: false), ['The splash image hasn\'t been uploaded.']],
            'icon file gone' => [function (self $test): void {
                $test->withAssets();
                Storage::disk('public')->delete($test->tenant->app_icon);
            }, ['The app icon file is missing. Upload it again.']],
            'splash not square' => [function (self $test): void {
                $test->withAssets();
                Storage::disk('public')->put($test->tenant->app_splash, AppAssetsSettingsTest::png(1080, 1920));
            }, ['The splash image must be square. This one is 1080 × 1920 px.']],
            'icon with transparency' => [function (self $test): void {
                $test->withAssets();
                Storage::disk('public')->put($test->tenant->app_icon, AppAssetsSettingsTest::png(1024, 1024, 'alpha'));
            }, ['The app icon can\'t have transparency.']],
        ];
    }

    /**
     * Card 6.1: a client build needs the client's own icon and splash, so the export fails with the
     * reasons and removes files from an earlier export instead of leaving the build a default.
     *
     * @param  \Closure(self): void  $setUp
     * @param  list<string>  $reasons
     */
    #[DataProvider('unbuildable')]
    public function test_without_a_valid_icon_and_splash_the_export_fails_and_leaves_nothing(\Closure $setUp, array $reasons): void
    {
        $setUp($this);
        File::makeDirectory($this->out, 0755, true);

        foreach (['icon.png', 'splash.png', 'app-assets.json', 'theme.json', 'analytics.json', 'sign-in.json'] as $name) {
            file_put_contents($this->out.'/'.$name, 'from an earlier export');
        }

        [$code, $output, $config] = $this->export();

        $this->assertSame(1, $code);
        $this->assertNull($config);
        $this->assertFileDoesNotExist($this->out.'/icon.png');
        $this->assertFileDoesNotExist($this->out.'/splash.png');
        $this->assertFileDoesNotExist($this->out.'/theme.json');
        $this->assertFileDoesNotExist($this->out.'/analytics.json');
        $this->assertStringContainsString('Acme Store can\'t have an app built yet', $output);
        $this->assertStringContainsString('uploads them on Branding', $output);

        foreach ($reasons as $reason) {
            $this->assertStringContainsString($reason, $output);
        }
    }

    public function test_a_failed_export_does_not_create_the_folder(): void
    {
        $this->assertSame(1, $this->export()[0]);
        $this->assertDirectoryDoesNotExist($this->out);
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

    /** An earlier export in the folder, plus files of other kinds next to it and around it. */
    private function earlierExportWithNeighbours(): void
    {
        File::makeDirectory($this->out.'/keep', 0755, true);
        File::makeDirectory(dirname($this->out).'/other', 0755, true);

        foreach (['icon.png', 'splash.png', 'app-assets.json', 'theme.json', 'analytics.json', 'sign-in.json'] as $name) {
            file_put_contents($this->out.'/'.$name, 'from an earlier export');
            file_put_contents($this->out.'/keep/'.$name, 'not ours to delete');
            file_put_contents(dirname($this->out).'/other/'.$name, 'not ours to delete');
            file_put_contents(dirname($this->out).'/'.$name, 'not ours to delete');
        }

        file_put_contents($this->out.'/notes.txt', 'not ours to delete');
    }

    private function assertOnlyTheEarlierExportIsGone(): void
    {
        foreach (['icon.png', 'splash.png', 'app-assets.json', 'theme.json', 'analytics.json', 'sign-in.json'] as $name) {
            $this->assertFileDoesNotExist($this->out.'/'.$name);
            $this->assertFileExists($this->out.'/keep/'.$name);
            $this->assertFileExists(dirname($this->out).'/other/'.$name);
            $this->assertFileExists(dirname($this->out).'/'.$name);
        }

        $this->assertFileExists($this->out.'/notes.txt');
    }

    /** Card 6.1 follow-up: every failure clears an earlier export, not only a failed image check. */
    public function test_an_unknown_client_clears_an_earlier_export_and_nothing_else(): void
    {
        $this->earlierExportWithNeighbours();

        [$code, $output] = $this->export('999');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No client with id or app key "999"', $output);
        $this->assertOnlyTheEarlierExportIsGone();
    }

    public function test_a_file_that_cannot_be_written_clears_the_export_and_nothing_else(): void
    {
        $this->withAssets();
        $this->earlierExportWithNeighbours();
        // The icon can't be written: a folder sits where icon.png goes.
        unlink($this->out.'/icon.png');
        File::makeDirectory($this->out.'/icon.png');

        [$code, $output, $config] = $this->export();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Could not write to '.$this->out, $output);
        $this->assertNull($config);
        $this->assertFileDoesNotExist($this->out.'/splash.png');
        $this->assertFileExists($this->out.'/keep/icon.png');
        $this->assertFileExists(dirname($this->out).'/icon.png');
        $this->assertFileExists($this->out.'/notes.txt');
    }

    public function test_a_folder_that_cannot_be_created_is_an_error_that_touches_nothing_else(): void
    {
        $this->withAssets();
        File::makeDirectory(dirname($this->out), 0755, true);
        // A file where the folder should be: it can't be created.
        file_put_contents($this->out, 'a file, not a folder');
        File::makeDirectory(dirname($this->out).'/other');
        file_put_contents(dirname($this->out).'/other/icon.png', 'not ours to delete');

        [$code, $output] = $this->export();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Could not create '.$this->out, $output);
        $this->assertSame('a file, not a folder', file_get_contents($this->out));
        $this->assertFileExists(dirname($this->out).'/other/icon.png');
    }

    public function test_a_successful_export_replaces_an_earlier_one(): void
    {
        $this->withAssets();
        $this->earlierExportWithNeighbours();

        [$code, $output, $config] = $this->export();

        $this->assertSame(0, $code, $output);
        $this->assertNotSame('from an earlier export', file_get_contents($this->out.'/icon.png'));
        $this->assertSame(realpath($this->out.'/splash.png'), $config['splash']['image']);
        $this->assertFileExists($this->out.'/notes.txt');
    }

    /** @return array{0: int, 1: string, 2: array<string, mixed>|null} exit code, output, theme.json */
    private function exportTheme(): array
    {
        [$code, $output] = $this->export();
        $theme = is_file($this->out.'/theme.json') ? json_decode(file_get_contents($this->out.'/theme.json'), true) : null;

        return [$code, $output, $theme];
    }

    private function servedTheme(): array
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('theme');
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function themes(): array
    {
        return [
            'fashion' => ['fashion', []],
            'fashion with brand colours' => ['fashion', ['primary_color' => '#112233', 'secondary_color' => '#5bc3f5']],
            'grocery' => ['grocery', []],
            'grocery with brand colours' => ['grocery', ['primary_color' => '#0b5fff', 'secondary_color' => '#FF6B00']],
        ];
    }

    /**
     * Card 6.9: theme.json is the client's theme exactly as /v1/home serves it (brand colours
     * applied, the design system values in tokens), valid against contracts/themes/v1.
     */
    #[DataProvider('themes')]
    public function test_theme_json_is_the_theme_v1_home_serves(string $key, array $brand): void
    {
        $this->tenant->update(['theme_id' => Theme::where('key', $key)->value('id')]);
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['basic' => $brand]]);
        $this->withAssets();

        [$code, $output, $theme] = $this->exportTheme();

        $this->assertSame(0, $code, $output);
        $this->assertSame($this->servedTheme(), $theme);
        $this->assertSame($key, $theme['key']);
        $this->assertSame(['section_gap', 'font_weights', 'color_roles'], array_values(array_intersect(array_keys($theme['tokens']), ['section_gap', 'font_weights', 'color_roles'])));
        $this->assertSame($theme['tokens']['colors']['accent'], $this->export()[2]['icon']['background']);
        $this->assertStringContainsString("Wrote {$this->out}/theme.json (the client's {$key} theme as /v1/home serves it)", $output);

        $contracts = dirname(__DIR__, 3).'/contracts';
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', $contracts);
        $this->assertSame([], $validator->validate(json_decode(file_get_contents($this->out.'/theme.json')), 'https://contracts.yottocode.com/themes/v1/theme.schema.json'));
    }

    public function test_the_grocery_and_fashion_exports_carry_their_own_design_values(): void
    {
        $this->withAssets();

        $this->tenant->update(['theme_id' => Theme::where('key', 'grocery')->value('id')]);
        $grocery = $this->exportTheme()[2]['tokens'];
        $this->tenant->update(['theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $fashion = $this->exportTheme()[2]['tokens'];

        $this->assertSame(['xl', ['heading' => 800, 'price' => 800, 'button' => 800], ['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'primary']],
            [$grocery['section_gap'], $grocery['font_weights'], $grocery['color_roles']]);
        $this->assertSame(['md', ['heading' => 600, 'price' => 600, 'button' => 500], ['selected_tab' => 'accent', 'price' => 'accent', 'button' => 'primary']],
            [$fashion['section_gap'], $fashion['font_weights'], $fashion['color_roles']]);
    }

    public function test_staff_design_system_edits_show_up_in_the_export(): void
    {
        $this->withAssets();
        $theme = Theme::where('key', 'fashion')->firstOrFail();
        $this->tenant->update(['theme_id' => $theme->id]);
        $this->servedTheme(); // cached before the edit

        $theme->applyDesignSystem([
            'spacing' => ['md' => 20],
            'section_gap' => 'lg',
            'font_weights' => ['heading' => 700, 'price' => 800, 'button' => 600],
            'color_roles' => ['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'secondary'],
        ]);
        $theme->save();

        $tokens = $this->exportTheme()[2]['tokens'];

        $this->assertSame(20, $tokens['spacing']['md']);
        $this->assertSame('lg', $tokens['section_gap']);
        $this->assertSame(['heading' => 700, 'price' => 800, 'button' => 600], $tokens['font_weights']);
        $this->assertSame(['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'secondary'], $tokens['color_roles']);
        $this->assertSame($this->servedTheme()['tokens'], $tokens);
    }

    public function test_without_a_theme_the_export_fails_and_leaves_nothing(): void
    {
        $this->withAssets();
        $this->earlierExportWithNeighbours();
        $this->tenant->update(['theme_id' => null]);
        DB::table('themes')->delete();

        [$code, $output, $config] = $this->export();

        $this->assertSame(1, $code);
        $this->assertNull($config);
        $this->assertStringContainsString('Acme Store can\'t have an app built yet: the client has no theme and there is no default theme.', $output);
        $this->assertOnlyTheEarlierExportIsGone();
    }

    /** @return array<string, array{bool, ?bool, bool}> Firebase connected, the client's switch (null: never saved), exported */
    /**
     * Card 8.12: sign-in.json is the app repo's client config `sign_in` (tool/src/client_config.dart:
     * store_scheme, google_ios_client_id, apple), only what the client uses, and none when nothing.
     */
    public function test_sign_in_json_is_the_build_tools_sign_in_config(): void
    {
        $this->withAssets();
        $settings = SignInSettings::for($this->tenant);

        // Nothing set up: no file (the build tool refuses an empty "sign_in"), and an earlier one goes.
        file_put_contents(tap($this->out, fn ($dir) => File::ensureDirectoryExists($dir)).'/sign-in.json', 'from an earlier export');
        [$code, $output] = $this->export();
        $this->assertSame(0, $code);
        $this->assertFileDoesNotExist($this->out.'/sign-in.json');
        $this->assertStringContainsString('no sign-in.json', $output);

        // A store with its own sign-in page: its callback scheme.
        $settings->forceFill(['store_hosted_sign_in' => true, 'store_callback_scheme' => 'shop.548380009.yottocode', 'store_client_id' => 'shp_1', 'saved_at' => now()])->save();
        $this->export();
        $this->assertSame(['store_scheme' => 'shop.548380009.yottocode'], json_decode(file_get_contents($this->out.'/sign-in.json'), true));

        // Our Google and Apple on a classic store.
        $settings->forceFill([
            'store_hosted_sign_in' => false, 'google_enabled' => true, 'apple_enabled' => true,
            'google_ios_client_id' => '123456789012-ios1abc.apps.googleusercontent.com', 'google_android_client_id' => '123456789012-and1abc.apps.googleusercontent.com', 'google_web_client_id' => '123456789012-web1abc.apps.googleusercontent.com',
            'apple_services_id' => 'com.acme.app.signin', 'apple_team_id' => 'A1B2C3D4E5', 'apple_key_id' => 'F6G7H8J9K0', 'android_package' => 'com.acme.app',
        ]);
        $settings->apple_private_key = 'key';
        $settings->save();
        [, $output] = $this->export();
        $this->assertSame("{\n    \"google_ios_client_id\": \"123456789012-ios1abc.apps.googleusercontent.com\",\n    \"apple\": true\n}\n", file_get_contents($this->out.'/sign-in.json'));
        $this->assertStringContainsString("Wrote {$this->out}/sign-in.json", $output);

        // Apple only.
        $settings->forceFill(['google_enabled' => false])->save();
        $this->export();
        $this->assertSame(['apple' => true], json_decode(file_get_contents($this->out.'/sign-in.json'), true));
    }

    public static function analyticsCases(): array
    {
        return [
            'never saved: on by default' => [true, null, true],
            'switched off' => [true, false, false],
            'switched on' => [true, true, true],
            'switched on, Firebase not connected' => [false, true, false],
        ];
    }

    /**
     * Card 8.11: analytics.json is `config.analytics` of /v1/app-config, so the build knows whether to
     * include Firebase Analytics; the GA4 property id is not in it.
     */
    #[DataProvider('analyticsCases')]
    public function test_analytics_json_is_the_switch_v1_app_config_serves(bool $firebase, ?bool $switch, bool $enabled): void
    {
        $this->withAssets();

        if ($firebase) {
            $this->tenant->forceFill([
                'firebase_service_account' => self::serviceAccount(),
                'firebase_android_config' => self::googleServicesJson(),
                'firebase_ios_config' => self::googleServiceInfoPlist(),
            ])->save();
        }

        if ($switch !== null) {
            AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['analytics' => ['enabled' => $switch, 'ga4_property_id' => '123456789']]]);
        }

        [$code, $output] = $this->export();

        $this->assertSame(0, $code, $output);
        $this->assertSame("{\n    \"enabled\": ".($enabled ? 'true' : 'false')."\n}\n", file_get_contents($this->out.'/analytics.json'));
        $this->assertStringContainsString("Wrote {$this->out}/analytics.json (analytics ".($enabled ? 'on: include Firebase Analytics' : 'off').')', $output);
        // The served app config (with this analytics.json in it) follows contracts/app-config/v1.
        $served = $this->getJson('/api/v1/app-config', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertSame($served->json('config.analytics'), json_decode(file_get_contents($this->out.'/analytics.json'), true));

        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($served->getContent()), 'https://contracts.yottocode.com/app-config/v1/app-config.schema.json'));
    }
}
