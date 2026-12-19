<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ClientAppStatus;
use App\Filament\Widgets\ClientLiveContent;
use App\Filament\Widgets\ClientOrdersChart;
use App\Filament\Widgets\ClientSalesStats;
use App\Filament\Widgets\ClientSetupAttention;
use App\Filament\Widgets\ClientSetupProgress;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Filament\Widgets\StaffClientsNeedingAttention;
use App\Filament\Widgets\StaffClientStats;
use App\Filament\Widgets\StaffOnboardingFunnel;
use App\Services\Overview\ClientOverview;
use BackedEnum;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;

/**
 * "Overview" in both sidebars (the brief's name for the landing page), card 3.3.
 *
 * Clients: their app's status (card 5.3) and Setup progress (card 8.2, which took over card 5.4's checklist), sales tiles with a 7 / 30 day switch, app orders per day,
 * live content.
 * Staff: client tiles, onboarding funnel, clients needing attention.
 *
 * The cart and checkout widgets that used to show here (every discovered widget) stay on
 * Insights → Cart & checkout.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Overview';

    protected static ?int $navigationSort = -2;

    public function getWidgets(): array
    {
        if (OverviewAccess::isStaff()) {
            return [StaffClientStats::class, StaffOnboardingFunnel::class, StaffClientsNeedingAttention::class];
        }

        return [ClientSalesStats::class, ClientOrdersChart::class, ClientLiveContent::class];
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                ToggleButtons::make('period')
                    ->hiddenLabel()
                    ->options(array_combine(
                        array_map('strval', ClientOverview::PERIODS),
                        array_map(fn (int $days): string => "Last {$days} days", ClientOverview::PERIODS),
                    ))
                    ->default((string) ClientOverview::PERIODS[0])
                    ->inline()
                    ->grouped()
                    ->extraAttributes(['class' => 'yc-overview-period']),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            // The app's status and Setup progress come first, above the period switch.
            Grid::make($this->getColumns())
                ->schema(fn (): array => $this->getWidgetsSchemaComponents([ClientSetupAttention::class, ClientAppStatus::class, ClientSetupProgress::class])),
            // The period switch only drives the sales tiles.
            ...(OverviewAccess::canSeeSales() ? [$this->getFiltersFormContentComponent()] : []),
            $this->getWidgetsContentComponent(),
        ]);
    }
}
