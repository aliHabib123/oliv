<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.12 (QA): a revoked or replaced session keeps no store credentials (platform_token null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_tokens', function (Blueprint $table): void {
            $table->text('platform_token')->nullable()->change();
        });

        DB::table('customer_tokens')->whereNotNull('revoked_at')->update(['platform_token' => null]);
    }

    public function down(): void
    {
        DB::table('customer_tokens')->whereNull('platform_token')->delete();

        Schema::table('customer_tokens', function (Blueprint $table): void {
            $table->text('platform_token')->nullable(false)->change();
        });
    }
};
