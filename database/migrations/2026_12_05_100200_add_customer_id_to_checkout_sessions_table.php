<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 2.4: the signed-in shopper's store customer id, so the order is linked to their
 * account (order history). Null for guest checkouts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('checkout_sessions', 'customer_id')) {
            return;
        }

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->string('customer_id')->nullable()->after('customer_phone');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('checkout_sessions', 'customer_id')) {
            return;
        }

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->dropColumn('customer_id');
        });
    }
};
