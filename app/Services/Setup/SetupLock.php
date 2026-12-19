<?php

namespace App\Services\Setup;

use App\Filament\Pages\Extras;
use App\Filament\Pages\Settings\Branding;
use App\Filament\Pages\Settings\StoreDetails;
use App\Filament\Pages\Setup;
use App\Filament\Pages\SetupGuides;
use App\Filament\Widgets\Concerns\OverviewAccess;

/**
 * Card 8.2: until the client's critical setup steps are done (SetupChecklist::criticalComplete()),
 * the rest of the portal waits. Open while locked: Setup, the pages Setup's buttons open (Branding,
 * Store details with the categories, the setup guides), Extras (billing), Messages, sign-in and sign-out. The onboarding wizard,
 * Shopify reconnect and billing live outside the panel and are never locked. Staff never are.
 *
 * Enforced on the server by RequireSetupFirst; the sidebar shows the other items disabled
 * (SetupLockedNavigation).
 */
final class SetupLock
{
    public const MESSAGE = 'Finish setup first';

    /** Panel routes that stay open while setup is locked. */
    public const OPEN_ROUTES = [
        'filament.admin.pages.setup',
        'filament.admin.pages.branding',
        'filament.admin.pages.store-details',
        'filament.admin.pages.guides',
        // Billing: buying extras is never held back by setup.
        'filament.admin.pages.extras',
        // Card 10.6: the client can always write to us, and answer our requests.
        'filament.admin.pages.messages',
        'filament.admin.auth.*',
    ];

    /**
     * Whether the signed-in user is held on Setup: a client user (not staff) whose app is still
     * on its first setup (Tenant::inFirstSetup()) and whose critical steps aren't all done. Once the
     * app is submitted (or later) the portal never locks again, also when a platform is sent back; a step that breaks shows as needing attention on
     * Setup and on the Overview (ClientSetupAttention). Decided once per request.
     */
    public static function isLocked(): bool
    {
        $request = request();
        $key = 'setup.locked.'.(auth()->id() ?? 'guest');

        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, Setup::shownToClient()
                && OverviewAccess::tenant()->inFirstSetup()
                && ! app(SetupChecklist::class)->criticalComplete(OverviewAccess::tenant()));
        }

        return (bool) $request->attributes->get($key);
    }

    /** Whether a portal link stays usable while locked (compared by path). */
    public static function opensWhileLocked(?string $url): bool
    {
        if ($url === null) {
            return false;
        }

        $path = fn (string $url): string => rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        foreach ([Setup::getUrl(), Branding::getUrl(), StoreDetails::getUrl(), SetupGuides::getUrl(), Extras::getUrl()] as $open) {
            if ($path($url) === $path($open)) {
                return true;
            }
        }

        return false;
    }
}
