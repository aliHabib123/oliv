<?php

namespace App\Filament\Navigation;

/**
 * Sidebar groups (card 2.3). Clients and staff see different groups because every
 * page and resource only registers navigation for its own audience; Filament hides
 * a group with no items, so one ordered list serves both sidebars.
 *
 * Client: Overview · Messages · Your app · Storefront · Marketing · Insights · Settings
 * Staff:  Overview · Clients · Content library · Billing · System
 */
final class NavigationGroups
{
    // Client
    /** Card 10.12: Setup, Progress (the "Your app" tracking page) and Store listing, first among the groups. */
    public const YOUR_APP = 'Your app';

    public const STOREFRONT = 'Storefront';

    public const MARKETING = 'Marketing';

    public const INSIGHTS = 'Insights';

    public const SETTINGS = 'Settings';

    // Staff
    public const CONTENT_LIBRARY = 'Content library';

    public const BILLING = 'Billing';

    public const SYSTEM = 'System';

    /**
     * @return list<string>
     */
    public static function ordered(): array
    {
        return [
            self::YOUR_APP,
            self::STOREFRONT,
            self::MARKETING,
            self::INSIGHTS,
            self::SETTINGS,
            self::CONTENT_LIBRARY,
            self::BILLING,
            self::SYSTEM,
        ];
    }

    public static function isStaff(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    /** Signed-in user who is not staff (owner, admin, ...). */
    public static function isClient(): bool
    {
        $user = auth()->user();

        return $user !== null && ! $user->hasRole('super_admin');
    }
}
