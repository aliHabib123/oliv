<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ExportsClientFiles;
use App\Rules\AppImage;
use App\Services\Analytics\AppAnalytics;
use App\Services\Home\ThemeBranding;
use App\Services\SignIn\SignInBuild;
use App\Support\StoredImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Writes a client's app icon, splash and theme for its app build (cards 5.1, 6.1, 6.9), with the
 * `icon` / `splash` entries of the app repo's client config (scripts/build_client.sh,
 * tool/src/app_assets.dart):
 *
 *   {"icon": {"image": "<folder>/icon.png", "background": "#RRGGBB"},
 *    "splash": {"image": "<folder>/splash.png", "color": "#RRGGBB"}}
 *
 * printed and saved as <folder>/app-assets.json. Always complete: both images and both colours.
 * The icon background is the client's accent colour (its theme's accent with its brand colours
 * applied); the splash colour is the one set in the portal, white when none is.
 *
 * Card 6.9: <folder>/theme.json is the client's theme exactly as /v1/home serves it as `theme`
 * (contracts/themes/v1, brand colours applied, the staff Design system values in `tokens`), the
 * build's starting theme until /v1/home loads. There is no app-wide default: no theme is an error.
 *
 * Card 8.11: <folder>/analytics.json is `{"enabled": bool}`, the same object /v1/app-config serves
 * as `config.analytics`: whether the build includes Firebase Analytics and logs the GA4 events.
 *
 * Card 8.12: <folder>/sign-in.json is the client config `sign_in` (SignInBuild): the store sign-in
 * callback scheme, the Google iOS client id and whether Sign in with Apple is on. Written only when
 * the client has something there (the app's build tool refuses an empty `sign_in`).
 *
 * A client build needs the client's own icon, splash and theme, so a client without a valid one
 * of each (uploaded, on the disk and passing the upload checks) is an error: nothing is written
 * and files from an earlier export are removed, so a build can't pick up stale ones. The same goes
 * for every other failure (unknown client, a folder or file that can't be written). What the portal
 * exports is the client's branding: it is meant to win over anything in clients/<client>.json.
 */
class ExportClientAppAssets extends Command
{
    use ExportsClientFiles;

    public const ICON_FILE = 'icon.png';

    public const SPLASH_FILE = 'splash.png';

    public const CONFIG_FILE = 'app-assets.json';

    public const THEME_FILE = 'theme.json';

    public const ANALYTICS_FILE = 'analytics.json';

    public const SIGN_IN_FILE = 'sign-in.json';

    /** Splash background when the client set none. */
    public const DEFAULT_COLOR = '#FFFFFF';

    protected $signature = 'client:app-assets
        {client : The client\'s id or app key}
        {folder : Folder to write icon.png, splash.png, app-assets.json, theme.json, analytics.json and sign-in.json to}';

    protected $description = 'Export a client\'s app icon and splash (with their colours), theme (theme.json: /v1/home\'s theme, contracts/themes/v1) analytics switch (analytics.json: /v1/app-config\'s analytics) and sign-in build settings (sign-in.json) for its app build';

    public function handle(): int
    {
        $out = self::absolute((string) $this->argument('folder'));

        // Whatever happens next, an earlier export in this folder is gone: a failed export (unknown
        // client, missing images, a folder or file that can't be written) leaves nothing to build with.
        self::removeEarlierExport($out);

        $tenant = $this->findClient((string) $this->argument('client'));

        if (! $tenant) {
            return self::FAILURE;
        }

        $problems = array_filter([
            AppImage::icon()->storedProblem($tenant, $tenant->app_icon),
            AppImage::splash()->storedProblem($tenant, $tenant->app_splash),
        ]);

        if ($problems !== []) {
            $this->error("{$tenant->name} can't have an app built yet:");

            foreach ($problems as $problem) {
                $this->line("  - {$problem}");
            }

            $this->line('The client uploads them on Branding (staff: the Client form, "App icon and splash").');

            return self::FAILURE;
        }

        $theme = ThemeBranding::themeFor($tenant);

        if ($theme === null) {
            $this->error("{$tenant->name} can't have an app built yet: the client has no theme and there is no default theme.");
            $this->line('Staff pick the client\'s theme on the Client form.');

            return self::FAILURE;
        }

        if (! is_dir($out) && ! @mkdir($out, 0755, true)) {
            $this->error("Could not create {$out}.");

            return self::FAILURE;
        }

        $icon = $this->copy($tenant->app_icon, $out, self::ICON_FILE);
        $splash = $icon === null ? null : $this->copy($tenant->app_splash, $out, self::SPLASH_FILE);

        $config = [
            'icon' => [
                'image' => $icon,
                'background' => ThemeBranding::normalize($theme['tokens']['colors']['accent'] ?? null) ?? self::DEFAULT_COLOR,
            ],
            'splash' => [
                'image' => $splash,
                'color' => ThemeBranding::normalize($tenant->app_splash_color) ?? self::DEFAULT_COLOR,
            ],
        ];

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $themeJson = json_encode($theme, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $analytics = AppAnalytics::forApp($tenant);
        $signIn = SignInBuild::config($tenant);
        $signInPath = $out.DIRECTORY_SEPARATOR.self::SIGN_IN_FILE;

        if (is_file($signInPath)) {
            unlink($signInPath);
        }

        if ($splash === null
            || @file_put_contents($out.DIRECTORY_SEPARATOR.self::THEME_FILE, $themeJson."\n") === false
            || @file_put_contents($out.DIRECTORY_SEPARATOR.self::ANALYTICS_FILE, json_encode($analytics, JSON_PRETTY_PRINT)."\n") === false
            || ($signIn !== [] && @file_put_contents($signInPath, json_encode($signIn, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n") === false)
            || @file_put_contents($out.DIRECTORY_SEPARATOR.self::CONFIG_FILE, $json."\n") === false) {
            self::removeEarlierExport($out);
            $this->error("Could not write to {$out}.");

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('The client\'s icon and splash from the portal (saved as '.$out.DIRECTORY_SEPARATOR.self::CONFIG_FILE.'); they replace any "icon" or "splash" in clients/<client>.json:');
        $this->line($json);
        $this->info('Wrote '.$out.DIRECTORY_SEPARATOR.self::THEME_FILE." (the client's {$theme['key']} theme as /v1/home serves it)");
        $this->info('Wrote '.$out.DIRECTORY_SEPARATOR.self::ANALYTICS_FILE.' (analytics '.($analytics['enabled'] ? 'on: include Firebase Analytics' : 'off').')');
        $signIn === []
            ? $this->line('No sign-in build settings (no store sign-in scheme, Google or Apple): no '.self::SIGN_IN_FILE.'.')
            : $this->info('Wrote '.$signInPath.' (the client config "sign_in")');

        return self::SUCCESS;
    }

    /** Copies a stored image (already checked) to $out/$name and returns its absolute path, or null when it can't be written. */
    private function copy(string $stored, string $out, string $name): ?string
    {
        $path = $out.DIRECTORY_SEPARATOR.$name;

        if (@file_put_contents($path, (string) Storage::disk(StoredImage::DISK)->get($stored)) === false) {
            return null;
        }

        $this->info("Wrote {$path}");

        return realpath($path) ?: $path;
    }

    /** Files from an earlier export of this folder, so a failed export leaves nothing to build with. Only these six names, only in $out. */
    private static function removeEarlierExport(string $out): void
    {
        foreach ([self::ICON_FILE, self::SPLASH_FILE, self::CONFIG_FILE, self::THEME_FILE, self::ANALYTICS_FILE, self::SIGN_IN_FILE] as $name) {
            $path = $out.DIRECTORY_SEPARATOR.$name;

            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
