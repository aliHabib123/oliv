<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Card 7.2: one-time extras a client paid for, at sign-up or from the Extras page. A row is
     * written only once Stripe confirms the payment, once per Checkout session and add-on.
     * Add-on prices live per country in addon_pricing, so the old USD base price goes.
     */
    public function up(): void
    {
        Schema::create('addon_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('addon_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('addon_name');
            $table->string('unit', 20);
            $table->unsignedInteger('quantity');
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3);
            $table->string('source', 20);
            $table->string('stripe_checkout_session_id');
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->unique(['stripe_checkout_session_id', 'addon_id']);
            $table->index(['tenant_id', 'paid_at']);
        });

        Schema::table('addons', function (Blueprint $table) {
            $table->dropColumn('price');
        });
    }

    public function down(): void
    {
        Schema::table('addons', function (Blueprint $table) {
            $table->decimal('price', 10, 2)->default(0)->after('video');
        });

        Schema::dropIfExists('addon_purchases');
    }
};
