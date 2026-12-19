<?php

namespace App\Services;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppPlatformStatus;
use App\Models\AppStatusEvent;
use App\Models\Tenant;
use App\Support\ClientTime;

/**
 * Card 10.4: each platform of a client's app as the Overview (client) and the Client form (staff)
 * show it: its status, what it means, the reason or test link, the usual steps, and its timeline,
 * newest first. Dates in the client's time zone.
 */
class AppTimeline
{
    /** Timeline entries shown per platform. */
    public const LIMIT = 20;

    /** @return list<array<string, mixed>> */
    public function forClient(Tenant $tenant): array
    {
        return $this->build($tenant, staff: false);
    }

    /** @return list<array<string, mixed>> */
    public function forStaff(Tenant $tenant): array
    {
        return $this->build($tenant, staff: true);
    }

    /** @return list<array<string, mixed>> */
    private function build(Tenant $tenant, bool $staff): array
    {
        $timezone = $tenant->timezoneName();
        $events = AppStatusEvent::with('user.roles')
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(self::LIMIT * count(AppPlatform::cases()))
            ->get()
            ->groupBy(fn (AppStatusEvent $event): string => $event->platform->value);

        return array_values(array_map(function (AppPlatformStatus $row) use ($events, $timezone, $staff): array {
            $platform = $row->platform;
            $status = $row->status;
            $position = array_search($status, AppStatus::STEPS, true);

            return [
                'platform' => $platform,
                'label' => $platform->label(),
                'status' => $status,
                'statusLabel' => $status->label(null, $platform),
                'description' => $status->description(),
                'reason' => $status->needsReason() ? $row->reason : null,
                'testLink' => $status === AppStatus::TestReady ? $row->test_link : null,
                'changedAt' => ClientTime::format($row->changed_at, $timezone, 'j M Y'),
                // Each usual step as done, current or upcoming; none is current in a side state.
                'steps' => array_map(fn (AppStatus $step, int $index): array => [
                    'status' => $step,
                    'label' => $step->label(null, $platform),
                    'state' => $position === false ? 'upcoming' : ($index < $position ? 'done' : ($index === $position ? 'current' : 'upcoming')),
                ], AppStatus::STEPS, array_keys(AppStatus::STEPS)),
                'events' => ($events->get($platform->value) ?? collect())->take(self::LIMIT)->map(fn (AppStatusEvent $event): array => [
                    'kind' => $event->kind,
                    'date' => ClientTime::format($event->created_at, $timezone),
                    'label' => $event->kind === AppStatusEvent::KIND_PROBLEM ? 'Problem reported' : $event->status->label(null, $platform),
                    'reason' => $event->reason,
                    'note' => $event->note,
                    'testLink' => $event->test_link,
                    'who' => $this->who($event, $staff),
                ])->values()->all(),
            ];
        }, $tenant->platforms()));
    }

    /** Staff see names; the client sees their own team by name and staff as "YottoCode". */
    private function who(AppStatusEvent $event, bool $staff): ?string
    {
        $user = $event->user;

        if ($user === null) {
            return null;
        }

        if ($staff) {
            return $user->name.' ('.$user->email.')';
        }

        return $user->hasRole('super_admin') ? 'YottoCode' : $user->name;
    }
}
