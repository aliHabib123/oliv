<?php

namespace Tests\Feature;

use App\Mail\PaymentFailedEmail;
use App\Models\Country;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Overview\StaffOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\Support\SignsStripeWebhooks;
use Tests\TestCase;

/**
 * Card 6.9, item 1: a failed renewal keeps the client's app working for the grace period
 * (yottocode.billing_grace_days) from the first failed payment; paying ends it.
 */
class BillingGracePeriodTest extends TestCase
{
    use RefreshDatabase;
    use SignsStripeWebhooks;

    private Tenant $tenant;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
        Mail::fake();
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        config()->set('yottocode.billing_grace_days', 7);

        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);
        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true]);
        $package = Package::create(['name' => 'YottoCode', 'description' => 'All in', 'price' => 1299, 'features' => [], 'is_active' => true]);

        $this->tenant = Tenant::create(['name' => 'Acme Store', 'email' => 'owner@acme.test', 'status' => 'active', 'timezone' => 'Asia/Dubai']);
        User::create(['tenant_id' => $this->tenant->id, 'name' => 'Ali Owner', 'email' => 'owner@acme.test', 'password' => Hash::make('secret-password')])
            ->assignRole('owner');

        $this->subscription = Subscription::create([
            'tenant_id' => $this->tenant->id,
            'package_id' => $package->id,
            'billing_period' => 'monthly',
            'country_code' => 'AE',
            'selected_addons' => json_encode([]),
            'status' => 'active',
            'stripe_subscription_id' => 'sub_1',
            'subscribed_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_the_app_keeps_working_for_the_grace_period_then_stops(): void
    {
        $this->failPayment();

        $this->assertSame('past_due', $this->tenant->fresh()->status);
        $this->assertTrue($this->tenant->fresh()->past_due_since->eq(now()));
        $this->ping()->assertOk();

        Carbon::setTestNow(now()->addDays(6));
        $this->ping()->assertOk();

        Carbon::setTestNow(now()->addDays(2));
        $this->ping()->assertNotFound()->assertJson(['ok' => false, 'error' => 'Invalid or inactive tenant.']);
    }

    public function test_the_grace_ends_exactly_at_the_configured_days(): void
    {
        config()->set('yottocode.billing_grace_days', 3);
        $this->failPayment();

        Carbon::setTestNow(now()->addDays(3)->subSecond());
        $this->ping()->assertOk();

        Carbon::setTestNow(now()->addSecond());
        $this->ping()->assertNotFound();
    }

    public function test_repeat_failures_do_not_extend_the_grace(): void
    {
        $this->failPayment();
        $since = $this->tenant->fresh()->past_due_since;

        Carbon::setTestNow(now()->addDays(3));
        $this->failPayment('evt_2', attempt: 2);
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('past_due'), 'evt_3')->assertOk();

        $this->assertTrue($this->tenant->fresh()->past_due_since->eq($since));

        Carbon::setTestNow(now()->addDays(5));
        $this->failPayment('evt_4', attempt: 3);
        $this->ping()->assertNotFound();
        $this->assertTrue($this->tenant->fresh()->past_due_since->eq($since));
    }

    public function test_paying_ends_the_grace_and_clears_the_date(): void
    {
        $this->failPayment();
        Carbon::setTestNow(now()->addDays(8));
        $this->ping()->assertNotFound();

        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(['amount_paid' => 129900]), 'evt_2')->assertOk();

        $this->assertSame('active', $this->tenant->fresh()->status);
        $this->assertNull($this->tenant->fresh()->past_due_since);
        $this->ping()->assertOk();

        // The next failure starts a new grace period.
        Carbon::setTestNow(now()->addDays(30));
        $this->failPayment('evt_3');
        $this->assertTrue($this->tenant->fresh()->past_due_since->eq(now()));
        Carbon::setTestNow(now()->addDays(6));
        $this->ping()->assertOk();
    }

    public function test_the_subscription_back_to_active_ends_the_grace(): void
    {
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('past_due'))->assertOk();
        $this->assertNotNull($this->tenant->fresh()->past_due_since);

        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('active'), 'evt_2')->assertOk();

        $this->assertNull($this->tenant->fresh()->past_due_since);
    }

    public function test_a_cancelled_or_suspended_client_gets_no_grace(): void
    {
        $this->failPayment();
        $this->tenant->fresh()->update(['status' => 'suspended']);

        $this->assertNull($this->tenant->fresh()->past_due_since);
        $this->ping()->assertNotFound();
    }

    public function test_a_past_due_client_without_a_recorded_start_gets_no_grace(): void
    {
        $this->tenant->forceFill(['status' => 'past_due'])->saveQuietly();
        Tenant::whereKey($this->tenant->id)->update(['past_due_since' => null]);

        $this->ping()->assertNotFound();
    }

    public function test_onboarding_still_needs_an_active_subscription(): void
    {
        $this->failPayment();

        $this->assertFalse($this->tenant->fresh()->mayOnboard());
    }

    public function test_the_failed_email_states_when_the_app_stops_in_the_clients_time_zone(): void
    {
        $this->failPayment();

        Mail::assertQueued(PaymentFailedEmail::class, function (PaymentFailedEmail $mail): bool {
            $html = $mail->render();

            // 10:00 UTC + 7 days = 14:00 in Dubai (UTC+4).
            return $mail->details['app_stops_at'] === '17 December 2026 at 14:00 (Asia/Dubai time)'
                && str_contains($html, 'Your app keeps working until 17 December 2026 at 14:00 (Asia/Dubai time)')
                && ! str_contains($html, 'your app is paused');
        });
    }

    public function test_the_failed_email_uses_utc_when_the_time_zone_is_not_valid(): void
    {
        Tenant::whereKey($this->tenant->id)->update(['timezone' => 'Mars/Olympus']);

        $this->failPayment();

        Mail::assertQueued(PaymentFailedEmail::class, fn (PaymentFailedEmail $mail): bool => $mail->details['app_stops_at'] === '17 December 2026 at 10:00 (UTC)');
    }

    public function test_a_failure_after_the_grace_says_the_app_is_paused(): void
    {
        $this->failPayment();
        Carbon::setTestNow(now()->addDays(8));
        $this->failPayment('evt_2', attempt: 4);

        Mail::assertQueued(PaymentFailedEmail::class, fn (PaymentFailedEmail $mail): bool => $mail->details['attempt_count'] === 4
            && $mail->details['app_stops_at'] === null
            && str_contains($mail->render(), 'your app is paused'));
    }

    public function test_stripe_events_never_lift_or_replace_a_staff_suspension(): void
    {
        $this->tenant->update(['status' => 'suspended']);

        $this->failPayment();

        $this->assertSame('past_due', $this->subscription->fresh()->status);
        $this->assertSame('suspended', $this->tenant->fresh()->status);
        $this->assertNull($this->tenant->fresh()->past_due_since);
        $this->ping()->assertNotFound();
        Mail::assertQueued(PaymentFailedEmail::class, function (PaymentFailedEmail $mail): bool {
            $html = $mail->render();

            return $mail->details['app_suspended'] === true
                && str_contains($html, 'Your app is paused. Please pay the invoice, then contact us')
                && ! str_contains($html, 'keeps working');
        });

        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(), 'evt_2')->assertOk();
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('active'), 'evt_3')->assertOk();
        $this->postStripeWebhook('customer.subscription.deleted', $this->stripeSubscription('canceled'), 'evt_4')->assertOk();

        $this->assertSame('cancelled', $this->subscription->fresh()->status);
        $this->assertSame('suspended', $this->tenant->fresh()->status);
    }

    public function test_a_late_failure_does_not_restart_the_grace_of_a_cancelled_client(): void
    {
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('unpaid'))->assertOk();
        $this->assertSame('cancelled', $this->tenant->fresh()->status);

        $this->failPayment('evt_2');
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('past_due'), 'evt_3')->assertOk();

        $this->assertSame('cancelled', $this->tenant->fresh()->status);
        $this->assertNull($this->tenant->fresh()->past_due_since);
        $this->ping()->assertNotFound();

        // Paying an unpaid subscription brings the client back.
        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(), 'evt_4')->assertOk();
        $this->assertSame('active', $this->tenant->fresh()->status);
    }

    public function test_active_goes_past_due_and_back_to_active(): void
    {
        $this->failPayment();
        $this->assertSame('past_due', $this->tenant->fresh()->status);

        $this->postStripeWebhook('invoice.payment_succeeded', $this->invoice(), 'evt_2')->assertOk();
        $this->assertSame('active', $this->tenant->fresh()->status);

        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('past_due'), 'evt_3')->assertOk();
        $this->assertSame('past_due', $this->tenant->fresh()->status);
        $this->postStripeWebhook('customer.subscription.updated', $this->stripeSubscription('active'), 'evt_4')->assertOk();
        $this->assertSame('active', $this->tenant->fresh()->status);
    }

    public function test_a_status_change_refreshes_the_staff_overview(): void
    {
        foreach ([StaffOverview::CLIENTS_KEY, StaffOverview::FUNNEL_KEY, StaffOverview::ATTENTION_KEY] as $key) {
            Cache::put($key, ['stale'], 300);
        }

        $this->failPayment();

        $this->assertFalse(Cache::has(StaffOverview::ATTENTION_KEY));
        $this->assertFalse(Cache::has(StaffOverview::CLIENTS_KEY));
        $this->assertFalse(Cache::has(StaffOverview::FUNNEL_KEY));

        Cache::put(StaffOverview::ATTENTION_KEY, ['stale'], 300);
        $this->failPayment('evt_2', attempt: 2); // already past due: no change
        $this->assertTrue(Cache::has(StaffOverview::ATTENTION_KEY));
    }

    private function ping()
    {
        return $this->getJson('/api/v1/ping', ['X-App-Key' => $this->tenant->app_key]);
    }

    private function failPayment(string $eventId = 'evt_1', int $attempt = 1): void
    {
        $this->postStripeWebhook('invoice.payment_failed', $this->invoice([
            'amount_paid' => 0,
            'attempt_count' => $attempt,
            'next_payment_attempt' => now()->addDays(3)->timestamp,
        ]), $eventId)->assertOk();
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
            'created' => now()->timestamp,
            'status_transitions' => ['paid_at' => now()->timestamp],
            'hosted_invoice_url' => 'https://invoice.stripe.com/i/1',
            'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_1']],
        ], $overrides);
    }

    private function stripeSubscription(string $status): array
    {
        return ['id' => 'sub_1', 'object' => 'subscription', 'status' => $status];
    }
}
