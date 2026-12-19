<?php

namespace App\Services\Apps;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Card 10.5: the daily stuck check (apps:check-stuck). Every staff user (super_admin) gets one bell
 * notification per client with a platform in the same state for more than
 * AppsBoard::STUCK_AFTER_DAYS days (Setting up and Live never count). Each platform's state is
 * reported once (app_stuck_notices), however long it stays; leaving the state and coming back to it
 * later is a new state.
 */
class StuckApps
{
    public function __construct(private AppsBoard $board) {}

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
                'since' => $stuck['since']->format('Y-m-d H:i:s'),
                'created_at' => $now,
            ]) > 0)->values()->all();

            if ($new !== [] && ($tenant = Tenant::find($tenantId)) !== null) {
                $this->tellStaff($tenant, $new);
                $told++;
            }
        }

        return $told;
    }

    /** @param  list<array{platform: AppPlatform, status: AppStatus, days: int}>  $stuck */
    private function tellStaff(Tenant $tenant, array $stuck): void
    {
        $lines = array_map(
            fn (array $item): string => sprintf('%s has been at "%s" for %d days', $item['platform']->label('en'), $item['status']->label('en', $item['platform']), $item['days']),
            $stuck,
        );

        Log::info('Apps stuck in the same state', ['tenant_id' => $tenant->id, 'stuck' => $lines]);

        try {
            Notification::make()
                ->title("App stuck: {$tenant->name}")
                ->body(implode('. ', $lines).'. Move it on, or ask the client what is holding it up.')
                ->warning()
                ->actions([
                    Action::make('openClient')
                        ->label('Open client')
                        ->url(TenantResource::getUrl('edit', ['record' => $tenant], panel: 'admin'))
                        ->markAsRead(),
                ])
                ->sendToDatabase(User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->get());
        } catch (\Throwable $e) {
            Log::error('Stuck apps: could not notify staff', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);
        }
    }
}
