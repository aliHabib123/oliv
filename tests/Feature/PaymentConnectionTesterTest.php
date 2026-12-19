<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Payment\ConnectionTestResult;
use App\Services\Payment\PaymentConnectionTester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 4.2: "Test connection" makes one read-only call per provider with the saved keys, against
 * sandbox or live per Test Mode, and answers OK or the provider's error in plain words. No payment
 * is made and no saved secret ever shows in the answer.
 */
class PaymentConnectionTesterTest extends TestCase
{
    use RefreshDatabase;

    private const TABBY_TEST_KEY = 'sk_test_tabby_secret_0001';

    private const TAP_TEST_KEY = 'sk_test_tap_secret_0001';

    private const TAMARA_TOKEN = 'tamara-token-secret-0001';

    private const STRIPE_TEST_KEY = 'sk_test_stripe_secret_0001';

    private const PAYPAL_SECRET = 'paypal-secret-0001';

    private const APS_CONFIG = [
        'merchant_identifier' => 'merchant123',
        'access_code' => 'aps-access-secret-0001',
        'sha_request_phrase' => 'aps-request-phrase-0001',
        'sha_type' => 'SHA-256',
    ];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function gateway(string $type, array $config, bool $testMode = true): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => $testMode,
            'config' => $config,
        ]);
    }

    private function test(PaymentGateway $gateway): ConnectionTestResult
    {
        return app(PaymentConnectionTester::class)->test($gateway);
    }

    public function test_tabby_ok_lists_one_payment_with_the_secret_key(): void
    {
        Http::fake(['api.tabby.ai/*' => Http::response(['payments' => []])]);

        $result = $this->test($this->gateway('tabby', ['public_key' => 'pk_test_1', 'secret_key' => self::TABBY_TEST_KEY]));

        $this->assertTrue($result->ok);
        $this->assertSame('Tabby accepted the saved keys (sandbox).', $result->message);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.tabby.ai/api/v2/payments?limit=1'
            && $request->hasHeader('Authorization', 'Bearer '.self::TABBY_TEST_KEY));
    }

    public function test_tabby_refused_key_says_so(): void
    {
        Http::fake(['api.tabby.ai/*' => Http::response(['status' => 'error', 'error' => 'Unauthorized'], 401)]);

        $result = $this->test($this->gateway('tabby', ['public_key' => 'pk_test_1', 'secret_key' => self::TABBY_TEST_KEY]));

        $this->assertFalse($result->ok);
        $this->assertSame('Tabby refused the secret key. Check it was copied in full and that it is for the sandbox account: Test Mode is on.', $result->message);
    }

    public function test_tabby_live_key_with_test_mode_on_is_the_wrong_mode_and_sends_nothing(): void
    {
        Http::fake();

        $result = $this->test($this->gateway('tabby', ['public_key' => 'pk_1', 'secret_key' => 'sk_live_tabby_secret_0001']));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Test Mode is on, but the secret key is a live Tabby key', $result->message);
        Http::assertNothingSent();
    }

    public function test_tabby_sandbox_key_with_test_mode_off_is_the_wrong_mode(): void
    {
        Http::fake();

        $result = $this->test($this->gateway('tabby', ['public_key' => 'pk_test_1', 'secret_key' => self::TABBY_TEST_KEY], testMode: false));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Test Mode is off, but the secret key is a sandbox Tabby key', $result->message);
        Http::assertNothingSent();
    }

    /** @return array<string, array{string, bool, array<string, string>, string}> */
    public static function mismatchedPublicKeys(): array
    {
        return [
            'tabby live secret, sandbox public' => ['tabby', false, ['public_key' => 'pk_test_1', 'secret_key' => 'sk_live_tabby'], 'Test Mode is off, but the public key is a sandbox Tabby key (pk_test_)'],
            'tabby sandbox secret, live public' => ['tabby', true, ['public_key' => 'pk_live_1', 'secret_key' => 'sk_test_tabby'], 'Test Mode is on, but the public key is a live Tabby key'],
            'tap live secret, sandbox public' => ['tap', false, ['public_key' => 'pk_test_1', 'secret_key' => 'sk_live_tap'], 'Test Mode is off, but the public key is a sandbox Tap key (pk_test_)'],
            'tap sandbox secret, live public' => ['tap', true, ['public_key' => 'pk_live_1', 'secret_key' => 'sk_test_tap'], 'Test Mode is on, but the public key is a live Tap key'],
        ];
    }

    /** Card 6.2: the public key must match Test Mode too, so a pass with Test Mode off means live keys. */
    #[DataProvider('mismatchedPublicKeys')]
    public function test_a_public_key_for_the_other_mode_is_refused_without_a_call(string $type, bool $testMode, array $config, string $message): void
    {
        Http::fake();

        $gateway = $this->gateway($type, $config, testMode: $testMode);
        $result = $this->test($gateway);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString($message, $result->message);
        $this->assertNull($gateway->fresh()->connection_tested_at);
        Http::assertNothingSent();
    }

    public function test_tamara_ok_when_the_made_up_order_is_not_found_on_sandbox(): void
    {
        Http::fake(['api-sandbox.tamara.co/*' => Http::response(['message' => 'Order not found'], 404)]);

        $result = $this->test($this->gateway('tamara', ['api_token' => self::TAMARA_TOKEN]));

        $this->assertTrue($result->ok);
        $this->assertSame('Tamara accepted the saved keys (sandbox).', $result->message);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api-sandbox.tamara.co/orders/')
            && $request->hasHeader('Authorization', 'Bearer '.self::TAMARA_TOKEN));
    }

    public function test_tamara_live_uses_the_live_host_and_reports_a_refused_token(): void
    {
        Http::fake(['api.tamara.co/*' => Http::response(['message' => 'Unauthorized'], 401)]);

        $result = $this->test($this->gateway('tamara', ['api_token' => self::TAMARA_TOKEN], testMode: false));

        $this->assertFalse($result->ok);
        $this->assertSame('Tamara refused the API token. Check it was copied in full and that it is for the live account: Test Mode is off.', $result->message);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.tamara.co/orders/'));
    }

    public function test_tamara_trouble_on_its_side_says_try_later(): void
    {
        Http::fake(['api-sandbox.tamara.co/*' => Http::response('Bad gateway', 502)]);

        $result = $this->test($this->gateway('tamara', ['api_token' => self::TAMARA_TOKEN]));

        $this->assertFalse($result->ok);
        $this->assertSame('Tamara is having trouble right now (HTTP 502). Try again later.', $result->message);
    }

    public function test_tap_ok_lists_one_charge(): void
    {
        Http::fake(['api.tap.company/*' => Http::response(['charges' => [], 'has_more' => false])]);

        $result = $this->test($this->gateway('tap', ['public_key' => 'pk_test_1', 'secret_key' => self::TAP_TEST_KEY]));

        $this->assertTrue($result->ok);
        $this->assertSame('Tap accepted the saved keys (sandbox).', $result->message);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.tap.company/v2/charges/list'
            && $request['limit'] === 1
            && $request->hasHeader('Authorization', 'Bearer '.self::TAP_TEST_KEY));
    }

    public function test_tap_refused_key_says_so(): void
    {
        Http::fake(['api.tap.company/*' => Http::response(['errors' => [['code' => '2107', 'description' => 'Invalid API key']]], 401)]);

        $result = $this->test($this->gateway('tap', ['public_key' => 'pk_test_1', 'secret_key' => self::TAP_TEST_KEY]));

        $this->assertFalse($result->ok);
        $this->assertStringStartsWith('Tap refused the secret key.', $result->message);
    }

    public function test_tap_live_key_with_test_mode_on_is_the_wrong_mode(): void
    {
        Http::fake();

        $result = $this->test($this->gateway('tap', ['public_key' => 'pk_live_1', 'secret_key' => 'sk_live_tap_secret_0001']));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('is a live Tap key', $result->message);
        Http::assertNothingSent();
    }

    public function test_tap_error_text_is_shown_without_the_key_it_echoes(): void
    {
        Http::fake(['api.tap.company/*' => Http::response(['errors' => [['code' => '1108', 'description' => 'Key '.self::TAP_TEST_KEY.' is not allowed for this merchant']]], 400)]);

        $result = $this->test($this->gateway('tap', ['public_key' => 'pk_test_1', 'secret_key' => self::TAP_TEST_KEY]));

        $this->assertFalse($result->ok);
        $this->assertSame('Tap answered with an error (HTTP 400): Key [hidden] is not allowed for this merchant', $result->message);
    }

    public function test_aps_ok_when_the_unused_reference_is_not_found(): void
    {
        Http::fake(['sbcheckout.payfort.com/*' => Http::response(['response_code' => '12036', 'response_message' => 'Order not found'])]);

        $result = $this->test($this->gateway('amazon_payment_services', self::APS_CONFIG));

        $this->assertTrue($result->ok);
        $this->assertSame('Amazon Payment Services accepted the saved keys (sandbox).', $result->message);
        Http::assertSent(function (Request $request) {
            $data = $request->data();
            $signed = collect($data)->except('signature')->sortKeys()->map(fn ($value, $key) => "{$key}={$value}")->implode('');

            return $request->url() === 'https://sbcheckout.payfort.com/FortAPI/paymentApi'
                && $data['query_command'] === 'CHECK_STATUS'
                && $data['merchant_identifier'] === 'merchant123'
                && str_starts_with($data['merchant_reference'], 'yc_')
                && $data['signature'] === hash('sha256', 'aps-request-phrase-0001'.$signed.'aps-request-phrase-0001');
        });
    }

    public function test_aps_live_uses_the_live_host(): void
    {
        Http::fake(['checkout.payfort.com/*' => Http::response(['response_code' => '12036'])]);

        $this->assertTrue($this->test($this->gateway('amazon_payment_services', self::APS_CONFIG, testMode: false))->ok);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://checkout.payfort.com/FortAPI/paymentApi');
    }

    public static function apsFailures(): array
    {
        return [
            'signature mismatch' => ['12008', 'Amazon Payment Services says the signature does not match. Check the SHA Request Phrase and SHA Type (SHA-256 or SHA-512) against the sandbox account\'s settings.'],
            'invalid access code' => ['12010', 'Amazon Payment Services refused the merchant identifier or access code. Check it was copied in full and that it is for the sandbox account: Test Mode is on.'],
            'invalid merchant identifier' => ['12009', 'Amazon Payment Services refused the merchant identifier or access code. Check it was copied in full and that it is for the sandbox account: Test Mode is on.'],
            'inactive account' => ['12015', 'Amazon Payment Services says this merchant account is inactive in sandbox. Ask APS to activate it.'],
            'technical problem' => ['12006', 'Amazon Payment Services had a temporary problem. Try again in a minute.'],
            'other' => ['12002', 'Amazon Payment Services answered with an error: Invalid parameter format (code 12002).'],
        ];
    }

    #[DataProvider('apsFailures')]
    public function test_aps_failures_in_plain_words(string $code, string $message): void
    {
        Http::fake(['sbcheckout.payfort.com/*' => Http::response(['response_code' => $code, 'response_message' => 'Invalid parameter format'])]);

        $result = $this->test($this->gateway('amazon_payment_services', self::APS_CONFIG));

        $this->assertFalse($result->ok);
        $this->assertSame($message, $result->message);
    }

    public function test_aps_error_text_is_shown_without_the_secrets_it_echoes(): void
    {
        Http::fake(['sbcheckout.payfort.com/*' => Http::response(['response_code' => '12002', 'response_message' => 'access_code=aps-access-secret-0001 phrase=aps-request-phrase-0001'])]);

        $result = $this->test($this->gateway('amazon_payment_services', self::APS_CONFIG));

        $this->assertSame('Amazon Payment Services answered with an error: access_code=[hidden] phrase=[hidden] (code 12002).', $result->message);
    }

    public static function providers(): array
    {
        return [
            'tabby' => ['tabby', ['public_key' => 'pk_test_1', 'secret_key' => self::TABBY_TEST_KEY]],
            'tamara' => ['tamara', ['api_token' => self::TAMARA_TOKEN]],
            'tap' => ['tap', ['public_key' => 'pk_test_1', 'secret_key' => self::TAP_TEST_KEY]],
            'aps' => ['amazon_payment_services', self::APS_CONFIG],
            'stripe' => ['stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => self::STRIPE_TEST_KEY, 'webhook_secret' => 'whsec_stripe_secret_0001']],
        ];
    }

    #[DataProvider('providers')]
    public function test_an_unreachable_provider_says_try_again(string $type, array $config): void
    {
        Http::fake(fn () => Http::failedConnection());

        $result = $this->test($this->gateway($type, $config));

        $this->assertFalse($result->ok);
        $this->assertStringEndsWith('could not be reached (no answer in time or a network error). Try again in a minute.', $result->message);
    }

    #[DataProvider('providers')]
    public function test_one_read_only_call_and_no_payment(string $type, array $config): void
    {
        Http::fake(fn () => Http::response(['response_code' => '12036'], $type === 'tamara' ? 404 : 200));

        $this->test($this->gateway($type, $config));

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => preg_match('#/(api/v2/checkout|checkout|v2/charges|v2/tokens|v2/refunds)$#', $request->url())
            || in_array($request['command'] ?? null, ['PURCHASE', 'AUTHORIZATION'], true));
    }

    #[DataProvider('providers')]
    public function test_no_secret_shows_in_any_answer(string $type, array $config): void
    {
        $secrets = array_values(array_diff_key($config, array_flip(['public_key', 'publishable_key', 'merchant_identifier', 'sha_type'])));
        $echo = 'echo '.implode(' ', $secrets);

        $statuses = [200, 400, 401, 404, 500];
        $answers = $statuses;
        Http::fake(function () use (&$answers, $echo) {
            return Http::response(['error' => $echo, 'message' => $echo, 'errors' => [['description' => $echo]], 'response_code' => '12002', 'response_message' => $echo], array_shift($answers));
        });
        $gateway = $this->gateway($type, $config);

        foreach ($statuses as $status) {
            $message = $this->test($gateway)->message;

            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $message, "HTTP {$status}");
            }
        }
    }

    #[DataProvider('providers')]
    public function test_an_object_shaped_error_is_answered_without_its_text(string $type, array $config): void
    {
        $object = ['code' => 'bad_request', 'detail' => ['field' => 'limit']];
        Http::fake(fn () => Http::response(['error' => $object, 'message' => $object, 'errors' => [['description' => $object]], 'response_code' => '12002', 'response_message' => $object], $type === 'amazon_payment_services' ? 200 : 400));

        $result = $this->test($this->gateway($type, $config));

        $this->assertFalse($result->ok);
        $this->assertStringNotContainsString('bad_request', $result->message);
        $this->assertStringEndsWith($type === 'amazon_payment_services' ? 'answered with an error (code 12002).' : 'answered with an error (HTTP 400).', $result->message);
    }

    public function test_missing_keys_are_named_and_nothing_is_sent(): void
    {
        Http::fake();

        $result = $this->test($this->gateway('amazon_payment_services', ['merchant_identifier' => 'merchant123']));

        $this->assertFalse($result->ok);
        $this->assertSame('Fill in and save Access Code, SHA Request Phrase first.', $result->message);
        Http::assertNothingSent();
    }

    public function test_other_providers_are_not_supported(): void
    {
        Http::fake();
        $telr = $this->gateway('telr', ['store_id' => 'store-1', 'auth_key' => 'auth-1']);

        $this->assertFalse(PaymentConnectionTester::supports($telr));
        $this->assertSame('Test connection is not available for Telr yet.', $this->test($telr)->message);
        Http::assertNothingSent();
    }

    public function test_stripe_ok_lists_one_payment_intent_with_the_secret_key(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['object' => 'list', 'data' => [], 'has_more' => false])]);

        $gateway = $this->gateway('stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => self::STRIPE_TEST_KEY, 'webhook_secret' => 'whsec_1']);
        $result = $this->test($gateway);

        $this->assertTrue($result->ok);
        $this->assertSame('Stripe accepted the saved keys (sandbox).', $result->message);
        $this->assertNotNull($gateway->fresh()->connection_tested_at);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.stripe.com/v1/payment_intents?limit=1'
            && $request->hasHeader('Authorization', 'Bearer '.self::STRIPE_TEST_KEY));
    }

    public function test_stripe_live_keys_pass_with_test_mode_off_and_restricted_keys_are_taken(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['object' => 'list', 'data' => []])]);

        $gateway = $this->gateway('stripe', ['publishable_key' => 'pk_live_1', 'secret_key' => 'sk_live_stripe_1', 'webhook_secret' => 'whsec_1'], testMode: false);
        $this->assertTrue($this->test($gateway)->ok);

        $gateway->update(['is_test_mode' => true, 'config' => ['publishable_key' => 'pk_test_1', 'secret_key' => 'rk_test_stripe_1', 'webhook_secret' => 'whsec_1']]);
        $this->assertTrue($this->test($gateway->fresh())->ok);
    }

    public function test_stripe_refused_key_says_so(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: sk_test_****0001']], 401)]);

        $result = $this->test($this->gateway('stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => self::STRIPE_TEST_KEY, 'webhook_secret' => 'whsec_1']));

        $this->assertFalse($result->ok);
        $this->assertSame('Stripe refused the secret key. Check it was copied in full and that it is for the sandbox account: Test Mode is on.', $result->message);
    }

    public function test_stripe_restricted_key_without_payment_access_says_what_to_grant(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'secret_key_required']], 403)]);

        $result = $this->test($this->gateway('stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => 'rk_test_stripe_1', 'webhook_secret' => 'whsec_1']));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('write access to PaymentIntents', $result->message);
    }

    public function test_stripe_error_text_is_shown(): void
    {
        Http::fake(['api.stripe.com/*' => Http::response(['error' => ['message' => 'Your account cannot currently make live charges.']], 400)]);

        $result = $this->test($this->gateway('stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => self::STRIPE_TEST_KEY, 'webhook_secret' => 'whsec_1']));

        $this->assertSame('Stripe answered with an error (HTTP 400): Your account cannot currently make live charges.', $result->message);
    }

    private function payPal(bool $testMode = true, array $config = []): PaymentGateway
    {
        return $this->gateway('paypal', [...['client_id' => 'paypal-client-1', 'client_secret' => self::PAYPAL_SECRET, 'webhook_id' => 'WH-1'], ...$config], testMode: $testMode);
    }

    private function fakePayPal(string $host, array $webhook = [], int $tokenStatus = 200, int $webhookStatus = 200): void
    {
        config(['app.url' => 'https://portal.yottocode.com']);
        Http::fake([
            "{$host}/v1/oauth2/token" => Http::response($tokenStatus === 200 ? ['access_token' => 'A21-token', 'expires_in' => 32400] : ['error' => 'invalid_client', 'error_description' => 'Client Authentication failed'], $tokenStatus),
            "{$host}/v1/notifications/webhooks/*" => Http::response($webhookStatus === 200 ? [
                'id' => 'WH-1',
                'url' => 'https://portal.yottocode.com/api/webhooks/paypal',
                'event_types' => [['name' => 'CHECKOUT.ORDER.APPROVED'], ['name' => 'PAYMENT.CAPTURE.COMPLETED'], ['name' => 'PAYMENT.CAPTURE.DENIED']],
                ...$webhook,
            ] : ['name' => 'INVALID_RESOURCE_ID', 'message' => 'Specified resource ID does not exist.'], $webhookStatus),
        ]);
    }

    public function test_paypal_ok_gets_a_token_and_reads_the_saved_webhook(): void
    {
        $this->fakePayPal('api-m.sandbox.paypal.com');

        $gateway = $this->payPal();
        $result = $this->test($gateway);

        $this->assertTrue($result->ok, $result->message);
        $this->assertSame('PayPal accepted the saved keys (sandbox).', $result->message);
        $this->assertNotNull($gateway->fresh()->connection_tested_at);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api-m.sandbox.paypal.com/v1/oauth2/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('paypal-client-1:'.self::PAYPAL_SECRET))
            && $request['grant_type'] === 'client_credentials');
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api-m.sandbox.paypal.com/v1/notifications/webhooks/WH-1'
            && $request->hasHeader('Authorization', 'Bearer A21-token'));
    }

    public function test_paypal_live_uses_the_live_host_and_takes_all_events(): void
    {
        $this->fakePayPal('api-m.paypal.com', ['event_types' => [['name' => '*']]]);

        $this->assertTrue($this->test($this->payPal(testMode: false))->ok);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api-m.paypal.com/'));
    }

    public function test_paypal_refused_credentials_say_so_for_the_mode(): void
    {
        $this->fakePayPal('api-m.sandbox.paypal.com', tokenStatus: 401);

        $result = $this->test($this->payPal());

        $this->assertFalse($result->ok);
        $this->assertSame('PayPal refused the client ID and secret. Check it was copied in full and that it is for the sandbox account: Test Mode is on.', $result->message);
        $this->assertStringNotContainsString(self::PAYPAL_SECRET, $result->message);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{array<string, mixed>, int, string}> */
    public static function payPalWebhookProblems(): array
    {
        return [
            'unknown webhook id' => [[], 404, 'PayPal has no webhook with the saved Webhook ID in this sandbox app.'],
            'another url' => [['url' => 'https://old.example.com/hooks/paypal'], 200, 'The PayPal webhook sends to another address. Set its URL to https://portal.yottocode.com/api/webhooks/paypal.'],
            'missing events' => [['event_types' => [['name' => 'PAYMENT.CAPTURE.COMPLETED']]], 200, 'The PayPal webhook is missing the events CHECKOUT.ORDER.APPROVED, PAYMENT.CAPTURE.DENIED.'],
        ];
    }

    #[DataProvider('payPalWebhookProblems')]
    public function test_paypal_webhook_problems_are_named(array $webhook, int $status, string $message): void
    {
        $this->fakePayPal('api-m.sandbox.paypal.com', $webhook, webhookStatus: $status);

        $gateway = $this->payPal();
        $result = $this->test($gateway);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString($message, $result->message);
        $this->assertNull($gateway->fresh()->connection_tested_at);
    }

    public function test_paypal_without_a_webhook_id_is_not_tested(): void
    {
        Http::fake();

        $result = $this->test($this->gateway('paypal', ['client_id' => 'paypal-client-1', 'client_secret' => self::PAYPAL_SECRET]));

        $this->assertSame('Fill in and save Webhook ID first.', $result->message);
        Http::assertNothingSent();
    }

    public function test_paypal_unreachable_says_try_again(): void
    {
        Http::fake(fn () => Http::failedConnection());

        $this->assertStringEndsWith('could not be reached (no answer in time or a network error). Try again in a minute.', $this->test($this->payPal())->message);
    }

    /** @return array<string, array{bool, array<string, string>, string}> */
    public static function stripeKeysRefusedWithoutACall(): array
    {
        return [
            'live secret, test mode on' => [true, ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_live_stripe_1', 'webhook_secret' => 'whsec_1'], 'Test Mode is on, but the secret key is a live Stripe key'],
            'test secret, test mode off' => [false, ['publishable_key' => 'pk_live_1', 'secret_key' => 'sk_test_stripe_1', 'webhook_secret' => 'whsec_1'], 'Test Mode is off, but the secret key is a sandbox Stripe key (sk_test_)'],
            'test publishable, test mode off' => [false, ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_live_stripe_1', 'webhook_secret' => 'whsec_1'], 'Test Mode is off, but the publishable key is a sandbox Stripe key (pk_test_)'],
            'live publishable, test mode on' => [true, ['publishable_key' => 'pk_live_1', 'secret_key' => 'sk_test_stripe_1', 'webhook_secret' => 'whsec_1'], 'Test Mode is on, but the publishable key is a live Stripe key'],
            'publishable key as the secret' => [true, ['publishable_key' => 'pk_test_1', 'secret_key' => 'pk_test_2', 'webhook_secret' => 'whsec_1'], 'The secret key is not a Stripe secret key'],
            'webhook secret of another kind' => [true, ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_stripe_1', 'webhook_secret' => 'sk_test_stripe_1'], 'The webhook signing secret is not a Stripe one'],
            'no webhook secret' => [true, ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_stripe_1'], 'Fill in and save Webhook Signing Secret first.'],
        ];
    }

    #[DataProvider('stripeKeysRefusedWithoutACall')]
    public function test_stripe_keys_for_the_wrong_mode_or_field_are_refused_without_a_call(bool $testMode, array $config, string $message): void
    {
        Http::fake();

        $gateway = $this->gateway('stripe', $config, testMode: $testMode);
        $result = $this->test($gateway);

        $this->assertFalse($result->ok);
        $this->assertStringContainsString($message, $result->message);
        $this->assertNull($gateway->fresh()->connection_tested_at);
        Http::assertNothingSent();
    }
}
