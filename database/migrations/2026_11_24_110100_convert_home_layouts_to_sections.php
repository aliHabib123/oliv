<?php

use App\Services\Home\LegacyBlockConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Converts legacy layout_data blocks into v2 sections. Only rows without sections
 * are touched, so it is safe to run again; layout_data is kept as-is for /v1/home-layout.
 * The table is renamed to home_tabs later (card 2.3), so use whichever name exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $converter = new LegacyBlockConverter;
        $table = Schema::hasTable('home_tabs') ? 'home_tabs' : 'home_layouts';

        DB::table($table)->whereNull('sections')->lazyById()->each(function (object $row) use ($converter, $table): void {
            $blocks = json_decode((string) $row->layout_data, true);

            $sections = $converter->convert(is_array($blocks) ? $blocks : [], [
                'tenant_id' => $row->tenant_id,
                'home_tab_id' => $row->id,
            ]);

            DB::table($table)->where('id', $row->id)->update(['sections' => json_encode($sections)]);
        });
    }

    public function down(): void
    {
        //
    }
};
