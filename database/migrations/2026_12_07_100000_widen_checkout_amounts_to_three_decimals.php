<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.8: KWD, BHD and OMR have 3 decimals (ISO 4217), so checkout amounts keep 3 (13,3: the
 * same 10 integer digits as before).
 * Rolling back rounds any 3-decimal amount to 2.
 */
return new class extends Migration
{
    private const TABLES = ['checkout_sessions', 'payment_transactions'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->decimal('amount', 13, 3)->change();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->decimal('amount', 12, 2)->change();
            });
        }
    }
};
