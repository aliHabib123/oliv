<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 2.3: theme_id replaces industry; layout_html / layout_css (left over from an old
 * HTML builder) were never read. Rolling back restores the columns; layout_html and
 * layout_css come back empty and industry is rebuilt from the theme
 * (fashion -> fashion, grocery -> food_grocery), so the original industry is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('presets', function (Blueprint $table): void {
            $table->dropColumn(['industry', 'layout_html', 'layout_css']);
        });
    }

    public function down(): void
    {
        Schema::table('presets', function (Blueprint $table): void {
            $table->string('industry')->nullable()->after('name');
            $table->longText('layout_html')->nullable()->after('layout_json');
            $table->longText('layout_css')->nullable()->after('layout_html');
        });

        $industries = ['fashion' => 'fashion', 'grocery' => 'food_grocery'];

        foreach ($industries as $themeKey => $industry) {
            $themeId = DB::table('themes')->where('key', $themeKey)->value('id');

            if ($themeId !== null) {
                DB::table('presets')->where('theme_id', $themeId)->update(['industry' => $industry]);
            }
        }
    }
};
