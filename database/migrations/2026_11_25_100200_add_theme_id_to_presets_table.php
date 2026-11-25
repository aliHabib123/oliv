<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Card 2.3: a preset belongs to one theme. theme_id is filled from the old free-text
 * `industry` (dropped in the next migration):
 *
 *   food_grocery                                  -> grocery
 *   fashion, jewellery, beauty, perfume,
 *   watches_accessories, home_furniture,
 *   sportswear_fitness, kids_baby, health_wellness,
 *   modest_fashion, luggage_travel, pet_products,
 *   optical_eyewear, stationery_lifestyle,
 *   electronics                                   -> fashion
 *
 * These are every option the preset form offered. Anything else (empty, or a value
 * the form never offered) stays null and is logged, so staff can pick a theme by hand.
 */
return new class extends Migration
{
    public const INDUSTRY_THEMES = [
        'food_grocery' => 'grocery',
        'fashion' => 'fashion',
        'jewellery' => 'fashion',
        'beauty' => 'fashion',
        'perfume' => 'fashion',
        'watches_accessories' => 'fashion',
        'home_furniture' => 'fashion',
        'sportswear_fitness' => 'fashion',
        'kids_baby' => 'fashion',
        'health_wellness' => 'fashion',
        'modest_fashion' => 'fashion',
        'luggage_travel' => 'fashion',
        'pet_products' => 'fashion',
        'optical_eyewear' => 'fashion',
        'stationery_lifestyle' => 'fashion',
        'electronics' => 'fashion',
    ];

    public function up(): void
    {
        Schema::table('presets', function (Blueprint $table): void {
            $table->foreignId('theme_id')->nullable()->after('name')->constrained('themes')->nullOnDelete();
        });

        $themeIds = DB::table('themes')->pluck('id', 'key');

        DB::table('presets')->lazyById()->each(function (object $preset) use ($themeIds): void {
            $themeKey = self::INDUSTRY_THEMES[$preset->industry ?? ''] ?? null;
            $themeId = $themeKey !== null ? ($themeIds[$themeKey] ?? null) : null;

            if ($themeId === null) {
                Log::warning('Preset has no theme after the industry -> theme mapping; pick one in Presets', [
                    'preset_id' => $preset->id,
                    'preset_name' => $preset->name,
                    'industry' => $preset->industry,
                    'mapped_theme' => $themeKey,
                ]);

                return;
            }

            DB::table('presets')->where('id', $preset->id)->update(['theme_id' => $themeId]);
        });
    }

    public function down(): void
    {
        Schema::table('presets', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('theme_id');
        });
    }
};
