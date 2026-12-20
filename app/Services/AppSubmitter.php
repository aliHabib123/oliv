<?php

namespace App\Services;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppSubmission;
use App\Models\SetupReopening;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Overview\StaffOverview;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupEditing;
use Illuminate\Support\Facades\DB;

/**
 * "Submit my app" (card 10.3): once every Setup step is done, the client's owner or an admin sends
 * their app to YottoCode. This records an AppSubmission, moves the app from Setting up to Submitted
 * (AppStatusChanger, which emails the owner) and tells staff (bell + email). It replaces the
 * automatic Setting up → Ready to publish move: nothing moves until the client submits.
 *
 * Every check runs again on the server, under a lock on the client row, so two presses at once
 * make one submission.
 */
class AppSubmitter
{
    /** Who may submit: the client's owner and admins (as for the account-level Setup steps). */
    public const ROLES = ['owner', 'admin'];

    public function __construct(
        private SetupChecklist $setup,
        private AppStatusChanger $changer,
        private StaffAlerts $alerts,
    ) {}

    public static function maySubmit(?User $user, Tenant $tenant): bool
    {
        return $user !== null && (int) $user->tenant_id === $tenant->id && $user->hasAnyRole(self::ROLES);
    }

    /**
     * The titles of the required Setup steps that aren't done yet, in order ("N steps left: …").
     * Card 10.10: a step staff made optional is never left.
     *
     * @return list<string>
     */
    public function stepsLeft(Tenant $tenant): array
    {
        return SetupChecklist::left($this->setup->steps($tenant));
    }

    /**
     * Submits the client's app.
     *
     * @throws SubmitRefused with what the client should know (already submitted, steps left)
     */
    public function submit(Tenant $tenant, User $user): AppSubmission
    {
        if (! self::maySubmit($user, $tenant)) {
            throw new SubmitRefused('Your account owner or an admin submits the app.');
        }

        $submission = DB::transaction(function () use ($tenant, $user): AppSubmission {
            $tenant = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();

            // Card 10.4: any platform at Setting up can be submitted while no submission is open.
            $platforms = $tenant->platformsSettingUp();

            if (AppSubmission::openFor($tenant->id) !== null || $platforms === []) {
                throw new SubmitRefused('Your app is already submitted. We\'ll email you as it moves on.');
            }

            // Worked out again now, not from earlier in the request.
            SetupChecklist::forget($tenant->id);

            if (! $this->setup->readyToPublish($tenant)) {
                throw new SubmitRefused(self::stepsLeftMessage($this->stepsLeft($tenant)));
            }

            $submission = AppSubmission::create([
                'tenant_id' => $tenant->id,
                'submitted_by' => $user->id,
                'submitted_at' => now(),
                'platforms' => array_map(fn (AppPlatform $platform): string => $platform->value, $platforms),
                'status' => AppSubmission::STATUS_OPEN,
            ]);

            $this->changer->change($tenant, AppStatus::Submitted, platforms: $platforms, by: $user);

            return $submission->setRelation('submitter', $user)->setRelation('tenant', $tenant);
        });

        StaffOverview::forget();
        // Card 10.12: anything staff reopened before is part of what was just sent.
        app(SetupEditing::class)->close($submission->tenant, SetupReopening::CLOSED_SUBMITTED, $user);
        $this->alerts->clientSubmittedApp($submission->tenant, $submission);

        return $submission;
    }

    /** @param  list<string>  $left */
    public static function stepsLeftMessage(array $left): string
    {
        return count($left).' '.(count($left) === 1 ? 'step' : 'steps').' left: '.implode(', ', $left).'.';
    }
}
