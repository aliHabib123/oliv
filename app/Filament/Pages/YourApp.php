<?php

namespace App\Filament\Pages;

use App\Enums\AppStatus;
use App\Filament\Concerns\AnswersTestVersion;
use App\Filament\Guides\Guide;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\ClientRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AppTracking;
use App\Services\TestVersionFeedback;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

/**
 * "Your app" (card 10.11): where the client's app is on its way to the App Store and Google Play,
 * written for the client. A headline of where it is and whose turn it is; one timeline of the nine
 * steps in three phases (AppTracking), as one "iOS and Android" timeline or a tab per platform; the
 * current step opened up with what is happening, what comes next, the usual time and the client's
 * action (test version: Approve / Report a problem, AnswersTestVersion; Needs your action: the
 * reason and Reply; Rejected: the store's reason and what we do next); a side panel with open
 * requests, Message us, the account guides and the optional Store listing; "Full history" closed.
 *
 * Every client role sees it (as the Overview's summary); staff are sent to the Clients list and
 * keep the platforms on the Client form (AppStatusSettings). The sidebar item has a dot when the
 * client has something to do. Status emails link here (AppStatusChanged).
 */
class YourApp extends Page
{
    use AnswersTestVersion;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?string $slug = 'your-app';

    /** Card 10.12: "Progress" in the "Your app" group, after Setup and before Store listing. */
    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::YOUR_APP;

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.your-app';

    /** Card 10.12: the sidebar says "Progress" under the "Your app" group; the page title stays "Your app". */
    public static function getNavigationLabel(): string
    {
        return __('app_status.tracking.nav_label');
    }

    public function getTitle(): string
    {
        return __('app_status.tracking.title');
    }

    public function getSubheading(): ?string
    {
        return __('app_status.tracking.subheading');
    }

    /** Staff open it too, to be sent to the Clients list (as on every client page); they never see it. */
    public static function canAccess(): bool
    {
        return NavigationGroups::isStaff() || OverviewAccess::canSeeLiveContent();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return OverviewAccess::canSeeLiveContent();
    }

    public function mount(): void
    {
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());
        }
    }

    /**
     * A dot when the client has something to do: a test version to answer (owner and admins), our
     * Needs your action, or a request from us that isn't answered yet.
     */
    public static function getNavigationBadge(): ?string
    {
        return self::clientHasSomethingToDo() ? '●' : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return self::clientHasSomethingToDo() ? __('app_status.tracking.nav_badge') : null;
    }

    public static function clientHasSomethingToDo(): bool
    {
        return OverviewAccess::canSeeLiveContent() && self::somethingToDoFor(auth()->user());
    }

    /**
     * Worked out once per request and user (the sidebar asks for the badge and its tooltip on every
     * page), from the client the signed-in user already has loaded.
     */
    private static function somethingToDoFor(User $user): bool
    {
        return once(function () use ($user): bool {
            $tenant = $user->tenant;

            if (! $tenant instanceof Tenant) {
                return false;
            }

            return AppTracking::clientHasSomethingToDo($tenant, TestVersionFeedback::mayAnswer($user, $tenant))
                || ClientRequest::open()->where('tenant_id', $tenant->id)->exists();
        });
    }

    protected function getViewData(): array
    {
        if (! OverviewAccess::canSeeLiveContent()) {
            return ['app' => null];
        }

        $tenant = OverviewAccess::tenant();
        $mayAnswer = TestVersionFeedback::mayAnswer(auth()->user(), $tenant);
        $live = $tenant->appStatus() === AppStatus::Live;

        return [
            'app' => app(AppTracking::class)->forClient($tenant, $mayAnswer),
            'mayAnswer' => $mayAnswer,
            'requests' => ClientRequest::open()->where('tenant_id', $tenant->id)->orderBy('id')->get(),
            // Card 5.5: what the client sets up outside YottoCode before we can publish, until the app is live.
            'guides' => $live ? [] : array_values(array_filter(
                [Guide::DeveloperAccounts, Guide::Firebase],
                fn (Guide $guide): bool => $guide->canRead(),
            )),
            // Card 10.9: optional, for the roles that may edit it.
            'storeListing' => StoreListing::canAccess() ? StoreListing::getUrl() : null,
            'setupUrl' => Setup::shownToClient() ? Setup::getUrl() : null,
            'messagesUrl' => Messages::getUrl(),
        ];
    }
}
