<?php

use App\Services\Home\LegacyBlockConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.7: /v1/home-layout is gone, so home tabs keep only v2 sections. A tab that still has
 * no sections gets them from its legacy blocks first, so nothing shoppers see is lost.
 * down() brings the column back empty (nullable): the old blocks are not rebuilt.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('home_tabs', 'layout_data')) {
            return;
        }

        $converter = new LegacyBlockConverter;

        DB::table('home_tabs')->whereNull('sections')->lazyById()->each(function (object $row) use ($converter): void {
            $blocks = json_decode((string) $row->layout_data, true);

            DB::table('home_tabs')->where('id', $row->id)->update(['sections' => json_encode($converter->convert(is_array($blocks) ? $blocks : [], [
                'tenant_id' => $row->tenant_id,
                'home_tab_id' => $row->id,
            ]))]);
        });

        Schema::table('home_tabs', function (Blueprint $table) {
            $table->dropColumn('layout_data');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('home_tabs', 'layout_data')) {
            return;
        }

        Schema::table('home_tabs', function (Blueprint $table) {
            $table->json('layout_data')->nullable()->after('is_default');
        });
    }
};
