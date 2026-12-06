<?php

namespace App\Filament\Widgets;

use App\Enums\AppStatus;
use App\Filament\Guides\Guide;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Support\ClientTime;
use Filament\Widgets\Widget;

/**
 * Client Overview "Your app" (card 5.3): where the client's app is on its way to the stores, what
 * that means, and for "Needs your action" what staff asked them to do. Staff set it on the Client
 * form (AppStatusSettings). Shown first, above the sales tiles, to every client role.
 */
class ClientAppStatus extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 0;

    /** One small query and the first thing on the page: rendered with it, not after. */
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.client-app-status';

    public static function canView(): bool
    {
        return OverviewAccess::canSeeLiveContent();
    }

    protected function getViewData(): array
    {
        $tenant = OverviewAccess::tenant();
        $status = $tenant->appStatus();
        $position = array_search($status, AppStatus::STEPS, true);

        return [
            'status' => $status,
            'reason' => $status->needsReason() ? $tenant->app_status_reason : null,
            // Each usual step as done, current or upcoming; none is current while the client's action is needed.
            'steps' => array_map(fn (AppStatus $step, int $index): array => [
                'status' => $step,
                'state' => $position === false ? 'upcoming' : ($index < $position ? 'done' : ($index === $position ? 'current' : 'upcoming')),
            ], AppStatus::STEPS, array_keys(AppStatus::STEPS)),
            'changedAt' => ClientTime::format($tenant->app_status_changed_at, $tenant->timezoneName(), 'j M Y'),
            // Card 5.5: what the client sets up outside YottoCode before we can publish, until the app is live.
            'guides' => $status === AppStatus::Live ? [] : array_values(array_filter(
                [Guide::DeveloperAccounts, Guide::Firebase],
                fn (Guide $guide): bool => $guide->canRead(),
            )),
        ];
    }
}
