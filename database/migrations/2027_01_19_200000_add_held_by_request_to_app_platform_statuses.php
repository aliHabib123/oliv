<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.6: the open request that put a platform at Needs your action (ClientRequests). Cleared by
 * AppStatusChanger whenever the platform moves another way, so a request only moves back a
 * platform it still holds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_platform_statuses', function (Blueprint $table) {
            $table->foreignId('held_by_request_id')->nullable()->after('test_link')->constrained('client_requests')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('app_platform_statuses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('held_by_request_id');
        });
    }
};
