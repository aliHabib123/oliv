<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6.13: a template (preset) can hold ready-made Home sections ("sections", contracts
 * sections v1) and a short description for the sign-up Template step. Columns only: the starter
 * templates come from StarterPresetSeeder (DatabaseSeeder on a fresh install; once on an existing
 * database with `php artisan db:seed --class=StarterPresetSeeder`). down() drops the two columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('presets', 'sections')) {
            Schema::table('presets', function (Blueprint $table): void {
                $table->text('description')->nullable()->after('name');
                $table->json('sections')->nullable()->after('layout_json');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('presets', 'sections')) {
            return;
        }

        Schema::table('presets', function (Blueprint $table): void {
            $table->dropColumn(['description', 'sections']);
        });
    }
};
