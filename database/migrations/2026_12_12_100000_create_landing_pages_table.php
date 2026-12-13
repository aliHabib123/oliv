<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.21: event landing pages (GET /v1/landing-pages/{handle}).
 *
 * - handle: the link value ({type: landing_page, value: handle}), unique per client.
 * - title, banner, sections, product_scope, starts_at, ends_at: what shoppers see once published.
 *   Text is a language map, images are disk paths, dates are UTC.
 * - draft: the editor's unpublished content (same keys); null = no draft.
 * - status: draft (never published), published, unpublished (taken down, content kept).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landing_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('handle', 64);
            $table->json('title')->nullable();
            $table->json('banner')->nullable();
            $table->json('sections')->nullable();
            $table->json('product_scope')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->json('draft')->nullable();
            $table->timestamp('draft_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'handle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_pages');
    }
};
