<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.5: the daily stuck check (apps:check-stuck) tells staff once per run of a state: one row
 * per client, platform and status, keyed on the timeline entry that started the run (0 for a run
 * that started before the timeline). A new reason or test link in the same status is the same run;
 * leaving the status and coming back to it later is a new one.
 *
 * Also an index for the Apps page and the check, which find where each platform's current run
 * started from its status and reset entries (App\Services\Apps\AppsBoard::runStarts()).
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
            $table->unsignedBigInteger('run_event_id')->default(0);
            $table->timestamp('since')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['tenant_id', 'platform', 'status', 'run_event_id']);
        });

        Schema::table('app_status_events', function (Blueprint $table) {
            // The runs are read per client and platform in id order, from the status and reset entries.
            $table->index(['tenant_id', 'platform', 'id', 'kind'], 'app_status_events_runs_index');
        });
    }

    public function down(): void
    {
        Schema::table('app_status_events', function (Blueprint $table) {
            $table->dropIndex('app_status_events_runs_index');
        });

        Schema::dropIfExists('app_stuck_notices');
    }
};
