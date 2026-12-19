<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 9.5: where each payment provider is shown (all countries, only some, or all except some) and
 * the shopper's country a checkout session was started in, which wallet-pay and the PSP
 * initializations check the provider against.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table): void {
            $table->string('show_in', 10)->default('all')->after('sort_order');
            $table->json('show_in_countries')->nullable()->after('show_in');
        });

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->string('country', 2)->nullable()->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table): void {
            $table->dropColumn(['show_in', 'show_in_countries']);
        });

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->dropColumn('country');
        });
    }
};
