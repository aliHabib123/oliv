<?php

namespace App\Filament\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Limits a query to the signed-in user's client. The panel does not use Filament tenancy,
 * so filament()->getTenant() is always null and must never be relied on for scoping.
 *
 * Staff (super_admin) see every client. Anyone else sees only rows of their own client,
 * and nothing at all when their account is not linked to a client.
 */
final class ScopesToClient
{
    public static function apply(Builder $query, string $column = 'tenant_id'): Builder
    {
        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasRole('super_admin')) {
            return $query;
        }

        if ($user->tenant_id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($query->qualifyColumn($column), $user->tenant_id);
    }

    /** The signed-in user's client id, or null for staff and unlinked accounts. */
    public static function tenantId(): ?int
    {
        $user = auth()->user();

        return $user && ! $user->hasRole('super_admin') && $user->tenant_id !== null
            ? (int) $user->tenant_id
            : null;
    }

    /** Client users must create records for their own client; abort when they have none. */
    public static function ownTenantIdOrAbort(): int
    {
        $tenantId = auth()->user()?->tenant_id;

        abort_if($tenantId === null, 403, 'Your account isn\'t linked to a client.');

        return (int) $tenantId;
    }
}
