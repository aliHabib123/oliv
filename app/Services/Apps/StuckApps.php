<?php

namespace App\Services\Apps;

use App\Models\Tenant;
use App\Services\StaffAlerts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Card 10.5: the daily stuck check (apps:check-stuck). Staff get one bell notification
 * (StaffAlerts::appsStuck()) per client with a platform in the same state for more than
 * AppsBoard::STUCK_AFTER_DAYS days (Setting up and Live never count). Each run of a state is
 * reported once (app_stuck_notices, keyed on the timeline entry that started it), however long it
 * stays and whatever reason or link staff change in it; leaving the state and coming back to it
 * later is a new run.
 */
class StuckApps
{
    public function __construct(private AppsBoard $board, private StaffAlerts $alerts) {}

    /** @return int how many clients staff were told about */
    public function check(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $told = 0;

        foreach (collect($this->board->stuck($now))->groupBy('tenant_id') as $tenantId => $platforms) {
            // Only platforms not reported yet in this state: a new row means a new notice.
            $new = $platforms->filter(fn (array $stuck): bool => DB::table('app_stuck_notices')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'platform' => $stuck['platform']->value,
                'status' => $stuck['status']->value,
                'run_event_id' => $stuck['run'],
                'since' => $stuck['since']->format('Y-m-d H:i:s'),
                'created_at' => $now,
            ]) > 0)->values()->all();

            if ($new !== [] && ($tenant = Tenant::find($tenantId)) !== null) {
                $this->alerts->appsStuck($tenant, $new);
                $told++;
            }
        }

        return $told;
    }
}
