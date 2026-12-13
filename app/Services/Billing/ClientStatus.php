<?php

namespace App\Services\Billing;

use App\Models\Tenant;

/**
 * Card 6.9: a client's status as staff see and change it. The billing statuses (waiting for
 * payment, past due, cancelled) are set by Stripe only (StripeWebhookHandler::CLIENT_TRANSITIONS);
 * staff only suspend a client or resume a suspended one, which returns it to what billing says.
 */
class ClientStatus
{
    public const LABELS = [
        'active' => 'Active',
        'pending_payment' => 'Waiting for payment',
        'past_due' => 'Past due',
        'cancelled' => 'Cancelled',
        'suspended' => 'Suspended',
    ];

    public const COLORS = [
        'active' => 'success',
        'pending_payment' => 'gray',
        'past_due' => 'warning',
        'cancelled' => 'gray',
        'suspended' => 'danger',
    ];

    /** The client's label; a past-due one says until when its app works, or that it stopped. */
    public static function label(Tenant $tenant, ?string $status = null): string
    {
        $status ??= (string) $tenant->status;

        if ($status !== 'past_due') {
            return self::LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
        }

        $graceEndsAt = $tenant->status === 'past_due' ? $tenant->billingGraceEndsAt() : null;

        return $graceEndsAt !== null && now()->lt($graceEndsAt)
            ? 'Past due (grace until '.$graceEndsAt->copy()->utc()->format('j M Y H:i').' UTC)'
            : 'Past due (app stopped)';
    }

    /**
     * The status billing gives the client: active with an active subscription or none at all,
     * else its latest subscription's (waiting for payment, past due or cancelled).
     */
    public static function fromBilling(Tenant $tenant): string
    {
        if (! $tenant->subscriptions()->exists() || $tenant->subscriptions()->where('status', 'active')->exists()) {
            return 'active';
        }

        return match ($tenant->subscriptions()->latest('id')->value('status')) {
            'pending_payment' => 'pending_payment',
            'past_due' => 'past_due',
            default => 'cancelled',
        };
    }

    /**
     * Statuses staff may pick for the client: the current one, plus Suspended, or for a suspended
     * client the one billing gives it (resume). A new client is active or suspended.
     *
     * @return array<string, string> status => label
     */
    public static function staffOptions(?Tenant $tenant): array
    {
        if ($tenant === null) {
            return ['active' => self::LABELS['active'], 'suspended' => self::LABELS['suspended']];
        }

        if ($tenant->status === 'suspended') {
            $resume = self::fromBilling($tenant);

            // Back to past due starts a new grace (Tenant: past_due_since is set on the move).
            $label = $resume === 'past_due'
                ? 'Past due (new grace of '.max(0, (int) config('yottocode.billing_grace_days')).' days)'
                : self::label($tenant, $resume);

            return ['suspended' => self::LABELS['suspended'], $resume => 'Resume: '.$label];
        }

        return [(string) $tenant->status => self::label($tenant), 'suspended' => self::LABELS['suspended']];
    }
}
