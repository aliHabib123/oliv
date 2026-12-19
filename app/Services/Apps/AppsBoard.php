<?php

namespace App\Services\Apps;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Models\AppStatusEvent;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Card 10.5: where every client's app stands, per platform, for the staff Apps page and the daily
 * stuck check. One query: each platform's state and since when are joined in SQL (its status row,
 * and where its current run of that status started, runStarts()), so the page, its tiles and its
 * filters never load a client's rows one by one.
 *
 * A platform's state is its app_platform_statuses row, or the client's overall status while it has
 * no row yet (as Tenant::platforms()). Since when: the timeline entry (app_status_events) that
 * started its current run of that status, so a new reason, test link or note in the same status
 * keeps the date; else the row's changed_at (statuses migrated in card 10.4 have no entry), else
 * when the overall status last changed, else when the client signed up.
 *
 * Counting: a tile counts clients with at least one platform in its states, so a client whose
 * platforms are in the same state counts once, and a client whose platforms differ counts in both
 * tiles (the tiles can add up to more than the number of clients).
 */
class AppsBoard
{
    public const STUCK_AFTER_DAYS = 7;

    /** Clients that never paid or closed their account have no app on its way: left out. */
    public const LEFT_OUT = ['pending_payment', 'cancelled'];

    /**
     * Tiles in order: key => label, what it holds, the states it counts, colour.
     *
     * @var array<string, array{label: string, description: string, states: list<AppStatus>, color: string}>
     */
    public const TILES = [
        'setting_up' => ['label' => 'Setting up', 'description' => 'Still doing Setup', 'states' => [AppStatus::SettingUp], 'color' => 'gray'],
        'submitted' => ['label' => 'Submitted', 'description' => 'Waiting for our review', 'states' => [AppStatus::Submitted], 'color' => 'info'],
        'reviewing' => ['label' => 'In review by YottoCode', 'description' => 'We are checking the setup', 'states' => [AppStatus::Reviewing], 'color' => 'info'],
        'building' => ['label' => 'Building', 'description' => 'We are building the app', 'states' => [AppStatus::Building], 'color' => 'info'],
        'testing' => ['label' => 'Testing', 'description' => 'Test version ready or approved', 'states' => [AppStatus::TestReady, AppStatus::Approved], 'color' => 'warning'],
        'store_review' => ['label' => 'In store review', 'description' => 'Submitted to the stores or in their review', 'states' => [AppStatus::StoreSubmitted, AppStatus::InReview], 'color' => 'info'],
        'live' => ['label' => 'Live', 'description' => 'In the App Store or Google Play', 'states' => [AppStatus::Live], 'color' => 'success'],
        'needs_action' => ['label' => 'Needs client action', 'description' => 'Waiting on the client', 'states' => [AppStatus::NeedsAction], 'color' => 'warning'],
        'rejected' => ['label' => 'Rejected', 'description' => 'Rejected by Apple or Google', 'states' => [AppStatus::Rejected], 'color' => 'danger'],
    ];

    /**
     * States a platform can be stuck in: every one but Setting up (the client's own pace) and Live
     * (the end of the road).
     *
     * @return list<AppStatus>
     */
    public static function stuckStates(): array
    {
        return array_values(array_filter(AppStatus::cases(), fn (AppStatus $status): bool => ! in_array($status, [AppStatus::SettingUp, AppStatus::Live], true)));
    }

