<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\HomeScreen;
use App\Filament\Pages\WelcomeScreens;
use App\Filament\Widgets\Concerns\ChecksWidgetAccess;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Services\Overview\ClientOverview;
use App\Support\ClientTime;
use Filament\Widgets\Widget;

/**
 * Client Overview "Live now / Coming up" (card 3.3): scheduled Home screen content that is
 * showing (with its end date) or starts soon, the announcement bar and welcome screens.
 */
class ClientLiveContent extends Widget
{
    use ChecksWidgetAccess;

    protected static ?int $sort = 3;

    protected string $view = 'filament.widgets.client-live-content';

    public static function canView(): bool
    {
        return OverviewAccess::canSeeLiveContent();
    }

    /** Editor link for a Home screen tab, or null when this user can't open the editor. */
    public static function homeScreenUrl(?string $tabHandle = null): ?string
    {
        if (! HomeScreen::canAccess()) {
            return null;
        }

        return HomeScreen::getUrl($tabHandle === null ? [] : ['tab' => $tabHandle]);
    }

    public static function welcomeScreensUrl(): ?string
    {
        return WelcomeScreens::canAccess() ? WelcomeScreens::getUrl() : null;
    }

    /** "28 Nov, 18:00": a stored UTC time in the client's time zone (as in the Home screen editor). */
    public static function when(?string $iso, string $timezone): ?string
    {
        return ClientTime::format($iso, $timezone, 'j M, H:i');
    }

    protected function getViewData(): array
    {
        $tenant = OverviewAccess::tenant();
        $timezone = $tenant->timezoneName();

        return [
            'content' => app(ClientOverview::class)->liveContent($tenant),
            'comingUpDays' => ClientOverview::COMING_UP_DAYS,
            'timezone' => $timezone,
            'timezoneLabel' => ClientTime::label($timezone),
        ];
    }
}
