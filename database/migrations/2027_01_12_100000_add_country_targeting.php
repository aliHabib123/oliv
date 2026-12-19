<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 9.3: country targeting.
 * - landing_pages.countries, in_app_messages.countries: the countries the page or message is for
 *   (ISO 3166-1 alpha-2 codes, CountryTargeting); null is all countries. Home sections and welcome
 *   screens keep theirs inside their JSON.
 * - device_tokens.country: the shopper's country the app last registered with, for pushes "By country";
 *   null when it never sent one (counts as the client's default country).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('landing_pages', function (Blueprint $table) {
            $table->json('countries')->nullable()->after('ends_at');
        });

        Schema::table('in_app_messages', function (Blueprint $table) {
            $table->json('countries')->nullable()->after('audience_language');
        });

        Schema::table('device_tokens', function (Blueprint $table) {
            $table->string('country', 2)->nullable()->after('language');
            $table->index(['tenant_id', 'country']);
        });
    }

    public function down(): void
    {
        Schema::table('landing_pages', function (Blueprint $table) {
            $table->dropColumn('countries');
        });

        Schema::table('in_app_messages', function (Blueprint $table) {
            $table->dropColumn('countries');
        });

        Schema::table('device_tokens', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'country']);
            $table->dropColumn('country');
        });
    }
};
