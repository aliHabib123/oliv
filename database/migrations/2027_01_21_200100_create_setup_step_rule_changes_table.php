<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.10: every change staff made on the Setup rules page, never edited or deleted. Its latest
 * id is also the generation of the staff Apps page's cached Setup progress (SetupProgress).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setup_step_rule_changes', function (Blueprint $table) {
            $table->id();
            $table->string('step', 40);
            // The rule after the change: true = Required, false = Optional.
            $table->boolean('required');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_step_rule_changes');
    }
};
