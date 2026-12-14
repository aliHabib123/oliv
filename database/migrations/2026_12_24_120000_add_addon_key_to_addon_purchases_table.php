<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Card 7.2 QA: a purchase is unique per Checkout session and the add-on id Stripe was sent
     * (addon_key), which stays set when the add-on is deleted and addon_id becomes null.
     */
    public function up(): void
    {
        Schema::table('addon_purchases', function (Blueprint $table) {
            $table->string('addon_key', 64)->nullable()->after('addon_id');
        });

        // A purchase whose add-on was deleted keeps a key no real add-on id can have.
        DB::table('addon_purchases')->whereNotNull('addon_id')->update(['addon_key' => DB::raw('addon_id')]);

        foreach (DB::table('addon_purchases')->whereNull('addon_id')->pluck('id') as $id) {
            DB::table('addon_purchases')->where('id', $id)->update(['addon_key' => 'deleted-'.$id]);
        }

        Schema::table('addon_purchases', function (Blueprint $table) {
            $table->string('addon_key', 64)->nullable(false)->change();
            $table->unique(['stripe_checkout_session_id', 'addon_key']);
            $table->dropUnique(['stripe_checkout_session_id', 'addon_id']);
        });
    }

    public function down(): void
    {
        Schema::table('addon_purchases', function (Blueprint $table) {
            $table->unique(['stripe_checkout_session_id', 'addon_id']);
            $table->dropUnique(['stripe_checkout_session_id', 'addon_key']);
            $table->dropColumn('addon_key');
        });
    }
};
