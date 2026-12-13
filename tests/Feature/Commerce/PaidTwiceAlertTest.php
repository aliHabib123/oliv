<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\InvalidStateTransitionException;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Payment\PspPaymentStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 4.1: every payment recorded paid (recordPaid, a PSP webhook) alerts staff when another
 * payment of the checkout is already recorded paid, not only after a Tamara authorise.
 */
class PaidTwiceAlertTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $staff;

    private CheckoutSessionService $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);

        Role::create(['name' => 'super_admin']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $this->staff->assignRole('super_admin');

        $this->sessions = app(CheckoutSessionService::class);
    }

    private function checkoutSession(string $status = CheckoutSession::STATUS_PAYMENT_INITIATED): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'psp_type' => 'tap',
            'amount' => '298.00',
            'currency' => 'SAR',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+966500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Riyadh', 'country_code' => 'SA'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => now()->addMinutes(20),
        ]);
    }

    private function payment(CheckoutSession $session, string $pspType, string $pspTransactionId, string $status = PaymentTransaction::STATUS_PENDING): PaymentTransaction
    {
        return PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => $pspType,
            'psp_transaction_id' => $pspTransactionId,
            'status' => $status,
            'amount' => '298.00',
            'currency' => 'SAR',
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function alerts(): string
    {
        return $this->staff->notifications()->get()->map(fn ($notification) => $notification->data['title'].': '.$notification->data['body'])->implode("\n");
    }

    public function test_one_payment_recorded_paid_alerts_nobody(): void
    {
        $session = $this->checkoutSession();
        $tap = $this->payment($session, 'tap', 'chg_1');

        $this->sessions->recordPaid($session, $tap, new PspPaymentStatus('captured', '298.00', 'SAR'), 'confirm');
        $this->sessions->recordPaid($session->fresh(), $tap->fresh(), new PspPaymentStatus('captured', '298.00', 'SAR'), 'checkout:expire-sessions');

        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    public function test_a_second_provider_recorded_paid_on_a_paid_session_alerts_staff_once(): void
    {
        $session = $this->checkoutSession();
        $this->payment($session, 'tap', 'chg_1', PaymentTransaction::STATUS_CAPTURED);
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED]);
        $tabby = $this->payment($session, 'tabby', 'tabby-pay-1');

        $this->sessions->recordPaid($session, $tabby, new PspPaymentStatus('captured', '298.00', 'SAR'), 'record-payment');
        $this->sessions->recordPaid($session->fresh(), $tabby->fresh(), new PspPaymentStatus('captured', '298.00', 'SAR'), 'confirm');

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $tabby->fresh()->status);
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('Checkout paid twice', $this->alerts());
        $this->assertStringContainsString('tabby-pay-1', $this->alerts());
        $this->assertStringContainsString('chg_1', $this->alerts());
    }

    public function test_an_authorized_payment_recorded_on_a_captured_session_still_alerts_staff(): void
    {
        $session = $this->checkoutSession();
        $this->payment($session, 'tap', 'chg_1', PaymentTransaction::STATUS_CAPTURED);
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED]);
        $tabby = $this->payment($session, 'tabby', 'tabby-pay-1');

        try {
            $this->sessions->recordPaid($session, $tabby, new PspPaymentStatus('authorized', '298.00', 'SAR'), 'confirm');
        } catch (InvalidStateTransitionException) {
            // captured cannot go back to authorized; the payment is still recorded and reported.
        }

        $this->assertStringContainsString('Checkout paid twice', $this->alerts());
    }

    public function test_a_psp_webhook_reporting_a_second_payment_paid_alerts_staff(): void
    {
        $session = $this->checkoutSession();
        $this->payment($session, 'tap', 'chg_1', PaymentTransaction::STATUS_CAPTURED);
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED]);
        $tabby = $this->payment($session, 'tabby', 'tabby-pay-1', PaymentTransaction::STATUS_AUTHORIZED);

        $this->sessions->authorizeFromPsp($session, $tabby, 'Tabby webhook');

        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('Tabby webhook reports payment tabby-pay-1 (tabby)', $this->alerts());
    }

    public function test_the_same_double_payment_reported_from_either_side_alerts_once_and_a_third_payment_alerts_again(): void
    {
        $session = $this->checkoutSession(CheckoutSession::STATUS_CAPTURED);
        $tap = $this->payment($session, 'tap', 'chg_1', PaymentTransaction::STATUS_CAPTURED);
        $tabby = $this->payment($session, 'tabby', 'tabby-pay-1', PaymentTransaction::STATUS_CAPTURED);

        $this->sessions->captureFromPsp($session, $tabby, 'Tabby webhook');
        $this->sessions->captureFromPsp($session->fresh(), $tap, 'Tap');

        $this->assertSame(1, $this->staff->notifications()->count());

        $tamara = $this->payment($session, 'tamara', 'tam-order-1');
        $this->sessions->recordPaid($session->fresh(), $tamara, new PspPaymentStatus('captured', '298.00', 'SAR'), 'confirm');

        $this->assertSame(2, $this->staff->notifications()->count());
    }
}