    /**
     * Every client with an app on its way, with `{platform}_state`, `{platform}_since` and
     * `{platform}_run` (the timeline entry that started the current run of the state, 0 before the
     * timeline) per platform, and the dates last activity is read from.
     */
    public static function query(): Builder
    {
        $query = Tenant::query()
            ->whereNotIn('tenants.status', self::LEFT_OUT)
            ->select('tenants.*');

        foreach (AppPlatform::cases() as $platform) {
            $p = $platform->value;

            $query->leftJoin("app_platform_statuses as {$p}_ps", fn ($join) => $join->on("{$p}_ps.tenant_id", '=', 'tenants.id')->where("{$p}_ps.platform", '=', $p))
                ->leftJoinSub(self::runStarts(), "{$p}_run", fn ($join) => $join->on("{$p}_run.tenant_id", '=', 'tenants.id')->where("{$p}_run.platform", '=', $p))
                ->selectRaw(self::stateSql($platform)." as {$p}_state")
                ->selectRaw(self::sinceSql($platform)." as {$p}_since")
                ->selectRaw(self::runSql($platform)." as {$p}_run");
        }

        // Last activity: a timeline entry (a move, or a problem the client reported), a submission,
        // the app settings or a Home screen tab saved, or (card 10.6) a message from either side.
        return $query
            ->selectRaw('(select max(e.created_at) from app_status_events e where e.tenant_id = tenants.id) as last_timeline_at')
            ->selectRaw('(select max(s.submitted_at) from app_submissions s where s.tenant_id = tenants.id) as last_submission_at')
            ->selectRaw('(select max(c.updated_at) from app_configurations c where c.tenant_id = tenants.id) as last_settings_at')
            ->selectRaw('(select max(h.updated_at) from home_tabs h where h.tenant_id = tenants.id) as last_home_at')
            ->selectRaw('(select max(m.created_at) from client_messages m where m.tenant_id = tenants.id) as last_message_at');
    }

    /** @param  list<AppStatus>  $states  clients with at least one platform in one of them */
    public static function whereInStates(Builder $query, array $states): Builder
    {
        $values = array_map(fn (AppStatus $status): string => $status->value, $states);
        $marks = implode(', ', array_fill(0, count($values), '?'));

        return $query->where(function (Builder $query) use ($values, $marks): void {
            foreach (AppPlatform::cases() as $platform) {
                $query->orWhereRaw(self::stateSql($platform)." in ({$marks})", $values);
            }
        });
    }

    /** Clients with a platform in the same stuck state (stuckStates()) for more than STUCK_AFTER_DAYS. */
    public static function whereStuck(Builder $query, ?Carbon $now = null): Builder
    {
        $values = array_map(fn (AppStatus $status): string => $status->value, self::stuckStates());
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $cutoff = self::cutoff($now)->format('Y-m-d H:i:s');

        return $query->where(function (Builder $query) use ($values, $marks, $cutoff): void {
            foreach (AppPlatform::cases() as $platform) {
                $query->orWhere(fn (Builder $query) => $query
                    ->whereRaw(self::stateSql($platform)." in ({$marks})", $values)
                    ->whereRaw(self::sinceSql($platform).' < ?', [$cutoff]));
            }
        });
    }

    /**
     * How many clients each tile holds (see the class note on counting), and how many are stuck.
     *
     * @return array<string, int> tile key => clients, plus 'stuck'
     */
    public function counts(?Carbon $now = null): array
    {
        $counts = array_fill_keys([...array_keys(self::TILES), 'stuck'], 0);
        $tiles = array_map(fn (array $tile): array => array_map(fn (AppStatus $status): string => $status->value, $tile['states']), self::TILES);

        foreach (self::query()->toBase()->get() as $row) {
            $platforms = array_map(fn (AppPlatform $platform): array => self::platform($row, $platform, $now), AppPlatform::cases());

            foreach ($tiles as $key => $states) {
                foreach ($platforms as $platform) {
                    if (in_array($platform['status']->value, $states, true)) {
                        $counts[$key]++;
                        break;
                    }
                }
            }

            foreach ($platforms as $platform) {
                if ($platform['stuck']) {
                    $counts['stuck']++;
                    break;
                }
            }
        }

        return $counts;
    }

    /**
     * Where one platform of a row from query() (a Tenant, or a plain row) stands.
     *
     * @return array{status: AppStatus, since: Carbon, days: int, stuck: bool, run: int}
     */
    public static function platform(object $row, AppPlatform $platform, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $status = AppStatus::tryFrom((string) ($row->{$platform->value.'_state'} ?? '')) ?? AppStatus::DEFAULT;
        $since = Carbon::parse($row->{$platform->value.'_since'} ?? $now);

        return [
            'status' => $status,
            'since' => $since,
            'days' => max(0, (int) $since->diffInDays($now)),
            'stuck' => in_array($status, self::stuckStates(), true) && $since->lt(self::cutoff($now)),
            'run' => (int) ($row->{$platform->value.'_run'} ?? 0),
        ];
    }

