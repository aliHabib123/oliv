<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.20: push goes through Firebase Cloud Messaging only. OneSignal player ids can't be sent
 * to, so those devices are removed (the app registers again with its Firebase token). Rolling
 * back only restores the column default.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('device_tokens')->where('provider', '!=', 'firebase')->delete();

        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('provider')->default('firebase')->change();
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('provider')->default('onesignal')->change();
        });
    }
};
