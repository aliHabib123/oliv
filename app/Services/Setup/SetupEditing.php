<?php

namespace App\Services\Setup;

use App\Enums\AppStatus;
use App\Models\AppPlatformStatus;
use App\Models\AppStatusEvent;
use App\Models\AppSubmission;
use App\Models\ClientRequest;
use App\Models\SetupReopening;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StaffAlerts;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use WeakMap;

/**
 * Card 10.12: may this client change a Setup step now? Ali: "once submitted, the steps should be
 * closed for editing unless the YottoCode admin requested a change or info, then it should reopen.
 * The customer shouldn't be able to change anything after submission because it will affect the
 * build."
 *
 * - Closed from "Submit my app" on: the client submitted in the current run (since the last store
 *   reset) and the app isn't back at Setting up on every platform (staff sending both back, or a
 *   store reset, opens Setup again).
 * - Once a platform is live the build steps stay closed ("Locked after your app went live");
 *   categories, store details and payments open again (OPEN_AFTER_LIVE).
 * - The Home screen is content served live, never part of the build: never closed (nor are the
 *   welcome screens, landing pages, push or in-app messages, which aren't Setup steps).
 * - Staff reopen steps for one client with a request for information or "Needs your action"
 *   (reopen()); those steps stay open until the request is answered or closed, the client presses
 *   "Send changes to YottoCode", or staff close them (close()).
 * - Staff are never locked.
 *
 * Everything reads this: the Setup page, each page behind a step (read-only with a banner, saves
 * refused on the server), Livewire actions, the sign-up wizard's routes, Shopify reconnect (the
 * same store may be reconnected when its access is gone, never a different one) and Payments.
 */
class SetupEditing
{
    /** Every Setup step but the Home screen, which is content served live. */
    public const LOCKABLE = ['shopify', 'template', 'branding', 'categories', 'store_details', 'payments', 'firebase', 'app_stores', 'analytics', 'sign_in'];

    /** Not part of the build: open again once the app is live. */
    public const OPEN_AFTER_LIVE = ['categories', 'store_details', 'payments'];

    public const CLOSED_SUBMITTED = 'submitted';

    public const CLOSED_LIVE = 'live';

    public const MAX_REASON = 1000;

    /** @var WeakMap<Request, array<int, array{closed: ?string, reopenings: Collection<int, SetupReopening>}>> */
    private WeakMap $byRequest;

    public function __construct(private StaffAlerts $alerts)
    {
        $this->byRequest = new WeakMap;
    }

    /** Whether staff may reopen this step (the Home screen is never closed). */
    public static function lockable(string $step): bool
    {
        return in_array($step, self::LOCKABLE, true);
    }

    /**
     * The steps staff can tick to reopen, in Setup order, with their titles.
     *
     * @return array<string, string>
     */
    public static function reopenOptions(): array
    {
        return array_combine(self::LOCKABLE, array_map(fn (string $step): string => SetupChecklist::title($step), self::LOCKABLE));
    }

    /** Why the client's Setup is closed (CLOSED_SUBMITTED, CLOSED_LIVE), or null while it is open. */
    public function closedBecause(Tenant $tenant): ?string
    {
        return $this->state($tenant)['closed'];
    }

    public function access(Tenant $tenant, string $step): SetupStepAccess
    {
        $state = $this->state($tenant);
        $closed = $state['closed'];

        if ($closed === null || ! self::lockable($step) || ($closed === self::CLOSED_LIVE && in_array($step, self::OPEN_AFTER_LIVE, true))) {
            return new SetupStepAccess($step, open: true);
        }

        $reopening = $state['reopenings']->first(fn (SetupReopening $reopening): bool => in_array($step, $reopening->steps, true));

        return $reopening !== null
            ? new SetupStepAccess($step, open: true, reopening: $reopening)
            : new SetupStepAccess($step, open: false, closedBecause: $closed);
    }

    /** Staff always; a client user while the step is open for their client. */
    public function mayEdit(?User $user, Tenant $tenant, string $step): bool
    {
        return $user?->hasRole('super_admin') || $this->access($tenant, $step)->open;
    }

    /**
     * Refuses a change to a closed step on the server.
     *
     * @throws SetupStepClosed with what the client reads
     */
    public function guard(?User $user, Tenant $tenant, string $step): void
    {
        if (! $this->mayEdit($user, $tenant, $step)) {
            throw new SetupStepClosed($this->access($tenant, $step));
        }
    }

    /**
     * Runs a change to a Setup step only while the step is open, and remembers a client's change to
     * a reopened step on its reopening (for staff's bell when it closes). The check and the change
     * happen together: in one transaction, with the reopening that opens the step locked and read
     * again, so staff closing it in between can't let the change land (nor have it go unrecorded).
     * Staff are never refused and their changes aren't recorded. A null step is never closed.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws SetupStepClosed with what the client reads; nothing was changed
     */
    public function saving(?User $user, Tenant $tenant, ?string $step, callable $change): mixed
    {
        if ($step === null || $user?->hasRole('super_admin')) {
            return $change();
        }

        return DB::transaction(function () use ($user, $tenant, $step, $change): mixed {
            // Read again now, not from earlier in the request.
            $this->forget($tenant->id);
            $access = $this->access($tenant, $step);

            if ($access->closed()) {
                throw new SetupStepClosed($access);
            }

            $reopening = $access->reopening === null ? null : SetupReopening::whereKey($access->reopening->id)->lockForUpdate()->first();

            if ($access->reopening !== null && ($reopening === null || ! $reopening->isOpen())) {
                $this->forget($tenant->id);

                throw new SetupStepClosed($this->access($tenant, $step));
            }

            $result = $change();

            if ($reopening !== null && $user !== null && ! in_array($step, $reopening->changed_steps ?? [], true)) {
                $reopening->forceFill(['changed_steps' => [...($reopening->changed_steps ?? []), $step]])->save();
            }

            return $result;
        });
    }

