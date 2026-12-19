<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.10: the app language a device reports when it registers (for pushes "By language"),
 * and scheduled portal pushes: what the push carries (`data`, with the tap link), when it is
 * due (`scheduled_at`, UTC) and when it actually went out (`sent_at`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->string('language', 16)->nullable()->after('app_version');
            $table->index(['tenant_id', 'language']);
        });

        Schema::table('push_sends', function (Blueprint $table): void {
            $table->json('data')->nullable()->after('message');
            $table->timestamp('scheduled_at')->nullable()->after('error');
            $table->timestamp('sent_at')->nullable()->after('scheduled_at');
            $table->index(['status', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::table('push_sends', function (Blueprint $table): void {
            $table->dropIndex(['status', 'scheduled_at']);
            $table->dropColumn(['data', 'scheduled_at', 'sent_at']);
        });

        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'language']);
            $table->dropColumn('language');
        });
    }
};
