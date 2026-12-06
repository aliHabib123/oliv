<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 5.3: where the client's app is on its way to the stores (App\Enums\AppStatus values), set by
 * staff. Every client, new and existing, starts at "setting_up". The reason is only kept for
 * "needs_action".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('app_status', 32)->default('setting_up')->after('status');
            $table->text('app_status_reason')->nullable()->after('app_status');
            $table->timestamp('app_status_changed_at')->nullable()->after('app_status_reason');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['app_status', 'app_status_reason', 'app_status_changed_at']);
        });
    }
};
