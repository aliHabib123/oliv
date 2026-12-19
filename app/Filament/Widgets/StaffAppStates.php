<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Apps;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Apps\AppsBoard;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Card 10.5: the Apps page tiles. Clients per state (AppsBoard::TILES; a client counts once per
 * tile, in each tile one of its platforms is in) and clients stuck more than 7 days; each tile
 * opens the list filtered to it. Shown on the Apps page only (the Overview lists its own widgets).
 */
class StaffAppStates extends StatsOverviewWidget
{
    use ChecksWidgetAccess;

    protected ?string $pollingInterval = null;

    protected int|array|null $columns = ['md' => 3, 'xl' => 5];

    public static function canView(): bool
    {
        return OverviewAccess::isStaff();
    }

    protected function getStats(): array
    {
        $counts = app(AppsBoard::class)->counts();
        $stats = [];

        foreach (AppsBoard::TILES as $key => $tile) {
            $stats[] = Stat::make($tile['label'], number_format($counts[$key]))
                ->description($tile['description'])
                ->color($counts[$key] > 0 ? $tile['color'] : 'gray')
                ->url(Apps::getUrl(['filters' => ['state' => ['value' => $key]]]))
                ->extraAttributes(['data-tile' => $key]);
        }

        $stats[] = Stat::make('Stuck more than '.AppsBoard::STUCK_AFTER_DAYS.' days', number_format($counts['stuck']))
            ->description('Same state for over a week')
            ->color($counts['stuck'] > 0 ? 'danger' : 'gray')
            ->url(Apps::getUrl(['filters' => ['stuck' => ['isActive' => true]]]))
            ->extraAttributes(['data-tile' => 'stuck']);

        return $stats;
    }
}
