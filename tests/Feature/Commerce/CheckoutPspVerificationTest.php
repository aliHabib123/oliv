<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

class CheckoutPspVerificationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();

        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    private function gateway(string $type, array $config): void
    {
        PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => $config,
        ]);
    }

    private function checkoutSession(string $pspType = 'tabby', bool $withTransaction = true): CheckoutSession
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'psp_type' => $pspType,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => now()->addMinutes(30),
        ]);

        if ($withTransaction) {
            PaymentTransaction::create([
                'tenant_id' => $this->tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => $pspType,
                'psp_transaction_id' => 'psp-tx-1',
                // APS: the merchant reference the server issued (sdk-token), as PspAnswer echoes it.
                'psp_session_data' => in_array($pspType, ['aps', 'amazon_payment_services'], true) ? [AmazonPaymentService::SERVER_REFERENCE => 'psp-tx-1'] : null,
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => '298.00',
                'currency' => 'AED',
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }

        return $session;
    }

    private const CONFIGS = [
        'tabby' => ['tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']],
        'tamara' => ['tamara', ['api_token' => 'tamara_test_token']],
        'tap' => ['tap', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']],
        'aps' => ['amazon_payment_services', ['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'request-phrase']],
    ];

    private function pspSession(string $psp): CheckoutSession
    {
        [$type, $config] = self::CONFIGS[$psp];
        $this->gateway($type, $config);

        return $this->checkoutSession($psp);
    }

    private function pspAnswers(string $psp, string $status): array
    {
        return $psp === 'aps'
            ? ['response_code' => '12000', 'transaction_status' => $status]
            : ['status' => $status];
    }

    private function confirm(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    public function test_psp_connection_error_returns_503_and_a_later_confirm_creates_the_order_once(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession();

        $reachable = false;
        Http::fake(function () use (&$reachable) {
            if (! $reachable) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(PspAnswer::with(['status' => 'AUTHORIZED']));
        });

        $response = $this->confirm($session)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertJson(['ok' => false, 'error' => 'psp_unavailable', 'retry_after' => 5]);

        $this->assertStringNotContainsString('sk_test_secret', $response->getContent());
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());

        $reachable = true;

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame('fake-order-2', ShopifyOrderMapping::sole()->shopify_order_id);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertCount(2, $this->store->orders);
    }

    public function test_psp_server_error_returns_503(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession();

        Http::fake(['*' => Http::response(['error' => 'upstream'], 502)]);

        $this->confirm($session)
            ->assertStatus(503)
            ->assertJson(['error' => 'psp_unavailable']);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
    }

    public function test_aps_server_error_returns_503(): void
    {
        $this->gateway('amazon_payment_services', [
            'merchant_identifier' => 'merchant',
            'access_code' => 'access',
            'sha_request_phrase' => 'request-phrase',
        ]);
        $session = $this->checkoutSession('aps');

        Http::fake(['*' => Http::response('', 500)]);

        $this->confirm($session)
            ->assertStatus(503)
            ->assertJson(['error' => 'psp_unavailable']);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
    }

    public function test_declined_payment_still_returns_402(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession();

        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'REJECTED']))]);

        $this->confirm($session)
            ->assertStatus(402)
            ->assertJson(['ok' => false, 'error' => 'Payment not authorized', 'psp_status' => 'failed']);

        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_transaction_unknown_to_the_psp_returns_402(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession();

        Http::fake(['*' => Http::response(['error' => 'not found'], 404)]);

        $this->confirm($session)
            ->assertStatus(402)
            ->assertExactJson(['ok' => false, 'error' => 'Payment not authorized']);
    }

    public function test_psp_credentials_error_returns_502_without_the_raw_psp_message(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession();

        Http::fake(['*' => Http::response(['error' => 'invalid secret key sk_test_secret'], 401)]);

        $response = $this->confirm($session)
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);

        $this->assertStringNotContainsString('sk_test_secret', $response->getContent());
        $this->assertStringNotContainsString('401', $response->getContent());
        $this->assertStringNotContainsString('tabby', $response->getContent());
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_pending_payment_returns_409_and_a_later_confirm_creates_the_order_once(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession();

        $status = 'CREATED';
        Http::fake(function () use (&$status) {
            return Http::response(PspAnswer::with(['status' => $status]));
        });

        $this->confirm($session)
            ->assertStatus(409)
            ->assertHeader('Retry-After', '5')
            ->assertJson(['ok' => false, 'error' => 'payment_pending', 'retry_after' => 5]);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());

        $status = 'AUTHORIZED';

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertSame('fake-order-2', ShopifyOrderMapping::sole()->shopify_order_id);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertCount(2, $this->store->orders);
    }

    public static function terminalStatuses(): array
    {
        return [
            'tabby rejected' => ['tabby', 'REJECTED'],
            'tabby expired' => ['tabby', 'EXPIRED'],
            'tamara declined' => ['tamara', 'declined'],
            'tamara expired' => ['tamara', 'expired'],
            'tamara canceled' => ['tamara', 'canceled'],
            'tamara refunded' => ['tamara', 'fully_refunded'],
            'tap abandoned' => ['tap', 'ABANDONED'],
            'tap restricted' => ['tap', 'RESTRICTED'],
            'tap timed out' => ['tap', 'TIMEDOUT'],
            'tap declined' => ['tap', 'DECLINED'],
            'tap cancelled' => ['tap', 'CANCELLED'],
            'aps authorization failed' => ['aps', '03'],
            'aps capture failed' => ['aps', '05'],
            'aps voided' => ['aps', '08'],
            'aps purchase failed' => ['aps', '13'],
        ];
    }

    #[DataProvider('terminalStatuses')]
    public function test_terminal_psp_status_returns_402(string $psp, string $status): void
    {
        $session = $this->pspSession($psp);
        Http::fake(['*' => Http::response(PspAnswer::with($this->pspAnswers($psp, $status)))]);

        $this->confirm($session)
            ->assertStatus(402)
            ->assertJson(['ok' => false, 'error' => 'Payment not authorized', 'psp_status' => 'failed']);

        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public static function unknownStatuses(): array
    {
        return [
            'tabby' => ['tabby', 'SOMETHING_NEW'],
            'tamara' => ['tamara', 'SOMETHING_NEW'],
            'tamara partially refunded' => ['tamara', 'partially_refunded'],
            'tap' => ['tap', 'SOMETHING_NEW'],
            'tap unknown' => ['tap', 'UNKNOWN'],
            'aps' => ['aps', '99'],
            'aps refund failed' => ['aps', '07'],
            'aps void failed' => ['aps', '09'],
        ];
    }

    #[DataProvider('unknownStatuses')]
    public function test_unknown_psp_status_is_not_treated_as_pending(string $psp, string $status): void
    {
        $session = $this->pspSession($psp);
        Http::fake(['*' => Http::response(PspAnswer::with($this->pspAnswers($psp, $status)))]);

        $this->confirm($session)
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);

        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_aps_check_status_rejected_returns_502_and_record_payment_keeps_the_session_open(): void
    {
        $session = $this->pspSession('aps');
        $session->paymentTransactions()->delete();
        Http::fake(['*' => Http::response(PspAnswer::with(['response_code' => '00008', 'response_message' => 'Signature mismatch']))]);

        $this->postJson('/api/v1/checkout/record-payment', [
            'session_id' => $session->session_uuid,
            'psp_type' => 'aps',
            'psp_transaction_id' => 'fort-1',
        ], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['status' => PaymentTransaction::STATUS_PENDING]);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $this->confirm($session)
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);
    }

    public static function tamaraPendingStatuses(): array
    {
        return [['on_hold'], ['authorise_pending'], ['updated']];
    }

    #[DataProvider('tamaraPendingStatuses')]
    public function test_tamara_in_progress_status_is_pending_until_the_session_expires(string $status): void
    {
        $session = $this->pspSession('tamara');
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => $status]))]);

        // Card 10.8: Tamara is working on it, so money may be taken.
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending', 'waiting_for' => 'provider']);

        $this->travel(31)->minutes();

        $this->confirm($session)->assertStatus(402)->assertJson(['error' => 'payment_expired']);
    }

    /** Card 10.8: a checkout the shopper has not completed at the provider waits for the shopper; nothing taken. */
    public static function notCompletedByTheShopper(): array
    {
        return [
            'tamara new' => ['tamara', 'new'],
            'tabby created' => ['tabby', 'CREATED'],
            'tabby new' => ['tabby', 'NEW'],
        ];
    }

    #[DataProvider('notCompletedByTheShopper')]
    public function test_a_payment_the_shopper_has_not_completed_waits_for_the_shopper(string $psp, string $status): void
    {
        $session = $this->pspSession($psp);
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => $status]))]);

        $this->confirm($session)
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'payment_pending', 'retry_after' => 5, 'waiting_for' => 'shopper']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
    }

    public function test_aps_purchase_success_creates_the_order(): void
    {
        $session = $this->pspSession('aps');
        Http::fake(['*' => Http::response(PspAnswer::with($this->pspAnswers('aps', '14')))]);

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $session->paymentTransactions()->sole()->status);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
    }

    public function test_pending_payment_past_session_expiry_is_final(): void
    {
        $session = $this->pspSession('tap');
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'INITIATED']))]);

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending']);

        $this->travel(31)->minutes();

        $this->confirm($session)
            ->assertStatus(402)
            ->assertJson(['ok' => false, 'error' => 'payment_expired', 'psp_status' => 'pending']);
    }

    public function test_missing_gateway_returns_502_and_record_payment_keeps_the_session_open(): void
    {
        $session = $this->checkoutSession(withTransaction: false);
        Http::fake();

        $this->postJson('/api/v1/checkout/record-payment', [
            'session_id' => $session->session_uuid,
            'psp_type' => 'tabby',
            'psp_transaction_id' => 'psp-tx-1',
        ], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['status' => PaymentTransaction::STATUS_PENDING]);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $this->confirm($session)
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);

        Http::assertNothingSent();
    }

    public function test_incomplete_gateway_config_returns_502_without_calling_the_psp(): void
    {
        $this->gateway('amazon_payment_services', ['merchant_identifier' => 'merchant', 'access_code' => 'access']);
        $session = $this->checkoutSession('aps');
        Http::fake();

        $this->confirm($session)
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);

        Http::assertNothingSent();
    }

    public function test_confirm_racing_another_confirm_answers_with_the_current_state(): void
    {
        $session = $this->pspSession('tabby');

        Http::fake(function () use ($session) {
            // The other confirm captured the payment while this one waited on the PSP.
            CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_CAPTURED]);

            return Http::response(PspAnswer::with(['status' => 'AUTHORIZED']));
        });

        $this->confirm($session)
            ->assertStatus(202)
            ->assertJson(['ok' => true, 'status' => 'processing']);
    }

    public function test_confirm_racing_a_finished_confirm_returns_the_order(): void
    {
        $session = $this->pspSession('tabby');
        $transaction = $session->paymentTransactions()->sole();

        Http::fake(function () use ($session, $transaction) {
            ShopifyOrderMapping::create([
                'tenant_id' => $session->tenant_id,
                'checkout_session_id' => $session->id,
                'payment_transaction_id' => $transaction->id,
                'shopify_order_id' => 'fake-order-1',
                'shopify_order_name' => '#1001',
            ]);
            CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_ORDER_CREATED]);

            return Http::response(PspAnswer::with(['status' => 'CLOSED']));
        });

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-1']);

        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    public function test_record_payment_survives_an_unreachable_psp_and_confirm_finishes_later(): void
    {
        $this->gateway('tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']);
        $session = $this->checkoutSession(withTransaction: false);

        $reachable = false;
        Http::fake(function () use (&$reachable) {
            if (! $reachable) {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(PspAnswer::with(['status' => 'CLOSED']));
        });

        $this->postJson('/api/v1/checkout/record-payment', [
            'session_id' => $session->session_uuid,
            'psp_type' => 'tabby',
            'psp_transaction_id' => 'psp-tx-1',
        ], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => PaymentTransaction::STATUS_PENDING, 'psp_status' => null]);

        $this->confirm($session)->assertStatus(503);

        $reachable = true;

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created']);

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $session->paymentTransactions()->sole()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }
}
