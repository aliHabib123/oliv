<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.13 (from 3.12 QA): one PSP payment pays one checkout. record-payment refuses a payment
 * already on another session (unique per client, PSP and id), and APS only counts references the
 * server issued for the session.
 */
class PaymentReplayTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIGS = [
        'tabby' => ['tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_tabby']],
        'tamara' => ['tamara', ['api_token' => 'tamara_token', 'notification_webhook_id' => 'tamara-secret']],
        'tap' => ['tap', ['public_key' => 'pk_test', 'secret_key' => 'sk_tap']],
        'aps' => ['amazon_payment_services', ['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'resp']],
    ];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $store);

        foreach (self::CONFIGS as [$type, $config]) {
            PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => $type, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $config]);
        }
    }

    private function checkoutSession(string $status = CheckoutSession::STATUS_PENDING, ?Tenant $tenant = null): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => now()->addMinutes(20),
        ]);
    }

    private function payment(CheckoutSession $session, string $pspType, string $pspId, array $data = [], string $status = PaymentTransaction::STATUS_CAPTURED): PaymentTransaction
    {
        return PaymentTransaction::create([
            'tenant_id' => $session->tenant_id,
            'checkout_session_id' => $session->id,
            'psp_type' => $pspType,
            'psp_transaction_id' => $pspId,
            'psp_session_data' => $data ?: null,
            'status' => $status,
            'amount' => '298.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function recordPayment(CheckoutSession $session, string $psp, string $pspId)
    {
        return $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => $psp, 'psp_transaction_id' => $pspId], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function confirm(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    /** psp_type in record-payment, psp_type as stored on the first session, the payment id */
    public static function replays(): array
    {
        return [
            'tabby payment' => ['tabby', 'tabby', 'pay-tabby-1'],
            'tap charge' => ['tap', 'tap', 'chg_TS01A1'],
            'tap wallet charge' => ['tap', 'tap', 'chg_wallet_paid'],
            'aps sdk reference' => ['aps', 'amazon_payment_services', 'yc_'.str_repeat('a', 32)],
            'aps fort id recorded by the app' => ['aps', 'aps', '169996200000158270'],
        ];
    }

    #[DataProvider('replays')]
    public function test_record_payment_refuses_a_payment_already_on_another_checkout(string $psp, string $storedAs, string $pspId): void
    {
        $paid = $this->checkoutSession(CheckoutSession::STATUS_CAPTURED);
        $this->payment($paid, $storedAs, $pspId);
        $replay = $this->checkoutSession();
        Http::fake();

        $this->recordPayment($replay, $psp, $pspId)
            ->assertStatus(409)
            ->assertExactJson(['ok' => false, 'error' => 'payment_already_used', 'message' => 'This payment belongs to another checkout.']);

        Http::assertNothingSent();
        $this->assertSame(0, $replay->paymentTransactions()->count());
        $this->assertSame(CheckoutSession::STATUS_PENDING, $replay->fresh()->status);
    }

    public function test_tamara_refuses_another_checkouts_order(): void
    {
        $paid = $this->checkoutSession(CheckoutSession::STATUS_AUTHORIZED);
        $this->payment($paid, 'tamara', 'tam-order-1', status: PaymentTransaction::STATUS_AUTHORIZED);
        $replay = $this->checkoutSession();
        Http::fake();

        $this->recordPayment($replay, 'tamara', 'tam-order-1')->assertStatus(409);

        Http::assertNothingSent();
        $this->assertSame(0, $replay->paymentTransactions()->count());
    }

    public function test_the_same_checkout_recording_its_payment_again_is_still_answered(): void
    {
        $session = $this->checkoutSession(CheckoutSession::STATUS_PAYMENT_INITIATED);
        $transaction = $this->payment($session, 'tap', 'chg_TS01A1', status: PaymentTransaction::STATUS_PENDING);
        Http::fake();

        $this->recordPayment($session, 'tap', 'chg_TS01A1')->assertOk()->assertJson(['transaction_id' => $transaction->id]);
    }

    public function test_another_client_may_hold_the_same_id(): void
    {
        $other = Tenant::create(['name' => 'Bazaar', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->payment($this->checkoutSession(CheckoutSession::STATUS_CAPTURED, $other), 'tap', 'chg_shared');
        $session = $this->checkoutSession();
        Http::fake(['*' => Http::response(PspAnswer::with(['id' => 'chg_shared', 'status' => 'CAPTURED']))]);

        $this->recordPayment($session, 'tap', 'chg_shared')->assertOk();
        $this->assertSame(1, $session->paymentTransactions()->count());
    }

    public function test_the_database_refuses_a_second_row_for_one_payment(): void
    {
        $this->payment($this->checkoutSession(), 'tap', 'chg_TS01A1');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->payment($this->checkoutSession(), 'tap', 'chg_TS01A1');
    }

    public function test_an_aps_payment_made_for_another_checkout_does_not_pay_this_one(): void
    {
        // Checkout A paid through the SDK under the reference sdk-token issued for it.
        $paid = $this->checkoutSession(CheckoutSession::STATUS_CAPTURED);
        $this->payment($paid, 'amazon_payment_services', 'yc_'.str_repeat('a', 32), [AmazonPaymentService::SERVER_REFERENCE => 'yc_'.str_repeat('a', 32)]);

        // Checkout B (same total) got its own reference, then the app records A's fort id on it.
        $replay = $this->checkoutSession(CheckoutSession::STATUS_PAYMENT_INITIATED);
        $this->payment($replay, 'amazon_payment_services', 'yc_'.str_repeat('b', 32), [AmazonPaymentService::SERVER_REFERENCE => 'yc_'.str_repeat('b', 32)], PaymentTransaction::STATUS_PENDING);
        Http::fake(['*' => Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => '169996200000158270'], apsReference: 'yc_'.str_repeat('a', 32)))]);

        $this->recordPayment($replay, 'aps', '169996200000158270')->assertOk()->assertJson(['status' => PaymentTransaction::STATUS_PENDING]);
        $this->confirm($replay)->assertStatus(409)->assertJson(['error' => 'payment_pending']);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $replay->fresh()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_an_aps_reference_the_app_recorded_is_not_one_of_the_checkouts_own(): void
    {
        $replay = $this->checkoutSession(CheckoutSession::STATUS_PAYMENT_INITIATED);
        $this->payment($replay, 'aps', 'yc_'.str_repeat('a', 32), status: PaymentTransaction::STATUS_PENDING);

        $this->assertSame([], AmazonPaymentService::sessionReferences($replay));
    }

    private static function apsSignature(array $params, string $phrase): string
    {
        ksort($params);
        $string = $phrase;
        foreach ($params as $key => $value) {
            $string .= "{$key}={$value}";
        }

        return hash('sha256', $string.$phrase);
    }

    public function test_a_signed_aps_callback_for_another_checkout_is_refused(): void
    {
        $paid = $this->checkoutSession(CheckoutSession::STATUS_PAYMENT_INITIATED);
        $this->payment($paid, 'amazon_payment_services', 'yc_'.str_repeat('a', 32), [AmazonPaymentService::SERVER_REFERENCE => 'yc_'.str_repeat('a', 32)], PaymentTransaction::STATUS_PENDING);
        $replay = $this->checkoutSession(CheckoutSession::STATUS_PAYMENT_INITIATED);
        $this->payment($replay, 'amazon_payment_services', 'yc_'.str_repeat('b', 32), [AmazonPaymentService::SERVER_REFERENCE => 'yc_'.str_repeat('b', 32)], PaymentTransaction::STATUS_PENDING);

        // APS's genuine, signed answer for checkout A, posted for B (the session parameter is not signed).
        $payload = ['response_code' => '14000', 'status' => '14', 'fort_id' => '169996200000158270', 'merchant_reference' => 'yc_'.str_repeat('a', 32), 'amount' => '29800', 'currency' => 'AED'];
        $this->postJson("/api/v1/payments/aps/callback?session={$replay->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])
            ->assertStatus(400)
            ->assertJson(['error' => 'Payment does not belong to this session']);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $replay->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $replay->paymentTransactions()->sole()->status);
        $this->assertSame('yc_'.str_repeat('b', 32), $replay->paymentTransactions()->sole()->psp_transaction_id);

        // The same answer for its own checkout settles it.
        $this->postJson("/api/v1/payments/aps/callback?session={$paid->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])->assertOk();
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $paid->paymentTransactions()->sole()->status);
    }

    public function test_the_migration_keeps_the_first_of_existing_duplicates_and_can_be_rolled_back(): void
    {
        $migration = require database_path('migrations/2026_12_09_100000_unique_psp_transaction_per_client.php');
        $migration->down();

        $first = $this->payment($this->checkoutSession(), 'tap', 'chg_dup');
        $second = $this->payment($this->checkoutSession(), 'tap', 'chg_dup', ['wallet' => 'apple_pay']);
        $third = $this->payment($this->checkoutSession(), 'tap', 'chg_dup');
        $other = $this->payment($this->checkoutSession(), 'tabby', 'chg_dup');

        $migration->up();

        $this->assertSame('chg_dup', $first->fresh()->psp_transaction_id);
        $this->assertSame("chg_dup#dup-{$second->id}", $second->fresh()->psp_transaction_id);
        $this->assertSame(['wallet' => 'apple_pay', 'original_psp_transaction_id' => 'chg_dup'], $second->fresh()->psp_session_data);
        $this->assertSame("chg_dup#dup-{$third->id}", $third->fresh()->psp_transaction_id);
        $this->assertSame('chg_dup', $other->fresh()->psp_transaction_id, 'Another PSP may use the same id.');
        $this->assertSame(4, PaymentTransaction::count());

        $migration->down();

        $this->assertSame(['chg_dup'], PaymentTransaction::pluck('psp_transaction_id')->unique()->values()->all());
        $this->assertSame(['wallet' => 'apple_pay'], $second->fresh()->psp_session_data);

        $this->assertSame(0, DB::table('payment_transactions')->where('psp_transaction_id', 'like', '%#dup-%')->count());
        $migration->up();
    }
}
