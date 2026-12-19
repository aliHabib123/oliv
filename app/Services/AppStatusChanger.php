<?php

namespace App\Services;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppPlatformStatus;
use App\Models\AppStatusEvent;
use App\Models\AppSubmission;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AppStatusChanged;
use App\Services\Overview\StaffOverview;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

/**
 * The one place a client's app status changes (card 5.3; per platform since card 10.4): staff on
 * the Client form, the client's "Submit my app" (card 10.3, AppSubmitter) and their test version
 * approval (TestVersionFeedback). For each platform that really changes it saves the status, adds a
 * timeline entry (AppStatusEvent: when, who, note), works out the client's overall status
 * (AppStatus::overall()) and queues one email to the client's owners in the client's default language.
 */
class AppStatusChanger
{
    /**
     * @param  string|null  $reason  required for Needs your action (what the client must do) and Rejected (the store's reason); dropped otherwise
     * @param  list<AppPlatform>|null  $platforms  the platforms to move; null: both
     * @param  string|null  $note  staff's note for the client (on the timeline and in the email)
     * @param  string|null  $testLink  required for Test version ready (TestFlight / Play internal test link); dropped otherwise
     * @param  User|null  $by  who made the change (on the timeline)
     * @param  bool  $notifyOwners  false when the owner or an admin made the change themselves
     * @return bool whether anything changed (and so an email went out)
     */
    public function change(
        Tenant $tenant,
        AppStatus $status,
        ?string $reason = null,
        ?array $platforms = null,
        ?string $note = null,
        ?string $testLink = null,
        ?User $by = null,
        bool $notifyOwners = true,
    ): bool {
        $reason = $status->needsReason() ? trim((string) $reason) : null;
        $testLink = $status->needsTestLink() ? trim((string) $testLink) : null;
        $note = trim((string) $note) ?: null;
        $platforms = $platforms ?? AppPlatform::cases();

        if ($reason === '') {
            throw new InvalidArgumentException($status === AppStatus::Rejected
                ? '"Rejected" needs the store\'s reason in plain words.'
                : '"Needs your action" needs a reason the client can act on.');
        }

        if ($testLink !== null && ! preg_match('~^https://\S+$~i', $testLink)) {
            throw new InvalidArgumentException('"Test version ready" needs the TestFlight or Play internal test link (https://…).');
        }

        $changed = DB::transaction(function () use ($tenant, $status, $reason, $platforms, $note, $testLink, $by): array {
            // One change at a time per client: the overall status is worked out from what is saved.
            Tenant::whereKey($tenant->id)->lockForUpdate()->first();
            $current = $tenant->platforms();
            $changed = [];

            foreach ($platforms as $platform) {
                $row = $current[$platform->value];

                // The same status with the same reason and link is no news (a note alone is not a change).
                if ($row->status === $status && $row->reason === $reason && $row->test_link === $testLink) {
                    continue;
                }

                $row->forceFill(['status' => $status, 'reason' => $reason, 'test_link' => $testLink, 'changed_at' => now()])->save();

                AppStatusEvent::create([
                    'tenant_id' => $tenant->id,
                    'platform' => $platform,
                    'kind' => AppStatusEvent::KIND_STATUS,
                    'status' => $status,
                    'note' => $note,
                    'reason' => $reason,
                    'test_link' => $testLink,
                    'user_id' => $by?->id,
                ]);

                $changed[] = $platform;
            }

            if ($changed !== []) {
                $this->saveOverall($tenant, $current);
            }

            return $changed;
        });

        if ($changed === []) {
            return false;
        }

        if ($notifyOwners) {
            $this->notifyOwners($tenant, $status, $reason, $changed, $note, $testLink);
        }

        return true;
    }

    /**
     * Card 6.6: a store reset puts both platforms back to "Setting up". No email: the client's owner
     * or staff asked for the reset, and staff get their own entry about it.
     */
    public function restart(Tenant $tenant, ?User $by = null): void
    {
        DB::transaction(function () use ($tenant, $by): void {
            Tenant::whereKey($tenant->id)->lockForUpdate()->first();
            $current = $tenant->platforms();

            foreach ($current as $row) {
                if ($row->status === AppStatus::DEFAULT && $row->reason === null) {
                    continue;
                }

                $row->forceFill(['status' => AppStatus::DEFAULT, 'reason' => null, 'test_link' => null, 'changed_at' => now()])->save();

                AppStatusEvent::create([
                    'tenant_id' => $tenant->id,
                    'platform' => $row->platform,
                    'kind' => AppStatusEvent::KIND_STATUS,
                    'status' => AppStatus::DEFAULT,
                    'note' => 'Store reset',
                    'user_id' => $by?->id,
                ]);
            }

            $this->saveOverall($tenant, $current);
        });

        // Card 10.3: the client submits again once they have set up their app again.
        AppSubmission::closeFor($tenant->id);
    }

    /**
     * The overall status from the platforms (AppStatus::overall()), with the reason of the platform
     * that decides it. Card 10.3: back to Setting up or live on both platforms ends the submission.
     *
     * @param  array<string, AppPlatformStatus>  $platforms
     */
    private function saveOverall(Tenant $tenant, array $platforms): void
    {
        // A platform without a row yet stood where the overall status did: keep it there from now on.
        foreach ($platforms as $row) {
            if (! $row->exists) {
                $row->save();
            }
        }

        $statuses = array_map(fn (AppPlatformStatus $row): AppStatus => $row->status, array_values($platforms));
        $overall = AppStatus::overall($statuses);
        $reason = null;

        if ($overall->needsReason()) {
            foreach ($platforms as $row) {
                if ($row->status === $overall) {
                    $reason = $row->reason;
                    break;
                }
            }
        }

        if ($tenant->appStatus() !== $overall || $tenant->app_status_reason !== $reason) {
            $tenant->forceFill([
                'app_status' => $overall,
                'app_status_reason' => $reason,
                'app_status_changed_at' => now(),
            ])->save();
        }

        if ($overall === AppStatus::SettingUp || $overall === AppStatus::Live) {
            AppSubmission::closeFor($tenant->id);
        }

        // The staff attention list shows Submitted and Needs your action clients (cards 6.2, 10.3).
        DB::afterCommit(fn () => Cache::forget(StaffOverview::ATTENTION_KEY));
    }

    /** The language the client's emails are written in: its default language when we have the words, else English. */
    public static function emailLocale(Tenant $tenant): string
    {
        $code = strtolower(explode('-', $tenant->defaultLanguage())[0]);

        return Lang::hasForLocale('app_status.email.subject', $code) ? $code : 'en';
    }

    /** @param  list<AppPlatform>  $platforms */
    private function notifyOwners(Tenant $tenant, AppStatus $status, ?string $reason, array $platforms, ?string $note, ?string $testLink): void
    {
        $owners = User::where('tenant_id', $tenant->id)
            ->whereHas('roles', fn ($query) => $query->where('name', 'owner'))
            ->get();

        if ($owners->isEmpty()) {
            Log::info('App status changed; the client has no owner to email', ['tenant_id' => $tenant->id, 'app_status' => $status->value]);

            return;
        }

        // Both platforms moving together read as one app; one platform is named.
        $platform = count($platforms) === 1 ? $platforms[0] : null;

        Notification::send($owners, (new AppStatusChanged($status, $reason, $tenant->name, $platform, $note, $testLink))->locale(self::emailLocale($tenant)));
    }
}
