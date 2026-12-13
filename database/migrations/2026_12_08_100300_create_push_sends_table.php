<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.10: one row per push sent from the portal: who sent it, to which target, how
 * many devices it went to, and how many of them OneSignal batches failed for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_sends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('target');
            $table->json('target_options')->nullable();
            $table->string('title');
            $table->text('message');
            $table->unsignedInteger('customer_count')->default(0);
            $table->unsignedInteger('device_count')->default(0);
            $table->unsignedInteger('recipients')->nullable();
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('status');
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_sends');
    }
};
