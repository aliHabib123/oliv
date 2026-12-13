<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.14: when the client last connected (or reconnected) its Shopify store through OAuth.
 * A shop/redact that arrives again before a reconnect has nothing left to erase and is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->timestamp('shopify_connected_at')->nullable()->after('shopify_admin_refresh_token');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('shopify_connected_at');
        });
    }
};
