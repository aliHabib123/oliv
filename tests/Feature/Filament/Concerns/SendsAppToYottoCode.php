<?php

namespace Tests\Feature\Filament\Concerns;

use App\Enums\AppStatus;
use App\Models\AppSubmission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppStatusChanger;

/**
 * Card 10.12: the client pressed "Submit my app" (as AppSubmitter records it, without needing every
 * Setup step done): a submission, both platforms at Submitted to YottoCode. Setup is closed from here.
 */
trait SendsAppToYottoCode
{
    protected function sendAppToYottoCode(Tenant $tenant, User $by): void
    {
        AppSubmission::create([
            'tenant_id' => $tenant->id,
            'submitted_by' => $by->id,
            'submitted_at' => now(),
            'platforms' => ['ios', 'android'],
            'status' => AppSubmission::STATUS_OPEN,
        ]);

        app(AppStatusChanger::class)->change($tenant, AppStatus::Submitted, by: $by, notifyOwners: false);
    }
}
