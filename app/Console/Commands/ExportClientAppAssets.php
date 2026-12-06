<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ExportsClientFiles;
use App\Models\Tenant;
use App\Services\Home\ThemeBranding;
use App\Support\StoredImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Card 5.1: writes a client's app icon and splash for its app build, with the `icon` / `splash`
 * entries of the app repo's client config (scripts/build_client.sh, card M4.2):
 *
 *   {"icon": {"image": "<folder>/icon.png", "background": "#RRGGBB"},
 *    "splash": {"image": "<folder>/splash.png", "color": "#RRGGBB"}}
 *
 * printed and saved as <folder>/app-assets.json. A client without its own icon or splash gets no
 * entry for it, so the build uses the YottoCode default. The icon background is the client's accent
 * colour (its theme's accent with its brand colours applied, card 6.1); the splash colour is left
 * out when not set (the build then uses white).
 */
class ExportClientAppAssets extends Command
{
    use ExportsClientFiles;

    public const ICON_FILE = 'icon.png';

    public const SPLASH_FILE = 'splash.png';

    public const CONFIG_FILE = 'app-assets.json';

    protected $signature = 'client:app-assets
        {client : The client\'s id or app key}
        {folder : Folder to write icon.png, splash.png and app-assets.json to}';

    protected $description = 'Export a client\'s app icon and splash (with their colours) for its app build';

    public function handle(): int
    {
        $tenant = $this->findClient((string) $this->argument('client'));

        if (! $tenant) {
            return self::FAILURE;
        }

        $out = self::absolute((string) $this->argument('folder'));

        if (! is_dir($out) && ! @mkdir($out, 0755, true)) {
            $this->error("Could not create {$out}.");

            return self::FAILURE;
        }

        $color = ThemeBranding::normalize($tenant->app_splash_color);
        $config = [];

        if ($icon = $this->export($tenant, $tenant->app_icon, 'app icon', $out, self::ICON_FILE)) {
            $config['icon'] = array_filter(['image' => $icon, 'background' => self::accentColor($tenant)]);
        }

        if ($splash = $this->export($tenant, $tenant->app_splash, 'splash image', $out, self::SPLASH_FILE)) {
            $config['splash'] = array_filter(['image' => $splash, 'color' => $color]);
        }

        $json = json_encode((object) $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($out.DIRECTORY_SEPARATOR.self::CONFIG_FILE, $json."\n");

        $this->newLine();
        $this->line('Add to the client config (also saved as '.$out.DIRECTORY_SEPARATOR.self::CONFIG_FILE.'):');
        $this->line($json);

        return self::SUCCESS;
    }

    /** Card 6.1: the client's accent colour (theme accent with brand colours applied), or null. */
    private static function accentColor(Tenant $tenant): ?string
    {
        return ThemeBranding::normalize(ThemeBranding::themeFor($tenant)['tokens']['colors']['accent'] ?? null);
    }

    /**
     * Copies the stored image to $out/$name and returns its path; null (and no file left from an
     * earlier export) when the client has none, so the build uses the YottoCode default.
     */
    private function export(Tenant $tenant, ?string $stored, string $label, string $out, string $name): ?string
    {
        $path = $out.DIRECTORY_SEPARATOR.$name;
        $contents = null;

        if (blank($stored)) {
            $this->warn("{$tenant->name} has no {$label} of its own: the build uses the YottoCode default.");
        } elseif (StoredImage::isUrl($stored) || ! StoredImage::exists($stored)) {
            $this->warn("{$tenant->name}'s {$label} file is missing. Upload it again on Branding (or the Client form); until then the build uses the YottoCode default.");
        } else {
            $contents = Storage::disk(StoredImage::DISK)->get($stored);
        }

        if (! is_string($contents)) {
            if (is_file($path)) {
                unlink($path);
            }

            return null;
        }

        file_put_contents($path, $contents);
        $this->info("Wrote {$path}");

        return realpath($path) ?: $path;
    }
}
