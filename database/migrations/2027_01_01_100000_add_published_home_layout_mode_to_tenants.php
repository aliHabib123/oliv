<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.8: the Home layout shoppers see while the client's switch (one Home <-> a Home per top-level
 * category) is still a draft. Null: shoppers see the client's choice (tenants.home_layout_mode, else the
 * industry default). Set when the client switches in the portal, cleared when they publish the new layout
 * (App\Services\Home\HomeLayoutSwitch). Existing clients start at null, so nothing shoppers see changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('published_home_layout_mode', 20)->nullable()->after('home_layout_mode');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('published_home_layout_mode');
        });
    }
};
