<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\SubmitsApp;
use App\Filament\Pages\Setup;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupStatus;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;

/**
 * Client Overview "Setup" (card 8.2): how far the
 * client is through their Setup list, the next step, a button to the Setup page, where the one
 * list is, and "Submit my app" (card 10.3). Shown to every client role, under "Your app", until the app is live.
 */
class ClientSetupProgress extends Widget implements HasActions, HasSchemas
{
    use ChecksWidgetAccess;
    use InteractsWithActions;
    use InteractsWithSchemas;

    // Card 10.3: "Submit my app" under the progress.
    use SubmitsApp;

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
