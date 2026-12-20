<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Setup;
use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStatus;
use Filament\Widgets\Widget;

/**
 * Card 8.2: once the app has moved past Setting up the portal never locks again, so a critical
 * step that breaks later (a disconnected store, a missing icon file) is shown here, first on the
 * Overview, with what is wrong and the button that fixes it.
 *
 * Card 9.5: also a switched-on payment provider shown in none of the client's countries, at any
 * app status (PaymentGatewayResource::countryNotices()).
 */
class ClientSetupAttention extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = -1;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.client-setup-attention';

    public static function canView(): bool
    {
        return OverviewAccess::canSeeLiveContent() && (self::broken() !== [] || PaymentGatewayResource::countryNotices(OverviewAccess::tenant()) !== []);
    }

    /** @return list<array<string, mixed>> critical steps not done, once the app is past Setting up */
    public static function broken(): array
    {
        $tenant = OverviewAccess::tenant();

        // Card 10.4: on the first setup the steps are simply to do (SetupLock); after it, a broken one needs attention.
        if ($tenant->inFirstSetup()) {
            return [];
        }

        return array_values(array_filter(
            app(SetupChecklist::class)->steps($tenant),
            fn (array $step): bool => $step['critical'] && $step['status'] !== SetupStatus::Done,
        ));
    }

    protected function getViewData(): array
    {
        $tenant = OverviewAccess::tenant();

        $editing = app(SetupEditing::class);

        return [
            'steps' => array_map(function (array $step) use ($tenant, $editing): array {
                $access = $editing->access($tenant, $step['key']);

                return [
                    ...$step,
                    // Card 10.12: a step sent to YottoCode is fixed by asking us (the store: by connecting it again).
                    'action' => Setup::opens($access, $step)
                        ? Setup::action($step['key'], $tenant, $step['status'])
                        : ['url' => $access->askUrl(), 'label' => 'Ask for a change', 'external' => false],
                ];
            }, self::broken()),
            'notices' => PaymentGatewayResource::countryNotices($tenant),
            'setupUrl' => Setup::shownToClient() ? Setup::getUrl() : null,
        ];
    }
}
