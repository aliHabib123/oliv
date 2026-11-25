<?php

use App\Services\Home\LegacyLayoutConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Converts legacy layout_data blocks into v2 sections. Only rows without sections
 * are touched, so it is safe to run again; layout_data is kept as-is for /v1/home-layout.
 */
return new class extends Migration
{
    public function up(): void
    {
        $converter = new LegacyLayoutConverter;

        DB::table('home_layouts')->whereNull('sections')->lazyById()->each(function (object $row) use ($converter): void {
            $blocks = json_decode((string) $row->layout_data, true);

            $sections = $converter->convert(is_array($blocks) ? $blocks : [], [
                'tenant_id' => $row->tenant_id,
                'home_layout_id' => $row->id,
            ]);

            DB::table('home_layouts')->where('id', $row->id)->update(['sections' => json_encode($sections)]);
        });
    }

    public function down(): void
    {
        //
    }
};
