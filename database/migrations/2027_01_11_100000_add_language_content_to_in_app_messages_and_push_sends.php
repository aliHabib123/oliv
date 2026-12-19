<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 9.4: editing in several languages.
 * - in_app_messages.image_by_language: the message's picture for some languages ({code: {url, ratio}}),
 *   served next to `image` (contracts in-app-messages/v1); null when there are none.
 * - push_sends.translations: a push's title and message in the client's other languages
 *   ({code: {title, message}}); title and message stay the default language's text. Null for a push
 *   written in one language.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('in_app_messages', function (Blueprint $table) {
            $table->json('image_by_language')->nullable()->after('image');
        });

        Schema::table('push_sends', function (Blueprint $table) {
            $table->json('translations')->nullable()->after('message');
        });
    }

    public function down(): void
    {
        Schema::table('in_app_messages', function (Blueprint $table) {
            $table->dropColumn('image_by_language');
        });

        Schema::table('push_sends', function (Blueprint $table) {
            $table->dropColumn('translations');
        });
    }
};
