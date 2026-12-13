<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.10: a device registered with a valid X-Customer-Token is linked to that shopper
 * (the store's opaque customer id) through the session it was registered with, so ending
 * the session unlinks the device.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('customer_id')->nullable()->after('user_id');
            $table->foreignId('customer_token_id')->nullable()->after('customer_id')->constrained()->nullOnDelete();

            $table->index(['tenant_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'customer_id']);
            $table->dropConstrainedForeignId('customer_token_id');
            $table->dropColumn('customer_id');
        });
    }
};
