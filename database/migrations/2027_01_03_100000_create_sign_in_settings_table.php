<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.12: how a client's shoppers sign in. What the store offers (checked on connect and
 * nightly), the store's sign-in client id, or our own Google and Apple sign-in. The Apple
 * private key is encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sign_in_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('store_hosted_sign_in')->nullable();
            $table->json('store_sign_in_methods')->nullable();
            $table->string('store_callback_scheme')->nullable();
            $table->timestamp('store_checked_at')->nullable();
            $table->string('store_client_id')->nullable();
            $table->boolean('google_enabled')->default(false);
            $table->string('google_ios_client_id')->nullable();
            $table->string('google_android_client_id')->nullable();
            $table->string('google_web_client_id')->nullable();
            $table->boolean('apple_enabled')->default(false);
            $table->string('apple_services_id')->nullable();
            $table->string('apple_team_id')->nullable();
            $table->string('apple_key_id')->nullable();
            $table->text('apple_private_key')->nullable();
            $table->timestamp('saved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_settings');
    }
};
