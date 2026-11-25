<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;

/**
 * Clients (Tenant records). Staff manage every client. A client's owner or admin may open and
 * update their own record; what they may change on it is limited in TenantResource::form()
 * (no status, no Shopify secrets). Only staff create or delete clients, one by one or in bulk.
 */
class TenantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('super_admin');
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $this->isStaff($user) || $this->ownsClient($user, $tenant);
    }

    public function create(User $user): bool
    {
        return $this->isStaff($user);
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $this->isStaff($user) || $this->ownsClient($user, $tenant);
    }

    public function delete(User $user, Tenant $tenant): bool
    {
        return $this->isStaff($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->isStaff($user);
    }

    public function restore(User $user, Tenant $tenant): bool
    {
        return $this->isStaff($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->isStaff($user);
    }

    public function forceDelete(User $user, Tenant $tenant): bool
    {
        return $this->isStaff($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->isStaff($user);
    }

    private function isStaff(User $user): bool
    {
        return $user->hasRole('super_admin');
    }

    private function ownsClient(User $user, Tenant $tenant): bool
    {
        return $user->hasAnyRole(['owner', 'admin'])
            && $user->tenant_id !== null
            && (int) $user->tenant_id === (int) $tenant->id;
    }
}
