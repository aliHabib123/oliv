<?php

namespace App\Policies;

use App\Models\User;

/**
 * Portal users. Staff manage everyone. A client's owner manages the users of their own client,
 * but only staff delete users, one by one or in bulk (so an owner can't remove a co-owner).
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'owner']);
    }

    public function view(User $user, User $model): bool
    {
        return $this->isStaff($user) || $this->sameClientOwner($user, $model);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'owner']);
    }

    public function update(User $user, User $model): bool
    {
        return $this->isStaff($user) || $this->sameClientOwner($user, $model);
    }

    public function delete(User $user, User $model): bool
    {
        return $this->isStaff($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->isStaff($user);
    }

    public function restore(User $user, User $model): bool
    {
        return $this->isStaff($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->isStaff($user);
    }

    public function forceDelete(User $user, User $model): bool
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

    private function sameClientOwner(User $user, User $model): bool
    {
        return $user->hasRole('owner')
            && $user->tenant_id !== null
            && (int) $user->tenant_id === (int) $model->tenant_id;
    }
}
