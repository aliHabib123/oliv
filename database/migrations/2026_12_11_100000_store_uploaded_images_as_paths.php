<?php

use App\Services\Home\HomeTabCache;
use App\Services\Welcome\WelcomeScreens;
use App\Support\StoredImage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Card 3.19: full addresses of our public storage ("<any host>/storage/home-screen/…", from
 * whatever APP_URL was set at upload: Expose, local, production) become paths on the disk, in
 * home tabs (published and draft), welcome screens (published and draft), the Branding logo and
 * payment methods image, and preset preview images. Outside URLs (e.g. cdn.shopify.com) stay.
 * Running it again changes nothing. Each client's home and welcome caches are forgotten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('home_tabs')->orderBy('id')->chunkById(200, function ($tabs): void {
            foreach ($tabs as $tab) {
                $this->update('home_tabs', $tab, ['sections', 'draft_sections'], fn (array $sections) => StoredImage::toPaths($sections));
            }
        });

        DB::table('tenants')->orderBy('id')->chunkById(200, function ($tenants): void {
            foreach ($tenants as $tenant) {
                $this->update('tenants', $tenant, ['welcome_screens', 'welcome_screens_draft'], fn (array $welcome) => StoredImage::toPaths($welcome));

                HomeTabCache::forgetTenant($tenant->id);
                WelcomeScreens::forget($tenant->id);
            }
        });

        DB::table('app_configurations')->orderBy('id')->chunkById(200, function ($configurations): void {
            foreach ($configurations as $configuration) {
                $this->update('app_configurations', $configuration, ['config'], function (array $config): array {
                    foreach (['basic.logo', 'ecommerce.payment_options_image'] as $key) {
                        if (is_string($image = Arr::get($config, $key)) && $image !== '') {
                            Arr::set($config, $key, StoredImage::toPath($image));
                        }
                    }

                    return $config;
                });
            }
        });

        DB::table('presets')->whereNotNull('preview_image')->orderBy('id')->chunkById(200, function ($presets): void {
            foreach ($presets as $preset) {
                if (($path = StoredImage::toPath($preset->preview_image)) !== $preset->preview_image) {
                    DB::table('presets')->where('id', $preset->id)->update(['preview_image' => $path]);
                }
            }
        });
    }

    public function down(): void {}

    /**
     * @param  list<string>  $columns  JSON columns
     */
    private function update(string $table, object $row, array $columns, callable $convert): void
    {
        $changes = [];

        foreach ($columns as $column) {
            $value = is_string($row->{$column} ?? null) ? json_decode($row->{$column}, true) : null;

            if (is_array($value) && ($converted = $convert($value)) !== $value) {
                $changes[$column] = json_encode($converted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        if ($changes !== []) {
            DB::table($table)->where('id', $row->id)->update($changes);
        }
    }
};
