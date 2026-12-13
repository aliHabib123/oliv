<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6.8: when Stripe confirmed the sign-up's first payment (SubscriptionActivation). A client
 * whose subscriptions were never activated never paid: it may not onboard or use the portal.
 * Subscriptions activated before this column were the ones given a Stripe subscription id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestamp('activated_at')->nullable()->after('stripe_subscription_id');
        });

        DB::table('subscriptions')
            ->whereNotNull('stripe_subscription_id')
            ->update(['activated_at' => DB::raw('subscribed_at')]);
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('activated_at');
        });
    }
};
