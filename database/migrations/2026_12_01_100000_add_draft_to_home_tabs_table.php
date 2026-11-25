<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.1: draft → publish for home tabs.
 *
 * - draft_sections: the editor's unpublished sections; null = no draft (shoppers and the
 *   editor both see `sections`).
 * - draft_updated_at: when the draft was last saved.
 * - published_at: when `sections` were last published; null = never published (a tab set
 *   up in the editor stays hidden from shoppers until its first publish).
 *
 * Existing tabs start with no draft and count as published (published_at = updated_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('home_tabs', 'draft_sections')) {
            return;
        }

        Schema::table('home_tabs', function (Blueprint $table): void {
            $table->json('draft_sections')->nullable()->after('sections_source');
            $table->timestamp('draft_updated_at')->nullable()->after('draft_sections');
            $table->timestamp('published_at')->nullable()->after('draft_updated_at');
        });

        DB::table('home_tabs')->update(['published_at' => DB::raw('COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('home_tabs', 'draft_sections')) {
            return;
        }

        Schema::table('home_tabs', function (Blueprint $table): void {
            $table->dropColumn(['draft_sections', 'draft_updated_at', 'published_at']);
        });
    }
};
