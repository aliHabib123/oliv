<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.18: the client's languages ([{code, name}], store order) and its default language.
 * Empty until filled from the store (App\Services\ClientLanguages); English is served meanwhile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->json('languages')->nullable()->after('timezone');
            $table->string('default_language', 16)->nullable()->after('languages');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['languages', 'default_language']);
        });
    }
};
