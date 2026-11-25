<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Copies tenants.home_layout into home_layouts as each tenant's default layout.
 *
 * Query builder only, against the table as it was in January 2026 (home_layouts): the
 * HomeLayout model was renamed to HomeTab in card 2.3, and models may change again, so
 * migrations must not depend on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('tenants')
            ->whereNotNull('home_layout')
            ->orderBy('id')
            ->each(function (object $tenant) use ($now): void {
                $layout = json_decode((string) $tenant->home_layout, true);

                if (empty($layout)) {
                    return;
                }

                $hasDefault = DB::table('home_layouts')
                    ->where('tenant_id', $tenant->id)
                    ->where('is_default', true)
                    ->exists();

                if ($hasDefault) {
                    return;
                }

                DB::table('home_layouts')->insert([
                    'tenant_id' => $tenant->id,
                    'category_handle' => null,
                    'category_gid' => null,
                    'category_title' => null,
                    'is_default' => true,
                    'layout_data' => json_encode($layout),
                    'name' => 'Default Layout',
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
    }

    public function down(): void
    {
        DB::table('home_layouts')
            ->whereNull('category_handle')
            ->where('is_default', true)
            ->delete();
    }
};
