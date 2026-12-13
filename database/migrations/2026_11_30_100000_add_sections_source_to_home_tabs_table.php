<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.1: which column of a home tab is the source of truth.
 * null = legacy (sections are rebuilt from layout_data on save);
 * "v2" = edited in the v2 section editor (sections are kept, layout_data is derived).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('home_tabs', 'sections_source')) {
            return;
        }

        Schema::table('home_tabs', function (Blueprint $table): void {
            $table->string('sections_source', 16)->nullable()->after('sections');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('home_tabs', 'sections_source')) {
            return;
        }

        Schema::table('home_tabs', function (Blueprint $table): void {
            $table->dropColumn('sections_source');
        });
    }
};
