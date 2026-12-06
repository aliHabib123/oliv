<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 5.1: each client's app icon and splash, uploaded by staff on the Client form and exported
 * for the app build by `client:app-assets`. The images are paths on the public disk (as card 3.19).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('app_icon')->nullable()->after('firebase_ios_config');
            $table->string('app_splash')->nullable()->after('app_icon');
            $table->string('app_splash_color', 7)->nullable()->after('app_splash');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['app_icon', 'app_splash', 'app_splash_color']);
        });
    }
};
