<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.6: before a stale session expires, checkout:expire-sessions asks the PSP whether it
 * was paid. Sessions it can't settle are retried, then flagged for staff (needs_review_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('checkout_sessions', 'reconcile_attempts')) {
            return;
        }

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('reconcile_attempts')->default(0)->after('expires_at');
            $table->timestamp('last_reconciled_at')->nullable()->after('reconcile_attempts');
            $table->timestamp('needs_review_at')->nullable()->after('last_reconciled_at');
            $table->string('review_reason')->nullable()->after('needs_review_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('checkout_sessions', 'reconcile_attempts')) {
            return;
        }

        Schema::table('checkout_sessions', function (Blueprint $table): void {
            $table->dropColumn(['reconcile_attempts', 'last_reconciled_at', 'needs_review_at', 'review_reason']);
        });
    }
};
