<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Setup;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Filament\Widgets\Widget;

/**
 * Client Overview "Setup" (card 8.2, replacing card 5.4's Ready to publish lines): how far the
 * client is through their Setup list, the next step, and a button to the Setup page, where the one
 * list is. Shown to every client role, under "Your app", until the app is live.
 */
class ClientSetupProgress extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.client-setup-progress';

    public static function canView(): bool
    {
        return Setup::shownToClient();
    }

    protected function getViewData(): array
    {
        $steps = app(SetupChecklist::class)->steps(OverviewAccess::tenant());
        $next = array_values(array_filter($steps, fn (array $step): bool => $step['current']))[0] ?? null;

        return [
            'done' => count(array_filter($steps, fn (array $step): bool => $step['status'] === SetupStatus::Done)),
            'total' => count($steps),
            'next' => $next,
            'url' => Setup::getUrl(),
        ];
    }
}
