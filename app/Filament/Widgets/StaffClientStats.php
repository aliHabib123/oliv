<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Overview\StaffOverview;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Staff Overview client tiles (card 3.3): total, live, in onboarding, suspended. */
class StaffClientStats extends StatsOverviewWidget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected int|array|null $columns = ['md' => 2, 'xl' => 4];

    public static function canView(): bool
    {
        return OverviewAccess::isStaff();
    }

    protected function getHeading(): ?string
    {
        return 'Clients';
    }

    protected function getStats(): array
    {
        $counts = app(StaffOverview::class)->clientCounts();

        return [
            Stat::make('All clients', number_format($counts['total']))
                ->description('Every client account')
                ->extraAttributes(['data-tile' => 'total']),
            Stat::make('Live', number_format($counts['live']))
                ->description('Onboarding done and subscription active')
                ->color('success')
                ->extraAttributes(['data-tile' => 'live']),
            Stat::make('In onboarding', number_format($counts['onboarding']))
                ->description('Paid, setup not finished')
                ->color('info')
                ->extraAttributes(['data-tile' => 'onboarding']),
            Stat::make('Suspended', number_format($counts['suspended']))
                ->description('Suspended by staff')
                ->color($counts['suspended'] > 0 ? 'danger' : 'gray')
                ->extraAttributes(['data-tile' => 'suspended']),
        ];
    }
}
