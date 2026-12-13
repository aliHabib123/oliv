<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.2: a client's welcome screens in the welcome/v1 contract shape
 * (contracts/welcome/v1/welcome.schema.json), served as-is by GET /v1/welcome.
 * null = never set up. intro_config (the old shape, /v1/introduction) stays until backlog B5.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tenants', 'welcome_screens')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->json('welcome_screens')->nullable()->after('intro_config');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('tenants', 'welcome_screens')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('welcome_screens');
        });
    }
};
