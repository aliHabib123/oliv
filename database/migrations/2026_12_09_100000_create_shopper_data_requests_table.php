<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.14: privacy requests from the store platform (Shopify's mandatory compliance
 * webhooks): a shopper's data export, a shopper's erasure, or a whole client's shopper
 * data erasure. `subject` (who it is about, encrypted) is cleared once handled; `export`
 * (encrypted) is what staff hand to the client for a data request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopper_data_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('status', 16)->default('pending');
            $table->string('delivery_id')->nullable();
            $table->string('platform_request_id')->nullable();
            $table->char('customer_hash', 64)->nullable();
            $table->text('subject')->nullable();
            $table->json('summary')->nullable();
            $table->longText('export')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'delivery_id']);
            $table->index(['tenant_id', 'customer_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopper_data_requests');
    }
};
