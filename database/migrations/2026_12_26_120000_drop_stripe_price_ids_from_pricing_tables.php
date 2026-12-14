<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Card 7.4: Stripe Checkout is sent our own prices (price_data), so the stored Stripe price ids
     * of plan and add-on prices were never read.
     */
    public function up(): void
    {
        foreach (['package_pricing', 'addon_pricing'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn(['stripe_monthly_price_id', 'stripe_yearly_price_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['package_pricing', 'addon_pricing'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('stripe_monthly_price_id', 100)->nullable()->after('yearly_price');
                $table->string('stripe_yearly_price_id', 100)->nullable()->after('stripe_monthly_price_id');
            });
        }
    }
};
