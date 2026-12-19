<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 9.1: a client's countries. What the store sells to (its markets, read on connect and nightly)
 * and which of them the app offers, with the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('country_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('store_countries')->nullable();
            $table->string('store_default_country', 2)->nullable();
            $table->timestamp('store_checked_at')->nullable();
            $table->json('offered_countries')->nullable();
            $table->string('default_country', 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('country_settings');
    }
};
