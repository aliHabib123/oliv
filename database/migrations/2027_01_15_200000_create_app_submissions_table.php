<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.3: "Submit my app". One row per submission: which client, who pressed the button, when,
 * for which platforms, and whether it is still open (one open submission per client at a time).
 * The automatic "Ready to publish" status is gone: the client submits instead, so clients that
 * were moved there are now Submitted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at');
            $table->json('platforms');
            $table->string('status', 20)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });

        // Clients the old automatic move put at Ready to publish count as submitted: a submission
        // row (nobody pressed the button, so no submitter) dated when their status last changed.
        $ready = DB::table('tenants')->where('app_status', 'ready_to_publish')->get(['id', 'app_status_changed_at', 'updated_at']);
        $now = now();

        foreach ($ready as $tenant) {
            DB::table('app_submissions')->insert([
                'tenant_id' => $tenant->id,
                'submitted_by' => null,
                'submitted_at' => $tenant->app_status_changed_at ?? $tenant->updated_at ?? $now,
                'platforms' => json_encode(['ios', 'android']),
                'status' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('tenants')->whereIn('id', $ready->pluck('id'))->update(['app_status' => 'submitted']);
    }

    public function down(): void
    {
        DB::table('tenants')->where('app_status', 'submitted')->update(['app_status' => 'ready_to_publish']);

        Schema::dropIfExists('app_submissions');
    }
};
