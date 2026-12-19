<?php

namespace Tests\Feature\Filament;

use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Tests\Support\SetupChecklistProbeJob;
use Tests\TestCase;

/**
 * Card 8.2: the Setup statuses are kept for one request or one queue job, never longer.
 */
class SetupStatusMemoTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_queued_jobs_in_one_worker_each_read_the_list_afresh(): void
    {
        config(['queue.default' => 'database']);
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        SetupChecklistProbeJob::$reads = [];

        SetupChecklistProbeJob::dispatch($tenant->id)->onConnection('database');
        SetupChecklistProbeJob::dispatch($tenant->id)->onConnection('database');

        app('queue.worker')->daemon('database', 'default', new WorkerOptions(memory: 4096, sleep: 0, maxTries: 1, stopWhenEmpty: true, maxJobs: 2));

        // One worker process, two jobs: the second did not get the first one's answer. (memory: the
        // test process is larger than a worker's default limit, which would stop it after one job.)
        $this->assertSame([1, 1], SetupChecklistProbeJob::$reads);
    }

    public function test_within_one_request_the_list_is_read_once_until_a_step_changes(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $checklist = app(SetupChecklist::class);
        $payments = fn (): SetupStatus => array_column($checklist->steps($tenant), 'status', 'key')['payments'];

        $this->assertSame(SetupStatus::ToDo, $payments());

        // A save that can change a step drops the kept answer.
        $gateway = PaymentGateway::create(['tenant_id' => $tenant->id, 'gateway_type' => 'tabby', 'is_enabled' => true, 'is_test_mode' => false, 'config' => []]);
        $gateway->forceFill(['connection_tested_at' => now()])->save();

        $this->assertSame(SetupStatus::Done, $payments());
    }
}
