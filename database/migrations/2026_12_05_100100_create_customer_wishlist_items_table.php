<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 2.4: shoppers' wishlists, kept by YottoCode per client and customer (not in the
 * store platform). Newest first by id; at most 500 per customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_wishlist_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('customer_id');
            $table->string('product_id');
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'customer_id', 'product_id'], 'cwi_customer_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_wishlist_items');
    }
};
