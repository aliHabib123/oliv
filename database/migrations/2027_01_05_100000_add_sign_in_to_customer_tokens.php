<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.12: how the shopper signed in for this session: email and password, the store's own
 * sign-in page, Google or Apple. Only password sessions can change the password or email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_tokens', function (Blueprint $table): void {
            $table->string('sign_in', 16)->default('password')->after('customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('customer_tokens', function (Blueprint $table): void {
            $table->dropColumn('sign_in');
        });
    }
};
