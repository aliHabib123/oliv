<?php

namespace App\Services;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppPlatformStatus;
use App\Models\AppStatusEvent;
use App\Models\SetupReopening;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Setup\SetupChecklist;
use App\Support\ClientTime;
use Illuminate\Support\Collection;

/**
 * Card 10.11: the client's app as the "Your app" page and the Overview summary show it. One track
 * ("iOS and Android") while both platforms stand at the same step with the same status and reason,
 * one track per platform once they differ. Each track has the nine usual steps in three phases
 * (AppStatus::PHASES) as done (date, who), current or upcoming; a side state (Needs your action,
 * Rejected) keeps the step the platform had reached as its current one. Above them: one headline
 * of where the app is and whose turn it is (for an editor, a test version waits on the owner or an admin). Below: every change, newest first. Words come from
 * lang/{en,ar}/app_status.php; dates in the client's time zone; staff show as "YottoCode".
 */
class AppTracking
{
    /** Entries kept in "Full history". */
    public const HISTORY_LIMIT = 100;

    public function __construct(private AppTimeline $timeline) {}

    /**
     * @return array{headline: string, turn: string, changedAt: ?string, combined: bool, selected: string, tracks: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    public function forClient(Tenant $tenant, bool $mayAnswerTests = true): array
    {
        $timezone = $tenant->timezoneName();
        $rows = $tenant->platforms();
        $events = AppStatusEvent::with('user.roles')
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(500)
            ->get();
        $byPlatform = $events->groupBy(fn (AppStatusEvent $event): string => $event->platform->value);

        $positions = [];

        foreach ($rows as $key => $row) {
            $positions[$key] = $this->position($row, $byPlatform->get($key) ?? collect());
        }

        [$ios, $android] = [$rows[AppPlatform::Ios->value], $rows[AppPlatform::Android->value]];
        $combined = $ios->status === $android->status
            && $ios->reason === $android->reason
            && $positions[AppPlatform::Ios->value] === $positions[AppPlatform::Android->value];

        $groups = $combined ? ['both' => array_values($rows)] : array_map(fn (AppPlatformStatus $row): array => [$row], $rows);
        $tracks = [];

        foreach ($groups as $key => $members) {
            $tracks[] = $this->track((string) $key, $members, $positions[$members[0]->platform->value], $byPlatform, $timezone, $mayAnswerTests);
        }

        $lead = $this->lead($tracks);
        $changed = collect($rows)->map(fn (AppPlatformStatus $row) => $row->changed_at)->filter()->max();

        return [
            'headline' => $lead['turn'] === 'owner'
                ? ($lead['platform'] ? __('app_status.tracking.waiting_owner_platform', ['platform' => $lead['platform']->label()]) : __('app_status.tracking.waiting_owner'))
                : $lead['status']->text('headline', $lead['platform']),
            'turn' => $lead['turn'],
            'changedAt' => ClientTime::format($changed, $timezone, 'j M Y'),
            'combined' => $combined,
            'selected' => (collect($tracks)->firstWhere('turn', 'client') ?? collect($tracks)->firstWhere('turn', 'owner') ?? $tracks[0])['key'],
            'tracks' => $tracks,
            'history' => $this->history($tenant, $events, $timezone),
        ];
    }

    /**
     * Every change, newest first: the platforms' events and (card 10.12) the Setup steps YottoCode
     * reopened after the app was sent, and their closing again.
     *
     * @param  Collection<int, AppStatusEvent>  $events  newest first
     * @return list<array<string, mixed>>
     */
    private function history(Tenant $tenant, Collection $events, string $timezone): array
    {
        $entries = $events->take(self::HISTORY_LIMIT)->map(fn (AppStatusEvent $event): array => [
            'at' => $event->created_at,
            'kind' => $event->kind,
            'platform' => $event->platform->label(),
            'label' => match ($event->kind) {
                AppStatusEvent::KIND_PROBLEM => __('app_status.tracking.problem_reported'),
                AppStatusEvent::KIND_RESET => __('app_status.tracking.store_reset'),
                default => $event->status->label(null, $event->platform),
            },
            'date' => ClientTime::format($event->created_at, $timezone),
            'who' => $this->timeline->who($event, staff: false),
            'reason' => $event->reason,
            'note' => $event->kind === AppStatusEvent::KIND_RESET ? null : $event->note,
            'testLink' => $event->test_link,
        ]);

        $titles = fn (?array $steps): string => implode(', ', array_map(fn (string $step): string => SetupChecklist::title($step), $steps ?? []));
        $who = fn (?User $user): ?string => $user === null ? null : ($user->hasRole('super_admin') ? 'YottoCode' : $user->name);
        $both = __('app_status.tracking.both');

        // Newest first, as the events: a closing before its reopening.
        foreach (SetupReopening::with(['opener.roles', 'closer.roles'])->where('tenant_id', $tenant->id)->latest('id')->limit(self::HISTORY_LIMIT)->get() as $reopening) {
            if ($reopening->closed_at !== null) {
                $entries->push([
                    'at' => $reopening->closed_at,
                    'kind' => 'setup_closed',
                    'platform' => $both,
                    'label' => __('app_status.tracking.setup_closed', ['steps' => $titles($reopening->steps)]),
                    'date' => ClientTime::format($reopening->closed_at, $timezone),
                    'who' => $who($reopening->closer),
                    'reason' => null,
                    'note' => trim(__('app_status.tracking.setup_closed_reasons.'.$reopening->closed_reason)
                        .($reopening->changed_steps ? ' '.__('app_status.tracking.setup_changed', ['steps' => $titles($reopening->changed_steps)]) : '')),
                    'testLink' => null,
                ]);
            }

            $entries->push([
                'at' => $reopening->created_at,
                'kind' => 'setup_reopened',
                'platform' => $both,
                'label' => __('app_status.tracking.setup_reopened', ['steps' => $titles($reopening->steps)]),
                'date' => ClientTime::format($reopening->created_at, $timezone),
                'who' => $who($reopening->opener),
                'reason' => $reopening->reason,
                'note' => null,
                'testLink' => null,
            ]);
        }

        // Newest first; at the same moment, in the order added (each list is newest first).
        return $entries->values()
            ->map(fn (array $entry, int $index): array => [...$entry, 'order' => $index])
            ->sort(fn (array $a, array $b): int => [$b['at']?->getTimestamp() ?? 0, $a['order']] <=> [$a['at']?->getTimestamp() ?? 0, $b['order']])
            ->take(self::HISTORY_LIMIT)
            ->map(fn (array $entry): array => array_diff_key($entry, ['at' => true, 'order' => true]))
            ->values()
            ->all();
    }

