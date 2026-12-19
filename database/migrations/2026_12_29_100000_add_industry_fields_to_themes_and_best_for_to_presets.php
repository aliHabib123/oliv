<?php

use App\Services\Home\StarterTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.4: industries (themes) get what the industry and template picker shows, set by staff on
 * Industries: a name, examples of the stores it suits, an icon (or an image) and their order. Templates
 * (presets) get a "Best for ..." line. Ships the values for the built-in industries and starter
 * templates; values staff have already set are left as they are.
 */
return new class extends Migration
{
    /** Built-in industries, by theme key. */
    private const INDUSTRIES = [
        'fashion' => [
            'industry_name' => 'Fashion and lifestyle',
            'industry_examples' => 'Clothing, shoes, accessories, beauty and gifts',
            'industry_icon' => 'heroicon-o-shopping-bag',
            'sort_order' => 1,
        ],
        'grocery' => [
            'industry_name' => 'Food and grocery',
            'industry_examples' => 'Supermarkets, fresh food, drinks and everyday essentials',
            'industry_icon' => 'heroicon-o-shopping-cart',
            'sort_order' => 2,
        ],
    ];

    public function up(): void
    {
        Schema::table('themes', function (Blueprint $table): void {
            $table->string('industry_name')->nullable()->after('name');
            $table->string('industry_examples')->nullable()->after('industry_name');
            $table->string('industry_icon')->nullable()->after('industry_examples');
            $table->string('industry_image')->nullable()->after('industry_icon');
            $table->unsignedInteger('sort_order')->default(0)->after('industry_image');
        });

        Schema::table('presets', function (Blueprint $table): void {
            $table->string('best_for')->nullable()->after('description');
        });

        // Written directly: these fields are not part of the theme the app reads, so no client cache changes.
        foreach (self::INDUSTRIES as $key => $values) {
            foreach ($values as $column => $value) {
                DB::table('themes')
                    ->where('key', $key)
                    ->when($column === 'sort_order', fn ($query) => $query->where($column, 0), fn ($query) => $query->whereNull($column))
                    ->update([$column => $value]);
            }
        }

        $themes = DB::table('themes')->pluck('id', 'key');

        foreach (StarterTemplates::templates() as $themeKey => $templates) {
            foreach ($templates as $template) {
                if (isset($themes[$themeKey])) {
                    DB::table('presets')
                        ->where('theme_id', $themes[$themeKey])
                        ->where('name', $template['name'])
                        ->whereNull('best_for')
                        ->update(['best_for' => $template['best_for']]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('presets', function (Blueprint $table): void {
            $table->dropColumn('best_for');
        });

        Schema::table('themes', function (Blueprint $table): void {
            $table->dropColumn(['industry_name', 'industry_examples', 'industry_icon', 'industry_image', 'sort_order']);
        });
    }
};
