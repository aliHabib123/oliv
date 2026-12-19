<?php

use App\Services\Home\HomeTabCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Card 8.8 QA: "Hide tab" is gone (a Home per top-level category has a tab for every top-level category), so
 * category tabs that were published and then hidden are shown again; otherwise nothing could show them.
 * Tabs never published stay hidden until their first publish.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenants = DB::table('home_tabs')
            ->whereNotNull('category_handle')
            ->whereNotNull('published_at')
            ->where('status', '!=', 'active')
            ->distinct()
            ->pluck('tenant_id');

        DB::table('home_tabs')
            ->whereNotNull('category_handle')
            ->whereNotNull('published_at')
            ->where('status', '!=', 'active')
            ->update(['status' => 'active']);

        foreach ($tenants as $tenantId) {
            HomeTabCache::forgetTenant((int) $tenantId);
        }
    }

    public function down(): void
    {
        // Which tabs were hidden isn't kept; nothing to undo.
    }
};
