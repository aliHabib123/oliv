<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.12: the client's Android app package name, where Apple's Android sign-in returns the shopper
 * (the Services ID's return URL hands the result to this app). Needed with Sign in with Apple.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sign_in_settings', function (Blueprint $table): void {
            $table->string('android_package')->nullable()->after('apple_private_key');
        });
    }

    public function down(): void
    {
        Schema::table('sign_in_settings', function (Blueprint $table): void {
            $table->dropColumn('android_package');
        });
    }
};
