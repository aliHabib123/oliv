<?php

namespace App\Services\Checkout;

use App\Models\AppConfiguration;
use App\Models\Tenant;

/**
 * The email for an order where the shopper gave none: the client's contact email (Store details)
 * when it is a valid address, else the global CHECKOUT_GUEST_EMAIL.
 */
class GuestEmail
{
    public static function forTenant(Tenant $tenant): string
    {
        $contact = self::contactEmail($tenant);

        return $contact !== null && filter_var($contact, FILTER_VALIDATE_EMAIL)
            ? $contact
            : (string) config('commerce.checkout.guest_email');
    }

    /**
     * Emails shared by many orders of this client, so never proof that an order is yours.
     *
     * @return list<string> lower case
     */
    public static function shared(Tenant $tenant): array
    {
        return array_values(array_unique(array_filter([
            mb_strtolower(trim((string) config('commerce.checkout.guest_email'))),
            mb_strtolower((string) self::contactEmail($tenant)),
        ])));
    }

    private static function contactEmail(Tenant $tenant): ?string
    {
        $email = AppConfiguration::where('tenant_id', $tenant->id)->value('config')['contact']['email'] ?? null;

        return is_string($email) && trim($email) !== '' ? trim($email) : null;
    }
}
