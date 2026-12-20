<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.12: once a client has submitted their app, Setup is closed for editing; staff reopen the
 * steps they need changed, with a request for information or "Needs your action". One row per
 * reopening: which steps, why, and when and how it closed again. Kept as the app's history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setup_reopenings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            // The request for information it came with; null for "Needs your action".
            $table->foreignId('client_request_id')->nullable()->constrained()->nullOnDelete();
            // Setup step keys (SetupChecklist::STEPS) the client may change while it is open.
            $table->json('steps');
            $table->text('reason');
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            // The steps the client saved while it was open, for staff's bell when it closes.
            $table->json('changed_steps')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            // answered, cancelled, sent, staff, submitted, reset (SetupReopening::CLOSED_*).
            $table->string('closed_reason', 20)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'closed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_reopenings');
    }
};
