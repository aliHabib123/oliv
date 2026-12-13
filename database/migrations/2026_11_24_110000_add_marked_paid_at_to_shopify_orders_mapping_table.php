<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $startedAt = now();

        Schema::table('shopify_orders_mapping', function (Blueprint $table) {
            $table->timestamp('marked_paid_at')->nullable()->after('shopify_order_data');
        });

        // Rows written before this column existed were only saved once the order was marked paid.
        DB::table('shopify_orders_mapping')
            ->whereNull('marked_paid_at')
            ->where('created_at', '<', $startedAt)
            ->update(['marked_paid_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('shopify_orders_mapping', function (Blueprint $table) {
            $table->dropColumn('marked_paid_at');
        });
    }
};
