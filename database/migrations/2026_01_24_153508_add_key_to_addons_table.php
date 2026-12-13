<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('addons', 'key')) {
            Schema::table('addons', function (Blueprint $table) {
                $table->string('key')->nullable()->unique()->after('name');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Drop the unique index first: SQLite can't drop a column an index still uses.
        if (Schema::hasIndex('addons', 'addons_key_unique')) {
            Schema::table('addons', function (Blueprint $table) {
                $table->dropUnique('addons_key_unique');
            });
        }

        Schema::table('addons', function (Blueprint $table) {
            $table->dropColumn('key');
        });
    }
};
