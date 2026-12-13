<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.20: each client's Firebase project, entered by staff. The service account (the server
 * key) and the two app config files are stored encrypted; see App\Services\Push\Firebase.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->text('firebase_service_account')->nullable()->after('default_language');
            $table->text('firebase_android_config')->nullable()->after('firebase_service_account');
            $table->text('firebase_ios_config')->nullable()->after('firebase_android_config');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['firebase_service_account', 'firebase_android_config', 'firebase_ios_config']);
        });
    }
};
