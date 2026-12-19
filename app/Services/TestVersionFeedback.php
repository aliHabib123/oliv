<?php

namespace App\Services;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppStatusEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Card 10.4: the client's answer to a test version (a platform at Test version ready): "Approve test
 * version" moves it to Approved by you; "Report a problem" adds the problem to its timeline and
 * keeps it where it is. Either way staff are told (bell + email). Owner and admins only; each is
 * checked again under a lock on the client row, so a second press or a stale page changes nothing.
 */
class TestVersionFeedback
{
    public function __construct(
        private AppStatusChanger $changer,
        private StaffAlerts $alerts,
    ) {}

    /** Who may answer: the client's owner and admins (as for "Submit my app"). */
    public static function mayAnswer(?User $user, Tenant $tenant): bool
    {
        return AppSubmitter::maySubmit($user, $tenant);
    }

    /** @throws TestFeedbackRefused */
    public function approve(Tenant $tenant, AppPlatform $platform, User $user): void
    {
        DB::transaction(function () use ($tenant, $platform, $user): void {
            $this->lockAtTestReady($tenant, $platform, $user);

            // The owner or admin did this themselves: no status email to the owner.
            $this->changer->change($tenant, AppStatus::Approved, platforms: [$platform], by: $user, notifyOwners: false);
        });

        $this->alerts->clientApprovedTestVersion($tenant, $platform, $user);
    }

    /** @throws TestFeedbackRefused */
    public function reportProblem(Tenant $tenant, AppPlatform $platform, User $user, string $problem): void
    {
        $problem = trim($problem);

        if ($problem === '') {
            throw new TestFeedbackRefused('Tell us what is wrong with the test version.');
        }

        DB::transaction(function () use ($tenant, $platform, $user, $problem): void {
            $this->lockAtTestReady($tenant, $platform, $user);

            AppStatusEvent::create([
                'tenant_id' => $tenant->id,
                'platform' => $platform,
                'kind' => AppStatusEvent::KIND_PROBLEM,
                'status' => AppStatus::TestReady,
                'note' => $problem,
                'user_id' => $user->id,
            ]);
        });

        $this->alerts->clientReportedTestProblem($tenant, $platform, $user, $problem);
    }

    private function lockAtTestReady(Tenant $tenant, AppPlatform $platform, User $user): void
    {
        if (! self::mayAnswer($user, $tenant)) {
            throw new TestFeedbackRefused('Your account owner or an admin answers the test version.');
        }

        Tenant::whereKey($tenant->id)->lockForUpdate()->first();

        if ($tenant->platforms()[$platform->value]->status !== AppStatus::TestReady) {
            throw new TestFeedbackRefused('This test version has already been answered or replaced. Reload the page to see where your app is.');
        }
    }
}
