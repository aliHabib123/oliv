<?php

namespace App\Filament\Widgets\Concerns;

use App\Models\Tenant;

/**
 * Who sees which Overview widget (card 3.3), using the portal's existing role rules:
 * sales numbers follow Insights (owner and admin), live content is shown to every
 * client role, staff widgets to super_admin only. A client always sees their own client.
 */
final class OverviewAccess
{
    /** Owner or admin of a client (the roles that open Insights → Cart & checkout). */
    public static function canSeeSales(): bool
    {
        $user = auth()->user();

        return $user !== null
            && ! $user->hasRole('super_admin')
            && $user->tenant_id !== null
            && $user->hasAnyRole(['owner', 'admin']);
    }

    /** Any client user linked to a client. */
    public static function canSeeLiveContent(): bool
    {
        $user = auth()->user();

        return $user !== null
            && ! $user->hasRole('super_admin')
            && $user->tenant_id !== null
            && $user->hasAnyRole(['owner', 'admin', 'editor']);
    }

    public static function isStaff(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    /** The signed-in client user's own client; never another one. */
    public static function tenant(): Tenant
    {
        $tenantId = auth()->user()?->tenant_id;

        abort_if($tenantId === null || self::isStaff(), 403);

        return Tenant::findOrFail($tenantId);
    }
}
