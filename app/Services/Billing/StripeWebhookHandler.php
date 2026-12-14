<?php

namespace App\Services\Billing;

use App\Mail\PaymentFailedEmail;
use App\Mail\PaymentReceiptEmail;
use App\Mail\SubscriptionCancelledEmail;
use App\Models\Subscription;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Card 6.8: what each Stripe subscription event does. The controller verifies the signature and
 * skips events already handled; errors are not caught here, so Stripe gets a 500 and retries.
 *
 * A sign-up still waiting for payment is activated only by checkout.session.completed (or the
 * success page), which sends the welcome email; the other events never change its status.
 */
class StripeWebhookHandler
{
    /**
     * Card 6.9: client status => the statuses a Stripe event may move the client to. A staff
     * suspension is never lifted or replaced; only an active client goes past due (a late failure
     * never restarts the grace of a cancelled client); paying restores past-due and cancelled
     * (Stripe's unpaid) clients. Anything else keeps the client's status; the subscription
     * always follows Stripe.
     */
    public const CLIENT_TRANSITIONS = [
        'pending_payment' => ['cancelled'],
        'active' => ['past_due', 'cancelled'],
        'past_due' => ['active', 'cancelled'],
        'cancelled' => ['active'],
        'suspended' => [],
    ];

    public function __construct(
        private SubscriptionActivation $activation,
        private ExtraPurchases $extras,
    ) {}

    public function handle(object $event): void
    {
        $object = $event->data->object;

        match ($event->type) {
            'checkout.session.completed' => $this->checkoutCompleted($object),
            'invoice.payment_succeeded' => $this->paymentSucceeded($object),
            'invoice.payment_failed' => $this->paymentFailed($object),
            'customer.subscription.updated' => $this->subscriptionUpdated($object),
            'customer.subscription.deleted' => $this->subscriptionDeleted($object),
            default => Log::info('Unhandled webhook event', ['type' => $event->type]),
        };
    }

    private function checkoutCompleted(object $session): void
    {
        // Card 7.2: an extra bought from the Extras page (payment mode), not a sign-up.
        if (ExtraPurchases::isExtraPurchase($session)) {
            $this->extras->record($session);

            return;
        }

        Log::info('Webhook: Checkout completed', [
            'subscription_id' => $session->metadata->subscription_id ?? null,
            'tenant_id' => $session->metadata->tenant_id ?? null,
            'stripe_subscription_id' => $session->subscription ?? null,
        ]);

        $this->activation->activate($session);
    }

    private function paymentSucceeded(object $invoice): void
    {
        $subscription = $this->forInvoice($invoice);

        if (! $subscription) {
            return;
        }

        if ($subscription->status !== 'pending_payment') {
            $this->setStatus($subscription, 'active');
        }

        Log::info('Subscription payment successful', ['subscription_id' => $subscription->id]);

        if (($invoice->amount_paid ?? 0) > 0) {
            $this->emailOwners($subscription, fn (string $name) => new PaymentReceiptEmail($subscription->tenant, $name, [
                'number' => $invoice->number ?? null,
                'amount' => self::money($invoice->amount_paid, $invoice->currency ?? ''),
                'paid_at' => Carbon::createFromTimestamp($invoice->status_transitions->paid_at ?? $invoice->created ?? time())->toFormattedDateString(),
                'plan' => $subscription->package?->name,
                'invoice_url' => $invoice->hosted_invoice_url ?? null,
                'pdf_url' => $invoice->invoice_pdf ?? null,
            ]));
        }
    }

    private function paymentFailed(object $invoice): void
    {
        $subscription = $this->forInvoice($invoice);

        if (! $subscription || $subscription->status === 'pending_payment') {
            return;
        }

        $attemptCount = (int) ($invoice->attempt_count ?? 1);
        $nextAttempt = $invoice->next_payment_attempt ?? null;

        Log::warning('Webhook: Payment failed', ['subscription_id' => $subscription->id, 'attempt_count' => $attemptCount]);

        $this->setStatus($subscription, 'past_due');

        $tenant = $subscription->tenant;
        $appStopsAt = $tenant->billingGraceEndsAt();

        $this->emailOwners($subscription, fn (string $name) => new PaymentFailedEmail($tenant, $name, [
            'amount' => self::money($invoice->amount_due ?? 0, $invoice->currency ?? ''),
            'attempt_count' => $attemptCount,
            'next_attempt_at' => $nextAttempt ? Carbon::createFromTimestamp($nextAttempt)->toFormattedDateString() : null,
            'app_stops_at' => $appStopsAt?->isFuture() ? self::clientTime($appStopsAt, $tenant->validTimezone()) : null,
            'app_suspended' => $tenant->status === 'suspended',
            'invoice_url' => $invoice->hosted_invoice_url ?? null,
        ]));
    }

