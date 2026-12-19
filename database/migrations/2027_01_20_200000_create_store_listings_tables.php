<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.9: the client's optional store listing (what the App Store and Google Play pages say),
 * one per client, and its optional pictures (screenshots per device size, the Google Play feature
 * graphic) on the private disk. Kept on a store reset: it belongs to the business.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            // Texts per language ({"en": "...", "ar": "..."}), as the portal's other localized text.
            $table->json('name')->nullable();
            $table->json('subtitle')->nullable();
            $table->json('short_description')->nullable();
            $table->json('description')->nullable();
            $table->json('keywords')->nullable();
            // Store category codes (StoreCategory): App Store and Google Play name them differently.
            $table->string('apple_category', 40)->nullable();
            $table->string('google_category', 40)->nullable();
            $table->string('support_email')->nullable();
            $table->string('support_url')->nullable();
            $table->string('privacy_url')->nullable();
            $table->string('marketing_url')->nullable();
            // The plain questions: null until answered.
            $table->boolean('collects_personal_data')->nullable();
            $table->text('personal_data_details')->nullable();
            $table->boolean('has_ads')->nullable();
            $table->boolean('age_restricted')->nullable();
            $table->text('age_restriction_details')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('store_listing_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // StoreAssetKind: iphone_69, iphone_65, ipad_13, android_phone, feature_graphic.
            $table->string('kind', 30);
            $table->string('path');
            $table->string('name');
            $table->string('mime', 50);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('size');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'kind', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_listing_assets');
        Schema::dropIfExists('store_listings');
    }
};
