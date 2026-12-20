<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.10: staff choose which before-publish Setup steps every client must do before "Submit my
 * app". One row per step staff changed; a step with no row is required (SetupRules).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setup_step_rules', function (Blueprint $table) {
            $table->id();
            // A SetupChecklist::BEFORE_PUBLISH key.
            $table->string('step', 40)->unique();
            $table->boolean('required')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setup_step_rules');
    }
};
