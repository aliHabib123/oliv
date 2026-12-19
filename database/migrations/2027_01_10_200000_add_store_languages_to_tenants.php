<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 9.2: the store's published languages as last read ([{code, name}], the store's primary one
 * first), including the ones the app can't show yet. tenants.languages stays the set the client
 * allows (offered to shoppers); this is what the Languages page offers to switch on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->json('store_languages')->nullable()->after('default_language');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('store_languages');
        });
    }
};
