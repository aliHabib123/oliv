<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6.9: when the client's subscription went past due (the first failed renewal of the
 * episode). The app keeps working for the billing grace period after it; set and cleared by
 * Tenant whenever the status moves to or from past_due.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->timestamp('past_due_since')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('past_due_since');
        });
    }
};
