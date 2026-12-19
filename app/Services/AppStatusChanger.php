<?php

namespace App\Services;

use App\Enums\AppStatus;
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
 * The one place a client's app status changes (card 5.3): staff on the Client form, and the client's
 * "Submit my app" (Setting up → Submitted, card 10.3, AppSubmitter). On a real change it saves the
 * status and queues an email to the client's owners in the client's default language.
 */
class AppStatusChanger
{
    /**
     * @param  string|null  $reason  required for "Needs your action" (what the client must do); dropped for any other status
     * @return bool whether anything changed (and so an email went out)
     */
    public function change(Tenant $tenant, AppStatus $status, ?string $reason = null): bool
    {
        $reason = $status->needsReason() ? trim((string) $reason) : null;

        if ($reason === '') {
            throw new InvalidArgumentException('"Needs your action" needs a reason the client can act on.');
        }

        // A new reason while still "Needs your action" is news for the client too.
        if ($tenant->appStatus() === $status && $tenant->app_status_reason === $reason) {
            return false;
        }

        $tenant->forceFill([
            'app_status' => $status,
            'app_status_reason' => $reason,
            'app_status_changed_at' => now(),
        ])->save();

        // Card 10.3: back to Setting up (the client submits again when ready) or live: the submission is over.
        if (in_array($status, [AppStatus::SettingUp, AppStatus::Live], true)) {
            AppSubmission::closeFor($tenant->id);
        }

        // The staff attention list shows Submitted and Needs your action clients (cards 6.2, 10.3).
        DB::afterCommit(fn () => Cache::forget(StaffOverview::ATTENTION_KEY));

        $this->notifyOwners($tenant, $status, $reason);

        return true;
    }

    /**
     * Card 6.6: a store reset puts the app back to "Setting up". No email: the client's owner or
     * staff asked for the reset, and staff get their own entry about it.
     */
    public function restart(Tenant $tenant): void
    {
        // Card 10.3: the client submits again once they have set up their app again.
        AppSubmission::closeFor($tenant->id);

        if ($tenant->appStatus() === AppStatus::DEFAULT && $tenant->app_status_reason === null) {
            return;
        }

        $tenant->forceFill([
            'app_status' => AppStatus::DEFAULT,
            'app_status_reason' => null,
            'app_status_changed_at' => now(),
        ])->save();

        DB::afterCommit(fn () => Cache::forget(StaffOverview::ATTENTION_KEY));
    }

    /** The language the client's emails are written in: its default language when we have the words, else English. */
    public static function emailLocale(Tenant $tenant): string
    {
        $code = strtolower(explode('-', $tenant->defaultLanguage())[0]);

        return Lang::hasForLocale('app_status.email.subject', $code) ? $code : 'en';
    }

    private function notifyOwners(Tenant $tenant, AppStatus $status, ?string $reason): void
    {
        $owners = User::where('tenant_id', $tenant->id)
            ->whereHas('roles', fn ($query) => $query->where('name', 'owner'))
            ->get();

        if ($owners->isEmpty()) {
            Log::info('App status changed; the client has no owner to email', ['tenant_id' => $tenant->id, 'app_status' => $status->value]);

            return;
        }

        Notification::send($owners, (new AppStatusChanged($status, $reason, $tenant->name))->locale(self::emailLocale($tenant)));
    }
}
