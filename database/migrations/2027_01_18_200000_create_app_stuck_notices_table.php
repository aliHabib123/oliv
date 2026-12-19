<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.5: the daily stuck check (apps:check-stuck) tells staff once per app, per platform, per
 * state: one row per platform that stayed in a state since a given moment. A platform that leaves
 * the state and comes back later has a new "since", so it can be reported again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_stuck_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('status', 40);
            $table->timestamp('since');
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'platform', 'status', 'since']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_stuck_notices');
    }
};
