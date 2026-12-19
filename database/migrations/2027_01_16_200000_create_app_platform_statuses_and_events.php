<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 10.4: a status per platform (iOS, Android) and a timeline of every change. The client's
 * single status (tenants.app_status) becomes the overall status worked out from both platforms
 * (AppStatus::overall()); each client's current status and reason are copied to both platforms.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_platform_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('status', 40)->default('setting_up');
            // Needs your action: what the client must do. Rejected: the store's reason in plain words.
            $table->text('reason')->nullable();
            // Test version ready: the TestFlight / Play internal test link.
            $table->string('test_link', 2048)->nullable();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'platform']);
        });

        Schema::create('app_status_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            // "status" (the platform moved) or "problem" (the client reported a problem with a test version).
            $table->string('kind', 20)->default('status');
            $table->string('status', 40);
            $table->text('note')->nullable();
            $table->text('reason')->nullable();
            $table->string('test_link', 2048)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'platform', 'id']);
        });

        $now = now();

        DB::table('tenants')->orderBy('id')->select(['id', 'app_status', 'app_status_reason', 'app_status_changed_at'])
            ->chunk(200, function ($tenants) use ($now): void {
                $rows = [];

                foreach ($tenants as $tenant) {
                    foreach (['ios', 'android'] as $platform) {
                        $rows[] = [
                            'tenant_id' => $tenant->id,
                            'platform' => $platform,
                            'status' => $tenant->app_status ?: 'setting_up',
                            'reason' => $tenant->app_status_reason,
                            'test_link' => null,
                            'changed_at' => $tenant->app_status_changed_at,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                DB::table('app_platform_statuses')->insert($rows);
            });
    }

    /** The statuses before card 10.4 for each status it added (rejected keeps its reason). */
    private const BACK = [
        'reviewing' => 'submitted',
        'test_ready' => 'building',
        'approved' => 'building',
        'store_submitted' => 'in_review',
        'rejected' => 'needs_action',
    ];

    public function down(): void
    {
        foreach (self::BACK as $new => $old) {
            DB::table('tenants')->where('app_status', $new)->update(['app_status' => $old]);
        }

        Schema::dropIfExists('app_status_events');
        Schema::dropIfExists('app_platform_statuses');
    }
};
