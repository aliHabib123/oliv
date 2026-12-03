<?php

use App\Services\Home\HomeTabCache;
use App\Services\Welcome\WelcomeScreens;
use App\Support\LocalizedText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Card 3.18: stored text {en, ar|null} becomes the localized_text map (empty languages left out) in
 * home tabs (published and draft), welcome screens (published and draft) and the delivery time in
 * Store details. Old content converted on the fly (home_layout, intro_config, presets) is converted
 * by its converter. Each client's home and welcome caches are forgotten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('home_tabs')->orderBy('id')->chunkById(200, function ($tabs): void {
            foreach ($tabs as $tab) {
                $this->update('home_tabs', $tab, ['sections', 'draft_sections'], fn (array $sections) => LocalizedText::cleanAll($sections));
            }
        });

        DB::table('tenants')->orderBy('id')->chunkById(200, function ($tenants): void {
            foreach ($tenants as $tenant) {
                $this->update('tenants', $tenant, ['welcome_screens', 'welcome_screens_draft'], fn (array $welcome) => LocalizedText::cleanAll($welcome));

                HomeTabCache::forgetTenant($tenant->id);
                WelcomeScreens::forget($tenant->id);
            }
        });

        DB::table('app_configurations')->orderBy('id')->chunkById(200, function ($configurations): void {
            foreach ($configurations as $configuration) {
                $this->update('app_configurations', $configuration, ['config'], function (array $config): array {
                    if (Arr::has($config, 'store.delivery_eta_text')) {
                        Arr::set($config, 'store.delivery_eta_text', LocalizedText::clean(Arr::get($config, 'store.delivery_eta_text')));
                    }

                    return $config;
                });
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
