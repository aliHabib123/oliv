<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 5.4: when "Test connection" (card 4.2) last passed with the gateway's saved keys. Cleared
 * when a test fails or the keys or Test Mode change, so it always describes the keys in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->timestamp('connection_tested_at')->nullable()->after('is_test_mode');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn('connection_tested_at');
        });
    }
};
