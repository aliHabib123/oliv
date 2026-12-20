<?php

namespace App\Policies;

use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Setup\SetupEditing;
use Illuminate\Database\Eloquent\Model;

/**
 * Card 6.4: a provider's secret keys (the non-public fields in PaymentGatewayType) are for staff
 * and the client's owner only. A client admin still opens Payments, changes the other settings
 * and runs Test connection / Test payment, but never receives the secrets; adding a provider
 * means entering its keys, so that is owner-only too. Editors stay out of Payments (card S1).
 *
 * Card 10.12: once the client has sent their app to YottoCode the Payments step is closed until
 * staff reopen it (or the app is live): providers can be looked at, not added, changed or removed
 * (SetupEditing). Staff are never held.
 */
class PaymentGatewayPolicy extends PaymentSettingsPolicy
{
    public const SECRET_ROLES = ['super_admin', 'owner'];

    public function create(User $user): bool
    {
        return $user->hasAnyRole(self::SECRET_ROLES) && self::stepOpen($user);
    }

    public function update(User $user, Model $record): bool
    {
        return parent::update($user, $record) && self::stepOpen($user);
    }

    public function delete(User $user, Model $record): bool
    {
        return parent::delete($user, $record) && self::stepOpen($user);
    }

    public function deleteAny(User $user): bool
    {
        return parent::deleteAny($user) && self::stepOpen($user);
    }

    public function viewSecrets(User $user, PaymentGateway $gateway): bool
    {
        return $user->hasAnyRole(self::SECRET_ROLES) && $this->update($user, $gateway);
    }

    /** The Payments step is open for the user's own client (always for staff). */
    private static function stepOpen(User $user): bool
    {
        if ($user->hasRole('super_admin')) {
            return true;
        }

        $tenant = $user->tenant;

        return ! $tenant instanceof Tenant || app(SetupEditing::class)->mayEdit($user, $tenant, 'payments');
    }
}
