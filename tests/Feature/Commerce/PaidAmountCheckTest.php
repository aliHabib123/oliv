<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\InvalidStateTransitionException;
use App\Jobs\CreateShopifyOrderJob;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Checkout\CheckoutReconciler;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\PspPaymentStatus;
use App\Support\CurrencyExponent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.12: a session is paid only when the PSP's paid amount and currency are the session's, at
 * the currency's exponent. A mismatch flags the session amount_mismatch, alerts staff and never
 * places the order; confirm answers 409 payment_review. Paid without an amount (or a zero one) is not
 * verified: confirm answers payment_pending and the reconciler hands it to staff at the cap.
 */
class PaidAmountCheckTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIGS = [
        'tabby' => ['tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_tabby']],
        'tamara' => ['tamara', ['api_token' => 'tamara_token', 'notification_webhook_id' => 'tamara-secret']],
        'tap' => ['tap', ['public_key' => 'pk_test', 'secret_key' => 'sk_tap']],
        'aps' => ['amazon_payment_services', ['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'resp']],
    ];

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        Role::create(['name' => 'super_admin']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $this->staff->assignRole('super_admin');
    }

    private function checkoutSession(string $psp, string $amount = '298.00', string $currency = 'AED', bool $stale = false, string $pspId = 'psp-tx-1'): CheckoutSession
    {
        [$type, $config] = self::CONFIGS[$psp];
        PaymentGateway::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'gateway_type' => $type],
            ['is_enabled' => true, 'is_test_mode' => true, 'config' => $config],
        );

        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'psp_type' => $psp,
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => $stale ? now()->subMinute() : now()->addMinutes(20),
        ]);

        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => $psp,
            'psp_transaction_id' => $pspId,
            // APS: the merchant reference the server issued (sdk-token), as PspAnswer echoes it.
            'psp_session_data' => in_array($psp, ['aps', 'amazon_payment_services'], true) ? [AmazonPaymentService::SERVER_REFERENCE => 'psp-tx-1'] : null,
            'status' => PaymentTransaction::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        return $session;
    }

    /**
     * A paid answer from the PSP's status call, with the amount in the PSP's own format; null leaves the amount out.
     */
    private static function paidAnswer(string $psp, ?string $amount, string $currency = 'AED'): array
    {
        return match ($psp) {
            'tabby' => ['status' => 'AUTHORIZED', ...($amount === null ? [] : ['amount' => $amount, 'currency' => $currency])],
            'tamara' => ['status' => 'approved', ...($amount === null ? [] : ['total_amount' => ['amount' => (float) $amount, 'currency' => $currency]])],
            'tap' => ['status' => 'CAPTURED', ...($amount === null ? [] : ['amount' => (float) $amount, 'currency' => $currency])],
            'aps' => ['response_code' => '12000', 'transaction_status' => '14', 'merchant_reference' => 'psp-tx-1', ...($amount === null ? [] : ['captured_amount' => (string) CurrencyExponent::toMinor($amount, $currency), 'authorized_amount' => (string) CurrencyExponent::toMinor($amount, $currency)])],
        };
    }

    public static function psps(): array
    {
        return ['tabby' => ['tabby'], 'tamara' => ['tamara'], 'tap' => ['tap'], 'aps' => ['aps']];
    }

    private function confirm(CheckoutSession $session): TestResponse
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function assertFlaggedWithoutOrder(CheckoutSession $session, int $ordersBefore): void
    {
        $session->refresh();
        $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->latest('id')->first()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertCount($ordersBefore, $this->store->orders);
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('does not match the checkout', $this->staff->notifications()->sole()->data['title']);
    }

    #[DataProvider('psps')]
    public function test_confirm_with_another_paid_amount_flags_the_session_and_places_no_order(string $psp): void
    {
        $session = $this->checkoutSession($psp);
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer($psp, '29.80'))));

        $this->confirm($session)
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'payment_review', 'current_status' => CheckoutSession::STATUS_PAYMENT_INITIATED]);
        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
        $this->assertStringContainsString('paid 29.80 ', $this->staff->notifications()->sole()->data['body']);

        // Final: a repeat confirm answers the same without asking the PSP again.
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
        Http::assertSentCount(1);
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_another_currency_is_a_mismatch(): void
    {
        $session = $this->checkoutSession('tabby');
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tabby', '298.00', 'SAR'))));

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
    }

    #[DataProvider('psps')]
    public function test_reconciler_flags_a_mismatch_and_places_no_order(string $psp): void
    {
        $session = $this->checkoutSession($psp, stale: true);
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer($psp, '300.00'))));

        $this->assertSame(0, Artisan::call('checkout:expire-sessions'));
        $this->assertSame(0, Artisan::call('checkout:expire-sessions'));

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
        // Flagged sessions wait for staff: the second run left it alone.
        Http::assertSentCount(1);
    }

    public function test_record_payment_with_another_amount_flags_the_session(): void
    {
        $session = $this->checkoutSession('tap', pspId: 'chg_other');
        $session->paymentTransactions()->delete();
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tap', '1.00'))));

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_paid'], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => PaymentTransaction::STATUS_PENDING, 'psp_status' => 'captured']);

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
    }

    /* ---- Webhooks and callbacks ---- */

    public function test_tabby_webhook_with_another_amount_flags_the_session(): void
    {
        $session = $this->checkoutSession('tabby');
        $ordersBefore = count($this->store->orders);
        $payload = ['id' => 'psp-tx-1', 'status' => 'authorized', 'amount' => '200.00', 'currency' => 'AED'];

        $this->postJson('/api/webhooks/tabby', $payload, ['X-Tabby-Signature' => hash_hmac('sha256', json_encode($payload), 'sk_tabby')])->assertOk();

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
    }

    public function test_tamara_webhook_reads_the_order_amount_from_tamara(): void
    {
        $session = $this->checkoutSession('tamara');
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tamara', '150.00'))));
        $payload = ['order_id' => 'psp-tx-1', 'event_type' => 'order_approved'];

        $this->postJson('/api/webhooks/tamara', $payload, ['X-Tamara-Signature' => hash_hmac('sha256', json_encode($payload), 'tamara-secret')])->assertOk();

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
    }

    public static function tamaraOrderAnswers(): array
    {
        return [
            'tamara down' => [[], 503],
            'no amount' => [['status' => 'approved'], 200],
        ];
    }

    #[DataProvider('tamaraOrderAnswers')]
    public function test_tamara_webhook_without_the_order_amount_changes_nothing_and_asks_for_a_retry(array $order, int $status): void
    {
        $session = $this->checkoutSession('tamara');
        Http::fake(['*/orders/psp-tx-1' => Http::response($order, $status)]);
        $payload = ['order_id' => 'psp-tx-1', 'event_type' => 'order_approved'];

        $this->postJson('/api/webhooks/tamara', $payload, ['X-Tamara-Signature' => hash_hmac('sha256', json_encode($payload), 'tamara-secret')])->assertStatus(503);

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
        $this->assertNull($session->review_reason);
    }

    private static function tapHash(array $charge, string $secret): string
    {
        return hash_hmac('sha256', 'x_id'.$charge['id'].'x_amount'.CurrencyExponent::format($charge['amount'], $charge['currency']).'x_currency'.$charge['currency']
            .'x_gateway_referencegw-ref-1x_payment_referencepay-ref-1x_status'.$charge['status'].'x_created1764000000000', $secret);
    }

    private function tapCallback(CheckoutSession $session, array $charge): TestResponse
    {
        $charge = [...$charge, 'reference' => ['gateway' => 'gw-ref-1', 'payment' => 'pay-ref-1'], 'transaction' => ['created' => '1764000000000']];

        return $this->postJson('/api/v1/payments/tap/callback?session='.$session->session_uuid, $charge, ['hashstring' => self::tapHash($charge, 'sk_tap')]);
    }

    public function test_tap_callback_with_another_amount_flags_the_session(): void
    {
        $session = $this->checkoutSession('tap', pspId: 'chg_TS01A1');
        $ordersBefore = count($this->store->orders);

        $this->tapCallback($session, ['id' => 'chg_TS01A1', 'status' => 'CAPTURED', 'amount' => 29.8, 'currency' => 'AED'])->assertOk();

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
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

    public static function apsCallbackAmounts(): array
    {
        return [
            'lower amount' => [['amount' => '2980', 'currency' => 'AED']],
            'another currency' => [['amount' => '29800', 'currency' => 'SAR']],
        ];
    }

    #[DataProvider('apsCallbackAmounts')]
    public function test_aps_callback_with_another_amount_flags_the_session(array $amount): void
    {
        $session = $this->checkoutSession('aps', pspId: 'fort-1');
        $ordersBefore = count($this->store->orders);
        $payload = ['merchant_reference' => 'psp-tx-1', 'response_code' => '14000', 'status' => '14', 'fort_id' => 'fort-1', ...$amount];

        $this->postJson("/api/v1/payments/aps/callback?session={$session->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])->assertOk();

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
    }

    public function test_aps_callback_with_the_session_amount_is_paid(): void
    {
        $session = $this->checkoutSession('aps', '10.505', 'KWD', pspId: 'fort-1');
        $payload = ['merchant_reference' => 'psp-tx-1', 'response_code' => '14000', 'status' => '14', 'fort_id' => 'fort-1', 'amount' => '10505', 'currency' => 'KWD'];

        $this->postJson("/api/v1/payments/aps/callback?session={$session->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])->assertOk();

        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        $this->assertNull($session->fresh()->review_reason);
    }

    /* ---- Currency exponent ---- */

    #[DataProvider('psps')]
    public function test_three_decimal_kwd_exact_match_places_the_order(string $psp): void
    {
        $session = $this->checkoutSession($psp, '10.505', 'KWD');
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer($psp, '10.505', 'KWD'))));

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertNull($session->fresh()->review_reason);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    public function test_one_fils_off_in_kwd_is_a_mismatch(): void
    {
        $session = $this->checkoutSession('tap', '10.505', 'KWD');
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tap', '10.504', 'KWD'))));

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
    }

    /* ---- Paid without an amount: not verified (fails closed) ---- */

    public static function amountlessAnswers(): array
    {
        $answers = [];

        foreach (['tabby', 'tamara', 'tap', 'aps'] as $psp) {
            $answers["{$psp} no amount"] = [$psp, null];
            $answers["{$psp} zero amount"] = [$psp, '0'];
        }

        return $answers;
    }

    #[DataProvider('amountlessAnswers')]
    public function test_paid_without_an_amount_places_no_order_and_is_flagged_at_the_cap(string $psp, ?string $amount): void
    {
        $session = $this->checkoutSession($psp);
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer($psp, $amount))));

        $this->confirm($session)->assertStatus(409)->assertHeader('Retry-After')->assertJson(['error' => 'payment_pending']);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $session->update(['expires_at' => now()->subMinute()]);
        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS + 1; $run++) {
            Artisan::call('checkout:expire-sessions');
        }

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PSP_UNCLEAR, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertCount($ordersBefore, $this->store->orders);
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('needs checking', $this->staff->notifications()->sole()->data['body']);
    }

    public function test_record_payment_does_not_record_a_payment_without_an_amount(): void
    {
        $session = $this->checkoutSession('tap');
        $session->paymentTransactions()->delete();
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tap', null))));

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_paid'], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['status' => PaymentTransaction::STATUS_PENDING, 'psp_status' => null]);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertNull($session->fresh()->review_reason);
    }

    public function test_tap_verify_endpoint_does_not_record_a_payment_without_an_amount(): void
    {
        $session = $this->checkoutSession('tap', pspId: 'chg_TS01A1');
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tap', null))));

        $this->postJson('/api/v1/payments/tap/verify/chg_TS01A1', [], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(409)
            ->assertJson(['error' => 'payment_pending']);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
    }

    /* ---- APS: the CHECK_STATUS answer must be for this session's payment ---- */

    public static function foreignApsAnswers(): array
    {
        return [
            'another session\'s reference' => [['merchant_reference' => 'yc_another_session']],
            'no reference' => [['merchant_reference' => null]],
        ];
    }

    #[DataProvider('foreignApsAnswers')]
    public function test_aps_answer_for_another_payment_is_not_verified(array $change): void
    {
        $session = $this->checkoutSession('aps');
        $other = $this->checkoutSession('aps', pspId: 'yc_another_session');
        Http::fake(fn () => Http::response(array_filter([...self::paidAnswer('aps', '298.00'), ...$change], fn ($value) => $value !== null)));

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending']);

        $session->update(['expires_at' => now()->subMinute()]);
        $other->update(['status' => CheckoutSession::STATUS_EXPIRED]);
        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            Artisan::call('checkout:expire-sessions');
        }

        $this->assertSame(CheckoutSession::REVIEW_PSP_UNCLEAR, $session->fresh()->review_reason);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_aps_answer_for_another_fort_id_is_not_verified(): void
    {
        $session = $this->checkoutSession('aps', pspId: '169996200000158270');
        $session->paymentTransactions()->sole()->update(['psp_session_data' => [AmazonPaymentService::SERVER_REFERENCE => 'psp-tx-1']]);
        $fortId = '169996200000999999';
        Http::fake(function () use (&$fortId) {
            return Http::response([...self::paidAnswer('aps', '298.00'), 'fort_id' => $fortId]);
        });

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending']);
        $this->assertSame(0, ShopifyOrderMapping::count());

        $fortId = '169996200000158270';
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_aps_check_status_without_currency_compares_in_the_session_currency(): void
    {
        $paid = PspPaymentStatus::fromMinor('captured', '10505', null, 'KWD');

        $this->assertSame('10.505', $paid->amount);
        $this->assertNull($paid->currency);

        $this->assertSame('10.50', PspPaymentStatus::fromDecimal('authorized', 10.5, 'aed')->amount);
        $this->assertSame('AED', PspPaymentStatus::fromDecimal('authorized', 10.5, 'aed')->currency);
        $this->assertNull(PspPaymentStatus::fromDecimal('authorized', 'n/a', 'AED')->amount);
        $this->assertNull(PspPaymentStatus::fromDecimal('authorized', -1, 'AED')->amount);
        $this->assertNull(PspPaymentStatus::fromMinor('captured', '10.5', 'KWD')->amount);
        $this->assertNull(PspPaymentStatus::fromMinor('captured', '1050', null)->amount);
        $this->assertNull(PspPaymentStatus::fromMinor('captured', '0', 'AED')->amount);
        $this->assertNull(PspPaymentStatus::fromDecimal('captured', '0.00', 'AED')->amount);
    }

    /* ---- Never an order for a flagged session ---- */

    public function test_a_later_paid_report_without_an_amount_does_not_lift_the_flag(): void
    {
        $session = $this->checkoutSession('tabby');
        $ordersBefore = count($this->store->orders);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tabby', '1.00'))));
        $this->confirm($session)->assertStatus(409);

        $payload = ['id' => 'psp-tx-1', 'status' => 'authorized'];
        $this->postJson('/api/webhooks/tabby', $payload, ['X-Tabby-Signature' => hash_hmac('sha256', json_encode($payload), 'sk_tabby')])->assertOk();
        $session->update(['expires_at' => now()->subMinute()]);
        Artisan::call('checkout:expire-sessions');

        $this->assertFlaggedWithoutOrder($session, $ordersBefore);
    }

    public function test_store_order_is_refused_for_a_flagged_session_already_paid(): void
    {
        $session = $this->checkoutSession('tap');
        $transaction = $session->paymentTransactions()->sole();
        $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED, 'review_reason' => CheckoutSession::REVIEW_AMOUNT_MISMATCH, 'needs_review_at' => now()]);
        $ordersBefore = count($this->store->orders);

        try {
            app(CheckoutSessionService::class)->finishOrder($session, $transaction);
            $this->fail('An order was placed for a session flagged amount_mismatch.');
        } catch (InvalidStateTransitionException $e) {
            $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $e->currentState);
        }

        (new CreateShopifyOrderJob($session->id))->handle(app(CheckoutSessionService::class));
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review', 'current_status' => CheckoutSession::STATUS_CAPTURED]);

        $this->assertCount($ordersBefore, $this->store->orders);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_flagged_session_is_never_reopened_or_handed_over(): void
    {
        $session = $this->checkoutSession('tap');
        $transaction = $session->paymentTransactions()->sole();
        $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $service = app(CheckoutSessionService::class);

        $session->update(['status' => CheckoutSession::STATUS_EXPIRED, 'review_reason' => CheckoutSession::REVIEW_AMOUNT_MISMATCH, 'needs_review_at' => now()]);
        $this->assertNull($service->paidOnClosedSession($session, $transaction, 'test'));
        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);

        $session->update(['status' => CheckoutSession::STATUS_CAPTURED]);
        $this->assertNull($service->handOrderToStaff($session, 'Store down'));
        $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $session->fresh()->review_reason);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
    }

    public function test_mismatch_alert_tells_staff_to_check_for_a_store_order(): void
    {
        $session = $this->checkoutSession('tabby');
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(self::paidAnswer('tabby', '1.00'))));

        $this->confirm($session)->assertStatus(409);

        $this->assertStringContainsString('whether a store order exists', $this->staff->notifications()->sole()->data['body']);
    }

    /* ---- mark_paid_failed cleared at order_created (from B16) ---- */

    public function test_mark_paid_failed_flag_is_cleared_when_the_session_reaches_order_created(): void
    {
        $session = $this->checkoutSession('tap');
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED]);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $this->store->markPaidFailures = 1;
        $service = app(CheckoutSessionService::class);

        try {
            $service->placeOrder($session, $session->paymentTransactions()->sole());
        } catch (\Throwable) {
        }
        $this->assertSame(CheckoutSession::REVIEW_MARK_PAID_FAILED, $service->handOrderToStaff($session, 'Store down'));

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->status);
        $this->assertNull($session->review_reason);
        $this->assertNull($session->needs_review_at);
    }

    public function test_other_review_reasons_stay_at_order_created(): void
    {
        $session = $this->checkoutSession('tap');
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED, 'review_reason' => CheckoutSession::REVIEW_PAID_AFTER_CLOSE]);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);

        app(CheckoutSessionService::class)->finishOrder($session, $session->paymentTransactions()->sole());

        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_CLOSE, $session->fresh()->review_reason);
    }
}