    /** The latest of the dates query() reads for last activity; null when there is none. */
    public static function lastActivity(object $row): ?Carbon
    {
        $dates = array_filter([$row->last_timeline_at ?? null, $row->last_submission_at ?? null, $row->last_settings_at ?? null, $row->last_home_at ?? null, $row->last_message_at ?? null]);

        return $dates === [] ? null : Carbon::parse(max(array_map(fn ($date): string => Carbon::parse($date)->format('Y-m-d H:i:s'), $dates)));
    }

    /**
     * Every platform stuck right now, for the daily check: client, platform, state and since when.
     *
     * @return list<array{tenant_id: int, name: string, platform: AppPlatform, status: AppStatus, since: Carbon, days: int, run: int}>
     */
    public function stuck(?Carbon $now = null): array
    {
        $stuck = [];

        foreach (self::whereStuck(self::query(), $now)->orderBy('tenants.id')->toBase()->get() as $row) {
            foreach (AppPlatform::cases() as $platform) {
                $state = self::platform($row, $platform, $now);

                if ($state['stuck']) {
                    $stuck[] = ['tenant_id' => (int) $row->id, 'name' => (string) $row->name, 'platform' => $platform, 'status' => $state['status'], 'since' => $state['since'], 'days' => $state['days'], 'run' => $state['run']];
                }
            }
        }

        return $stuck;
    }

    private static function cutoff(?Carbon $now): Carbon
    {
        return ($now ?? Carbon::now())->copy()->subDays(self::STUCK_AFTER_DAYS);
    }

    /**
     * Per client and platform, the timeline entry that started the latest run of one status: the
     * newest move whose status differs from the entry before it, or a store reset (card 10.4: a reset
     * entry always starts over, even at Setting up). Window functions: SQLite 3.25+, MySQL 8+. One
     * pass over the status and reset entries of app_status_events, index (tenant_id, platform, id, kind).
     */
    private static function runStarts(): QueryBuilder
    {
        $entries = DB::table('app_status_events')
            ->whereIn('kind', [AppStatusEvent::KIND_STATUS, AppStatusEvent::KIND_RESET])
            ->select(['id', 'tenant_id', 'platform', 'kind', 'status', 'created_at'])
            ->selectRaw('lag(status) over (partition by tenant_id, platform order by id) as previous_status');

        $starts = DB::query()->fromSub($entries, 'e')
            ->where(fn (QueryBuilder $query) => $query->whereNull('previous_status')->orWhereColumn('previous_status', '<>', 'status')->orWhere('kind', AppStatusEvent::KIND_RESET))
            ->select(['id', 'tenant_id', 'platform', 'status', 'created_at'])
            ->selectRaw('row_number() over (partition by tenant_id, platform order by id desc) as newest');

        return DB::query()->fromSub($starts, 's')
            ->where('newest', 1)
            ->select(['id', 'tenant_id', 'platform', 'status', 'created_at']);
    }

    /** SQL: the platform's state (its row, else the client's overall status). */
    private static function stateSql(AppPlatform $platform): string
    {
        $p = $platform->value;

        return "coalesce({$p}_ps.status, tenants.app_status, '".AppStatus::DEFAULT->value."')";
    }

    /** SQL: since when the platform is in its state (see the class note). */
    private static function sinceSql(AppPlatform $platform): string
    {
        $p = $platform->value;

        return "coalesce(case when {$p}_run.status = ".self::stateSql($platform)." then {$p}_run.created_at end, {$p}_ps.changed_at, tenants.app_status_changed_at, tenants.created_at)";
    }

    /** SQL: the timeline entry that started the current run of the state; 0 when the run started before the timeline. */
    private static function runSql(AppPlatform $platform): string
    {
        $p = $platform->value;

        return "coalesce(case when {$p}_run.status = ".self::stateSql($platform)." then {$p}_run.id end, 0)";
    }
}
