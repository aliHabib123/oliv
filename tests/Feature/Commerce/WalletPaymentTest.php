<?php

namespace Tests\Feature\Commerce;

use App\Enums\PaymentGatewayType;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Checkout\WalletPaymentService;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\PspPaymentStatus;
use App\Services\Payment\TapService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.9: Apple Pay / Google Pay through checkout session + wallet-pay + confirm.
 */
class WalletPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const APPLE_DATA = 'APPLE-ENCRYPTED-DATA-must-never-be-logged';

    private const GOOGLE_SIGNED_MESSAGE = 'GOOGLE-SIGNED-MESSAGE-must-never-be-logged';

    private const TAP_URL = 'https://api.tap.company';

    private const APS_URL = 'https://sbcheckout.payfort.com/FortAPI/paymentApi';

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Sahara Studio', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logged[] = $event->message.' '.json_encode($event->context);
        });
    }

    private function tapGateway(array $overrides = []): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tap',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['public_key' => 'pk_test_tap', 'secret_key' => 'sk_test_tap_secret', 'merchant_id' => '1234567'],
            'apple_pay_enabled' => true,
            'google_pay_enabled' => true,
            'wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.sahara', 'apple_pay_domain' => 'sahara.example', 'google_pay_merchant_id' => 'BCR2DN4T'],
            ...$overrides,
        ]);
    }

    private function apsGateway(array $overrides = []): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'amazon_payment_services',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => [
                'merchant_identifier' => 'aps-merchant',
                'access_code' => 'aps-access',
                'sha_request_phrase' => 'aps-request-phrase',
                'sha_response_phrase' => 'aps-response-phrase',
            ],
            'apple_pay_enabled' => true,
            'google_pay_enabled' => true,
            'wallet_config' => [
                'apple_pay_merchant_id' => 'merchant.com.sahara',
                'apple_pay_certificate' => '-----BEGIN CERTIFICATE-----secret-cert',
                'apple_pay_key' => '-----BEGIN PRIVATE KEY-----secret-key',
                'apple_pay_domain' => 'sahara.example',
                'google_pay_merchant_id' => 'BCR2DN4T',
                'google_pay_merchant_name' => 'Sahara',
            ],
            ...$overrides,
        ]);
    }

    private function checkoutSession(string $amount = '298.00', string $currency = 'AED', array $overrides = []): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => now()->addMinutes(30),
            ...$overrides,
        ]);
    }

    private static function appleToken(string $transactionId = 'apple-tx-1'): array
    {
        return [
            'paymentData' => [
                'version' => 'EC_v1',
                'data' => self::APPLE_DATA,
                'signature' => 'apple-signature',
                'header' => ['ephemeralPublicKey' => 'apple-epk', 'publicKeyHash' => 'apple-pkh', 'transactionId' => $transactionId],
            ],
            'paymentMethod' => ['displayName' => 'Visa 0492', 'network' => 'Visa', 'type' => 'debit'],
            'transactionIdentifier' => strtoupper($transactionId),
        ];
    }

    private static function googleToken(): string
    {
        return json_encode([
            'signature' => 'google-signature',
            'intermediateSigningKey' => ['signedKey' => '{"keyValue":"k"}', 'signatures' => ['s']],
            'protocolVersion' => 'ECv2',
            'signedMessage' => self::GOOGLE_SIGNED_MESSAGE,
        ]);
    }

    private function walletPay(CheckoutSession $session, string $psp, string $wallet, mixed $token = null, array $extra = [])
    {
        return $this->postJson('/api/v1/checkout/wallet-pay', [
            'session_id' => $session->session_uuid,
            'psp_type' => $psp,
            'wallet' => $wallet,
            'token' => $token ?? ($wallet === 'apple_pay' ? self::appleToken() : self::googleToken()),
            ...$extra,
        ], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function confirm(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    private int $tapCharges = 0;

    private function fakeTap(string $status = 'CAPTURED', array $charge = []): void
    {
        Http::fake([
            self::TAP_URL.'/v2/tokens' => Http::response(['id' => 'tok_wallet_1', 'object' => 'token']),
            // Tap charge ids are unique: one per charge request.
            self::TAP_URL.'/v2/charges' => fn () => Http::response(['id' => 'chg_wallet_'.(++$this->tapCharges), 'status' => $status, ...$charge]),
        ]);
    }

    private function fakeAps(array $answer = ['response_code' => '14000', 'status' => '14', 'fort_id' => '169996200005']): void
    {
        Http::fake([self::APS_URL => Http::response($answer)]);
    }

    /** psp, wallet, gateway factory, PSP answer faker for a captured charge */
    public static function walletPaths(): array
    {
        return [
            'tap apple pay' => ['tap', 'apple_pay'],
            'tap google pay' => ['tap', 'google_pay'],
            'aps apple pay' => ['aps', 'apple_pay'],
        ];
    }

    private function gatewayFor(string $psp): PaymentGateway
    {
        return $psp === 'tap' ? $this->tapGateway() : $this->apsGateway();
    }

    private function fakeCaptured(string $psp): void
    {
        $psp === 'tap' ? $this->fakeTap() : $this->fakeAps();
    }

    private function fakeDeclined(string $psp): void
    {
        $psp === 'tap'
            ? $this->fakeTap('DECLINED')
            : $this->fakeAps(['response_code' => '13003', 'status' => '13', 'fort_id' => '169996200006', 'response_message' => 'Transaction declined']);
    }

    private function chargeRequests(): array
    {
        return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/v2/charges') || $request->url() === self::APS_URL)->values()->all();
    }

    private function assertNothingLeaked(): void
    {
        $leaks = [self::APPLE_DATA, self::GOOGLE_SIGNED_MESSAGE, 'sk_test_tap_secret', 'aps-request-phrase'];

        foreach ($this->logged as $line) {
            foreach ($leaks as $secret) {
                $this->assertStringNotContainsString($secret, $line, 'Logs never hold wallet tokens or secrets');
            }
        }

        foreach (PaymentTransaction::all() as $transaction) {
            foreach ($leaks as $secret) {
                $this->assertStringNotContainsString($secret, json_encode($transaction->psp_session_data), 'Transactions never store wallet tokens');
            }
        }
    }

    #[DataProvider('walletPaths')]
    public function test_wallet_payment_is_charged_recorded_and_confirm_places_the_order(string $psp, string $wallet): void
    {
        $this->gatewayFor($psp);
        $session = $this->checkoutSession();
        $this->fakeCaptured($psp);

        $response = $this->walletPay($session, $psp, $wallet)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'captured', 'psp_type' => $psp, 'wallet' => $wallet, 'redirect_url' => null]);

        $transaction = PaymentTransaction::sole();
        $this->assertSame($transaction->id, $response->json('transaction_id'));
        $this->assertSame($psp === 'tap' ? 'chg_wallet_1' : '169996200005', $transaction->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $transaction->status);
        $this->assertSame('298.00', (string) $transaction->amount);
        $this->assertSame($psp, $session->fresh()->psp_type);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        $this->assertStringNotContainsString('secret', $response->getContent());

        $this->confirm($session)
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created']);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame($transaction->id, ShopifyOrderMapping::sole()->payment_transaction_id);
        $this->assertCount(1, $this->chargeRequests());
        $this->assertNothingLeaked();
    }

    public function test_tap_turns_the_wallet_token_into_a_card_token_and_charges_the_session_amount(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakeTap();

        $this->walletPay($session, 'tap', 'apple_pay')->assertOk();
        $this->walletPay($this->checkoutSession(), 'tap', 'google_pay')->assertOk();

        $tokens = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/tokens'))->map(fn ($pair) => $pair[0])->values();
        $this->assertSame('applepay', $tokens[0]['type']);
        $this->assertSame(self::appleToken()['paymentData'], $tokens[0]['token_data']);
        $this->assertSame('Bearer sk_test_tap_secret', $tokens[0]->header('Authorization')[0]);
        $this->assertSame('googlepay', $tokens[1]['type']);
        $this->assertSame(json_decode(self::googleToken(), true), $tokens[1]['token_data']);

        [$charge] = $this->chargeRequests()[0];
        $this->assertSame(0, bccomp((string) $charge['amount'], '298', 2));
        $this->assertSame('AED', $charge['currency']);
        $this->assertSame(['id' => 'tok_wallet_1'], $charge['source']);
        $this->assertSame('1234567', $charge['merchant']['id']);
        $this->assertStringStartsWith('yc_', $charge['reference']['transaction']);
    }

    public function test_aps_purchase_carries_the_apple_pay_token_with_a_valid_signature(): void
    {
        $this->apsGateway();
        $session = $this->checkoutSession();
        $this->fakeAps();

        $this->walletPay($session, 'aps', 'apple_pay')->assertOk();

        [$request] = $this->chargeRequests()[0];
        $this->assertSame('APPLE_PAY', $request['digital_wallet']);
        $this->assertSame('PURCHASE', $request['command']);
        $this->assertSame('29800', $request['amount']);
        $this->assertSame('aps-access', $request['access_code']);
        $this->assertSame(self::APPLE_DATA, $request['apple_data']);
        $this->assertSame(['apple_transactionId' => 'apple-tx-1', 'apple_ephemeralPublicKey' => 'apple-epk', 'apple_publicKeyHash' => 'apple-pkh'], $request['apple_header']);
        $this->assertSame(['apple_displayName' => 'Visa 0492', 'apple_network' => 'Visa', 'apple_type' => 'debit'], $request['apple_paymentMethod']);
        $this->assertSame(PaymentTransaction::sole()->psp_session_data['wallet_reference'], $request['merchant_reference']);

        // APS signs nested objects as key={k=v, k=v}, sorted by key, wrapped in the SHA request phrase.
        $params = $request->data();
        unset($params['signature']);
        ksort($params);
        $string = 'aps-request-phrase';
        foreach ($params as $key => $value) {
            $string .= $key.'='.(is_array($value) ? '{'.implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($value), $value)).'}' : $value);
        }
        $this->assertSame(hash('sha256', $string.'aps-request-phrase'), $request['signature']);
    }

    public function test_aps_apple_pay_uses_its_own_access_code_and_phrase_when_set(): void
    {
        $gateway = $this->apsGateway();
        $gateway->update(['wallet_config' => [...$gateway->wallet_config, 'apple_pay_access_code' => 'apple-access', 'apple_pay_sha_request_phrase' => 'apple-phrase']]);
        $this->fakeAps();

        $this->walletPay($this->checkoutSession(), 'aps', 'apple_pay')->assertOk();

        [$request] = $this->chargeRequests()[0];
        $this->assertSame('apple-access', $request['access_code']);
        $params = $request->data();
        unset($params['signature']);
        ksort($params);
        $string = 'apple-phrase';
        foreach ($params as $key => $value) {
            $string .= $key.'='.(is_array($value) ? '{'.implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($value), $value)).'}' : $value);
        }
        $this->assertSame(hash('sha256', $string.'apple-phrase'), $request['signature']);
    }

    #[DataProvider('walletPaths')]
    public function test_a_decline_is_402_and_leaves_the_session_open_for_another_try(string $psp, string $wallet): void
    {
        $this->gatewayFor($psp);
        $session = $this->checkoutSession();
        $this->fakeDeclined($psp);

        $this->walletPay($session, $psp, $wallet)
            ->assertStatus(402)
            ->assertExactJson(['ok' => false, 'error' => 'payment_declined', 'message' => 'The payment was declined. Try another card or payment method.']);

        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $this->confirm($session)->assertStatus(402);
        $this->assertSame(0, ShopifyOrderMapping::count());

        Http::swap(new Factory);
        $this->fakeCaptured($psp);

        $this->walletPay($session, $psp, $wallet, $wallet === 'apple_pay' ? self::appleToken('apple-tx-2') : null)
            ->assertOk()
            ->assertJson(['status' => 'captured']);

        $this->assertSame(2, PaymentTransaction::count());
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertNothingLeaked();
    }

    public function test_tap_refusing_the_wallet_token_is_a_decline(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        Http::fake([self::TAP_URL.'/v2/tokens' => Http::response(['errors' => [['code' => '1126', 'description' => 'Invalid token data']]], 400)]);

        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(402)->assertJson(['error' => 'payment_declined']);
        $this->assertCount(0, $this->chargeRequests());
        $this->assertNothingLeaked();
    }

    #[DataProvider('walletPaths')]
    public function test_psp_down_is_503_with_retry_after_and_nothing_recorded_as_paid(string $psp, string $wallet): void
    {
        $this->gatewayFor($psp);
        $session = $this->checkoutSession();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->walletPay($session, $psp, $wallet)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertExactJson([
                'ok' => false,
                'error' => 'psp_unavailable',
                'message' => 'The payment provider could not be reached. Try again shortly.',
                'retry_after' => 5,
            ]);

        // Tap: the wallet token step failed, so no charge was sent. APS: the purchase itself was
        // sent, so it may have gone through and stays pending until it is looked up.
        $transaction = PaymentTransaction::sole();
        $this->assertSame($psp === 'tap' ? PaymentTransaction::STATUS_FAILED : PaymentTransaction::STATUS_PENDING, $transaction->status);
        $this->assertSame($psp === 'aps', ! empty($transaction->psp_session_data['outcome_unknown']));
        $this->assertStringStartsWith('yc_', $transaction->psp_transaction_id);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertNothingLeaked();
    }

    #[DataProvider('walletPaths')]
    public function test_psp_server_error_is_503(string $psp, string $wallet): void
    {
        $this->gatewayFor($psp);
        Http::fake(['*' => Http::response('', 502)]);

        $this->walletPay($this->checkoutSession(), $psp, $wallet)->assertStatus(503)->assertJson(['error' => 'psp_unavailable']);
    }

    public function test_psp_refusing_our_credentials_is_502_not_a_decline(): void
    {
        $this->tapGateway();
        Http::fake(['*' => Http::response(['errors' => [['code' => '2107', 'description' => 'Invalid API key sk_test_tap_secret']]], 401)]);

        $response = $this->walletPay($this->checkoutSession(), 'tap', 'apple_pay')
            ->assertStatus(502)
            ->assertJson(['ok' => false, 'error' => 'psp_error']);

        $this->assertStringNotContainsString('sk_test_tap_secret', $response->getContent());
        $this->assertNothingLeaked();
    }

    public function test_aps_rejecting_the_request_is_502(): void
    {
        $this->apsGateway();
        $this->fakeAps(['response_code' => '00008', 'status' => '00', 'response_message' => 'Signature mismatch']);

        $this->walletPay($this->checkoutSession(), 'aps', 'apple_pay')->assertStatus(502)->assertJson(['error' => 'psp_error']);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
    }

    public function test_missing_server_credentials_is_502_without_calling_the_psp(): void
    {
        $this->tapGateway(['config' => ['public_key' => 'pk_test_tap']]);
        Http::fake();

        $this->walletPay($this->checkoutSession(), 'tap', 'google_pay')->assertStatus(502)->assertJson(['error' => 'psp_error']);
        Http::assertNothingSent();
    }

    #[DataProvider('walletPaths')]
    public function test_the_amount_always_comes_from_the_session(string $psp, string $wallet): void
    {
        $this->gatewayFor($psp);
        $session = $this->checkoutSession('12.500', 'KWD');
        $this->fakeCaptured($psp);

        $this->walletPay($session, $psp, $wallet, null, ['amount' => '0.010', 'currency' => 'AED'])->assertOk();

        [$request] = $this->chargeRequests()[0];
        // Tap takes major units (3 decimals for KWD once card 3.8 widens the column), APS minor units.
        $psp === 'tap'
            ? $this->assertSame(0, bccomp((string) $request['amount'], '12.5', 3))
            : $this->assertSame('12500', $request['amount']);
        $this->assertSame('KWD', $request['currency']);
        $this->assertSame('KWD', PaymentTransaction::sole()->currency);
    }

    #[DataProvider('walletPaths')]
    public function test_a_repeat_call_returns_the_payment_already_made_without_charging_again(string $psp, string $wallet): void
    {
        $this->gatewayFor($psp);
        $session = $this->checkoutSession();
        $this->fakeCaptured($psp);

        $first = $this->walletPay($session, $psp, $wallet)->assertOk()->json();
        $this->walletPay($session, $psp, $wallet)->assertOk()->assertExactJson($first);

        $this->confirm($session)->assertOk();
        $this->walletPay($session, $psp, $wallet)->assertOk()->assertExactJson($first);

        $this->assertCount(1, $this->chargeRequests());
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_a_concurrent_call_for_the_same_session_is_409_and_charges_nothing(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        Http::fake();

        $lock = Cache::lock("checkout:wallet-pay:{$this->tenant->id}:{$session->id}", WalletPaymentService::LOCK_SECONDS);
        $this->assertTrue($lock->get());

        $this->walletPay($session, 'tap', 'apple_pay')
            ->assertStatus(409)
            ->assertHeader('Retry-After', '5')
            ->assertJson(['ok' => false, 'error' => 'payment_in_progress', 'retry_after' => 5]);

        Http::assertNothingSent();
        $this->assertSame(0, PaymentTransaction::count());
        $lock->release();
    }

    public function test_a_3ds_pending_charge_returns_the_redirect_and_confirm_verifies_it_later(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakeTap('INITIATED', ['transaction' => ['url' => 'https://sandbox.payments.tap.company/3ds/chg_wallet_1']]);
        Http::fake([self::TAP_URL.'/v2/charges/chg_wallet_1' => Http::response(['id' => 'chg_wallet_1', 'status' => 'INITIATED'])]);

        $first = $this->walletPay($session, 'tap', 'google_pay')
            ->assertOk()
            ->assertJson(['status' => 'pending', 'redirect_url' => 'https://sandbox.payments.tap.company/3ds/chg_wallet_1'])
            ->json();

        $this->walletPay($session, 'tap', 'google_pay')->assertOk()->assertExactJson($first);
        $this->assertCount(1, $this->chargeRequests());

        Http::swap(new Factory);
        Http::fake([self::TAP_URL.'/v2/charges/chg_wallet_1' => Http::response(['id' => 'chg_wallet_1', 'status' => 'CAPTURED', 'amount' => 298, 'currency' => 'AED'])]);

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_a_wallet_charge_for_another_amount_is_flagged_not_paid(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakeTap('CAPTURED', ['amount' => 2.98, 'currency' => 'AED']);

        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['status' => PaymentTransaction::STATUS_PENDING]);

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $session->review_reason);
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);

        // A repeat call asks Tap about the same charge and never charges again.
        Http::fake([self::TAP_URL.'/v2/charges/chg_wallet_1' => Http::response(['id' => 'chg_wallet_1', 'status' => 'CAPTURED', 'amount' => 2.98, 'currency' => 'AED'])]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['status' => PaymentTransaction::STATUS_PENDING]);
        $this->assertSame(1, PaymentTransaction::count());
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
    }

    public function test_another_methods_payment_in_flight_blocks_a_wallet_charge(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession(overrides: ['status' => CheckoutSession::STATUS_PAYMENT_INITIATED, 'psp_type' => 'tap']);
        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tap',
            'psp_transaction_id' => 'chg_card_1',
            'status' => PaymentTransaction::STATUS_PENDING,
            'amount' => '298.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        Http::fake();

        $this->walletPay($session, 'tap', 'apple_pay')
            ->assertStatus(409)
            ->assertJson(['error' => 'payment_in_progress'])
            ->assertJsonMissingPath('retry_after');

        Http::assertNothingSent();
    }

    public static function closedSessions(): array
    {
        return [
            'failed' => [['status' => CheckoutSession::STATUS_FAILED], 'failed'],
            'expired' => [['status' => CheckoutSession::STATUS_EXPIRED], 'expired'],
            'past its expiry' => [['expires_at' => now()->subMinute()], 'expired'],
        ];
    }

    #[DataProvider('closedSessions')]
    public function test_a_closed_session_is_409_session_not_payable(array $overrides, string $currentStatus): void
    {
        $this->tapGateway();
        Http::fake();

        $this->walletPay($this->checkoutSession(overrides: $overrides), 'tap', 'apple_pay')
            ->assertStatus(409)
            ->assertJson(['ok' => false, 'error' => 'session_not_payable', 'current_status' => $currentStatus]);

        Http::assertNothingSent();
    }

    public static function unsupported(): array
    {
        return [
            'tabby has no wallets' => ['tabby', 'apple_pay'],
            'tamara has no wallets' => ['tamara', 'google_pay'],
            'stripe wallets are not charged by the server' => ['stripe', 'apple_pay'],
            'aps google pay is not charged by the server' => ['aps', 'google_pay'],
            'gateway not set up for the client' => ['telr', 'apple_pay'],
        ];
    }

    #[DataProvider('unsupported')]
    public function test_a_wallet_the_psp_cannot_take_is_422_wallet_not_supported(string $psp, string $wallet): void
    {
        $this->apsGateway();
        foreach (['tabby', 'tamara', 'stripe'] as $type) {
            PaymentGateway::create([
                'tenant_id' => $this->tenant->id,
                'gateway_type' => $type,
                'is_enabled' => true,
                'config' => ['secret_key' => 'sk'],
                'apple_pay_enabled' => true,
                'google_pay_enabled' => true,
            ]);
        }
        Http::fake();

        $this->walletPay($this->checkoutSession(), $psp, $wallet)
            ->assertStatus(422)
            ->assertExactJson(['ok' => false, 'error' => 'wallet_not_supported', 'message' => 'This payment method cannot be used with this wallet.']);

        Http::assertNothingSent();
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_a_wallet_the_client_has_not_switched_on_is_422(): void
    {
        $this->tapGateway(['apple_pay_enabled' => false]);
        Http::fake();

        $this->walletPay($this->checkoutSession(), 'tap', 'apple_pay')->assertStatus(422)->assertJson(['error' => 'wallet_not_supported']);

        PaymentGateway::sole()->update(['is_enabled' => false, 'apple_pay_enabled' => true]);

        $this->walletPay($this->checkoutSession(), 'tap', 'apple_pay')->assertStatus(422)->assertJson(['error' => 'wallet_not_supported']);
        Http::assertNothingSent();
    }

    public static function malformed(): array
    {
        return [
            'apple token as a string' => ['apple_pay', 'not-a-token', 'token'],
            'apple token without header' => ['apple_pay', ['paymentData' => ['version' => 'EC_v1', 'data' => 'd', 'signature' => 's']], 'token'],
            'google token that is not json' => ['google_pay', 'not json', 'token'],
            'google token as an object' => ['google_pay', ['signature' => 's', 'protocolVersion' => 'ECv2', 'signedMessage' => 'm'], 'token'],
            'google token missing signedMessage' => ['google_pay', '{"signature":"s","protocolVersion":"ECv2"}', 'token'],
            'unknown wallet' => ['samsung_pay', 'x', 'wallet'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_request_is_422_validation_failed(string $wallet, mixed $token, string $field): void
    {
        $this->tapGateway();
        Http::fake();

        $response = $this->walletPay($this->checkoutSession(), 'tap', $wallet, $token)
            ->assertStatus(422)
            ->assertJson(['ok' => false, 'error' => 'validation_failed'])
            ->assertJsonStructure(['errors' => [$field]]);

        $this->assertStringNotContainsString('not-a-token', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_unknown_psp_type_and_unknown_session(): void
    {
        $this->tapGateway();
        Http::fake();

        $this->walletPay($this->checkoutSession(), 'amazon_payment_services', 'apple_pay')
            ->assertStatus(422)->assertJsonStructure(['errors' => ['psp_type']]);

        $this->postJson('/api/v1/checkout/wallet-pay', [
            'session_id' => (string) Str::uuid(), 'psp_type' => 'tap', 'wallet' => 'apple_pay', 'token' => self::appleToken(),
        ], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(404)
            ->assertJson(['ok' => false, 'error' => 'session_not_found']);

        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->postJson('/api/v1/checkout/wallet-pay', [
            'session_id' => $this->checkoutSession()->session_uuid, 'psp_type' => 'tap', 'wallet' => 'apple_pay', 'token' => self::appleToken(),
        ], ['X-App-Key' => $other->app_key])->assertStatus(404);

        Http::assertNothingSent();
    }

    public function test_payment_settings_lists_the_wallets_with_public_ids_only(): void
    {
        $this->tapGateway();
        $this->apsGateway(['is_test_mode' => false]);
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'stripe', 'is_enabled' => true, 'config' => ['publishable_key' => 'pk', 'secret_key' => 'sk_stripe_secret'], 'apple_pay_enabled' => true, 'wallet_config' => ['apple_pay_domain' => 'x']]);
        Http::fake();

        $response = $this->getJson('/api/v1/payment-settings', ['X-App-Key' => $this->tenant->app_key])->assertOk();
        $methods = collect($response->json('payment_settings.payment_methods'))->keyBy('type');

        $this->assertSame([
            'apple_pay' => [
                'psp_type' => 'tap',
                'merchant_id' => 'merchant.com.sahara',
                'country_code' => 'AE',
                'supported_networks' => ['visa', 'masterCard', 'amex', 'mada'],
                'merchant_capabilities' => ['supports3DS'],
            ],
            'google_pay' => [
                'psp_type' => 'tap',
                'environment' => 'TEST',
                'gateway' => 'tappayments',
                'gateway_merchant_id' => '1234567',
                'merchant_id' => 'BCR2DN4T',
                'merchant_name' => null,
                'allowed_card_networks' => ['VISA', 'MASTERCARD', 'AMEX'],
                'allowed_auth_methods' => ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
            ],
        ], $methods['tap']['wallets']);

        // APS: Apple Pay only (the server can't charge APS Google Pay yet).
        $this->assertSame(['apple_pay'], array_keys($methods['amazon_payment_services']['wallets']));
        $this->assertSame('aps', $methods['amazon_payment_services']['wallets']['apple_pay']['psp_type']);
        // Stripe: switched on, but no server charge path.
        $this->assertSame('{}', json_encode((object) $methods['stripe']['wallets']));
        $this->assertStringContainsString('"wallets":{}', $response->getContent());

        foreach (['secret-cert', 'secret-key', 'sk_test_tap_secret', 'aps-request-phrase', 'sk_stripe_secret', 'sahara.example'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_a_wallet_without_its_public_ids_is_not_offered(): void
    {
        $this->tapGateway(['config' => ['public_key' => 'pk', 'secret_key' => 'sk'], 'wallet_config' => ['apple_pay_domain' => 'sahara.example']]);
        Http::fake();

        $this->getJson('/api/v1/payment-settings', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('payment_settings.payment_methods.0.type', 'tap')
            ->assertJsonPath('payment_settings.payment_methods.0.wallets', []);
    }

    /** Counts every PSP call by kind; $answers maps a kind to a closure answering (or throwing). */
    private function fakePsp(array $answers): void
    {
        $this->pspCalls = [];
        Http::swap(new Factory);

        Http::fake(function (HttpRequest $request) use ($answers) {
            $url = $request->url();
            $kind = match (true) {
                str_ends_with($url, '/v2/tokens') => 'tap_token',
                str_ends_with($url, '/v2/charges/list') => 'tap_list',
                str_ends_with($url, '/v2/charges') => 'tap_charge',
                str_contains($url, '/v2/charges/') => 'tap_verify',
                ($request['query_command'] ?? null) === 'CHECK_STATUS' => 'aps_lookup',
                default => 'aps_purchase',
            };
            $this->pspCalls[] = $kind;

            if ($kind === 'tap_token' && ! isset($answers['tap_token'])) {
                return Http::response(['id' => 'tok_wallet_1']);
            }

            return $answers[$kind]($request);
        });
    }

    private array $pspCalls = [];

    private function calls(string $kind): int
    {
        return count(array_filter($this->pspCalls, fn ($call) => $call === $kind));
    }

    private static function timeout(): Closure
    {
        return fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    }

    private function attemptReference(): string
    {
        return PaymentTransaction::oldest('id')->first()->psp_session_data['wallet_reference'];
    }

    public function test_tap_charge_timeout_keeps_the_attempt_pending_and_a_retry_returns_the_charge_that_went_through(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);

        $this->walletPay($session, 'tap', 'apple_pay')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertJson(['error' => 'psp_unavailable']);

        $attempt = PaymentTransaction::sole();
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $attempt->status);
        $this->assertTrue($attempt->psp_session_data['outcome_unknown']);
        $reference = $attempt->psp_session_data['wallet_reference'];

        // Tap did charge it: the retry finds it by reference and never charges again.
        $this->fakePsp([
            'tap_list' => fn () => Http::response(['charges' => [
                ['id' => 'chg_other', 'status' => 'CAPTURED', 'reference' => ['transaction' => 'yc_someone_else']],
                ['id' => 'chg_wallet_1', 'status' => 'CAPTURED', 'reference' => ['transaction' => $reference]],
            ], 'has_more' => false]),
            'tap_charge' => fn () => $this->fail('No second charge while the first may have gone through'),
        ]);

        $this->walletPay($session, 'tap', 'apple_pay', self::appleToken('apple-tx-2'))
            ->assertOk()
            ->assertJson(['transaction_id' => $attempt->id, 'status' => 'captured', 'wallet' => 'apple_pay']);

        $this->assertSame(0, $this->calls('tap_charge'));
        $this->assertSame(0, $this->calls('tap_token'));
        $this->assertSame('chg_wallet_1', $attempt->fresh()->psp_transaction_id);
        $this->assertArrayNotHasKey('outcome_unknown', $attempt->fresh()->psp_session_data);
        $this->assertSame(1, PaymentTransaction::count());

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertNothingLeaked();
    }

    public function test_tap_attempt_not_found_is_charged_again_only_after_the_grace_period(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'google_pay')->assertStatus(503);

        $this->fakePsp([
            'tap_list' => fn () => Http::response(['charges' => [], 'has_more' => false]),
            'tap_charge' => fn () => Http::response(['id' => 'chg_wallet_2', 'status' => 'CAPTURED']),
        ]);

        // Too soon: the first charge request may still be in flight at Tap.
        $this->travel(30)->seconds();
        $retryAfter = (int) $this->walletPay($session, 'tap', 'google_pay')
            ->assertStatus(503)
            ->assertJson(['error' => 'psp_unavailable'])
            ->json('retry_after');
        $this->assertGreaterThan(55, $retryAfter);
        $this->assertSame(0, $this->calls('tap_charge'));
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);

        $this->travel(WalletPaymentService::UNKNOWN_OUTCOME_GRACE_SECONDS)->seconds();
        $this->walletPay($session, 'tap', 'google_pay')->assertOk()->assertJson(['status' => 'captured']);

        $this->assertSame(1, $this->calls('tap_charge'));
        $this->assertSame([PaymentTransaction::STATUS_FAILED, PaymentTransaction::STATUS_CAPTURED], PaymentTransaction::orderBy('id')->pluck('status')->all());
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_tap_attempt_declined_at_lookup_is_charged_again(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => fn () => Http::response('', 504)]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $reference = $this->attemptReference();

        $this->fakePsp([
            'tap_list' => fn () => Http::response(['charges' => [['id' => 'chg_1', 'status' => 'DECLINED', 'reference' => ['transaction' => $reference]]], 'has_more' => false]),
            'tap_charge' => fn () => Http::response(['id' => 'chg_2', 'status' => 'CAPTURED']),
        ]);

        $this->walletPay($session, 'tap', 'apple_pay', self::appleToken('apple-tx-2'))->assertOk()->assertJson(['status' => 'captured']);
        $this->assertSame(1, $this->calls('tap_charge'));
        $this->assertSame(['chg_1', 'chg_2'], PaymentTransaction::orderBy('id')->pluck('psp_transaction_id')->all());
    }

    public static function unclearLookups(): array
    {
        return [
            'lookup unreachable' => [fn () => throw new ConnectionException('timed out'), 503],
            'lookup server error' => [fn () => Http::response('', 500), 503],
            'more charges than one page' => [fn () => Http::response(['charges' => [], 'has_more' => true]), 502],
            'unreadable answer' => [fn () => Http::response('<html>'), 502],
        ];
    }

    #[DataProvider('unclearLookups')]
    public function test_a_retry_never_charges_while_the_earlier_attempt_cannot_be_settled(Closure $list, int $status): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);

        $this->travel(WalletPaymentService::UNKNOWN_OUTCOME_GRACE_SECONDS + 1)->seconds();
        $this->fakePsp(['tap_list' => $list, 'tap_charge' => fn () => $this->fail('No charge while the first is unsettled')]);

        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus($status);
        $this->assertSame(0, $this->calls('tap_charge'));
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public static function unclearTapCharges(): array
    {
        return [
            'unknown status' => [fn () => Http::response(['id' => 'chg_1', 'status' => 'SOMETHING_NEW'])],
            'no charge id' => [fn () => Http::response(PspAnswer::with(['status' => 'CAPTURED']))],
            'not json' => [fn () => Http::response('<html>bad gateway</html>')],
            'gateway timeout' => [fn () => Http::response('', 504)],
        ];
    }

    #[DataProvider('unclearTapCharges')]
    public function test_an_unclear_tap_charge_answer_is_pending_not_failed(Closure $charge): void
    {
        $this->tapGateway();
        $this->fakePsp(['tap_charge' => $charge]);

        $this->walletPay($this->checkoutSession(), 'tap', 'apple_pay')->assertStatus(503)->assertJson(['error' => 'psp_unavailable']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
        $this->assertTrue(PaymentTransaction::sole()->psp_session_data['outcome_unknown']);
    }

    public function test_tap_down_before_the_charge_request_fails_the_attempt_and_a_retry_charges_at_once(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_token' => self::timeout(), 'tap_charge' => fn () => $this->fail('not reached')]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);

        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_1', 'status' => 'CAPTURED'])]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['status' => 'captured']);
        $this->assertSame(0, $this->calls('tap_list'));
    }

    public function test_aps_purchase_timeout_then_retry_returns_the_purchase_found_by_merchant_reference(): void
    {
        $this->apsGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['aps_purchase' => self::timeout()]);
        $this->walletPay($session, 'aps', 'apple_pay')->assertStatus(503);
        $attempt = PaymentTransaction::sole();
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $attempt->status);

        $this->fakePsp([
            'aps_lookup' => function (HttpRequest $request) use ($attempt) {
                $this->assertSame($attempt->psp_session_data['wallet_reference'], $request['merchant_reference']);
                $this->assertArrayNotHasKey('fort_id', $request->data());

                return Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => '169996200005']));
            },
            'aps_purchase' => fn () => $this->fail('No second purchase'),
        ]);

        $this->walletPay($session, 'aps', 'apple_pay', self::appleToken('apple-tx-2'))
            ->assertOk()
            ->assertJson(['transaction_id' => $attempt->id, 'status' => 'captured']);

        $this->assertSame(0, $this->calls('aps_purchase'));
        $this->assertSame('169996200005', $attempt->fresh()->psp_transaction_id);
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_aps_attempt_not_found_is_purchased_again_after_the_grace_period(): void
    {
        $this->apsGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['aps_purchase' => fn () => Http::response(PspAnswer::with(['response_code' => '13071', 'status' => '13', 'merchant_reference' => 'x']))]);
        $this->walletPay($session, 'aps', 'apple_pay')->assertStatus(503);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);

        $this->travel(WalletPaymentService::UNKNOWN_OUTCOME_GRACE_SECONDS + 1)->seconds();
        $this->fakePsp([
            'aps_lookup' => fn () => Http::response(PspAnswer::with(['response_code' => '12036', 'response_message' => 'Order not found'])),
            'aps_purchase' => fn () => Http::response(PspAnswer::with(['response_code' => '14000', 'status' => '14', 'fort_id' => '169996200009'])),
        ]);

        $this->walletPay($session, 'aps', 'apple_pay', self::appleToken('apple-tx-2'))->assertOk()->assertJson(['status' => 'captured']);
        $this->assertSame(1, $this->calls('aps_purchase'));
        $this->assertSame([PaymentTransaction::STATUS_FAILED, PaymentTransaction::STATUS_CAPTURED], PaymentTransaction::orderBy('id')->pluck('status')->all());
    }

    public function test_an_unclear_aps_answer_is_pending_not_failed(): void
    {
        $this->apsGateway();
        $this->fakePsp(['aps_purchase' => fn () => Http::response('<html>')]);

        $this->walletPay($this->checkoutSession(), 'aps', 'apple_pay')->assertStatus(503);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public function test_confirm_settles_a_tap_attempt_whose_charge_answer_never_came(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $reference = $this->attemptReference();

        $this->fakePsp(['tap_list' => fn () => Http::response(['charges' => [], 'has_more' => false])]);
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending']);

        $this->fakePsp(['tap_list' => fn () => Http::response(['charges' => [['id' => 'chg_1', 'status' => 'CAPTURED', 'amount' => 298, 'currency' => 'AED', 'reference' => ['transaction' => $reference]]], 'has_more' => false])]);
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(0, $this->calls('tap_verify'));
    }

    public function test_aps_web_only_apple_pay_fields_are_optional(): void
    {
        $fields = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApplePayFields();

        $this->assertSame(['apple_pay_merchant_id'], array_keys(array_filter($fields, fn ($field) => $field['required'])));
        $this->assertArrayHasKey('apple_pay_certificate', $fields);
        $this->assertArrayHasKey('apple_pay_domain', $fields);

        // Without them the native wallet path still works.
        $this->apsGateway(['wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.sahara']]);
        $this->fakeAps();
        $this->walletPay($this->checkoutSession(), 'aps', 'apple_pay')->assertOk();
    }

    public function test_a_pending_3ds_attempt_is_asked_again_and_an_abandoned_one_lets_the_shopper_retry(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_3ds', 'status' => 'INITIATED', 'transaction' => ['url' => 'https://sandbox.payments.tap.company/3ds/chg_3ds']])]);
        $this->walletPay($session, 'tap', 'google_pay')->assertOk()->assertJson(['status' => 'pending']);

        // Still pending at Tap: the same attempt, nothing charged.
        $this->fakePsp([
            'tap_verify' => fn () => Http::response(['id' => 'chg_3ds', 'status' => 'INITIATED']),
            'tap_charge' => fn () => $this->fail('No charge while 3-D Secure is pending'),
        ]);
        $this->walletPay($session, 'tap', 'google_pay')->assertOk()->assertJson(['status' => 'pending', 'redirect_url' => 'https://sandbox.payments.tap.company/3ds/chg_3ds']);
        $this->assertSame(1, $this->calls('tap_verify'));

        // The shopper abandoned 3-D Secure: the new token is charged.
        $this->fakePsp([
            'tap_verify' => fn () => Http::response(['id' => 'chg_3ds', 'status' => 'ABANDONED']),
            'tap_charge' => fn () => Http::response(['id' => 'chg_new', 'status' => 'CAPTURED']),
        ]);
        $this->walletPay($session, 'tap', 'google_pay')->assertOk()->assertJson(['status' => 'captured']);

        $this->assertSame(1, $this->calls('tap_charge'));
        $this->assertSame([PaymentTransaction::STATUS_FAILED, PaymentTransaction::STATUS_CAPTURED], PaymentTransaction::orderBy('id')->pluck('status')->all());
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_a_pending_3ds_attempt_completed_meanwhile_is_answered_without_a_new_charge(): void
    {
        $this->apsGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['aps_purchase' => fn () => Http::response(PspAnswer::with(['response_code' => '20064', 'status' => '20', 'fort_id' => '169996200011', '3ds_url' => 'https://sbcheckout.payfort.com/3ds/1']))]);
        $this->walletPay($session, 'aps', 'apple_pay')->assertOk()->assertJson(['status' => 'pending', 'redirect_url' => 'https://sbcheckout.payfort.com/3ds/1']);

        $this->fakePsp([
            'aps_lookup' => fn (HttpRequest $request) => Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => $request['fort_id']], apsReference: $this->attemptReference())),
            'aps_purchase' => fn () => $this->fail('No second purchase'),
        ]);
        $this->walletPay($session, 'aps', 'apple_pay', self::appleToken('apple-tx-2'))->assertOk()->assertJson(['status' => 'captured', 'redirect_url' => null]);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
    }

    public function test_a_pending_3ds_attempt_that_cannot_be_checked_is_never_charged_over(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_3ds', 'status' => 'INITIATED'])]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertOk();

        $this->fakePsp(['tap_verify' => self::timeout(), 'tap_charge' => fn () => $this->fail('No charge')]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503)->assertJson(['error' => 'psp_unavailable']);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
    }

    public function test_no_new_charge_when_the_session_is_about_to_expire(): void
    {
        $this->tapGateway();
        Http::fake();

        $this->walletPay($this->checkoutSession(overrides: ['expires_at' => now()->addSeconds(WalletPaymentService::EXPIRY_MARGIN_SECONDS - 10)]), 'tap', 'apple_pay')
            ->assertStatus(409)
            ->assertExactJson(['ok' => false, 'error' => 'session_expiring', 'message' => 'This checkout is about to expire. Start a new checkout.']);

        Http::assertNothingSent();
        $this->assertSame(0, PaymentTransaction::count());

        // A payment already made is still answered.
        $session = $this->checkoutSession();
        Http::swap(new Factory);
        $this->fakeTap();
        $first = $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->json();
        $session->update(['expires_at' => now()->addSeconds(30)]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertExactJson($first);
    }

    public function test_tap_lookup_asks_only_around_the_attempt_and_pages_through_the_list(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $attempt = PaymentTransaction::sole();
        $reference = $this->attemptReference();

        $this->travel(10)->minutes();
        $pages = [];
        $this->fakePsp(['tap_list' => function (HttpRequest $request) use (&$pages, $reference) {
            $pages[] = $request->data();

            return count($pages) === 1
                ? Http::response(['charges' => [['id' => 'chg_a', 'status' => 'CAPTURED', 'reference' => ['transaction' => 'yc_other']]], 'has_more' => true])
                : Http::response(['charges' => [['id' => 'chg_mine', 'status' => 'CAPTURED', 'reference' => ['transaction' => $reference]]], 'has_more' => false]);
        }]);

        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['transaction_id' => $attempt->id, 'status' => 'captured']);

        $created = $attempt->created_at->getTimestamp();
        $this->assertSame(($created - 300) * 1000, $pages[0]['period']['date']['from']);
        $this->assertSame(($created + WalletPaymentService::UNKNOWN_OUTCOME_GRACE_SECONDS + 300) * 1000, $pages[0]['period']['date']['to']);
        $this->assertArrayNotHasKey('starting_after', $pages[0]);
        $this->assertSame('chg_a', $pages[1]['starting_after']);
        $this->assertSame($pages[0]['period'], $pages[1]['period']);
    }

    public function test_confirm_looks_a_tap_attempt_up_around_its_own_time_and_fails_it_once_it_cannot_be_in_flight(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $created = PaymentTransaction::sole()->created_at->getTimestamp();

        $this->travel(5)->minutes();
        $periods = [];
        $this->fakePsp(['tap_list' => function (HttpRequest $request) use (&$periods) {
            $periods[] = $request['period']['date'];

            return Http::response(['charges' => [], 'has_more' => false]);
        }]);

        $this->confirm($session)->assertStatus(402);
        $this->assertSame(($created - 300) * 1000, $periods[0]['from']);
    }

    private function signedTapCallback(CheckoutSession $session, array $charge)
    {
        $hash = hash_hmac('sha256', 'x_id'.$charge['id'].'x_amount'.number_format($charge['amount'], 2, '.', '').'x_currency'.$charge['currency']
            .'x_gateway_reference'.$charge['reference']['gateway'].'x_payment_reference'.$charge['reference']['payment'].'x_status'.$charge['status'].'x_created'.$charge['transaction']['created'], 'sk_test_tap_secret');

        return $this->postJson('/api/v1/payments/tap/callback?session='.$session->session_uuid, $charge, ['X-App-Key' => $this->tenant->app_key, 'hashstring' => $hash]);
    }

    private static function tapCharge(string $id, string $status, ?string $reference = null): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'amount' => 298,
            'currency' => 'AED',
            'reference' => array_filter(['gateway' => 'gw-1', 'payment' => 'pay-1', 'transaction' => $reference]),
            'transaction' => ['created' => '1764000000000'],
        ];
    }

    public function test_tap_callback_updates_the_charge_it_is_about_not_the_sessions_first_tap_transaction(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_declined', 'status' => 'DECLINED'])]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(402);
        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_3ds', 'status' => 'INITIATED'])]);
        $this->walletPay($session, 'tap', 'apple_pay', self::appleToken('apple-tx-2'))->assertOk();

        $this->signedTapCallback($session, self::tapCharge('chg_3ds', 'AUTHORIZED'))->assertOk();

        $this->assertSame([PaymentTransaction::STATUS_FAILED, PaymentTransaction::STATUS_AUTHORIZED], PaymentTransaction::orderBy('id')->pluck('status')->all());
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);
    }

    public function test_tap_callback_settles_a_wallet_attempt_held_under_our_reference(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $attempt = PaymentTransaction::sole();
        $reference = $this->attemptReference();

        // Another charge id already linked elsewhere can't be attached through a reference.
        $other = $this->checkoutSession();
        PaymentTransaction::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $other->id, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_taken', 'status' => 'pending', 'amount' => '298.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid()]);
        $this->signedTapCallback($session, self::tapCharge('chg_taken', 'AUTHORIZED', $reference))->assertNotFound();
        $this->assertSame($reference, $attempt->fresh()->psp_transaction_id);

        $this->signedTapCallback($session, self::tapCharge('chg_late', 'AUTHORIZED', $reference))->assertOk();

        $attempt->refresh();
        $this->assertSame('chg_late', $attempt->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $attempt->status);
        $this->assertArrayNotHasKey('outcome_unknown', $attempt->psp_session_data);
        $this->assertSame($reference, $attempt->psp_session_data['wallet_reference']);
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);

        // The shopper's retry now answers that payment.
        $this->fakePsp(['tap_charge' => fn () => $this->fail('No second charge')]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['transaction_id' => $attempt->id, 'status' => 'authorized']);
    }

    /* ---- Card 3.13: wallet path on 3.6 reconciliation ---- */

    public static function apsSystemErrors(): array
    {
        return collect(AmazonPaymentService::SYSTEM_ERROR_MESSAGES)->mapWithKeys(fn ($code) => ["14{$code}" => ["14{$code}"]])->all();
    }

    #[DataProvider('apsSystemErrors')]
    public function test_an_aps_system_error_on_the_purchase_keeps_the_attempt_pending(string $responseCode): void
    {
        $this->apsGateway();
        $this->fakePsp(['aps_purchase' => fn () => Http::response(PspAnswer::with(['response_code' => $responseCode, 'status' => '14', 'fort_id' => '169996200005']))]);

        $this->walletPay($this->checkoutSession(), 'aps', 'apple_pay')->assertStatus(503)->assertJson(['error' => 'psp_unavailable']);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
        $this->assertTrue(PaymentTransaction::sole()->psp_session_data['outcome_unknown']);
    }

    public function test_an_unexpected_error_during_the_charge_keeps_the_attempt_pending_and_the_retry_looks_it_up(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->partialMock(TapService::class, fn ($mock) => $mock->shouldReceive('chargeWallet')->andThrow(new \RuntimeException('Bug after the charge request')));

        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503)->assertJson(['error' => 'psp_unavailable']);

        $attempt = PaymentTransaction::sole();
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $attempt->status);
        $this->assertTrue($attempt->psp_session_data['outcome_unknown']);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        $this->instance(TapService::class, $this->app->build(TapService::class));
        $this->fakePsp([
            'tap_list' => fn () => Http::response(['charges' => [['id' => 'chg_1', 'status' => 'CAPTURED', 'amount' => 298, 'currency' => 'AED', 'reference' => ['transaction' => $this->attemptReference()]]], 'has_more' => false]),
            'tap_charge' => fn () => $this->fail('No second charge'),
        ]);

        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['transaction_id' => $attempt->id, 'status' => 'captured']);
        $this->assertSame('chg_1', $attempt->fresh()->psp_transaction_id);
    }

    public function test_a_clear_charge_answer_clears_the_unknown_outcome_mark(): void
    {
        $this->tapGateway();
        $this->fakeTap();

        $this->walletPay($this->checkoutSession(), 'tap', 'apple_pay')->assertOk();

        $this->assertArrayNotHasKey('outcome_unknown', PaymentTransaction::sole()->psp_session_data);
    }

    public function test_a_wallet_charge_paid_on_a_session_closed_meanwhile_gets_its_order(): void
    {
        Role::create(['name' => 'super_admin']);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $staff->assignRole('super_admin');
        $this->tapGateway();
        $session = $this->checkoutSession();

        $this->partialMock(TapService::class, fn ($mock) => $mock->shouldReceive('chargeWallet')->andReturnUsing(function (CheckoutSession $charged) {
            CheckoutSession::whereKey($charged->id)->update(['status' => CheckoutSession::STATUS_EXPIRED]);

            return ['psp_transaction_id' => 'chg_late', 'status' => 'captured', 'psp_status' => 'captured', 'redirect_url' => null, 'paid' => PspPaymentStatus::fromDecimal('captured', 298, 'AED')];
        }));

        $this->walletPay($session, 'tap', 'apple_pay')->assertOk();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_CLOSE, $session->fresh()->review_reason);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $staff->notifications()->count());
    }

    public static function failedTapStatuses(): array
    {
        return ['declined' => ['DECLINED'], 'abandoned' => ['ABANDONED'], 'cancelled' => ['CANCELLED']];
    }

    #[DataProvider('failedTapStatuses')]
    public function test_a_failed_3ds_tap_callback_fails_the_wallet_attempt_not_the_session(string $status): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_3ds', 'status' => 'INITIATED', 'transaction' => ['url' => 'https://sandbox.payments.tap.company/3ds/chg_3ds']])]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertOk()->assertJson(['status' => 'pending']);

        $this->signedTapCallback($session, self::tapCharge('chg_3ds', $status))->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);

        // The shopper pays again in the same checkout without asking Tap about the failed attempt.
        $this->fakePsp(['tap_charge' => fn () => Http::response(['id' => 'chg_2', 'status' => 'CAPTURED', 'amount' => 298, 'currency' => 'AED'])]);
        $this->walletPay($session, 'tap', 'apple_pay', self::appleToken('apple-tx-2'))->assertOk()->assertJson(['status' => 'captured']);
        $this->assertSame(0, $this->calls('tap_verify'));
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_a_declined_tap_callback_for_a_card_payment_still_fails_the_session(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession(overrides: ['status' => CheckoutSession::STATUS_PAYMENT_INITIATED, 'psp_type' => 'tap']);
        PaymentTransaction::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_card', 'status' => 'pending', 'amount' => '298.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid()]);

        $this->signedTapCallback($session, self::tapCharge('chg_card', 'DECLINED'))->assertOk();

        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->fresh()->status);
    }

    private function expireAndReconcile(): void
    {
        $this->travel(31)->minutes();
        Artisan::call('checkout:expire-sessions');
    }

    public function test_the_expiry_job_settles_an_unknown_tap_attempt_that_was_charged(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);
        $attempt = PaymentTransaction::sole();
        $reference = $this->attemptReference();

        $this->fakePsp(['tap_list' => fn () => Http::response(['charges' => [['id' => 'chg_found', 'status' => 'CAPTURED', 'amount' => 298, 'currency' => 'AED', 'reference' => ['transaction' => $reference]]], 'has_more' => false])]);
        $this->expireAndReconcile();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $attempt->refresh();
        $this->assertSame('chg_found', $attempt->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $attempt->status);
        $this->assertArrayNotHasKey('outcome_unknown', $attempt->psp_session_data);
        $this->assertSame(0, $this->calls('tap_verify'));
    }

    public function test_the_expiry_job_fails_an_unknown_tap_attempt_tap_never_charged_and_expires_the_session(): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);

        $this->fakePsp(['tap_list' => fn () => Http::response(['charges' => [], 'has_more' => false])]);
        $this->expireAndReconcile();

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public static function unsettledLookups(): array
    {
        return [
            'tap unreachable' => [fn () => throw new ConnectionException('timed out')],
            'tap list missing' => [fn () => Http::response('', 404)],
        ];
    }

    #[DataProvider('unsettledLookups')]
    public function test_the_expiry_job_keeps_an_unknown_attempt_open_while_the_psp_cannot_tell(Closure $list): void
    {
        $this->tapGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['tap_charge' => self::timeout()]);
        $this->walletPay($session, 'tap', 'apple_pay')->assertStatus(503);

        $this->fakePsp(['tap_list' => $list]);
        $this->expireAndReconcile();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(1, $session->reconcile_attempts);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, PaymentTransaction::sole()->status);
        $this->assertTrue(PaymentTransaction::sole()->psp_session_data['outcome_unknown']);
    }

    public function test_the_expiry_job_settles_an_unknown_aps_attempt_with_the_apple_pay_credentials(): void
    {
        $this->apsGateway(['wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.sahara', 'apple_pay_access_code' => 'aps-apple-access', 'apple_pay_sha_request_phrase' => 'aps-apple-phrase']]);
        $session = $this->checkoutSession();
        $this->fakePsp(['aps_purchase' => self::timeout()]);
        $this->walletPay($session, 'aps', 'apple_pay')->assertStatus(503);
        $reference = $this->attemptReference();

        $this->fakePsp(['aps_lookup' => function (HttpRequest $request) use ($reference) {
            $this->assertSame('aps-apple-access', $request['access_code']);
            $this->assertSame($reference, $request['merchant_reference']);

            return Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => '169996200077']));
        }]);
        $this->expireAndReconcile();

        $this->assertSame(1, $this->calls('aps_lookup'));
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame('169996200077', PaymentTransaction::sole()->psp_transaction_id);
    }

    public function test_the_expiry_job_expires_an_unknown_aps_attempt_aps_declined(): void
    {
        $this->apsGateway();
        $session = $this->checkoutSession();
        $this->fakePsp(['aps_purchase' => self::timeout()]);
        $this->walletPay($session, 'aps', 'apple_pay')->assertStatus(503);

        $this->fakePsp(['aps_lookup' => fn () => Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '13', 'fort_id' => '169996200078']))]);
        $this->expireAndReconcile();

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, PaymentTransaction::sole()->status);
    }

    private function apsGatewayWithApplePayCredentials(): void
    {
        $this->apsGateway(['wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.sahara', 'apple_pay_access_code' => 'aps-apple-access', 'apple_pay_sha_request_phrase' => 'aps-apple-phrase']]);
    }

    private function pendingApsWalletAttempt(CheckoutSession $session): void
    {
        $this->fakePsp(['aps_purchase' => fn () => Http::response(PspAnswer::with(['response_code' => '20064', 'status' => '20', 'fort_id' => '169996200011', '3ds_url' => 'https://sbcheckout.payfort.com/3ds/1']))]);
        $this->walletPay($session, 'aps', 'apple_pay')->assertOk()->assertJson(['status' => 'pending']);
    }

    private static function signedWith(HttpRequest $request, string $phrase): bool
    {
        $params = $request->data();
        unset($params['signature']);
        ksort($params);
        $string = $phrase;
        foreach ($params as $key => $value) {
            $string .= "{$key}={$value}";
        }

        return hash('sha256', $string.$phrase) === $request['signature'];
    }

    public function test_a_pending_aps_wallet_attempt_is_rechecked_with_the_apple_pay_credentials(): void
    {
        $this->apsGatewayWithApplePayCredentials();
        $session = $this->checkoutSession();
        $this->pendingApsWalletAttempt($session);

        $this->fakePsp([
            'aps_lookup' => function (HttpRequest $request) {
                $this->assertSame('aps-apple-access', $request['access_code']);
                $this->assertTrue(self::signedWith($request, 'aps-apple-phrase'));

                return Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => $request['fort_id']], apsReference: $this->attemptReference()));
            },
            'aps_purchase' => fn () => $this->fail('No second purchase'),
        ]);

        $this->walletPay($session, 'aps', 'apple_pay', self::appleToken('apple-tx-2'))->assertOk()->assertJson(['status' => 'captured']);
        $this->assertSame(1, $this->calls('aps_lookup'));
    }

    public function test_confirm_asks_aps_about_a_wallet_attempt_with_the_apple_pay_credentials(): void
    {
        $this->apsGatewayWithApplePayCredentials();
        $session = $this->checkoutSession();
        $this->pendingApsWalletAttempt($session);

        $this->fakePsp(['aps_lookup' => function (HttpRequest $request) {
            $this->assertSame('aps-apple-access', $request['access_code']);
            $this->assertTrue(self::signedWith($request, 'aps-apple-phrase'));

            return Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => $request['fort_id']], apsReference: $this->attemptReference()));
        }]);

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(1, $this->calls('aps_lookup'));
    }

    public function test_confirm_asks_aps_about_a_card_payment_with_the_main_credentials(): void
    {
        $this->apsGatewayWithApplePayCredentials();
        $session = $this->checkoutSession(overrides: ['status' => CheckoutSession::STATUS_PAYMENT_INITIATED, 'psp_type' => 'aps']);
        PaymentTransaction::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'aps', 'psp_transaction_id' => 'yc_card', 'psp_session_data' => [AmazonPaymentService::SERVER_REFERENCE => 'yc_card', 'flow' => 'sdk'], 'status' => 'pending', 'amount' => '298.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid()]);

        $this->fakePsp(['aps_lookup' => function (HttpRequest $request) {
            $this->assertSame('aps-access', $request['access_code']);
            $this->assertTrue(self::signedWith($request, 'aps-request-phrase'));

            return Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => '169996200099'], apsReference: 'yc_card'));
        }]);

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }
}
