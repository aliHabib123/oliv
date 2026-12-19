<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.10: in-app messages a client shows inside their app (top banner, pop-up, bottom sheet,
 * full screen), served by GET /v1/in-app-messages (contracts/in-app-messages/v1). Texts are
 * localized_text maps; the image is {url, ratio} with a path on the public disk; the link is a
 * push link (contracts/push/v1). Dates are UTC; null means open-ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('in_app_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->json('title');
            $table->json('message')->nullable();
            $table->json('image')->nullable();
            $table->json('button_label')->nullable();
            $table->json('link')->nullable();
            $table->string('audience', 32)->default('everyone');
            $table->string('audience_language', 16)->nullable();
            $table->string('frequency', 16)->default('once');
            $table->boolean('active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('in_app_messages');
    }
};
