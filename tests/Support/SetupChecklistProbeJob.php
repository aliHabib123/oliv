<?php

namespace Tests\Support;

use App\Models\Tenant;
use App\Services\Setup\SetupChecklist;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Card 8.2 test job: works out a client's Setup list and records how many times the list was
 * actually read from the database (the payments step's query) in this job.
 */
class SetupChecklistProbeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** @var list<int> checklist reads per job, in the order the jobs ran */
    public static array $reads = [];

    public function __construct(public int $tenantId) {}

    public function handle(): void
    {
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            if (str_contains($query->sql, 'connection_tested_at')) {
                $reads++;
            }
        });

        app(SetupChecklist::class)->steps(Tenant::findOrFail($this->tenantId));

        self::$reads[] = $reads;
    }
}
