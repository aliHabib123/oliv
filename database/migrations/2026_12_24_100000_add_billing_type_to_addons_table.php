<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Card 7.2: an add-on is recurring (monthly/yearly price per country) or one-time, charged
     * once or per hour (one price per country); or priced on request (no price, not bought online).
     * A sign-up's chosen add-ons carry their quantity: [{"addon_id": 1, "quantity": 3}].
     */
    public function up(): void
    {
        Schema::table('addons', function (Blueprint $table) {
            $table->string('billing_type', 20)->default('recurring')->after('video');
            $table->string('unit', 20)->nullable()->after('billing_type');
            $table->boolean('priced_on_request')->default(false)->after('unit');
            $table->decimal('price', 10, 2)->default(0)->change();
        });

        Schema::table('addon_pricing', function (Blueprint $table) {
            $table->decimal('price', 10, 2)->nullable()->after('country_code');
            $table->decimal('monthly_price', 10, 2)->nullable()->change();
            $table->decimal('yearly_price', 10, 2)->nullable()->change();
        });

        DB::table('subscriptions')->whereNotNull('selected_addons')->orderBy('id')->each(function ($subscription) {
            $ids = json_decode($subscription->selected_addons, true) ?: [];

            DB::table('subscriptions')->where('id', $subscription->id)->update([
                'selected_addons' => json_encode(array_map(fn ($id) => ['addon_id' => (int) $id, 'quantity' => 1], array_values(array_filter($ids, 'is_numeric')))),
            ]);
        });
    }

    public function down(): void
    {
        DB::table('subscriptions')->whereNotNull('selected_addons')->orderBy('id')->each(function ($subscription) {
            $selection = json_decode($subscription->selected_addons, true) ?: [];

            DB::table('subscriptions')->where('id', $subscription->id)->update([
                'selected_addons' => json_encode(array_values(array_filter(array_column($selection, 'addon_id')))),
            ]);
        });

        DB::table('addon_pricing')->whereNull('monthly_price')->orWhereNull('yearly_price')->delete();

        Schema::table('addon_pricing', function (Blueprint $table) {
            $table->dropColumn('price');
            $table->decimal('monthly_price', 10, 2)->nullable(false)->change();
            $table->decimal('yearly_price', 10, 2)->nullable(false)->change();
        });

        Schema::table('addons', function (Blueprint $table) {
            $table->dropColumn(['billing_type', 'unit', 'priced_on_request']);
        });
    }
};
