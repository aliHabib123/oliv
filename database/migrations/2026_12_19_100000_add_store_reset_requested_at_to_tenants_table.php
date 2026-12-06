<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6.6: set when a store reset is asked for, cleared when the queued reset has run. While set,
 * onboarding waits and no second reset can start.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->timestamp('store_reset_requested_at')->nullable()->after('app_status_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('store_reset_requested_at');
        });
    }
};
