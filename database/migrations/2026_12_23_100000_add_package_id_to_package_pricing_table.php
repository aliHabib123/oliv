<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Card 7.1: each plan has its own price per country. Rows from the single-plan era go to the
     * lowest-id plan (or are removed when there is no plan to own them).
     */
    public function up(): void
    {
        Schema::table('package_pricing', function (Blueprint $table) {
            $table->unsignedBigInteger('package_id')->nullable()->after('id');
        });

        $packageId = DB::table('packages')->min('id');

        if ($packageId) {
            DB::table('package_pricing')->update(['package_id' => $packageId]);
        } else {
            DB::table('package_pricing')->delete();
        }

        Schema::table('package_pricing', function (Blueprint $table) {
            $table->unsignedBigInteger('package_id')->nullable(false)->change();
            $table->foreign('package_id')->references('id')->on('packages')->cascadeOnDelete();
            $table->unique(['package_id', 'country_code']);
            $table->dropUnique(['country_code']);
        });
    }

    public function down(): void
    {
        Schema::table('package_pricing', function (Blueprint $table) {
            $table->dropForeign(['package_id']);
            $table->dropUnique(['package_id', 'country_code']);
        });

        $keep = DB::table('package_pricing')->selectRaw('min(id) as id')->groupBy('country_code')->pluck('id');
        DB::table('package_pricing')->whereNotIn('id', $keep)->delete();

        Schema::table('package_pricing', function (Blueprint $table) {
            $table->dropColumn('package_id');
            $table->unique('country_code');
        });
    }
};
