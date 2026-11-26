<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.6: Tap and APS paths that see a captured payment used an undefined
 * CheckoutSession::STATUS_COMPLETED (a crash). They now move the session to captured, and
 * confirm or checkout:expire-sessions places the order.
 */
class PspCaptureStatusTest extends TestCase
{
    use RefreshDatabase;

    private const TAP_CONFIG = ['secret_key' => 'sk_test_tap', 'public_key' => 'pk_test_tap'];

    private const APS_CONFIG = ['merchant_identifier' => 'm', 'access_code' => 'a', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'resp'];

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    private function checkoutSession(string $gatewayType, array $config, string $status = CheckoutSession::STATUS_PAYMENT_INITIATED, ?string $pspId = 'chg_TS01A1234567890', bool $applePay = false): CheckoutSession
    {
        PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => $gatewayType,
            'is_enabled' => true,
            'is_test_mode' => true,
            'apple_pay_enabled' => $applePay,
            'config' => $config,
        ]);

        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'psp_type' => $gatewayType === 'amazon_payment_services' ? 'aps' : $gatewayType,
            'amount' => '100.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);

        if ($pspId !== null) {
            PaymentTransaction::create([
                'tenant_id' => $this->tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => $gatewayType,
                'psp_transaction_id' => $pspId,
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => '100.00',
                'currency' => 'AED',
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }

        return $session;
    }

    private function assertCaptured(CheckoutSession $session): void
    {
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $session->paymentTransactions()->sole()->status);
    }

    private function assertConfirmCreatesTheOrder(CheckoutSession $session): void
    {
        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1'])
            ->assertOk()
            ->assertJson(['status' => 'order_created']);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    /* ---- Tap ---- */

    private const TAP_CHARGE = [
        'id' => 'chg_TS01A1234567890',
        'status' => 'CAPTURED',
        'amount' => 100,
        'currency' => 'AED',
        'reference' => ['gateway' => 'gw-ref-1', 'payment' => 'pay-ref-1'],
        'transaction' => ['created' => '1764000000000'],
    ];

    private function tapCallback(CheckoutSession $session)
    {
        $hash = hash_hmac('sha256', 'x_id'.self::TAP_CHARGE['id'].'x_amount100.00x_currencyAEDx_gateway_referencegw-ref-1x_payment_referencepay-ref-1x_statusCAPTUREDx_created1764000000000', 'sk_test_tap');

        return $this->postJson('/api/v1/payments/tap/callback?session='.$session->session_uuid, self::TAP_CHARGE, ['hashstring' => $hash]);
    }

    public function test_tap_captured_callback_moves_the_session_to_captured(): void
    {
        $session = $this->checkoutSession('tap', self::TAP_CONFIG);

        $this->tapCallback($session)->assertOk()->assertJson(['ok' => true]);

        $this->assertCaptured($session);
        $this->assertConfirmCreatesTheOrder($session);
    }

    public function test_tap_captured_callback_after_awaiting_confirmation(): void
    {
        $session = $this->checkoutSession('tap', self::TAP_CONFIG, CheckoutSession::STATUS_AWAITING_CONFIRMATION);

        $this->tapCallback($session)->assertOk();

        $this->assertCaptured($session);
    }

    public function test_tap_captured_callback_on_an_expired_session_places_the_order_and_alerts_staff(): void
    {
        Role::create(['name' => 'super_admin']);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $staff->assignRole('super_admin');
        $session = $this->checkoutSession('tap', self::TAP_CONFIG, CheckoutSession::STATUS_EXPIRED);

        $this->tapCallback($session)->assertOk();
        $this->tapCallback($session)->assertOk();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $staff->notifications()->count());
        $this->assertStringContainsString($session->session_uuid, $staff->notifications()->first()->data['body']);
    }

    public function test_tap_verify_endpoint_with_a_captured_charge(): void
    {
        $session = $this->checkoutSession('tap', self::TAP_CONFIG);
        Http::fake(['api.tap.company/*' => Http::response(['id' => self::TAP_CHARGE['id'], 'status' => 'CAPTURED', 'amount' => 100, 'currency' => 'AED'])]);

        $this->postJson('/api/v1/payments/tap/verify/'.self::TAP_CHARGE['id'], [], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'captured']);

        $this->assertCaptured($session);
    }

    public function test_tap_verify_endpoint_does_not_reach_another_clients_charge(): void
    {
        $session = $this->checkoutSession('tap', self::TAP_CONFIG);
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        PaymentGateway::create(['tenant_id' => $other->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true, 'config' => self::TAP_CONFIG]);
        Http::fake();

        $this->postJson('/api/v1/payments/tap/verify/'.self::TAP_CHARGE['id'], [], ['X-App-Key' => $other->app_key])->assertNotFound();

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_tap_apple_pay_captured_charge(): void
    {
        $session = $this->checkoutSession('tap', self::TAP_CONFIG, CheckoutSession::STATUS_PENDING, null, applePay: true);
        Http::fake(['api.tap.company/*' => Http::response(['id' => 'chg_apple_1', 'status' => 'CAPTURED'])]);

        $this->postJson('/api/v1/payments/tap/apple-pay', ['session_id' => $session->session_uuid, 'apple_pay_token' => ['data' => 'token']], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'charge_id' => 'chg_apple_1']);

        $this->assertCaptured($session);
    }

    /* ---- Amazon Payment Services ---- */

    private static function apsSignature(array $params, string $phrase): string
    {
        ksort($params);
        $string = $phrase;
        foreach ($params as $key => $value) {
            $string .= "{$key}={$value}";
        }

        return hash('sha256', $string.$phrase);
    }

    public static function apsCapturedStatuses(): array
    {
        return ['04 captured' => ['04'], '14 purchase success' => ['14']];
    }

    #[DataProvider('apsCapturedStatuses')]
    public function test_aps_captured_callback_moves_the_session_to_captured(string $status): void
    {
        $session = $this->checkoutSession('amazon_payment_services', self::APS_CONFIG, pspId: 'ORD-ref');
        $payload = ['response_code' => '14000', 'status' => $status, 'fort_id' => 'fort-1'];

        $this->postJson("/api/v1/payments/aps/callback?session={$session->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])
            ->assertOk();

        $this->assertCaptured($session);
        $this->assertSame('fort-1', $session->paymentTransactions()->sole()->psp_transaction_id);
    }

    public function test_aps_authorized_callback_on_an_expired_session_places_the_order(): void
    {
        Role::create(['name' => 'super_admin']);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $staff->assignRole('super_admin');
        $session = $this->checkoutSession('amazon_payment_services', self::APS_CONFIG, CheckoutSession::STATUS_EXPIRED, pspId: 'ORD-ref');
        $payload = ['response_code' => '14000', 'status' => '02', 'fort_id' => '1700000000002'];

        $this->postJson("/api/v1/payments/aps/callback?session={$session->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])
            ->assertOk();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $staff->notifications()->count());
    }

    public function test_aps_apple_pay_captured_charge(): void
    {
        $session = $this->checkoutSession('amazon_payment_services', self::APS_CONFIG, CheckoutSession::STATUS_PENDING, null, applePay: true);
        Http::fake(['sbcheckout.payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '14000', 'status' => '14', 'fort_id' => 'fort-apple-1']))]);

        $this->postJson('/api/v1/payments/aps/apple-pay', [
            'session_id' => $session->session_uuid,
            'apple_pay_data' => ['paymentData' => ['data' => 'd', 'signature' => 's', 'header' => []], 'paymentMethod' => []],
        ], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'fort_id' => 'fort-apple-1']);

        $this->assertCaptured($session);
    }

    public function test_captured_session_nobody_confirmed_gets_its_order_from_the_reconciler(): void
    {
        $session = $this->checkoutSession('tap', self::TAP_CONFIG);
        $this->tapCallback($session)->assertOk();

        $this->travel(31)->minutes();
        Artisan::call('checkout:expire-sessions');

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }
}
