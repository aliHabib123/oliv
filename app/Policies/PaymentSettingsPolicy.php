<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Payments and card brands (card S1). They hold PSP secret keys, so only staff and a client's
 * owner or admin may open them; editors may not. Client users only reach their own client's
 * records. Extended by PaymentGatewayPolicy and CardBrandPolicy.
 */
abstract class PaymentSettingsPolicy
{
    public const ROLES = ['super_admin', 'owner', 'admin'];

    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(self::ROLES);
    }

    public function view(User $user, Model $record): bool
    {
        return $this->mayManage($user, $record);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole(self::ROLES);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->mayManage($user, $record);
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->mayManage($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return $user->hasAnyRole(self::ROLES);
    }

    private function mayManage(User $user, Model $record): bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        return $user->hasAnyRole(['owner', 'admin'])
            && $user->tenant_id !== null
            && (int) $user->tenant_id === (int) $record->getAttribute('tenant_id');
    }
}