    private function subscriptionUpdated(object $stripeSubscription): void
    {
        $subscription = $this->forSubscription($stripeSubscription);

        if (! $subscription || $subscription->status === 'pending_payment') {
            return;
        }

        $status = match ($stripeSubscription->status ?? null) {
            'active' => 'active',
            'past_due' => 'past_due',
            'canceled', 'unpaid' => 'cancelled',
            default => $subscription->status,
        };

        $this->setStatus($subscription, $status);

        Log::info('Subscription status updated', ['subscription_id' => $subscription->id, 'new_status' => $status]);
    }

    private function subscriptionDeleted(object $stripeSubscription): void
    {
        $subscription = $this->forSubscription($stripeSubscription);

        if (! $subscription) {
            return;
        }

        $wasPaying = $subscription->status !== 'pending_payment';

        $this->setStatus($subscription, 'cancelled');

        Log::warning('Subscription cancelled', ['subscription_id' => $subscription->id]);

        if ($wasPaying) {
            $this->emailOwners($subscription, fn (string $name) => new SubscriptionCancelledEmail($subscription->tenant, $name, [
                'plan' => $subscription->package?->name,
            ]));
        }
    }

    private function setStatus(Subscription $subscription, string $status): void
    {
        $subscription->update(['status' => $status]);

        $tenant = $subscription->tenant;

        if (in_array($status, self::CLIENT_TRANSITIONS[$tenant->status] ?? [], true)) {
            $tenant->update(['status' => $status]);
        }
    }

    /**
     * Invoices carry their subscription under parent.subscription_details (Stripe API 2025-03
     * and later) or as `subscription` (older API versions).
     */
    private function forInvoice(object $invoice): ?Subscription
    {
        $details = $invoice->parent->subscription_details ?? null;

        return $this->find($details->subscription ?? $invoice->subscription ?? null, $details->metadata ?? null, $invoice->id ?? null);
    }

    private function forSubscription(object $stripeSubscription): ?Subscription
    {
        return $this->find($stripeSubscription->id ?? null, $stripeSubscription->metadata ?? null, $stripeSubscription->id ?? null);
    }

    /**
     * By Stripe subscription id, else by our ids in its metadata (set at checkout), so an event
     * that arrives before checkout.session.completed still finds its sign-up.
     */
    private function find(mixed $stripeSubscriptionId, ?object $metadata, ?string $objectId): ?Subscription
    {
        $stripeSubscriptionId = is_object($stripeSubscriptionId) ? ($stripeSubscriptionId->id ?? null) : $stripeSubscriptionId;

        $subscription = ($stripeSubscriptionId ? Subscription::where('stripe_subscription_id', $stripeSubscriptionId)->first() : null)
            ?? (filled($metadata->subscription_id ?? null)
                ? Subscription::whereKey($metadata->subscription_id)->where('tenant_id', $metadata->tenant_id ?? null)->first()
                : null);

        if (! $subscription) {
            Log::warning('Stripe webhook: no subscription found', ['stripe_object_id' => $objectId]);
        }

        return $subscription;
    }

    /** @param  \Closure(string): Mailable  $mail */
    private function emailOwners(Subscription $subscription, \Closure $mail): void
    {
        foreach ($subscription->tenant->owners()->get() as $owner) {
            Mail::to($owner)->queue($mail($owner->name));
        }
    }

    /** A moment in the client's time zone (UTC when theirs isn't valid), naming the zone. */
    private static function clientTime(Carbon $moment, ?string $timezone): string
    {
        $timezone ??= 'UTC';

        return $moment->copy()->setTimezone($timezone)->format('j F Y \a\t H:i').' ('.($timezone === 'UTC' ? 'UTC' : $timezone.' time').')';
    }

    /** Stripe amounts are in minor units; the platform's currencies all have two decimals. */
    private static function money(int $minor, string $currency): string
    {
        return strtoupper($currency).' '.number_format($minor / 100, 2);
    }
}
