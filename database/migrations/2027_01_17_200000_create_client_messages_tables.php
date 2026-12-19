<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.6: one message thread per client between the client's team and YottoCode staff, with
 * attachments on the private disk, and staff's requests for information (a text answer or a file).
 * Read and emailed positions are kept per side (the client's team, staff) on the thread.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_threads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            // The last message each side has read, and the last one each side was emailed about.
            $table->unsignedBigInteger('client_read_up_to')->default(0);
            $table->unsignedBigInteger('staff_read_up_to')->default(0);
            $table->unsignedBigInteger('client_emailed_up_to')->default(0);
            $table->unsignedBigInteger('staff_emailed_up_to')->default(0);
            $table->timestamps();
        });

        Schema::create('client_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // "answer" (a text answer) or "file" (an upload).
            $table->string('kind', 20);
            $table->text('question');
            $table->string('status', 20)->default('open');
            // The platforms this request put at Needs your action, and where each was before
            // (platform => {status, reason, test_link}), to move it back once no request is open.
            $table->json('platforms')->nullable();
            $table->json('previous')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        Schema::create('client_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('from_staff');
            $table->text('body')->nullable();
            // The request this message asks (staff) or answers (client).
            $table->foreignId('client_request_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'id']);
        });

        Schema::create('client_message_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_message_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('mime', 100);
            $table->unsignedInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_message_attachments');
        Schema::dropIfExists('client_messages');
        Schema::dropIfExists('client_requests');
        Schema::dropIfExists('client_threads');
    }
};
