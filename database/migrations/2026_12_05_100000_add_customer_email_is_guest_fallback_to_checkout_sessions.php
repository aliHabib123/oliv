<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.5: marks sessions whose email the server filled in (the shopper gave none), so the
 * order status lookup never takes that email as proof, even after the client changes it.
 * Existing sessions with the global guest email are marked too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->boolean('customer_email_is_guest_fallback')->default(false)->after('customer_email');
        });

        DB::table('checkout_sessions')
            ->whereIn(DB::raw('LOWER(customer_email)'), array_unique(['info@yottocode.com', mb_strtolower((string) config('commerce.checkout.guest_email'))]))
            ->update(['customer_email_is_guest_fallback' => true]);
    }

    public function down(): void
    {
        Schema::table('checkout_sessions', function (Blueprint $table) {
            $table->dropColumn('customer_email_is_guest_fallback');
        });
    }
};
