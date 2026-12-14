<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Card 7.4: add-ons are listed in the order staff set (sign-up, Extras page, staff table,
     * /v1/addons), not by id.
     */
    public function up(): void
    {
        Schema::table('addons', function (Blueprint $table) {
            $table->integer('sort_order')->default(0)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('addons', function (Blueprint $table) {
            $table->dropColumn('sort_order');
        });
    }
};
