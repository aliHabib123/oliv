<?php

namespace Tests\Feature;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTestRun;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Payment\PaymentTestRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Card 5.2: "Test payment" makes a small sandbox payment on the provider's hosted page, then
 * records the provider's answer and webhook on a PaymentTestRun only: never a checkout session,
 * a transaction or an order. Webhooks are checked with the run's own gateway keys.
 */
class PaymentTestRunTest extends TestCase
{
    use RefreshDatabase;

    private const TABBY_KEY = 'sk_test_tabby_secret_0001';

    private const TAP_KEY = 'sk_test_tap_secret_0001';

    private const TAMARA_TOKEN = 'tamara-token-secret-0001';

    private const TAMARA_NOTIFY = 'tamara-notify-secret-0001';

    private const APS_CONFIG = [
        'merchant_identifier' => 'merchant123',
        'access_code' => 'aps-access-secret-0001',
        'sha_request_phrase' => 'aps-request-phrase-0001',
        'sha_response_phrase' => 'aps-response-phrase-0001',
        'sha_type' => 'SHA-256',
    ];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function gateway(string $type, array $config, bool $testMode = true, ?Tenant $tenant = null): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => $testMode,
            'config' => $config,
        ]);
    }

    private function tabbyRun(?PaymentGateway $gateway = null): PaymentTestRun
    {
        Http::fake(['api.tabby.ai/api/v2/checkout' => Http::response([
            'id' => 'tabby-pay-1',
            'payment' => ['id' => 'tabby-pay-1'],
            'configuration' => ['available_products' => ['installments' => [['web_url' => 'https://checkout.tabby.ai/pay/1']]]],
        ])]);

        return app(PaymentTestRunner::class)->start($gateway ?? $this->gateway('tabby', ['public_key' => 'pk_test_1', 'secret_key' => self::TABBY_KEY]), 'AED');
    }

    private function assertNoCheckoutTouched(): void
    {
        $this->assertSame(0, CheckoutSession::count());
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_tabby_creates_a_small_sandbox_checkout_with_the_test_buyer_and_its_own_return_pages(): void
    {
        $run = $this->tabbyRun();

        $this->assertSame(PaymentTestRun::STATUS_WAITING, $run->status);
        $this->assertSame('tabby-pay-1', $run->psp_reference);
        $this->assertSame('https://checkout.tabby.ai/pay/1', $run->payment_url);

        Http::assertSent(function (Request $request) use ($run) {
            return $request->url() === 'https://api.tabby.ai/api/v2/checkout'
                && $request->hasHeader('Authorization', 'Bearer '.self::TABBY_KEY)
                && $request['payment']['amount'] === '10.00'
                && $request['payment']['currency'] === 'AED'
                && $request['payment']['buyer']['email'] === PaymentTestRunner::TEST_EMAIL
                && $request['payment']['order']['reference_id'] === $run->merchant_reference
                && $request['merchant_urls']['success'] === route('payments.test-run.return', ['run' => $run, 'outcome' => 'success']);
        });
        $this->assertNoCheckoutTouched();
    }

    public function test_three_decimal_currencies_test_with_one_unit(): void
    {
        $this->assertSame('1.000', PaymentTestRunner::amountFor('KWD'));
        $this->assertSame('10.00', PaymentTestRunner::amountFor('SAR'));
    }

    public function test_a_refused_key_is_said_in_plain_words_without_the_key(): void
    {
        Http::fake(['api.tabby.ai/*' => Http::response(['error' => 'bad key '.self::TABBY_KEY], 401)]);

        $run = app(PaymentTestRunner::class)->start($this->gateway('tabby', ['public_key' => 'pk_test_1', 'secret_key' => self::TABBY_KEY]), 'AED');

        $this->assertSame(PaymentTestRun::STATUS_CREATE_FAILED, $run->status);
        $this->assertStringContainsString('Tabby refused the secret key', $run->status_message);
        $this->assertStringNotContainsString(self::TABBY_KEY, $run->status_message);
        $this->assertTrue($run->isFinished());
    }

    public function test_live_gateways_cannot_make_a_test_payment(): void
    {
        $live = $this->gateway('tabby', ['public_key' => 'pk_1', 'secret_key' => 'sk_live_1'], testMode: false);

        $this->assertFalse(PaymentTestRunner::supports($live));
        $this->assertFalse(PaymentTestRunner::supports($this->gateway('stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_1'])));

        $this->expectException(\InvalidArgumentException::class);
        app(PaymentTestRunner::class)->start($live, 'AED');
    }

    public function test_tamara_creates_a_sandbox_checkout_that_notifies_the_tamara_webhook(): void
    {
        Http::fake(['api-sandbox.tamara.co/checkout' => Http::response(['order_id' => 'tam-order-1', 'checkout_url' => 'https://checkout-sandbox.tamara.co/1'])]);

        $run = app(PaymentTestRunner::class)->start($this->gateway('tamara', ['api_token' => self::TAMARA_TOKEN, 'notification_webhook_id' => self::TAMARA_NOTIFY]), 'SAR');

        $this->assertSame('tam-order-1', $run->psp_reference);
        $this->assertSame('https://checkout-sandbox.tamara.co/1', $run->payment_url);
        Http::assertSent(fn (Request $request) => $request['country_code'] === 'SA'
            && $request['total_amount'] === ['amount' => 10.0, 'currency' => 'SAR']
            && $request['merchant_url']['notification'] === url('/api/webhooks/tamara')
            && $request['merchant_url']['cancel'] === route('payments.test-run.return', ['run' => $run, 'outcome' => 'cancel']));
    }

    public function test_tap_creates_a_charge_whose_webhook_comes_to_the_test_run(): void
    {
        Http::fake(['api.tap.company/v2/charges' => Http::response(['id' => 'chg_test_1', 'transaction' => ['url' => 'https://sandbox.payments.tap.company/1']])]);

        $run = app(PaymentTestRunner::class)->start($this->gateway('tap', ['public_key' => 'pk_test_1', 'secret_key' => self::TAP_KEY]), 'KWD');

        $this->assertSame('chg_test_1', $run->psp_reference);
        Http::assertSent(fn (Request $request) => (float) $request['amount'] === 1.0
            && $request['currency'] === 'KWD'
            && $request['post']['url'] === route('payments.test-run.tap-webhook', ['run' => $run])
            && $request['redirect']['url'] === route('payments.test-run.return', ['run' => $run, 'outcome' => 'redirect']));
    }

    public function test_tap_with_a_live_key_sends_nothing(): void
    {
        $run = app(PaymentTestRunner::class)->start($this->gateway('tap', ['public_key' => 'pk_live_1', 'secret_key' => 'sk_live_1']), 'KWD');

        $this->assertSame(PaymentTestRun::STATUS_CREATE_FAILED, $run->status);
        Http::assertNothingSent();
    }

    public function test_the_return_page_asks_the_provider_and_shows_the_result_without_a_checkout(): void
    {
        $run = $this->tabbyRun();
        Http::fake(['api.tabby.ai/api/v2/payments/tabby-pay-1' => Http::response(['id' => 'tabby-pay-1', 'status' => 'AUTHORIZED', 'amount' => '10.00', 'currency' => 'AED'])]);

        // The query string says nothing that counts: the status comes from Tabby.
        $this->get(route('payments.test-run.return', ['run' => $run, 'outcome' => 'success']).'?payment_id=other')
            ->assertOk()
            ->assertSee('Test payment went through');

        $run->refresh();
        $this->assertSame(PaymentTestRun::STATUS_PAID, $run->status);
        $this->assertSame('success', $run->return_outcome);
        $this->assertFalse($run->isFinished(), 'still waiting for the webhook');
        $this->assertNoCheckoutTouched();
    }

    public function test_a_declined_payment_is_shown_as_declined(): void
    {
        $run = $this->tabbyRun();
        Http::fake(['api.tabby.ai/api/v2/payments/*' => Http::response(['status' => 'REJECTED'])]);

        $this->get(route('payments.test-run.return', ['run' => $run, 'outcome' => 'failure']))->assertSee('declined');

        $this->assertSame(PaymentTestRun::STATUS_DECLINED, $run->fresh()->status);
    }

    public function test_a_signed_tabby_webhook_is_recorded_on_the_test_run_only(): void
    {
        $run = $this->tabbyRun();
        Http::fake(['api.tabby.ai/api/v2/payments/*' => Http::response(['status' => 'AUTHORIZED', 'amount' => '10.00', 'currency' => 'AED'])]);
        $body = json_encode(['id' => 'tabby-pay-1', 'status' => 'authorized', 'amount' => '10.00', 'currency' => 'AED']);

        $this->call('POST', '/api/webhooks/tabby', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TABBY_SIGNATURE' => hash_hmac('sha256', $body, self::TABBY_KEY)], $body)
            ->assertOk();

        $run->refresh();
        $this->assertSame(PaymentTestRun::WEBHOOK_VERIFIED, $run->webhook_status);
        $this->assertSame('authorized', $run->webhook_event);
        $this->assertSame(PaymentTestRun::STATUS_PAID, $run->status);
        $this->assertTrue($run->isFinished());
        $this->assertNoCheckoutTouched();
    }

    public function test_a_webhook_signed_with_another_clients_key_is_rejected_and_never_overwrites_a_verified_one(): void
    {
        $run = $this->tabbyRun();
        $this->gateway('tabby', ['public_key' => 'pk_test_2', 'secret_key' => 'sk_test_other_client'], tenant: Tenant::create(['name' => 'Other', 'status' => 'active']));
        $body = json_encode(['id' => 'tabby-pay-1', 'status' => 'rejected']);

        $this->call('POST', '/api/webhooks/tabby', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TABBY_SIGNATURE' => hash_hmac('sha256', $body, 'sk_test_other_client')], $body);

        $this->assertSame(PaymentTestRun::WEBHOOK_REJECTED, $run->fresh()->webhook_status);
        $this->assertSame(PaymentTestRun::STATUS_WAITING, $run->fresh()->status);

        $run->update(['webhook_status' => PaymentTestRun::WEBHOOK_VERIFIED]);
        $this->call('POST', '/api/webhooks/tabby', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TABBY_SIGNATURE' => 'forged'], $body);
        $this->assertSame(PaymentTestRun::WEBHOOK_VERIFIED, $run->fresh()->webhook_status);
    }

    public function test_a_signed_tamara_notification_is_recorded_and_the_order_is_never_authorised(): void
    {
        Http::fake([
            'api-sandbox.tamara.co/checkout' => Http::response(['order_id' => 'tam-order-1', 'checkout_url' => 'https://checkout-sandbox.tamara.co/1']),
            'api-sandbox.tamara.co/orders/tam-order-1' => Http::response(['status' => 'approved', 'total_amount' => ['amount' => 10, 'currency' => 'SAR']]),
        ]);
        $run = app(PaymentTestRunner::class)->start($this->gateway('tamara', ['api_token' => self::TAMARA_TOKEN, 'notification_webhook_id' => self::TAMARA_NOTIFY]), 'SAR');
        $body = json_encode(['order_id' => 'tam-order-1', 'event_type' => 'order_approved']);

        $this->call('POST', '/api/webhooks/tamara', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TAMARA_SIGNATURE' => hash_hmac('sha256', $body, self::TAMARA_NOTIFY)], $body)
            ->assertOk();

        $run->refresh();
        $this->assertSame(PaymentTestRun::WEBHOOK_VERIFIED, $run->webhook_status);
        $this->assertSame(PaymentTestRun::STATUS_PAID, $run->status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/authorise'));
        $this->assertNoCheckoutTouched();
    }

    public function test_a_signed_tap_webhook_on_the_test_run_url_is_recorded(): void
    {
        Http::fake([
            'api.tap.company/v2/charges' => Http::response(['id' => 'chg_test_1', 'transaction' => ['url' => 'https://sandbox.payments.tap.company/1']]),
            'api.tap.company/v2/charges/chg_test_1' => Http::response(['id' => 'chg_test_1', 'status' => 'CAPTURED', 'amount' => 1, 'currency' => 'KWD']),
        ]);
        $run = app(PaymentTestRunner::class)->start($this->gateway('tap', ['public_key' => 'pk_test_1', 'secret_key' => self::TAP_KEY]), 'KWD');
        $payload = ['id' => 'chg_test_1', 'amount' => 1, 'currency' => 'KWD', 'status' => 'CAPTURED', 'reference' => ['gateway' => 'g1', 'payment' => 'p1'], 'transaction' => ['created' => '1700000000']];
        $hash = hash_hmac('sha256', 'x_idchg_test_1x_amount1.000x_currencyKWDx_gateway_referenceg1x_payment_referencep1x_statusCAPTUREDx_created1700000000', self::TAP_KEY);

        $this->postJson(route('payments.test-run.tap-webhook', ['run' => $run]), $payload, ['hashstring' => $hash])->assertOk();

        $run->refresh();
        $this->assertSame(PaymentTestRun::WEBHOOK_VERIFIED, $run->webhook_status);
        $this->assertSame(PaymentTestRun::STATUS_PAID, $run->status);

        // Another charge id on this run's URL is not taken.
        $this->postJson(route('payments.test-run.tap-webhook', ['run' => $run]), [...$payload, 'id' => 'chg_other'], ['hashstring' => $hash])->assertNotFound();
        $this->assertNoCheckoutTouched();
    }

    public function test_aps_form_is_signed_and_its_signed_return_is_confirmed_with_a_status_check(): void
    {
        $gateway = $this->gateway('amazon_payment_services', self::APS_CONFIG);
        $run = app(PaymentTestRunner::class)->start($gateway, 'AED');
        Http::assertNothingSent();

        $form = app(PaymentTestRunner::class)->apsForm($run);
        $this->assertSame('https://sbcheckout.payfort.com/FortAPI/paymentPage', $form['action']);
        $this->assertSame('1000', $form['fields']['amount']);
        $this->assertSame($run->merchant_reference, $form['fields']['merchant_reference']);
        $this->assertSame(64, strlen($form['fields']['signature']));

        Http::fake(['sbcheckout.payfort.com/FortAPI/paymentApi' => Http::response([
            'response_code' => '12000', 'transaction_status' => '14', 'merchant_reference' => $run->merchant_reference, 'fort_id' => '1690000000001',
        ])]);
        $answer = ['command' => 'PURCHASE', 'merchant_reference' => $run->merchant_reference, 'response_message' => 'Success', 'status' => '14'];
        $answer['signature'] = hash('sha256', 'aps-response-phrase-0001'.collect($answer)->sortKeys()->map(fn ($v, $k) => "{$k}={$v}")->implode('').'aps-response-phrase-0001');

        $this->post(route('payments.test-run.return', ['run' => $run, 'outcome' => 'return']), $answer)
            ->assertOk()
            ->assertSee('Test payment went through');

        $run->refresh();
        $this->assertSame(PaymentTestRun::STATUS_PAID, $run->status);
        $this->assertSame('1690000000001', $run->psp_reference);
        $this->assertTrue($run->isFinished(), 'APS sends no webhook');
    }

    public function test_aps_return_with_a_bad_signature_is_not_noted(): void
    {
        $run = app(PaymentTestRunner::class)->start($this->gateway('amazon_payment_services', self::APS_CONFIG), 'AED');

        $this->post(route('payments.test-run.return', ['run' => $run, 'outcome' => 'return']), ['merchant_reference' => $run->merchant_reference, 'signature' => 'forged'])
            ->assertOk();

        $this->assertNull($run->fresh()->returned_at);
        Http::assertNothingSent();
    }

    public function test_an_unknown_test_run_is_not_found(): void
    {
        $this->get('/payments/test-runs/00000000-0000-0000-0000-000000000000/success')->assertNotFound();
    }

    public function test_tabby_with_a_live_key_in_test_mode_sends_nothing(): void
    {
        $run = app(PaymentTestRunner::class)->start($this->gateway('tabby', ['public_key' => 'pk_1', 'secret_key' => 'sk_live_tabby_1']), 'AED');

        $this->assertSame(PaymentTestRun::STATUS_CREATE_FAILED, $run->status);
        $this->assertStringContainsString('live Tabby key', $run->status_message);
        Http::assertNothingSent();
    }

    public function test_once_the_gateway_leaves_test_mode_the_provider_is_never_asked(): void
    {
        $run = $this->tabbyRun();
        $run->gateway->update(['is_test_mode' => false]);
        Http::fake(['api.tabby.ai/api/v2/payments/*' => Http::response(['status' => 'AUTHORIZED'])]);

        $this->get(route('payments.test-run.return', ['run' => $run, 'outcome' => 'success']))->assertOk();
        app(PaymentTestRunner::class)->check($run->fresh());

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/api/v2/payments/'));
        $this->assertSame(PaymentTestRun::STATUS_WAITING, $run->fresh()->status);
        $this->assertNull($run->fresh()->returned_at);
    }

    public function test_an_unsigned_aps_return_is_not_noted_when_no_response_phrase_is_saved(): void
    {
        $config = self::APS_CONFIG;
        unset($config['sha_response_phrase']);
        $run = app(PaymentTestRunner::class)->start($this->gateway('amazon_payment_services', $config), 'AED');

        $this->post(route('payments.test-run.return', ['run' => $run, 'outcome' => 'return']), ['response_message' => str_repeat('x', 500)])
            ->assertOk();

        $this->assertNull($run->fresh()->returned_at);
        $this->assertNull($run->fresh()->return_outcome);
        Http::assertNothingSent();
    }

    public function test_a_long_return_outcome_is_cut_to_100_characters(): void
    {
        $run = $this->tabbyRun();
        Http::fake(['api.tabby.ai/api/v2/payments/*' => Http::response(['status' => 'CREATED'])]);

        app(PaymentTestRunner::class)->returned($run, str_repeat('y', 500));

        $this->assertSame(100, strlen($run->fresh()->return_outcome));
    }
}
