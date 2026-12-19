<?php

namespace Tests\Support;

use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;

/**
 * A valid app icon and splash stored for a client (card 6.1: the files themselves are checked).
 * Call Storage::fake('public') in the test first.
 */
trait StoresAppAssets
{
    protected function appAssets(Tenant $tenant): void
    {
        $disk = Storage::disk('public');

        $disk->put($icon = $tenant->appAssetsFolder().'/icon.png', AppAssetsSettingsTest::png(1024, 1024));
        $disk->put($splash = $tenant->appAssetsFolder().'/splash.png', AppAssetsSettingsTest::png(960, 960, 'alpha'));

        $tenant->forceFill(['app_icon' => $icon, 'app_splash' => $splash])->save();
    }

    /**
     * A valid icon and splash as the wizard's Branding step uploads them (card 8.2).
     *
     * @return array{app_icon: UploadedFile, app_splash: UploadedFile}
     */
    protected static function appAssetUploads(): array
    {
        return [
            'app_icon' => UploadedFile::fake()->createWithContent('icon.png', AppAssetsSettingsTest::png(1024, 1024)),
            'app_splash' => UploadedFile::fake()->createWithContent('splash.png', AppAssetsSettingsTest::png(960, 960, 'alpha')),
        ];
    }
}
