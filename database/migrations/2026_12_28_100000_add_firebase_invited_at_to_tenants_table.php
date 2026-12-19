<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.2: when the client told us they added YottoCode to their Firebase project ("I've
 * invited YottoCode" on Setup). Staff then save the server key and app files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('firebase_invited_at')->nullable()->after('firebase_ios_config');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('firebase_invited_at');
        });
    }
};
