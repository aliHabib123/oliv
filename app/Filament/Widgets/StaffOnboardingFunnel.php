<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Overview\StaffOverview;
use Filament\Widgets\Widget;

/** Staff Overview onboarding funnel (card 3.3): how many clients reached each step. */
class StaffOnboardingFunnel extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 2;

    protected string $view = 'filament.widgets.staff-onboarding-funnel';

    public static function canView(): bool
    {
        return OverviewAccess::isStaff();
    }

    protected function getViewData(): array
    {
        return ['funnel' => app(StaffOverview::class)->funnel()];
    }
}
