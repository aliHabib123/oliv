<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('home_layouts', function (Blueprint $table): void {
            $table->json('sections')->nullable()->after('layout_data');
        });
    }

    public function down(): void
    {
        Schema::table('home_layouts', function (Blueprint $table): void {
            $table->dropColumn('sections');
        });
    }
};
