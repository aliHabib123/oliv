<?php

namespace Tests\Feature;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Payment\TapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Card 3.16: a Tap charge (created or reported by a callback) writes only a whitelist of its fields
 * (TapService::CHARGE_FIELDS) to psp_session_data. Fields the
 * server wrote (wallet, wallet_reference, outcome_unknown, redirect_url, psp_status) are never
 * overwritten, and card or customer details are not stored.
 */
class TapCallbackDataTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'sk_test_tap';

    private const CHARGE = [
        'id' => 'chg_TS01A1234567890',
        'status' => 'AUTHORIZED',
        'amount' => 100,
        'currency' => 'AED',
        'threeDSecure' => true,
        'reference' => ['gateway' => 'gw-ref-1', 'payment' => 'pay-ref-1', 'transaction' => 'txn-1', 'order' => 'ord-1', 'extra' => 'dropped'],
        'response' => ['code' => '000', 'message' => 'Authorized'],
        'transaction' => ['created' => '1764000000000', 'url' => 'https://tap.example/redirect'],
        'customer' => ['first_name' => 'Sara', 'email' => 'sara@example.com', 'phone' => ['number' => '500000000']],
        'card' => ['first_six' => '424242', 'last_four' => '4242', 'name' => 'SARA ALI'],
        'source' => ['id' => 'src_card', 'payment_method' => 'VISA'],
        'metadata' => ['note' => 'anything'],
        'wallet' => 'forged',
        'wallet_reference' => 'yc_forged',
        'outcome_unknown' => true,
        'redirect_url' => 'https://evil.example',
        'psp_status' => 'CAPTURED',
    ];

    private const STORED = [
        'id' => 'chg_TS01A1234567890',
        'status' => 'AUTHORIZED',
        'amount' => 100,
        'currency' => 'AED',
        'threeDSecure' => true,
        'reference' => ['transaction' => 'txn-1', 'order' => 'ord-1', 'payment' => 'pay-ref-1', 'gateway' => 'gw-ref-1'],
        'response' => ['code' => '000', 'message' => 'Authorized'],
        'transaction' => ['created' => '1764000000000', 'url' => 'https://tap.example/redirect'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function transaction(?array $sessionData = null): PaymentTransaction
    {
        $tenant = Tenant::create(['name' => 'Shop', 'status' => 'active']);
        PaymentGateway::create(['tenant_id' => $tenant->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => self::SECRET, 'public_key' => 'pk_test_tap']]);

        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'psp_type' => 'tap',
            'amount' => '100.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => '1', 'quantity' => 1, 'price' => 100]],
            'expires_at' => now()->addMinutes(30),
        ]);

        return PaymentTransaction::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tap',
            'psp_transaction_id' => self::CHARGE['id'],
            'psp_session_data' => $sessionData,
            'status' => PaymentTransaction::STATUS_PENDING,
            'amount' => '100.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function tapCallback(PaymentTransaction $transaction, array $charge)
    {
        $hash = hash_hmac('sha256', 'x_id'.$charge['id'].'x_amount100.00x_currencyAEDx_gateway_referencegw-ref-1x_payment_referencepay-ref-1x_status'.$charge['status'].'x_created1764000000000', self::SECRET);

        return $this->postJson('/api/v1/payments/tap/callback?session='.$transaction->checkoutSession->session_uuid, $charge, ['hashstring' => $hash]);
    }

    public function test_only_whitelisted_charge_fields_are_stored(): void
    {
        $transaction = $this->transaction();

        $this->tapCallback($transaction, self::CHARGE)->assertOk();

        $transaction->refresh();
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $transaction->status);
        $this->assertEquals(self::STORED, $transaction->psp_session_data);
    }

    public function test_server_written_fields_of_a_wallet_attempt_are_kept(): void
    {
        $server = ['wallet' => 'apple_pay', 'wallet_reference' => 'yc_abc123', 'psp_status' => 'INITIATED', 'redirect_url' => 'https://3ds.tap.example/abc'];
        $transaction = $this->transaction($server);

        $this->tapCallback($transaction, [...self::CHARGE, 'status' => 'DECLINED'])->assertOk();

        $transaction->refresh();
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $transaction->status);
        $this->assertEquals([...$server, ...self::STORED, 'status' => 'DECLINED'], $transaction->psp_session_data);
        $this->assertArrayNotHasKey('outcome_unknown', $transaction->psp_session_data);
        // Still a wallet attempt: only the attempt failed, the checkout stays open.
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $transaction->checkoutSession->fresh()->status);
    }

    public function test_nested_or_non_scalar_values_in_whitelisted_fields_are_dropped(): void
    {
        $transaction = $this->transaction();

        $this->tapCallback($transaction, [...self::CHARGE, 'threeDSecure' => ['forged' => true], 'response' => ['code' => ['x'], 'message' => 'Authorized']])->assertOk();

        $data = $transaction->fresh()->psp_session_data;
        $this->assertArrayNotHasKey('threeDSecure', $data);
        $this->assertSame(['message' => 'Authorized'], $data['response']);
    }

    public function test_a_created_charge_keeps_only_whitelisted_fields(): void
    {
        $transaction = $this->transaction();
        $gateway = PaymentGateway::where('tenant_id', $transaction->tenant_id)->sole();
        Http::fake(['*api.tap.company/*' => Http::response(self::CHARGE)]);

        $result = app(TapService::class)->initializePayment($transaction->checkoutSession, $gateway);

        $this->assertSame('https://tap.example/redirect', $result['payment_url']);
        $this->assertEquals(self::STORED, $result['psp_session_data']);
    }
}
