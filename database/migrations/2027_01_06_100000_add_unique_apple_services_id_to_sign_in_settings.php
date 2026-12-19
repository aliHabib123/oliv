<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.12 (QA): Apple's Android return URL finds the client by the Services ID in the ID token,
 * so no two clients may save the same one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sign_in_settings', function (Blueprint $table): void {
            $table->unique('apple_services_id');
        });
    }

    public function down(): void
    {
        Schema::table('sign_in_settings', function (Blueprint $table): void {
            $table->dropUnique(['apple_services_id']);
        });
    }
};