    /**
     * Whether the client has something to do on their app: a test version for the owner or an
     * admin to answer, or something we asked for (Needs your action). The sidebar dot (with open
     * requests, which YourApp adds).
     */
    public static function clientHasSomethingToDo(Tenant $tenant, bool $mayAnswerTests): bool
    {
        foreach ($tenant->platforms() as $row) {
            if ($row->status === AppStatus::NeedsAction || ($mayAnswerTests && $row->status === AppStatus::TestReady)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The usual step a platform stands at: its status, or for a side state the last usual step it
     * reached before (Setting up when there is none).
     *
     * @param  Collection<int, AppStatusEvent>  $events  the platform's events, newest first
     */
    private function position(AppPlatformStatus $row, Collection $events): int
    {
        $index = array_search($row->status, AppStatus::STEPS, true);

        if ($index !== false) {
            return $index;
        }

        $last = $events->first(fn (AppStatusEvent $event): bool => $event->kind !== AppStatusEvent::KIND_PROBLEM
            && in_array($event->status, AppStatus::STEPS, true));

        return $last === null ? 0 : (int) array_search($last->status, AppStatus::STEPS, true);
    }

    /**
     * @param  list<AppPlatformStatus>  $members  one platform, or both when they stand together
     * @param  bool  $mayAnswerTests  the signed-in user answers test versions (owner, admin); else it is "owner"'s turn
     * @param  Collection<string, Collection<int, AppStatusEvent>>  $byPlatform
     * @return array<string, mixed>
     */
    private function track(string $key, array $members, int $position, Collection $byPlatform, string $timezone, bool $mayAnswerTests): array
    {
        $first = $members[0];
        $status = $first->status;
        $platform = count($members) === 1 ? $first->platform : null;
        $side = $status->needsReason();
        $reached = $this->reached($members, $byPlatform);

        $phases = [];

        foreach (AppStatus::PHASES as $phase => $steps) {
            $phases[] = [
                'key' => $phase,
                'label' => __("app_status.tracking.phases.{$phase}"),
                'steps' => array_map(function (AppStatus $step) use ($position, $platform, $reached, $timezone): array {
                    $index = (int) array_search($step, AppStatus::STEPS, true);
                    $event = $reached[$step->value] ?? null;

                    return [
                        'status' => $step,
                        'number' => $index + 1,
                        'label' => $step->label(null, $platform),
                        'state' => $index < $position ? 'done' : ($index === $position ? 'current' : 'upcoming'),
                        'date' => $index <= $position && $event ? ClientTime::format($event->created_at, $timezone, 'j M Y') : null,
                        'who' => $index < $position && $event ? $this->timeline->who($event, staff: false) : null,
                        'line' => $step->text('upcoming', $platform),
                    ];
                }, $steps),
            ];
        }

        // Staff's note with the change that brought the platform to where it is now.
        $latest = ($byPlatform->get($first->platform->value) ?? collect())
            ->first(fn (AppStatusEvent $event): bool => $event->kind === AppStatusEvent::KIND_STATUS);
        $current = AppStatus::STEPS[$position];

        return [
            'key' => $key,
            'label' => $platform?->label() ?? __('app_status.tracking.both'),
            'platform' => $platform,
            'platforms' => array_map(fn (AppPlatformStatus $row): array => [
                'platform' => $row->platform,
                'label' => $row->platform->label(),
                'testLink' => $row->status === AppStatus::TestReady ? $row->test_link : null,
            ], $members),
            'status' => $status,
            'statusLabel' => $status->label(null, $platform),
            'side' => $side,
            'reason' => $side ? $first->reason : null,
            'note' => $latest?->status === $status ? $latest->note : null,
            // A test version is the owner's or an admin's to answer: for anyone else it waits on them.
            'turn' => $status === AppStatus::TestReady && ! $mayAnswerTests ? 'owner' : $status->turn(),
            'position' => $position,
            'stepNumber' => $position + 1,
            'stepCount' => count(AppStatus::STEPS),
            'currentStep' => $current->label(null, $platform),
            'phases' => $phases,
            'now' => $status->description(),
            'next' => $status->text('next', $platform),
            'usual' => $side ? null : $status->text('usual', $platform),
            'nextLine' => match (true) {
                $side => $status->text('next', $platform),
                $position + 1 < count(AppStatus::STEPS) => __('app_status.tracking.next_line', ['step' => AppStatus::STEPS[$position + 1]->label(null, $platform)]),
                default => null,
            },
        ];
    }

    /**
     * When each usual step was last reached in the platform's current run (since it was last at
     * Setting up), as the event that moved it there; for two platforms, the later of the two.
     *
     * @param  list<AppPlatformStatus>  $members
     * @param  Collection<string, Collection<int, AppStatusEvent>>  $byPlatform
     * @return array<string, AppStatusEvent>
     */
    private function reached(array $members, Collection $byPlatform): array
    {
        $reached = [];

        foreach ($members as $row) {
            $run = [];

            foreach ($byPlatform->get($row->platform->value) ?? [] as $event) {
                if ($event->kind === AppStatusEvent::KIND_PROBLEM) {
                    continue;
                }

                $run[$event->status->value] ??= $event;

                // Newest first: the run started at the last Setting up (sent back or a store reset).
                if ($event->status === AppStatus::SettingUp) {
                    break;
                }
            }

            foreach ($run as $value => $event) {
                if (! isset($reached[$value]) || $event->id > $reached[$value]->id) {
                    $reached[$value] = $event;
                }
            }
        }

        return $reached;
    }

    /**
     * The track the headline speaks for: one where it's the user's turn, else one waiting for their
     * account owner, else a rejected one, else the one furthest behind.
     *
     * @param  list<array<string, mixed>>  $tracks
     * @return array<string, mixed>
     */
    private function lead(array $tracks): array
    {
        return collect($tracks)->firstWhere('turn', 'client')
            ?? collect($tracks)->firstWhere('turn', 'owner')
            ?? collect($tracks)->first(fn (array $track): bool => $track['status'] === AppStatus::Rejected)
            ?? collect($tracks)->sortBy('position')->first();
    }
}
