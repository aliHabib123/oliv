<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.2: the client's invites to their Apple Developer and Google Play Console accounts
 * (App\Enums\StoreAccount). When the client said they invited YottoCode, when staff accepted it,
 * and the reason staff gave when they didn't receive it (shown to the client on Setup).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('apple_invited_at')->nullable()->after('firebase_invited_at');
            $table->timestamp('apple_invite_accepted_at')->nullable()->after('apple_invited_at');
            $table->text('apple_invite_problem')->nullable()->after('apple_invite_accepted_at');
            $table->timestamp('google_invited_at')->nullable()->after('apple_invite_problem');
            $table->timestamp('google_invite_accepted_at')->nullable()->after('google_invited_at');
            $table->text('google_invite_problem')->nullable()->after('google_invite_accepted_at');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'apple_invited_at', 'apple_invite_accepted_at', 'apple_invite_problem',
                'google_invited_at', 'google_invite_accepted_at', 'google_invite_problem',
            ]);
        });
    }
};
