<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.12 (QA): SHA-256 of the store session that was last put on the cart as its buyer. When the
 * shopper's session changes (e.g. the store's token was refreshed on a non-cart request), the next
 * cart call puts the current one on the cart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->char('buyer_session_hash', 64)->nullable()->after('customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropColumn('buyer_session_hash');
        });
    }
};
