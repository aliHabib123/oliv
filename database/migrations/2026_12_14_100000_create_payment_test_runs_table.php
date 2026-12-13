<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 5.2: a staff "Test payment" on a sandbox gateway. Kept apart from checkout sessions and
 * payment transactions, so a test never places an order or shows in sales figures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_test_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_gateway_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway_type');
            $table->decimal('amount', 12, 3);
            $table->string('currency', 3);
            $table->string('merchant_reference')->unique();
            $table->string('psp_reference')->nullable();
            $table->text('payment_url')->nullable();
            $table->string('status')->default('creating');
            $table->string('status_message', 500)->nullable();
            $table->string('return_outcome')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('webhook_status')->nullable();
            $table->string('webhook_event')->nullable();
            $table->timestamp('webhook_received_at')->nullable();
            $table->timestamps();

            $table->index(['gateway_type', 'psp_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_test_runs');
    }
};
