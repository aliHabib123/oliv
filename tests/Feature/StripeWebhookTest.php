<?php

namespace Tests\Feature;

use App\Mail\PaymentFailedEmail;
use App\Mail\PaymentReceiptEmail;
use App\Mail\SubscriptionCancelledEmail;
use App\Mail\WelcomeEmail;
use App\Models\Addon;
use App\Models\Country;
use App\Models\Package;
use App\Models\StripeWebhookEvent;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Tests\Support\SignsStripeWebhooks;
use Tests\TestCase;

/**
 * Card 6.8, items 3-4: Stripe subscription webhooks. Signed events only; each event is handled
 * once (a retry sends no second email); a failed handling is retried; owners get a receipt,
 * a payment-failed and a cancelled email in YottoCode styling.
 */
class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;
    use SignsStripeWebhooks;

    private Tenant $tenant;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        config()->set('yottocode.support_email', 'help@yottocode.test');

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);
        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true]);
        $package = Package::create(['name' => 'YottoCode', 'description' => 'All in', 'price' => 1299, 'features' => [], 'is_active' => true]);

        $this->tenant = Tenant::create(['name' => 'Acme Store', 'email' => 'owner@acme.test', 'status' => 'active']);
        $owner = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Ali Owner', 'email' => 'owner@acme.test', 'password' => Hash::make('secret-password')]);
        $owner->assignRole('owner');
        // A team member who isn't an owner gets no billing email.
        User::create(['tenant_id' => $this->tenant->id, 'name' => 'Editor', 'email' => 'editor@acme.test', 'password' => Hash::make('secret-password')]);

        $this->subscription = Subscription::create([
            'tenant_id' => $this->tenant->id,
            'package_id' => $package->id,
            'billing_period' => 'monthly',
            'country_code' => 'AE',
            'selected_addons' => [],
            'status' => 'active',
            'stripe_subscription_id' => 'sub_1',
            'subscribed_at' => now(),
        ]);
    }

    public function test_missing_signature_is_refused(): void
    {
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(), signed: false)->assertStatus(400);

        $this->assertNothingHandled();
    }

    public function test_bad_signature_is_refused(): void
    {
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(), secret: 'whsec_wrong')->assertStatus(400);

        $this->assertNothingHandled();
    }

    public function test_every_event_is_refused_without_a_signing_secret(): void
    {
        config()->set('services.stripe.webhook_secret', '');

        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(), secret: '')->assertStatus(400);

        $this->assertNothingHandled();
    }

    public function test_checkout_completed_activates_the_sign_up(): void
    {
        $this->subscription->update(['status' => 'pending_payment', 'stripe_subscription_id' => null]);
        $this->tenant->update(['status' => 'pending_payment']);

        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession())->assertOk();

        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertSame('active', $this->tenant->fresh()->status);
        $this->assertSame('sub_1', $this->subscription->fresh()->stripe_subscription_id);
        Mail::assertQueued(WelcomeEmail::class, 1);
    }

    public function test_invoice_paid_sends_one_receipt_per_event(): void
    {
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice())->assertOk();
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice())->assertOk();

        Mail::assertQueued(PaymentReceiptEmail::class, function (PaymentReceiptEmail $mail): bool {
            return $mail->hasTo('owner@acme.test')
                && $mail->details['amount'] === 'AED 1,299.00'
                && $mail->details['number'] === 'YC-0001'
                && $mail->details['invoice_url'] === 'https://invoice.stripe.com/i/1';
        });
        Mail::assertQueuedCount(1);
        $this->assertSame(1, StripeWebhookEvent::where('stripe_event_id', 'evt_1')->count());

        // The next month's invoice is a new event: a new receipt.
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(['id' => 'in_2']), 'evt_2')->assertOk();
        Mail::assertQueuedCount(2);
    }

    public function test_invoice_paid_reactivates_a_past_due_client(): void
    {
        $this->subscription->update(['status' => 'past_due']);
        $this->tenant->update(['status' => 'past_due']);

        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice())->assertOk();

        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertSame('active', $this->tenant->fresh()->status);
    }

    public function test_invoice_in_the_older_api_shape_is_found(): void
    {
        $invoice = $this->invoice();
        unset($invoice['parent']);
        $invoice['subscription'] = 'sub_1';

        $this->postStripeWebhook('invoice.payment_succeeded', $invoice)->assertOk();

        Mail::assertQueued(PaymentReceiptEmail::class, 1);
    }

    public function test_nothing_paid_sends_no_receipt(): void
    {
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(['amount_paid' => 0]))->assertOk();

        Mail::assertNothingQueued();
    }

    public function test_first_invoice_before_checkout_completed_leaves_activation_to_checkout(): void
    {
        $this->subscription->update(['status' => 'pending_payment', 'stripe_subscription_id' => null]);
        $this->tenant->update(['status' => 'pending_payment']);

        // Found through the metadata copied onto the Stripe subscription at checkout.
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(['billing_reason' => 'subscription_create']))->assertOk();

        $this->assertSame('pending_payment', $this->subscription->fresh()->status);
        Mail::assertQueued(PaymentReceiptEmail::class, 1);

        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession(), 'evt_2')->assertOk();

        $this->assertSame('active', $this->tenant->fresh()->status);
        Mail::assertQueued(WelcomeEmail::class, 1);
    }

    public function test_payment_failed_marks_past_due_and_emails_once(): void
    {
        $failed = $this->invoice(['attempt_count' => 2, 'amount_paid' => 0, 'next_payment_attempt' => now()->addDays(3)->timestamp]);

        $this->postStripeWebhook('invoice.payment_failed', $failed)->assertOk();
        $this->postStripeWebhook('invoice.payment_failed', $failed)->assertOk();

        $this->assertSame('past_due', $this->subscription->fresh()->status);
        $this->assertSame('past_due', $this->tenant->fresh()->status);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(PaymentFailedEmail::class, function (PaymentFailedEmail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('owner@acme.test')
                && $mail->hasReplyTo('help@yottocode.test')
                && str_contains($html, 'AED 1,299.00')
                && str_contains($html, '(attempt 2)')
                && str_contains($html, 'try your card again on '.now()->addDays(3)->toFormattedDateString())
                && str_contains($html, 'https://invoice.stripe.com/i/1');
        });
    }

    public function test_payment_failed_without_another_attempt_says_so(): void
    {
        $this->postStripeWebhook('invoice.payment_failed', $this->invoice(['attempt_count' => 4, 'next_payment_attempt' => null]))->assertOk();

        Mail::assertQueued(PaymentFailedEmail::class, fn (PaymentFailedEmail $mail): bool => str_contains($mail->render(), 'won&#039;t try your card again')
            || str_contains($mail->render(), "won't try your card again"));
    }

    public function test_subscription_updated_maps_the_status(): void
    {
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription(['status' => 'past_due']))->assertOk();
        $this->assertSame('past_due', $this->tenant->fresh()->status);

        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription(['status' => 'active']), 'evt_2')->assertOk();
        $this->assertSame('active', $this->tenant->fresh()->status);

        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription(['status' => 'unpaid']), 'evt_3')->assertOk();
        $this->assertSame('cancelled', $this->subscription->fresh()->status);
        $this->assertSame('cancelled', $this->tenant->fresh()->status);

        Mail::assertNothingQueued();
    }

    public function test_subscription_updated_never_activates_an_unpaid_sign_up(): void
    {
        $this->subscription->update(['status' => 'pending_payment', 'stripe_subscription_id' => null]);
        $this->tenant->update(['status' => 'pending_payment']);

        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription(['status' => 'active']))->assertOk();

        $this->assertSame('pending_payment', $this->tenant->fresh()->status);
    }

    public function test_subscription_deleted_cancels_and_emails_once(): void
    {
        $this->postStripeWebhook('customer.subscription.deleted', $this->stripeSubscription(['status' => 'canceled']))->assertOk();
        $this->postStripeWebhook('customer.subscription.deleted', $this->stripeSubscription(['status' => 'canceled']))->assertOk();

        $this->assertSame('cancelled', $this->subscription->fresh()->status);
        $this->assertSame('cancelled', $this->tenant->fresh()->status);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(SubscriptionCancelledEmail::class, function (SubscriptionCancelledEmail $mail): bool {
            return $mail->hasTo('owner@acme.test')
                && $mail->hasReplyTo('help@yottocode.test')
                && $mail->envelope()->subject === 'Your YottoCode subscription has ended'
                && str_contains($mail->render(), 'Acme Store (YottoCode) has ended');
        });
    }

    public function test_an_abandoned_sign_up_is_cancelled_without_an_email(): void
    {
        $this->subscription->update(['status' => 'pending_payment']);

        $this->postStripeWebhook('customer.subscription.deleted', $this->stripeSubscription(['status' => 'incomplete_expired']))->assertOk();

        $this->assertSame('cancelled', $this->subscription->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_failed_handling_is_not_recorded_so_the_retry_runs_it(): void
    {
        $this->subscription->update(['status' => 'pending_payment', 'stripe_subscription_id' => null, 'selected_addons' => [
            ['addon_id' => Addon::create(['name' => 'Loyalty', 'description' => 'Points', 'is_active' => true])->id, 'quantity' => 1],
        ]]);
        $this->tenant->update(['status' => 'pending_payment']);

        $this->mock(StripeBilling::class, function (MockInterface $mock): void {
            $mock->shouldReceive('subscription')->once()->andThrow(new \RuntimeException('Stripe is down'));
            $mock->shouldReceive('subscription')->andReturn(\Stripe\Subscription::constructFrom(['id' => 'sub_1', 'items' => ['data' => []]]));
            $mock->shouldReceive('checkoutLineItems')->andReturn([]);
        });

        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession())->assertStatus(500);

        $this->assertNothingHandled();
        $this->assertSame('pending_payment', $this->tenant->fresh()->status);

        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession())->assertOk();

        $this->assertSame('active', $this->tenant->fresh()->status);
        Mail::assertQueued(WelcomeEmail::class, 1);
    }

    public function test_unknown_subscriptions_and_other_events_are_acknowledged(): void
    {
        $invoice = $this->invoice();
        $invoice['parent']['subscription_details'] = ['subscription' => 'sub_unknown', 'metadata' => []];

        $this->postStripeWebhook('invoice.payment_succeeded', $invoice)->assertOk();
        $this->postStripeWebhook('customer.created', ['id' => 'cus_1', 'object' => 'customer'], 'evt_2')->assertOk();

        Mail::assertNothingQueued();
        $this->assertSame(2, StripeWebhookEvent::count());
    }

    public function test_receipt_email_in_yottocode_styling(): void
    {
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice())->assertOk();

        Mail::assertQueued(PaymentReceiptEmail::class, function (PaymentReceiptEmail $mail): bool {
            $html = $mail->render();

            return $mail->envelope()->subject === 'Your YottoCode receipt YC-0001'
                && $mail->hasReplyTo('help@yottocode.test')
                && str_contains($html, 'YottoCode')
                && str_contains($html, '#0f1626') // the theme's navy button
                && str_contains($html, 'https://invoice.stripe.com/i/1.pdf')
                && ! str_contains($html, 'Laravel');
        });
    }

    private function assertNothingHandled(): void
    {
        $this->assertSame(0, StripeWebhookEvent::count());
        Mail::assertNothingQueued();
    }

    private function metadata(): array
    {
        return ['tenant_id' => (string) $this->tenant->id, 'subscription_id' => (string) $this->subscription->id];
    }

    private function invoice(array $overrides = []): array
    {
        return array_replace([
            'id' => 'in_1',
            'object' => 'invoice',
            'number' => 'YC-0001',
            'currency' => 'aed',
            'amount_paid' => 129900,
            'amount_due' => 129900,
            'attempt_count' => 1,
            'billing_reason' => 'subscription_cycle',
            'created' => now()->timestamp,
            'status_transitions' => ['paid_at' => now()->timestamp],
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/1',
            'invoice_pdf' => 'https://invoice.stripe.com/i/1.pdf',
            'parent' => [
                'type' => 'subscription_details',
                'subscription_details' => ['subscription' => 'sub_1', 'metadata' => $this->metadata()],
            ],
        ], $overrides);
    }

    private function stripeSubscription(array $overrides = []): array
    {
        return array_replace(['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active', 'metadata' => $this->metadata()], $overrides);
    }

    private function checkoutSession(): array
    {
        return [
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'status' => 'complete',
            'payment_status' => 'paid',
            'subscription' => 'sub_1',
            'metadata' => $this->metadata(),
        ];
    }
}
