<?php

namespace App\Policies;

use App\Models\PaymentGateway;
use App\Models\User;

/**
 * Card 6.4: a provider's secret keys (the non-public fields in PaymentGatewayType) are for staff
 * and the client's owner only. A client admin still opens Payments, changes the other settings
 * and runs Test connection / Test payment, but never receives the secrets; adding a provider
 * means entering its keys, so that is owner-only too. Editors stay out of Payments (card S1).
 */
class PaymentGatewayPolicy extends PaymentSettingsPolicy
{
    public const SECRET_ROLES = ['super_admin', 'owner'];

    public function create(User $user): bool
    {
        return $user->hasAnyRole(self::SECRET_ROLES);
    }

    public function viewSecrets(User $user, PaymentGateway $gateway): bool
    {
        return $user->hasAnyRole(self::SECRET_ROLES) && $this->update($user, $gateway);
    }
}