    // ---- Reopen and close ----

    /**
     * Staff reopen some steps for one client, with the reason the client reads.
     *
     * @param  list<string>  $steps
     *
     * @throws InvalidArgumentException
     */
    public function reopen(Tenant $tenant, array $steps, string $reason, User $staff, ?ClientRequest $request = null): SetupReopening
    {
        if (! $staff->hasRole('super_admin')) {
            throw new InvalidArgumentException('Only YottoCode staff reopen Setup steps.');
        }

        $steps = array_values(array_intersect(self::LOCKABLE, $steps));
        $reason = trim($reason);

        if ($steps === []) {
            throw new InvalidArgumentException('Tick at least one Setup step to reopen.');
        }

        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            throw new InvalidArgumentException('Write what the client needs to change, up to '.self::MAX_REASON.' characters.');
        }

        $reopening = SetupReopening::create([
            'tenant_id' => $tenant->id,
            'client_request_id' => $request?->id,
            'steps' => $steps,
            'reason' => $reason,
            'opened_by' => $staff->id,
        ]);

        $this->forget($tenant->id);

        return $reopening;
    }

    /**
     * Closes the client's open reopenings (only the request's, with $request). Closed by the client
     * (answered, sent): staff get one bell listing the steps and what changed.
     *
     * @param  string  $reason  one of SetupReopening::CLOSED_*
     * @return list<SetupReopening> the ones this call closed
     */
    public function close(Tenant $tenant, string $reason, ?User $by, ?ClientRequest $request = null): array
    {
        $closed = DB::transaction(function () use ($tenant, $reason, $by, $request): array {
            $rows = SetupReopening::open()
                ->where('tenant_id', $tenant->id)
                ->when($request !== null, fn ($query) => $query->where('client_request_id', $request->id))
                ->lockForUpdate()
                ->orderBy('id')
                ->get();

            foreach ($rows as $row) {
                $row->forceFill(['closed_at' => now(), 'closed_by' => $by?->id, 'closed_reason' => $reason])->save();
            }

            return $rows->all();
        });

        $this->forget($tenant->id);

        if ($closed !== [] && $by !== null && in_array($reason, SetupReopening::CLOSED_BY_CLIENT, true)) {
            $this->alerts->clientSentSetupChanges($tenant, $by, $closed);
        }

        return $closed;
    }

    /**
     * "Send changes to YottoCode" on Setup: the client is done with the reopened steps.
     *
     * @throws InvalidArgumentException when nothing is reopened (a stale page)
     */
    public function sendChanges(Tenant $tenant, User $user): void
    {
        if ($user->hasRole('super_admin') || (int) $user->tenant_id !== $tenant->id) {
            throw new InvalidArgumentException('Your team sends the changes.');
        }

        if ($this->close($tenant, SetupReopening::CLOSED_SENT, $user) === []) {
            throw new InvalidArgumentException('There\'s nothing reopened to send. Reload the page.');
        }
    }

    /**
     * The client's open reopenings, oldest first.
     *
     * @return Collection<int, SetupReopening>
     */
    public function openReopenings(Tenant $tenant): Collection
    {
        return $this->state($tenant)['reopenings'];
    }

    // ---- State, once per request ----

    /** @return array{closed: ?string, reopenings: Collection<int, SetupReopening>} */
    private function state(Tenant $tenant): array
    {
        $request = request();
        $memo = $this->byRequest[$request] ?? [];

        if (! array_key_exists($tenant->id, $memo)) {
            $memo[$tenant->id] = [
                'closed' => $this->computeClosed($tenant),
                'reopenings' => SetupReopening::open()->where('tenant_id', $tenant->id)->orderBy('id')->get(),
            ];
            $this->byRequest[$request] = $memo;
        }

        return $memo[$tenant->id];
    }

    private function computeClosed(Tenant $tenant): ?string
    {
        $platforms = $tenant->platforms();
        $settingUp = array_filter($platforms, fn (AppPlatformStatus $row): bool => $row->status === AppStatus::SettingUp);

        if (count($settingUp) === count($platforms) || ! $tenant->submittedSinceReset()) {
            return null;
        }

        foreach ($platforms as $row) {
            if ($row->status === AppStatus::Live) {
                return self::CLOSED_LIVE;
            }
        }

        return self::CLOSED_SUBMITTED;
    }

    /** After anything the answer depends on changed: this request reads it again. */
    public function forget(int $tenantId): void
    {
        $request = request();

        if (isset($this->byRequest[$request])) {
            $memo = $this->byRequest[$request];
            unset($memo[$tenantId]);
            $this->byRequest[$request] = $memo;
        }
    }

    /** Registered once by AppServiceProvider: what the answer depends on, saved, forgets it. */
    public static function watch(): void
    {
        $forget = fn (int $tenantId) => app(self::class)->forget($tenantId);

        AppPlatformStatus::saved(fn (AppPlatformStatus $row) => $forget((int) $row->tenant_id));
        AppSubmission::saved(fn (AppSubmission $submission) => $forget((int) $submission->tenant_id));
        AppStatusEvent::created(fn (AppStatusEvent $event) => $forget((int) $event->tenant_id));
        SetupReopening::saved(fn (SetupReopening $reopening) => $forget((int) $reopening->tenant_id));
        Tenant::saved(function (Tenant $tenant) use ($forget): void {
            if ($tenant->wasChanged('app_status')) {
                $forget($tenant->id);
            }
        });
    }
}
