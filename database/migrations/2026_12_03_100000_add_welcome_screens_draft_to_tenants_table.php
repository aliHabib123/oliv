<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.2: the Welcome screens editor saves a draft (same welcome/v1 shape) before the
 * client publishes it to welcome_screens, which is what GET /v1/welcome serves.
 * null = no unpublished changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tenants', 'welcome_screens_draft')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->json('welcome_screens_draft')->nullable()->after('welcome_screens');
            $table->timestamp('welcome_screens_draft_saved_at')->nullable()->after('welcome_screens_draft');
            $table->timestamp('welcome_screens_published_at')->nullable()->after('welcome_screens_draft_saved_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('tenants', 'welcome_screens_draft')) {
            return;
        }

        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['welcome_screens_draft', 'welcome_screens_draft_saved_at', 'welcome_screens_published_at']);
        });
    }
};
