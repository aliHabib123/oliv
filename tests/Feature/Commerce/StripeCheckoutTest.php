<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Checkout\CheckoutReconciler;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 10.7: Stripe for shoppers with the client's own Stripe account. The server creates one
 * PaymentIntent per session and answers its client_secret for the payment sheet; record-payment,
 * confirm and checkout:expire-sessions verify with Stripe (status, amount, currency); the signed
 * webhook settles payments nobody confirmed. Stripe's answers are faked.
 */
class StripeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET_KEY = 'sk_test_maison_secret_7f2c';

    private const WEBHOOK_SECRET = 'whsec_maison_signing_9d1e';

    private const CLIENT_SECRET = 'pi_maison_1_secret_a8b7c6';

    private const SCHEMAS = 'https://contracts.yottocode.com/payments/v1/';

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    private PaymentGateway $gateway;

    private array $reads = [];

    private int $createStatus = 200;

    private ?\Closure $answer = null;

    /** @var list<array{message: string, context: array}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'stripe-device-1');

        $this->tenant = Tenant::create(['name' => 'Maison Nour', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->gateway = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'stripe',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['publishable_key' => 'pk_test_maison', 'secret_key' => self::SECRET_KEY, 'webhook_secret' => self::WEBHOOK_SECRET],
        ]);

        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = ['message' => $e->message, 'context' => $e->context]);
        $this->stripeAnswers();
    }

    private function checkoutSession(array $overrides = []): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '313.50',
            'currency' => 'AED',
            'country' => 'AE',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000001',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Haddad', 'address1' => 'Villa 12', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
            ...$overrides,
        ]);
    }

    private function intent(array $overrides = []): array
    {
        return [
            'id' => 'pi_maison_1',
            'object' => 'payment_intent',
            'amount' => 31350,
            'amount_received' => 0,
            'currency' => 'aed',
            'status' => 'requires_payment_method',
            'client_secret' => self::CLIENT_SECRET,
            'livemode' => false,
            'metadata' => ['tenant_id' => (string) $this->tenant->id, 'session_id' => 'x', 'platform' => 'yottocode'],
            ...$overrides,
        ];
    }

    /**
     * Stripe as faked for every test: the PaymentIntent created (or refused with $createStatus), then
     * as it is read back ($reads, in order, then as created), and cancelled. $answer replaces it all.
     */
    private function fakeStripe(array $reads = [], int $createStatus = 200, ?\Closure $answer = null): void
    {
        $this->reads = array_map(fn (array $read) => $this->intent($read), $reads);
        $this->createStatus = $createStatus;
        $this->answer = $answer;
    }

    private function stripeAnswers(): void
    {
        Http::fake(function (Request $request) {
            if ($this->answer) {
                return ($this->answer)($request);
            }

            if ($request->method() === 'POST' && $request->url() === 'https://api.stripe.com/v1/payment_intents') {
                return Http::response($this->createStatus === 200 ? $this->intent() : ['error' => ['type' => 'invalid_request_error', 'message' => 'Amount must be at least 2 AED']], $this->createStatus);
            }

            if (str_ends_with($request->url(), '/cancel')) {
                return Http::response($this->intent(['status' => 'canceled', 'cancellation_reason' => 'abandoned']));
            }

            return Http::response(array_shift($this->reads) ?? $this->intent());
        });
    }

    private function initialize(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/payments/stripe/initialize', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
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

    private function signedWebhook(array $event, ?string $secret = self::WEBHOOK_SECRET, ?int $time = null)
    {
        $body = json_encode($event);
        $time ??= time();
        $headers = ['CONTENT_TYPE' => 'application/json'];

        if ($secret !== null) {
            $headers['HTTP_STRIPE_SIGNATURE'] = "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
        }

        return $this->call('POST', '/api/webhooks/stripe', [], [], [], $headers, $body);
    }

    private function event(string $type, CheckoutSession $session, array $intent = []): array
    {
        return [
            'id' => 'evt_1',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $this->intent([
                'metadata' => ['tenant_id' => (string) $this->tenant->id, 'session_id' => $session->session_uuid, 'platform' => 'yottocode'],
                ...$intent,
            ])],
        ];
    }

    private function initializedSession(array $overrides = []): CheckoutSession
    {
        $session = $this->checkoutSession($overrides);
        $this->fakeStripe();
        $this->initialize($session)->assertOk();

        return $session->fresh();
    }

    public function test_initialize_creates_one_payment_intent_from_the_session_and_answers_the_sheet_keys(): void
    {
        $this->gateway->update(['apple_pay_enabled' => true, 'google_pay_enabled' => true, 'wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.maison']]);
        $this->fakeStripe();
        $session = $this->checkoutSession();

        $response = $this->initialize($session)->assertOk();

        $transaction = PaymentTransaction::sole();
        $response->assertExactJson([
            'ok' => true,
            'transaction_id' => $transaction->id,
            'psp_type' => 'stripe',
            'payment_intent_id' => 'pi_maison_1',
            'client_secret' => self::CLIENT_SECRET,
            'publishable_key' => 'pk_test_maison',
            'is_test_mode' => true,
            'amount' => '313.50',
            'currency' => 'AED',
            'merchant_display_name' => 'Maison Nour',
            'wallets' => ['apple_pay' => ['merchant_id' => 'merchant.com.maison'], 'google_pay' => ['environment' => 'TEST']],
        ]);
        $this->assertMatchesSchema('stripe_payment_intent', $response->getContent());
        $this->assertStringNotContainsString(self::SECRET_KEY, $response->getContent());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.stripe.com/v1/payment_intents'
            && $request->hasHeader('Authorization', 'Bearer '.self::SECRET_KEY)
            && $request->hasHeader('Idempotency-Key', "yottocode-checkout-{$session->session_uuid}")
            && $request->isForm()
            && $request['amount'] === 31350
            && $request['currency'] === 'aed'
            && $request['automatic_payment_methods'] === ['enabled' => 'true']
            && $request['metadata'] === ['tenant_id' => (string) $this->tenant->id, 'session_id' => $session->session_uuid, 'platform' => 'yottocode']);

        $this->assertSame('pi_maison_1', $transaction->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $transaction->status);
        $this->assertArrayNotHasKey('client_secret', $transaction->psp_session_data);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame('stripe', $session->fresh()->psp_type);
        $this->assertStringNotContainsString(self::CLIENT_SECRET, json_encode($this->logged));

        // Again for the session: the same PaymentIntent, read back from Stripe; no second one.
        $this->initialize($session)->assertOk()->assertJson(['transaction_id' => $transaction->id, 'payment_intent_id' => 'pi_maison_1', 'client_secret' => self::CLIENT_SECRET]);
        $this->assertSame(1, PaymentTransaction::count());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_maison_1');
    }

    /** @return array<string, array{string, string, int}> */
    public static function stripeAmounts(): array
    {
        return [
            'two decimals' => ['313.50', 'AED', 31350],
            'three decimals in tens' => ['10.250', 'KWD', 10250],
            'zero decimals' => ['1500', 'JPY', 1500],
            'zero decimals Stripe takes with two' => ['1500', 'ISK', 150000],
        ];
    }

    #[DataProvider('stripeAmounts')]
    public function test_amounts_go_to_stripe_in_its_minor_units_and_come_back(string $amount, string $currency, int $minor): void
    {
        $this->assertSame($minor, StripeService::toStripeAmount($amount, $currency));

        $paid = StripeService::paymentStatus(['id' => 'pi_1', 'status' => 'succeeded', 'amount_received' => $minor, 'currency' => strtolower($currency)]);
        $this->assertTrue($paid->isFor($amount, $currency));
        $this->assertSame('captured', $paid->status);
    }

    public function test_a_three_decimal_amount_stripe_cannot_take_is_refused_without_a_call(): void
    {
        $this->initialize($this->checkoutSession(['amount' => '10.255', 'currency' => 'KWD']))
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);

        Http::assertNothingSent();
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_an_open_payment_intent_of_an_expired_or_cancelled_session_is_not_payable(): void
    {
        $session = $this->initializedSession();
        $this->fakeStripe([['status' => 'canceled']]);

        $this->initialize($session)->assertStatus(409)->assertJson(['error' => 'session_not_payable', 'current_status' => 'expired']);

        $this->travel(31)->minutes();
        $sent = count(Http::recorded());
        $answer = $this->initialize($session)->assertStatus(409)->assertJson(['error' => 'session_not_payable', 'current_status' => 'expired']);
        $this->assertMatchesSchema('error', $answer->getContent());
        $this->assertCount($sent, Http::recorded(), 'Stripe is not asked for an expired session');
    }

    public function test_an_amount_with_more_decimals_than_the_currency_is_a_psp_error(): void
    {
        $this->expectException(PspApiException::class);

        StripeService::toStripeAmount('10.505', 'AED');
    }

    public function test_initialize_refusals(): void
    {
        $this->fakeStripe(createStatus: 400);
        $session = $this->checkoutSession();

        $refused = $this->initialize($session)->assertStatus(502)->assertJson(['error' => 'psp_error']);
        $this->assertMatchesSchema('error', $refused->getContent());
        $this->assertSame(CheckoutSession::STATUS_PENDING, $session->fresh()->status);

        $this->gateway->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['DE']]);
        $this->initialize($session)->assertStatus(422)->assertJson(['error' => 'provider_not_available_in_country', 'country' => 'AE']);

        $this->gateway->update(['is_enabled' => false]);
        $this->initialize($session)->assertStatus(422)->assertJson(['error' => 'psp_not_configured']);

        $this->gateway->update(['is_enabled' => true, 'show_in' => PaymentGateway::SHOW_IN_ALL]);
        $this->initialize($this->checkoutSession(['expires_at' => now()->subMinute()]))
            ->assertStatus(409)->assertJson(['error' => 'session_not_payable', 'current_status' => 'expired']);

        $this->fakeStripe(answer: fn () => Http::failedConnection());
        $this->initialize($session)->assertStatus(503)->assertJson(['error' => 'psp_unavailable', 'retry_after' => 5])->assertHeader('Retry-After', 5);
    }

    public function test_confirm_verifies_with_stripe_and_places_the_order(): void
    {
        $session = $this->initializedSession();
        $this->fakeStripe([['status' => 'succeeded', 'amount_received' => 31350]]);

        $this->confirm($session)->assertOk()->assertJson(['ok' => true, 'status' => 'order_created']);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::sole()->status);
        $this->assertCount(1, $this->store->paidOrderIds);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_maison_1'
            && $request->hasHeader('Authorization', 'Bearer '.self::SECRET_KEY));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function otherPaidAmounts(): array
    {
        return [
            'another amount' => [['amount_received' => 100]],
            'another currency' => [['currency' => 'usd']],
        ];
    }

    #[DataProvider('otherPaidAmounts')]
    public function test_a_paid_amount_or_currency_other_than_the_session_is_held_for_staff(array $paid): void
    {
        $session = $this->initializedSession();
        $this->fakeStripe([['status' => 'succeeded', 'amount_received' => 31350, ...$paid]]);

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);
        $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $session->fresh()->review_reason);
        $this->assertSame([], $this->store->paidOrderIds);
    }

    public function test_a_declined_attempt_stays_payable_and_confirm_asks_again(): void
    {
        $session = $this->initializedSession();
        $this->fakeStripe([['status' => 'requires_payment_method', 'last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']]]);

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending', 'waiting_for' => 'shopper']);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $this->fakeStripe([['status' => 'processing']]);
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending', 'waiting_for' => 'provider']);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/cancel'));
    }

    public function test_a_payment_intent_unknown_to_stripe_is_not_authorized(): void
    {
        $session = $this->initializedSession();
        $this->fakeStripe(answer: fn () => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']], 404));

        $this->confirm($session)->assertStatus(402);
    }

    public function test_record_payment_verifies_the_server_created_payment_intent_and_refuses_others(): void
    {
        $session = $this->initializedSession();
        $this->fakeStripe([['status' => 'succeeded', 'amount_received' => 31350]]);

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'stripe', 'psp_transaction_id' => 'pi_maison_1'], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => PaymentTransaction::STATUS_CAPTURED, 'psp_status' => 'captured']);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);

        $other = $this->checkoutSession();
        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $other->session_uuid, 'psp_type' => 'stripe', 'psp_transaction_id' => 'pi_from_the_app'], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'Stripe payments start with POST /v1/payments/stripe/initialize']);
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_the_webhook_settles_a_payment_the_app_never_confirmed_and_the_reconciler_places_the_order(): void
    {
        $session = $this->initializedSession();

        $this->signedWebhook($this->event('payment_intent.succeeded', $session, ['status' => 'succeeded', 'amount_received' => 31350]))
            ->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);

        $sent = count(Http::recorded());
        $this->travel(31)->minutes();
        $this->assertSame([CheckoutReconciler::ORDER_CREATED => 1], app(CheckoutReconciler::class)->run());
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertCount(1, $this->store->paidOrderIds);
        $this->assertCount($sent, Http::recorded(), 'paid by the webhook: Stripe is not asked again');
    }

    public function test_the_webhook_checks_the_paid_amount(): void
    {
        $session = $this->initializedSession();

        $this->signedWebhook($this->event('payment_intent.succeeded', $session, ['status' => 'succeeded', 'amount_received' => 1000]))->assertOk();

        $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $session->fresh()->review_reason);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public function test_a_failed_attempt_is_kept_and_a_cancelled_payment_intent_fails_the_session(): void
    {
        $session = $this->initializedSession();

        $this->signedWebhook($this->event('payment_intent.payment_failed', $session, ['last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'generic_decline']]))->assertOk();

        $transaction = PaymentTransaction::sole();
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $transaction->status);
        $this->assertSame('generic_decline', $transaction->psp_session_data['last_payment_error']['decline_code']);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $this->signedWebhook($this->event('payment_intent.canceled', $session, ['status' => 'canceled']))->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_FAILED, $transaction->fresh()->status);
        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->fresh()->status);
    }

    public function test_the_webhook_is_refused_without_a_valid_signature_from_the_clients_secret(): void
    {
        $session = $this->initializedSession();
        $paid = $this->event('payment_intent.succeeded', $session, ['status' => 'succeeded', 'amount_received' => 31350]);

        $this->signedWebhook($paid, secret: null)->assertStatus(401);
        $this->signedWebhook($paid, secret: 'whsec_someone_else')->assertStatus(401);
        $this->signedWebhook($paid, time: time() - 600)->assertStatus(401);

        // Another client's metadata is checked with that client's secret.
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        PaymentGateway::create(['tenant_id' => $other->id, 'gateway_type' => 'stripe', 'is_enabled' => true, 'config' => ['publishable_key' => 'pk_test_o', 'secret_key' => 'sk_test_o', 'webhook_secret' => 'whsec_other']]);
        $foreign = $paid;
        $foreign['data']['object']['metadata']['tenant_id'] = (string) $other->id;
        $this->signedWebhook($foreign, secret: 'whsec_other')->assertOk();

        $this->gateway->update(['config' => ['publishable_key' => 'pk_test_maison', 'secret_key' => self::SECRET_KEY]]);
        $this->signedWebhook($paid)->assertStatus(401);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
    }

    public function test_events_that_are_not_for_a_yottocode_checkout_are_ignored(): void
    {
        $session = $this->initializedSession();

        $notOurs = $this->event('payment_intent.succeeded', $session, ['status' => 'succeeded', 'amount_received' => 31350, 'metadata' => []]);
        $this->call('POST', '/api/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($notOurs))->assertOk();
        $this->signedWebhook([...$this->event('charge.succeeded', $session), 'type' => 'charge.succeeded'])->assertOk();
        $this->signedWebhook($this->event('payment_intent.succeeded', $session, ['id' => 'pi_unknown', 'status' => 'succeeded', 'amount_received' => 31350]))->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public function test_the_reconciler_cancels_an_unpaid_payment_intent_of_an_expired_session(): void
    {
        $session = $this->initializedSession();
        $this->travel(31)->minutes();
        $this->fakeStripe([['status' => 'requires_payment_method']]);

        $this->assertSame([CheckoutReconciler::EXPIRED => 1], app(CheckoutReconciler::class)->run());

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.stripe.com/v1/payment_intents/pi_maison_1/cancel'
            && $request['cancellation_reason'] === 'abandoned');
    }

    public function test_the_reconciler_places_the_order_when_stripe_reports_the_expired_session_paid(): void
    {
        $session = $this->initializedSession();
        $this->travel(31)->minutes();
        $this->fakeStripe([['status' => 'succeeded', 'amount_received' => 31350]]);

        $this->assertSame([CheckoutReconciler::ORDER_CREATED => 1], app(CheckoutReconciler::class)->run());
        $this->assertCount(1, $this->store->paidOrderIds);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/cancel'));
    }

    public function test_a_payment_intent_paid_while_being_cancelled_is_read_again(): void
    {
        $session = $this->initializedSession();
        $this->travel(31)->minutes();
        $reads = 0;
        $this->fakeStripe(answer: function (Request $request) use (&$reads) {
            if (str_ends_with($request->url(), '/cancel')) {
                return Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state']], 400);
            }

            return Http::response($this->intent(++$reads === 1 ? ['status' => 'requires_action'] : ['status' => 'succeeded', 'amount_received' => 31350]));
        });

        $this->assertSame([CheckoutReconciler::ORDER_CREATED => 1], app(CheckoutReconciler::class)->run());
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
    }
}
