<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the Overview dashboards (card 3.3): app orders by client and date, idle carts
 * by client and last activity, and failed checkouts of the last 24 hours across clients.
 * Each index is checked first, so the migration can run again safely.
 */
return new class extends Migration
{
    /** table => [index name => columns] */
    private const INDEXES = [
        'shopify_orders_mapping' => ['idx_som_tenant_created' => ['tenant_id', 'created_at']],
        'carts' => ['idx_carts_tenant_activity' => ['tenant_id', 'last_activity_at']],
        'checkout_sessions' => ['idx_cs_status_updated' => ['status', 'updated_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES, true) as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
                }
            }
        }
    }
};
