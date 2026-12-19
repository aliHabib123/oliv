<?php

use App\Services\Home\HomeTabCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.7: one Home screen for everyone (`single`) or one per top-level category with tabs
 * (`per_category`), served as `home_layout` in /v1/home. Clients choose it in the portal
 * (tenants.home_layout_mode, null until they do); each industry (theme) has a default.
 * Built-in industries: Fashion per category, Grocery single.
 */
return new class extends Migration
{
    private const DEFAULTS = [
        'fashion' => 'per_category',
        'grocery' => 'single',
    ];

    public function up(): void
    {
        Schema::table('themes', function (Blueprint $table): void {
            $table->string('default_home_layout_mode', 20)->default('single')->after('default_order');
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('home_layout_mode', 20)->nullable()->after('home_layout');
        });

        foreach (self::DEFAULTS as $key => $mode) {
            DB::table('themes')->where('key', $key)->update(['default_home_layout_mode' => $mode]);
        }

        // Cached Homes were built without home_layout: every client's Home is rebuilt on its next request.
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            HomeTabCache::forgetTenant($tenantId);
        }
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('home_layout_mode');
        });

        Schema::table('themes', function (Blueprint $table): void {
            $table->dropColumn('default_home_layout_mode');
        });
    }
};
