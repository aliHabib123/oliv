<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\PspApiException;
use App\Exceptions\WalletPaymentException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Checkout\CheckoutReconciler;
use App\Services\Checkout\OpenPayments;
use App\Services\Checkout\WalletPaymentService;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\PaymentReturnUrls;
use App\Services\Payment\PayPalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 10.8: PayPal for shoppers with the client's own PayPal app. The server creates one order
 * per session (intent CAPTURE) and answers its approval link; confirm, record-payment and
 * checkout:expire-sessions capture an approved order while the checkout takes payment and check
 * the amount and currency; the webhook (verified by PayPal) settles orders nobody confirmed.
 * PayPal's answers are faked.
 */
class PayPalCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'paypal-client-maison';

    private const CLIENT_SECRET = 'paypal-secret-maison-8c1d';

    private const WEBHOOK_ID = 'WH-MAISON-1';

    private const SANDBOX = 'https://api-m.sandbox.paypal.com';

    private const SCHEMAS = 'https://contracts.yottocode.com/payments/v1/';

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    private PaymentGateway $gateway;

    /** @var list<array> orders as read back from PayPal, in order (then the last status stays) */
    private array $reads = [];

    private ?array $captured = null;

    private ?array $captureError = null;

    private string $verification = 'SUCCESS';

    private ?\Closure $answer = null;

    private int $ordersCreated = 0;

    /** @var list<array{message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://portal.yottocode.com']);
        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'paypal-device-1');

        $this->tenant = Tenant::create(['name' => 'Maison Nour', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->gateway = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'paypal',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET, 'webhook_id' => self::WEBHOOK_ID],
        ]);

        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = ['message' => $e->message, 'context' => $e->context]);
        $this->fakePayPal();
    }

    private function order(string $status, array $overrides = []): array
    {
        return [
            'id' => 'ORDER-MAISON-1',
            'status' => $status,
            'purchase_units' => [['reference_id' => 'x', 'custom_id' => 'yc:1:x', 'amount' => ['currency_code' => 'USD', 'value' => '313.50']]],
            'links' => [
                ['rel' => 'self', 'href' => self::SANDBOX.'/v2/checkout/orders/ORDER-MAISON-1'],
                ['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER-MAISON-1'],
            ],
            ...$overrides,
        ];
    }

    private function completed(string $value = '313.50', string $currency = 'USD', string $captureStatus = 'COMPLETED'): array
    {
        return $this->order('COMPLETED', ['purchase_units' => [[
            'amount' => ['currency_code' => $currency, 'value' => $value],
            'payments' => ['captures' => [['id' => 'CAPTURE-1', 'status' => $captureStatus, 'amount' => ['currency_code' => $currency, 'value' => $value]]]],
        ]]]);
    }

    private function fakePayPal(): void
    {
        Http::fake(function (Request $request) {
            if ($this->answer && ($answer = ($this->answer)($request)) !== null) {
                return $answer;
            }

            $url = $request->url();

            return match (true) {
                $url === self::SANDBOX.'/v1/oauth2/token' => Http::response(['access_token' => 'A21-token', 'token_type' => 'Bearer', 'expires_in' => 32400]),
                $url === self::SANDBOX.'/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => $this->verification]),
                $url === self::SANDBOX.'/v2/checkout/orders' => Http::response($this->order('PAYER_ACTION_REQUIRED', ['id' => 'ORDER-MAISON-'.(++$this->ordersCreated)]), 200),
                str_ends_with($url, '/capture') => $this->captureError
                    ? Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [$this->captureError]], 422)
                    : Http::response($this->captured ?? $this->completed(), 201),
                default => Http::response(count($this->reads) > 1 ? array_shift($this->reads) : ($this->reads[0] ?? $this->order('PAYER_ACTION_REQUIRED'))),
            };
        });
    }

    private function checkoutSession(array $overrides = []): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '313.50',
            'currency' => 'USD',
            'country' => 'US',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+15550000001',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Haddad', 'address1' => '1 Main St', 'city' => 'Austin', 'country_code' => 'US'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
            ...$overrides,
        ]);
    }

    private function initialize(CheckoutSession $session, array $body = [])
    {
        return $this->postJson('/api/v1/payments/paypal/initialize', ['session_id' => $session->session_uuid, ...$body], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function initializedSession(array $overrides = []): CheckoutSession
    {
        $session = $this->checkoutSession($overrides);
        $this->initialize($session)->assertOk();

        return $session->fresh();
    }

    private function confirm(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function assertMatchesSchema(string $schema, string $json): void
    {
        $validator = new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts'));
        $this->assertSame([], $validator->validate(json_decode($json), self::SCHEMAS.$schema.'.schema.json'));
    }

    private function webhook(string $type, CheckoutSession $session, bool $signed = true)
    {
        $customId = "yc:{$this->tenant->id}:{$session->session_uuid}";
        $orderId = (string) PaymentTransaction::where('checkout_session_id', $session->id)->value('psp_transaction_id');
        $resource = $type === 'CHECKOUT.ORDER.APPROVED'
            ? $this->order('APPROVED', ['id' => $orderId, 'purchase_units' => [['custom_id' => $customId, 'amount' => ['currency_code' => 'USD', 'value' => '313.50']]]])
            : ['id' => 'CAPTURE-1', 'status' => 'COMPLETED', 'custom_id' => $customId, 'amount' => ['currency_code' => 'USD', 'value' => '313.50'], 'supplementary_data' => ['related_ids' => ['order_id' => $orderId]]];
        $headers = ['CONTENT_TYPE' => 'application/json'];

        if ($signed) {
            $headers += [
                'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA',
                'HTTP_PAYPAL_CERT_URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
                'HTTP_PAYPAL_TRANSMISSION_ID' => 'tx-1',
                'HTTP_PAYPAL_TRANSMISSION_SIG' => 'sig-1',
                'HTTP_PAYPAL_TRANSMISSION_TIME' => now()->toIso8601String(),
            ];
        }

        return $this->call('POST', '/api/webhooks/paypal', [], [], [], $headers, json_encode(['id' => 'WH-EVT-1', 'event_type' => $type, 'resource' => $resource]));
    }

    public function test_initialize_creates_one_order_from_the_session_and_answers_the_approval_link(): void
    {
        $session = $this->checkoutSession();

        $response = $this->initialize($session, ['return_scheme' => 'com.maisonnour.app'])->assertOk();

        $transaction = PaymentTransaction::sole();
        $response->assertExactJson([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'psp_type' => 'paypal',
            'order_id' => 'ORDER-MAISON-1',
            'approval_url' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER-MAISON-1',
            'return_url' => PaymentReturnUrls::payPal('success', 'com.maisonnour.app'),
            'cancel_url' => PaymentReturnUrls::payPal('cancel', 'com.maisonnour.app'),
            'is_test_mode' => true,
        ]);
        $this->assertStringStartsWith('https://portal.yottocode.com/payments/paypal/success?app=com.maisonnour.app&signature=', $response->json('return_url'));
        $this->assertMatchesSchema('paypal_order', $response->getContent());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, $response->getContent().json_encode($this->logged));

        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'/v1/oauth2/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET))
            && $request['grant_type'] === 'client_credentials');
        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'/v2/checkout/orders'
            && $request->hasHeader('Authorization', 'Bearer A21-token')
            && $request->hasHeader('PayPal-Request-Id', "yottocode-checkout-{$session->session_uuid}")
            && $request['intent'] === 'CAPTURE'
            && $request['purchase_units'][0]['amount'] === ['currency_code' => 'USD', 'value' => '313.50']
            && $request['purchase_units'][0]['custom_id'] === "yc:{$this->tenant->id}:{$session->session_uuid}"
            && $request['payment_source']['paypal']['experience_context']['return_url'] === PaymentReturnUrls::payPal('success', 'com.maisonnour.app')
            && $request['payment_source']['paypal']['experience_context']['cancel_url'] === PaymentReturnUrls::payPal('cancel', 'com.maisonnour.app'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame('paypal', $session->fresh()->psp_type);

        // Again for the session: the same order, from what was recorded; nothing new at PayPal.
        $sent = count(Http::recorded());
        $this->initialize($session)->assertOk()->assertJson(['transaction_id' => $transaction->id, 'order_id' => 'ORDER-MAISON-1']);
        $this->assertSame(1, PaymentTransaction::count());
        $this->assertCount($sent, Http::recorded());
    }

    public function test_without_a_scheme_the_return_pages_stay_on_yottocode(): void
    {
        $this->initialize($this->checkoutSession())->assertOk()->assertJson([
            'return_url' => 'https://portal.yottocode.com/payments/paypal/success',
            'cancel_url' => 'https://portal.yottocode.com/payments/paypal/cancel',
        ]);

        $this->initialize($this->checkoutSession(), ['return_scheme' => 'https'])->assertStatus(422)->assertJson(['error' => 'validation_failed']);
    }

    public function test_the_signed_return_page_sends_the_browser_on_to_the_apps_scheme_only(): void
    {
        $path = fn (string $outcome, string $scheme) => Str::after(PaymentReturnUrls::payPal($outcome, $scheme), 'https://portal.yottocode.com');

        // PayPal adds token and PayerID; they are outside the signature.
        $this->get($path('success', 'com.maisonnour.app').'&token=ORDER-1&PayerID=P1')
            ->assertRedirect('com.maisonnour.app://payments/paypal/success');
        $this->get($path('cancel', 'com.maisonnour.app').'&token=ORDER-1')
            ->assertRedirect('com.maisonnour.app://payments/paypal/cancel');

        // Crafted or altered: the neutral page, never a redirect.
        $this->get('/payments/paypal/success?app=com.maisonnour.app')->assertOk();
        $this->get(str_replace('app=com.maisonnour.app', 'app=evil.app', $path('success', 'com.maisonnour.app')))->assertOk();
        $this->get(str_replace('/success?', '/cancel?', $path('success', 'com.maisonnour.app')))->assertOk();
        $this->get($path('success', 'com.maisonnour.app').'&extra=1')->assertOk();

        foreach (['https', 'javascript'] as $scheme) {
            $this->get(URL::signedRoute('payments.return', ['psp' => 'paypal', 'outcome' => 'success', 'app' => $scheme], absolute: false))->assertOk();
        }

        $this->get('/payments/paypal/success')->assertOk();
        $this->get('/payments/paypal/failure')->assertNotFound();
    }

    /** @return array<string, array{string, string, string}> */
    public static function payPalValues(): array
    {
        return [
            'two decimals' => ['313.5', 'USD', '313.50'],
            'no decimals at paypal' => ['1500.00', 'HUF', '1500'],
            'yen' => ['1500', 'JPY', '1500'],
        ];
    }

    #[DataProvider('payPalValues')]
    public function test_amounts_go_to_paypal_with_its_decimals(string $amount, string $currency, string $value): void
    {
        $this->assertSame($value, PayPalService::toPayPalValue($amount, $currency));
    }

    public function test_an_amount_paypal_cannot_take_is_a_psp_error_without_an_order(): void
    {
        $this->expectException(PspApiException::class);
        PayPalService::toPayPalValue('1500.50', 'TWD');
    }

    public function test_initialize_refusals(): void
    {
        $session = $this->checkoutSession(['amount' => '10.50', 'currency' => 'TWD']);
        $this->initialize($session)->assertStatus(502)->assertJson(['error' => 'psp_error']);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::SANDBOX.'/v2/checkout/orders');

        $session = $this->checkoutSession();
        $this->gateway->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['DE']]);
        $this->initialize($session)->assertStatus(422)->assertJson(['error' => 'provider_not_available_in_country', 'country' => 'US']);

        $this->gateway->update(['is_enabled' => false]);
        $answer = $this->initialize($session)->assertStatus(422)->assertJson(['error' => 'psp_not_configured']);
        $this->assertMatchesSchema('error', $answer->getContent());

        $this->gateway->update(['is_enabled' => true, 'show_in' => PaymentGateway::SHOW_IN_ALL]);
        $this->answer = fn () => Http::failedConnection();
        $this->initialize($session)->assertStatus(503)->assertJson(['error' => 'psp_unavailable', 'retry_after' => 5]);

        $this->answer = fn (Request $request) => str_ends_with($request->url(), '/oauth2/token')
            ? Http::response(['error' => 'invalid_client', 'error_description' => 'Client Authentication failed'], 401)
            : Http::response([], 500);
        $this->initialize($session)->assertStatus(502)->assertJson(['error' => 'psp_error']);
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);
    }

    public function test_an_open_order_of_an_expired_session_is_not_payable(): void
    {
        $session = $this->initializedSession();
        $this->travel(31)->minutes();

        $this->initialize($session)->assertStatus(409)->assertJson(['error' => 'session_not_payable', 'current_status' => 'expired']);
    }

    public function test_confirm_captures_the_approved_order_and_places_the_order(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED')];

        $this->confirm($session)->assertOk()->assertJson(['ok' => true, 'status' => 'order_created']);

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::sole()->status);
        $this->assertCount(1, $this->store->paidOrderIds);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::SANDBOX.'/v2/checkout/orders/ORDER-MAISON-1/capture'
            && $request->hasHeader('PayPal-Request-Id', 'yottocode-capture-ORDER-MAISON-1'));
    }

    public function test_an_order_captured_already_is_read_again(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED'), $this->completed()];
        $this->captureError = ['issue' => 'ORDER_ALREADY_CAPTURED'];

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_a_declined_funding_source_fails_the_payment(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED')];
        $this->captureError = ['issue' => 'INSTRUMENT_DECLINED'];

        $this->confirm($session)->assertStatus(402);
        $this->assertSame([], $this->store->paidOrderIds);
    }

    public function test_an_unapproved_order_is_pending_and_nothing_is_captured(): void
    {
        $session = $this->initializedSession();

        $answer = $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending', 'waiting_for' => 'shopper']);
        $this->assertSame([], (new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts')))
            ->validate(json_decode($answer->getContent()), 'https://contracts.yottocode.com/checkout/v1/payment_pending.schema.json'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
    }

    public function test_a_pending_capture_waits_for_paypal_not_the_shopper(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED')];
        $this->captured = $this->completed(captureStatus: 'PENDING');

        $answer = $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending', 'waiting_for' => 'provider']);
        $this->assertSame([], (new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts')))
            ->validate(json_decode($answer->getContent()), 'https://contracts.yottocode.com/checkout/v1/payment_pending.schema.json'));
    }

    public function test_paid_without_a_checkable_amount_waits_for_paypal(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->completed(value: '0.00')];

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending', 'waiting_for' => 'provider']);
    }

    /** @return array<string, array{string, string}> */
    public static function otherPaidAmounts(): array
    {
        return [
            'another amount' => ['10.00', 'USD'],
            'another currency' => ['313.50', 'EUR'],
        ];
    }

    #[DataProvider('otherPaidAmounts')]
    public function test_a_captured_amount_or_currency_other_than_the_session_is_held_for_staff(string $value, string $currency): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->completed($value, $currency)];

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
        $this->assertSame([], $this->store->paidOrderIds);
    }

    public function test_an_approved_order_with_another_total_is_not_captured(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED', ['purchase_units' => [['amount' => ['currency_code' => 'USD', 'value' => '1.00']]]])];

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
    }

    public function test_record_payment_captures_the_server_created_order_and_refuses_others(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED')];

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'paypal', 'psp_transaction_id' => 'ORDER-MAISON-1'], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => PaymentTransaction::STATUS_CAPTURED, 'psp_status' => 'captured']);

        $other = $this->checkoutSession();
        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $other->session_uuid, 'psp_type' => 'paypal', 'psp_transaction_id' => 'ORDER-FROM-APP'], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'PayPal payments start with POST /v1/payments/paypal/initialize']);
    }

    public function test_the_approved_webhook_captures_an_order_the_app_never_came_back_for(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED')];

        $this->webhook('CHECKOUT.ORDER.APPROVED', $session)->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'/v1/notifications/verify-webhook-signature'
            && $request['webhook_id'] === self::WEBHOOK_ID
            && $request['transmission_id'] === 'tx-1'
            && json_decode($request->body(), true)['webhook_event']['event_type'] === 'CHECKOUT.ORDER.APPROVED');

        $this->travel(31)->minutes();
        $this->assertSame([CheckoutReconciler::ORDER_CREATED => 1], app(CheckoutReconciler::class)->run());
        $this->assertCount(1, $this->store->paidOrderIds);
    }

    public function test_the_capture_webhooks_settle_completed_and_denied(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->completed()];
        $this->webhook('PAYMENT.CAPTURE.COMPLETED', $session)->assertOk();
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);

        $denied = $this->initializedSession();
        $this->reads = [$this->completed(captureStatus: 'DECLINED')];
        $this->webhook('PAYMENT.CAPTURE.DENIED', $denied)->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::where('checkout_session_id', $denied->id)->value('status'));
        $this->assertSame(CheckoutSession::STATUS_FAILED, $denied->fresh()->status);
    }

    public function test_the_webhook_is_refused_unless_paypal_verifies_it_with_the_clients_webhook_id(): void
    {
        $session = $this->initializedSession();
        $this->reads = [$this->order('APPROVED')];

        $this->webhook('CHECKOUT.ORDER.APPROVED', $session, signed: false)->assertStatus(401);

        $this->verification = 'FAILURE';
        $this->webhook('CHECKOUT.ORDER.APPROVED', $session)->assertStatus(401);

        $this->verification = 'SUCCESS';
        $this->gateway->update(['config' => ['client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET]]);
        $this->webhook('CHECKOUT.ORDER.APPROVED', $session)->assertStatus(401);

        $this->gateway->update(['config' => ['client_id' => self::CLIENT_ID, 'client_secret' => self::CLIENT_SECRET, 'webhook_id' => self::WEBHOOK_ID]]);
        $this->answer = fn (Request $request) => str_ends_with($request->url(), 'verify-webhook-signature') ? Http::response([], 503) : Http::response(['access_token' => 'A21-token', 'expires_in' => 32400]);
        $this->webhook('CHECKOUT.ORDER.APPROVED', $session)->assertStatus(503);

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public function test_the_event_goes_to_paypal_byte_for_byte_as_received(): void
    {
        $session = $this->initializedSession();
        $orderId = (string) PaymentTransaction::sole()->psp_transaction_id;
        $this->reads = [$this->order('APPROVED')];
        // Escaped slashes, \u escapes, raw unicode and 1.0 change if decoded and encoded again.
        $raw = '{"id":"WH-EVT-1","event_version":"1.0","create_time":"2026-12-20T10:00:00Z","summary":"Order approved — متجر ✓","weight":1.0,'
            .'"links":[{"href":"https:\/\/api.sandbox.paypal.com\/v1\/notifications\/webhooks-events\/WH-EVT-1"}],'
            .'"event_type":"CHECKOUT.ORDER.APPROVED","resource":{"id":"'.$orderId.'","status":"APPROVED","purchase_units":[{"custom_id":"yc:'.$this->tenant->id.':'.$session->session_uuid.'"}]}}';

        $this->call('POST', '/api/webhooks/paypal', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA',
            'HTTP_PAYPAL_CERT_URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
            'HTTP_PAYPAL_TRANSMISSION_ID' => 'tx-1',
            'HTTP_PAYPAL_TRANSMISSION_SIG' => 'sig-1',
            'HTTP_PAYPAL_TRANSMISSION_TIME' => '2026-12-20T10:00:01Z',
        ], $raw)->assertOk();

        $sent = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/verify-webhook-signature'))->first()[0];
        $this->assertSame(
            '{"auth_algo":"SHA256withRSA","cert_url":"https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1","transmission_id":"tx-1","transmission_sig":"sig-1","transmission_time":"2026-12-20T10:00:01Z","webhook_id":"'.self::WEBHOOK_ID.'","webhook_event":'.$raw.'}',
            $sent->body(),
        );
        $this->assertTrue($sent->hasHeader('Content-Type', 'application/json'));
        $this->assertNotNull(json_decode($sent->body()));
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
    }

    public function test_a_refused_token_is_dropped_and_asked_for_once_more(): void
    {
        $session = $this->initializedSession();
        $tokens = 0;
        $orderReads = 0;
        $this->answer = function (Request $request) use (&$tokens, &$orderReads) {
            if (str_ends_with($request->url(), '/oauth2/token')) {
                return Http::response(['access_token' => 'A21-token-'.(++$tokens), 'expires_in' => 32400]);
            }

            $orderReads++;

            // The token cached at initialize has been revoked meanwhile.
            return $request->hasHeader('Authorization', 'Bearer A21-token')
                ? Http::response(['error' => 'invalid_token'], 401)
                : Http::response($this->order('PAYER_ACTION_REQUIRED'));
        };

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending']);
        $this->assertSame(1, $tokens);
        $this->assertSame(2, $orderReads);

        $this->confirm($session)->assertStatus(409);
        $this->assertSame(1, $tokens, 'the new token is kept');
    }

    public function test_a_second_refusal_is_a_credentials_problem_for_staff(): void
    {
        $session = $this->initializedSession();
        $this->answer = fn (Request $request) => str_ends_with($request->url(), '/oauth2/token')
            ? Http::response(['access_token' => 'A21-token', 'expires_in' => 32400])
            : Http::response(['error' => 'invalid_token'], 401);

        $this->confirm($session)->assertStatus(502)->assertJson(['error' => 'psp_error']);
        $this->assertCount(2, Http::recorded(fn (Request $request) => str_contains($request->url(), '/v2/checkout/orders/') && $request->method() === 'GET'));
    }

    /** @return array<string, array{string, string}> */
    public static function otherMethods(): array
    {
        return [
            'stripe' => ['stripe', '/api/v1/payments/stripe/initialize'],
            'tamara' => ['tamara', '/api/v1/payments/tamara/initialize'],
            'tabby' => ['tabby', '/api/v1/payments/tabby/initialize'],
        ];
    }

    #[DataProvider('otherMethods')]
    public function test_an_order_left_unapproved_gives_way_to_another_method(string $type, string $path): void
    {
        $session = $this->initializedSession();
        $this->otherGateway($type);

        $this->postJson($path, ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $paypal = PaymentTransaction::where('psp_type', 'paypal')->sole();
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $paypal->status);
        $this->assertStringStartsWith('Abandoned', $paypal->failure_reason);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::where('psp_type', $type)->sole()->status);
        $this->assertSame($type, $session->fresh()->psp_type);

        // Approved at PayPal afterwards: never captured.
        $this->reads = [$this->order('APPROVED')];
        $this->webhook('CHECKOUT.ORDER.APPROVED', $session)->assertOk();
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
    }

    public function test_an_approved_order_still_blocks_and_is_captured(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('stripe');
        $this->reads = [$this->order('APPROVED')];

        $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(409)
            ->assertJson(['error' => 'session_not_payable', 'current_status' => CheckoutSession::STATUS_CAPTURED]);

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::sole()->status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'stripe.com'));
    }

    public function test_paypal_unreachable_keeps_the_order_open_and_blocking(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('stripe');
        $this->answer = fn () => Http::failedConnection();

        $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(409)
            ->assertJson(['error' => 'payment_in_progress']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public function test_another_method_failing_its_own_checks_leaves_the_order_open(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('stripe');
        PaymentGateway::where('gateway_type', 'stripe')->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['DE']]);

        $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(422)->assertJson(['error' => 'provider_not_available_in_country']);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), '/v2/checkout/orders/'));
        $this->initialize($session)->assertOk()->assertJson(['order_id' => 'ORDER-MAISON-1']);
    }

    public function test_paypal_cancel_then_the_other_method_fails_then_paypal_again_gets_a_new_order(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('stripe');
        $answer = $this->answer;
        $this->answer = fn (Request $request) => str_contains($request->url(), 'api.stripe.com')
            ? Http::response(['error' => ['type' => 'card_error', 'message' => 'Amount too small']], 400)
            : $answer($request);

        $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(502)->assertJson(['error' => 'psp_error']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status, 'given up just before Stripe was asked');

        $this->initialize($session)->assertOk()->assertJson(['order_id' => 'ORDER-MAISON-2']);
        Http::assertSent(fn (Request $request) => $request->url() === self::SANDBOX.'/v2/checkout/orders'
            && $request->hasHeader('PayPal-Request-Id', "yottocode-checkout-{$session->session_uuid}-2"));
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::where('psp_transaction_id', 'ORDER-MAISON-2')->value('status'));
        $this->assertSame('paypal', $session->fresh()->psp_type);
    }

    public function test_paypal_cancel_then_one_method_fails_then_another_still_works(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('stripe');
        $this->otherGateway('tamara');
        $answer = $this->answer;
        $this->answer = fn (Request $request) => str_contains($request->url(), 'api.stripe.com')
            ? Http::response(['error' => ['type' => 'card_error']], 400)
            : $answer($request);

        $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertStatus(502);
        $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertStatus(502);
        $this->postJson('/api/v1/payments/tamara/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $this->assertSame('tamara', $session->fresh()->psp_type);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::where('psp_type', 'tamara')->sole()->status);
    }

    public function test_tap_initialize_starts_once_the_paypal_order_is_given_up(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('tap');

        $this->postJson('/api/v1/payments/tap/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()->assertJson(['charge_id' => 'chg_1']);

        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::where('psp_type', 'paypal')->sole()->status);
        $this->assertSame('tap', $session->fresh()->psp_type);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
    }

    public function test_record_payment_gives_up_an_unapproved_order_but_never_captures_one(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('tap');
        $this->reads = [$this->order('APPROVED')];
        $record = fn (string $charge) => $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tap', 'psp_transaction_id' => $charge], ['X-App-Key' => $this->tenant->app_key]);

        $record('chg_paid_1')->assertOk();
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::where('psp_type', 'paypal')->sole()->status);

        $other = $this->initializedSession();
        $this->reads = [];
        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $other->session_uuid, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_paid_2'], ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::where('checkout_session_id', $other->id)->where('psp_type', 'paypal')->sole()->status);
    }

    public function test_wallet_pay_on_a_session_paid_by_paypal_is_not_payable(): void
    {
        $session = $this->initializedSession();
        $tap = PaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true,
            'config' => ['public_key' => 'pk_test_tap', 'secret_key' => 'sk_test_tap', 'merchant_id' => '1'],
            'apple_pay_enabled' => true, 'wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.maison'],
        ]);
        $this->reads = [$this->order('APPROVED')];

        try {
            app(WalletPaymentService::class)->pay($session->fresh(), $tap, 'apple_pay', ['paymentData' => ['data' => 'x']]);
            $this->fail('A session PayPal paid takes no wallet payment.');
        } catch (WalletPaymentException $e) {
            $this->assertSame('session_not_payable', $e->error);
        }

        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.tap.company'));
    }

    public function test_an_order_already_captured_on_a_closed_session_is_settled_as_paid_after_close(): void
    {
        $session = $this->initializedSession();
        $session->update(['status' => CheckoutSession::STATUS_EXPIRED]);
        $this->reads = [$this->completed()];

        app(OpenPayments::class)->releaseAbandoned($session->fresh(), 'stripe');

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_CLOSE, $session->fresh()->review_reason);
        $this->assertCount(1, $this->store->paidOrderIds);
    }

    public function test_an_order_given_up_meanwhile_is_never_captured(): void
    {
        $session = $this->initializedSession();
        $transaction = PaymentTransaction::sole();
        $this->reads = [$this->order('APPROVED')];
        // Read as pending by a caller, then given up for another method before its capture.
        PaymentTransaction::whereKey($transaction->id)->update(['status' => PaymentTransaction::STATUS_FAILED]);

        $paid = app(PayPalService::class)->verifyPayment((string) $transaction->psp_transaction_id, $this->gateway, $session->fresh());

        $this->assertSame('failed', $paid->status);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
    }

    /** @return array<string, array{string}> */
    public static function payPalStillOpen(): array
    {
        return ['paypal unreachable' => ['unreachable'], 'approved but not captured' => ['approved']];
    }

    #[DataProvider('payPalStillOpen')]
    public function test_tap_hash_and_aps_sdk_token_refuse_while_a_paypal_order_is_still_open(string $case): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('tap');
        $this->otherGateway('tabby');
        PaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'gateway_type' => 'amazon_payment_services', 'is_enabled' => true, 'is_test_mode' => true,
            'config' => ['merchant_identifier' => 'aps-merchant', 'access_code' => 'aps-access', 'sha_request_phrase' => 'aps-phrase'],
        ]);
        $this->reads = [$this->order('APPROVED')];
        $this->answer = $case === 'unreachable'
            ? fn (Request $request) => str_contains($request->url(), 'paypal.com') ? Http::failedConnection() : null
            : fn (Request $request) => str_ends_with($request->url(), '/capture') ? Http::response(['name' => 'INTERNAL_SERVER_ERROR'], 503) : null;
        $headers = ['X-App-Key' => $this->tenant->app_key];

        $this->postJson('/api/v1/payments/tap/hash', ['session_id' => $session->session_uuid, 'amount' => '313.50', 'currency' => 'USD', 'transaction_reference' => 'ref-1'], $headers)
            ->assertStatus(409)->assertJson(['ok' => false, 'error' => 'Another payment is already on this session']);
        $this->postJson('/api/v1/payments/aps/sdk-token', ['session_id' => $session->session_uuid, 'device_id' => 'device-1'], $headers)
            ->assertStatus(409)->assertJson(['ok' => false, 'error' => 'Another payment is already on this session']);
        $this->postJson('/api/v1/payments/tabby/initialize', ['session_id' => $session->session_uuid], $headers)
            ->assertStatus(409)->assertJson(['error' => 'Another payment is already on this session']);
        $this->postJson('/api/v1/payments/tap/initialize', ['session_id' => $session->session_uuid], $headers)
            ->assertStatus(409)->assertJson(['error' => 'Another payment is already on this session']);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::where('psp_type', 'paypal')->sole()->status);
        $this->assertSame(1, PaymentTransaction::count(), 'no APS attempt recorded');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'payfort.com') || str_contains($request->url(), 'api.tap.company'));
    }

    public function test_tap_hash_answers_once_the_paypal_order_is_given_up(): void
    {
        $session = $this->initializedSession();
        $this->otherGateway('tap');

        $this->postJson('/api/v1/payments/tap/hash', ['session_id' => $session->session_uuid, 'amount' => '313.50', 'currency' => 'USD', 'transaction_reference' => 'ref-1'], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::where('psp_type', 'paypal')->sole()->status);
    }

    private function otherGateway(string $type): void
    {
        PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => match ($type) {
                'stripe' => ['publishable_key' => 'pk_test_m', 'secret_key' => 'sk_test_m', 'webhook_secret' => 'whsec_m'],
                'tamara' => ['api_token' => 'tamara-token', 'notification_webhook_id' => 'n'],
                'tabby' => ['public_key' => 'pk_test_t', 'secret_key' => 'sk_test_t'],
                'tap' => ['public_key' => 'pk_test_tap', 'secret_key' => 'sk_test_tap', 'merchant_id' => '1'],
            },
        ]);

        $answer = $this->answer;
        $this->answer = fn (Request $request) => match (true) {
            str_contains($request->url(), 'api.stripe.com') => Http::response(['id' => 'pi_1', 'object' => 'payment_intent', 'client_secret' => 'pi_1_secret_x', 'status' => 'requires_payment_method', 'amount' => 31350, 'currency' => 'usd']),
            str_contains($request->url(), 'tamara.co') => Http::response(['order_id' => 'tamara-1', 'checkout_id' => 'c1', 'checkout_url' => 'https://checkout-sandbox.tamara.co/c1', 'status' => 'new']),
            str_contains($request->url(), 'api.tap.company') => Http::response(str_contains($request->url(), '/v2/charges/')
                ? ['id' => 'chg_paid_1', 'status' => 'CAPTURED', 'amount' => 313.5, 'currency' => 'USD']
                : ['id' => 'chg_1', 'status' => 'INITIATED', 'transaction' => ['url' => 'https://checkout.tap.company/chg_1']]),
            str_contains($request->url(), 'tabby.ai') => Http::response(['id' => 'tabby-1', 'status' => 'created', 'configuration' => ['available_products' => ['installments' => [['web_url' => 'https://checkout.tabby.ai/1']]]], 'payment' => ['id' => 'tabby-pay-1']]),
            $answer !== null => $answer($request),
            default => null,
        };
    }

    public function test_events_that_are_not_for_a_yottocode_checkout_are_ignored(): void
    {
        $this->call('POST', '/api/webhooks/paypal', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => 'ORDER-ELSEWHERE', 'purchase_units' => [['custom_id' => 'shop-42']]],
        ]))->assertOk();
        $this->call('POST', '/api/webhooks/paypal', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['event_type' => 'BILLING.SUBSCRIPTION.CREATED', 'resource' => []]))->assertOk();

        Http::assertNothingSent();
    }

    public function test_the_reconciler_expires_an_unapproved_order_without_charging(): void
    {
        $session = $this->initializedSession();
        $this->travel(31)->minutes();

        $this->assertSame([CheckoutReconciler::EXPIRED => 1], app(CheckoutReconciler::class)->run());
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
    }

    public function test_the_reconciler_captures_an_order_approved_before_the_session_closed(): void
    {
        $session = $this->initializedSession();
        $this->travel(31)->minutes();
        $this->reads = [$this->order('APPROVED')];

        $this->assertSame([CheckoutReconciler::ORDER_CREATED => 1], app(CheckoutReconciler::class)->run());
        $this->assertCount(1, $this->store->paidOrderIds);
    }

    public function test_an_order_approved_after_the_session_closed_is_not_captured(): void
    {
        $session = $this->initializedSession();
        $session->update(['status' => CheckoutSession::STATUS_EXPIRED]);
        $this->reads = [$this->order('APPROVED')];

        $this->webhook('CHECKOUT.ORDER.APPROVED', $session)->assertOk();

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/capture'));
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::REVIEW_PAYMENT_NOT_TAKEN, $session->fresh()->review_reason);
    }
}
