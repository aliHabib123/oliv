<?php

namespace Tests\Feature;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Payment\AmazonPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.5 follow-up: PSP webhooks and callbacks fail closed. An unsigned or badly signed
 * notification, or one for a client with no secret to verify it, is rejected (401, logged)
 * and changes nothing.
 */
class PspWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'tabby' => ['secret_key' => 'sk_test_tabby', 'public_key' => 'pk_test_tabby'],
        'tamara' => ['api_token' => 'tk_test', 'notification_webhook_id' => 'tamara-notify-secret'],
        'tap' => ['secret_key' => 'sk_test_tap', 'public_key' => 'pk_test_tap'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function transaction(string $psp, ?array $gatewayConfig, string $pspId = 'psp-123', string $amount = '100.00', string $currency = 'AED'): PaymentTransaction
    {
        $tenant = Tenant::create(['name' => 'Shop', 'status' => 'active']);

        if ($gatewayConfig !== null) {
            PaymentGateway::create(['tenant_id' => $tenant->id, 'gateway_type' => $psp, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $gatewayConfig]);
        }

        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Market St', 'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000'],
            'line_items' => [['variant_id' => '1', 'quantity' => 1, 'price' => 100]],
            'expires_at' => now()->addMinutes(30),
        ]);

        return PaymentTransaction::create([
            'tenant_id' => $tenant->id,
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
    }

    private function assertUnchanged(PaymentTransaction $transaction): void
    {
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $transaction->fresh()->status);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $transaction->checkoutSession->fresh()->status);
    }

    private function assertAuthorized(PaymentTransaction $transaction): void
    {
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $transaction->fresh()->status);
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $transaction->checkoutSession->fresh()->status);
    }

    private static function hmac(array $payload, string $secret): string
    {
        return hash_hmac('sha256', json_encode($payload), $secret);
    }

    /* ---- Tabby and Tamara: HMAC of the raw body ---- */

    public static function hmacPsps(): array
    {
        return [
            'tabby' => ['tabby', '/api/webhooks/tabby', 'X-Tabby-Signature', ['id' => 'psp-123', 'status' => 'authorized'], 'secret_key'],
            'tamara' => ['tamara', '/api/webhooks/tamara', 'X-Tamara-Signature', ['order_id' => 'psp-123', 'event_type' => 'order_approved'], 'notification_webhook_id'],
        ];
    }

    #[DataProvider('hmacPsps')]
    public function test_unsigned_notification_is_rejected(string $psp, string $uri, string $header, array $payload, string $secretField): void
    {
        $transaction = $this->transaction($psp, self::SECRETS[$psp]);

        $this->postJson($uri, $payload)->assertUnauthorized()->assertJson(['ok' => false, 'error' => 'Invalid signature']);
        $this->assertUnchanged($transaction);
    }

    #[DataProvider('hmacPsps')]
    public function test_bad_signature_is_rejected(string $psp, string $uri, string $header, array $payload, string $secretField): void
    {
        $transaction = $this->transaction($psp, self::SECRETS[$psp]);
        Log::spy();

        $this->postJson($uri, $payload, [$header => self::hmac($payload, 'not-the-secret')])->assertUnauthorized();
        $this->postJson($uri, [...$payload, 'tampered' => true], [$header => self::hmac($payload, self::SECRETS[$psp][$secretField])])->assertUnauthorized();

        $this->assertUnchanged($transaction);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'invalid signature'))->twice();
    }

    #[DataProvider('hmacPsps')]
    public function test_valid_signature_is_accepted(string $psp, string $uri, string $header, array $payload, string $secretField): void
    {
        $transaction = $this->transaction($psp, self::SECRETS[$psp]);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(['status' => 'approved', 'total_amount' => ['amount' => 100, 'currency' => 'AED']])));

        $this->postJson($uri, $payload, [$header => self::hmac($payload, self::SECRETS[$psp][$secretField])])->assertOk()->assertJson(['ok' => true]);
        $this->assertAuthorized($transaction);
    }

    #[DataProvider('hmacPsps')]
    public function test_missing_secret_is_rejected_even_when_signed_with_an_empty_key(string $psp, string $uri, string $header, array $payload, string $secretField): void
    {
        $config = self::SECRETS[$psp];
        unset($config[$secretField]);
        $transaction = $this->transaction($psp, $config);
        Log::spy();

        $this->postJson($uri, $payload, [$header => self::hmac($payload, '')])->assertUnauthorized()->assertJson(['ok' => false, 'error' => 'Webhook not configured']);
        $this->postJson($uri, $payload)->assertUnauthorized();

        $this->assertUnchanged($transaction);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => str_contains($message, 'rejected') && $context['tenant_id'] === $transaction->tenant_id)->twice();
    }

    #[DataProvider('hmacPsps')]
    public function test_missing_or_disabled_gateway_is_rejected(string $psp, string $uri, string $header, array $payload, string $secretField): void
    {
        $transaction = $this->transaction($psp, null);
        $this->postJson($uri, $payload, [$header => self::hmac($payload, self::SECRETS[$psp][$secretField])])->assertUnauthorized();
        $this->assertUnchanged($transaction);

        $disabled = $this->transaction($psp, self::SECRETS[$psp], 'psp-456');
        PaymentGateway::where('tenant_id', $disabled->tenant_id)->update(['is_enabled' => false]);
        $payload = str_replace('psp-123', 'psp-456', json_encode($payload));
        $payload = json_decode($payload, true);
        $this->postJson($uri, $payload, [$header => self::hmac($payload, self::SECRETS[$psp][$secretField])])->assertUnauthorized();
        $this->assertUnchanged($disabled);
    }

    /* ---- Tap: "hashstring" header over the charge fields ---- */

    private const TAP_CHARGE = [
        'id' => 'chg_TS01A1234567890',
        'status' => 'AUTHORIZED',
        'amount' => 100,
        'currency' => 'AED',
        'reference' => ['gateway' => 'gw-ref-1', 'payment' => 'pay-ref-1'],
        'transaction' => ['created' => '1764000000000'],
    ];

    private static function tapHash(array $charge, string $secret): string
    {
        return hash_hmac('sha256', 'x_id'.$charge['id'].'x_amount100.00x_currencyAEDx_gateway_referencegw-ref-1x_payment_referencepay-ref-1x_status'.$charge['status'].'x_created1764000000000', $secret);
    }

    private function tapCallback(PaymentTransaction $transaction, array $charge, array $headers = []): TestResponse
    {
        return $this->postJson('/api/v1/payments/tap/callback?session='.$transaction->checkoutSession->session_uuid, $charge, $headers);
    }

    public function test_tap_unsigned_callback_is_rejected(): void
    {
        $transaction = $this->transaction('tap', self::SECRETS['tap'], self::TAP_CHARGE['id']);

        $this->tapCallback($transaction, self::TAP_CHARGE)->assertUnauthorized()->assertJson(['ok' => false, 'error' => 'Invalid signature']);
        $this->assertUnchanged($transaction);
    }

    public function test_tap_bad_signature_is_rejected(): void
    {
        $transaction = $this->transaction('tap', self::SECRETS['tap'], self::TAP_CHARGE['id']);

        $this->tapCallback($transaction, self::TAP_CHARGE, ['hashstring' => self::tapHash(self::TAP_CHARGE, 'sk_wrong')])->assertUnauthorized();
        $this->tapCallback($transaction, [...self::TAP_CHARGE, 'status' => 'CAPTURED'], ['hashstring' => self::tapHash(self::TAP_CHARGE, 'sk_test_tap')])->assertUnauthorized();
        $this->assertUnchanged($transaction);
    }

    public function test_tap_valid_signature_is_accepted(): void
    {
        $transaction = $this->transaction('tap', self::SECRETS['tap'], self::TAP_CHARGE['id']);

        $this->tapCallback($transaction, self::TAP_CHARGE, ['hashstring' => self::tapHash(self::TAP_CHARGE, 'sk_test_tap')])->assertOk()->assertJson(['ok' => true]);
        $this->assertAuthorized($transaction);
    }

    public function test_tap_amount_uses_the_currency_decimals(): void
    {
        $transaction = $this->transaction('tap', self::SECRETS['tap'], self::TAP_CHARGE['id'], '10.500', 'KWD');
        $charge = [...self::TAP_CHARGE, 'amount' => 10.5, 'currency' => 'KWD'];
        $hash = hash_hmac('sha256', 'x_idchg_TS01A1234567890x_amount10.500x_currencyKWDx_gateway_referencegw-ref-1x_payment_referencepay-ref-1x_statusAUTHORIZEDx_created1764000000000', 'sk_test_tap');

        $this->tapCallback($transaction, $charge, ['hashstring' => $hash])->assertOk();
        $this->assertAuthorized($transaction);
    }

    private static function tapHashFor(array $charge, string $secret): string
    {
        return hash_hmac('sha256', 'x_id'.$charge['id'].'x_amount'.number_format($charge['amount'], $charge['currency'] === 'KWD' ? 3 : 2, '.', '').'x_currency'.$charge['currency']
            .'x_gateway_reference'.$charge['reference']['gateway'].'x_payment_reference'.$charge['reference']['payment'].'x_status'.$charge['status'].'x_created'.$charge['transaction']['created'], $secret);
    }

    public static function mismatchedCharges(): array
    {
        return [
            // A charge id the session doesn't hold has no transaction to update (card 3.9).
            'another charge' => [['id' => 'chg_TS01OTHER'], 404, 'Transaction not found'],
            // The session's own charge with another amount or currency is flagged instead (card 3.12, PaidAmountCheckTest).
        ];
    }

    #[DataProvider('mismatchedCharges')]
    public function test_tap_signed_charge_for_another_session_is_rejected(array $change, int $status, string $error): void
    {
        $transaction = $this->transaction('tap', self::SECRETS['tap'], self::TAP_CHARGE['id']);
        $charge = [...self::TAP_CHARGE, ...$change];

        $this->tapCallback($transaction, $charge, ['hashstring' => self::tapHashFor($charge, 'sk_test_tap')])
            ->assertStatus($status)
            ->assertJson(['ok' => false, 'error' => $error]);
        $this->assertUnchanged($transaction);
        $this->assertNull($transaction->fresh()->psp_session_data);
    }

    public function test_tap_nested_fields_are_rejected_without_an_error(): void
    {
        $transaction = $this->transaction('tap', self::SECRETS['tap'], self::TAP_CHARGE['id']);

        foreach ([['id' => ['x']], ['status' => ['AUTHORIZED']], ['reference' => ['gateway' => ['a'], 'payment' => 'pay-ref-1']], ['transaction' => ['created' => ['1']]], ['amount' => [100]]] as $change) {
            $this->tapCallback($transaction, [...self::TAP_CHARGE, ...$change], ['hashstring' => self::tapHash(self::TAP_CHARGE, 'sk_test_tap')])
                ->assertUnauthorized();
        }

        $this->postJson('/api/v1/payments/tap/callback?session[]=x', self::TAP_CHARGE)->assertStatus(400);
        $this->assertUnchanged($transaction);
    }

    public function test_tap_missing_secret_is_rejected(): void
    {
        $transaction = $this->transaction('tap', ['public_key' => 'pk_test_tap'], self::TAP_CHARGE['id']);

        $this->tapCallback($transaction, self::TAP_CHARGE, ['hashstring' => self::tapHash(self::TAP_CHARGE, '')])->assertUnauthorized()->assertJson(['error' => 'Webhook not configured']);
        $this->assertUnchanged($transaction);

        $noGateway = $this->transaction('tap', null, self::TAP_CHARGE['id']);
        $this->tapCallback($noGateway, self::TAP_CHARGE, ['hashstring' => self::tapHash(self::TAP_CHARGE, '')])->assertUnauthorized();
        $this->assertUnchanged($noGateway);
    }

    /* ---- Amazon Payment Services: signature needs the SHA response phrase ---- */

    private static function apsSignature(array $params, string $phrase): string
    {
        ksort($params);
        $string = $phrase;
        foreach ($params as $key => $value) {
            $string .= "{$key}={$value}";
        }

        return hash('sha256', $string.$phrase);
    }

    public function test_aps_callback_without_a_response_phrase_is_rejected(): void
    {
        $transaction = $this->transaction('amazon_payment_services', ['merchant_identifier' => 'm', 'access_code' => 'a', 'sha_request_phrase' => 'req']);
        $uuid = $transaction->checkoutSession->session_uuid;
        $payload = ['merchant_reference' => 'psp-tx-1', 'response_code' => '14000', 'status' => '02', 'fort_id' => 'fort-1'];

        $this->postJson("/api/v1/payments/aps/callback?session={$uuid}", [...$payload, 'signature' => self::apsSignature($payload, '')])
            ->assertUnauthorized()
            ->assertJson(['ok' => false, 'error' => 'Webhook not configured']);
        $this->assertUnchanged($transaction);
    }

    public function test_aps_callback_with_a_valid_signature_is_accepted(): void
    {
        $transaction = $this->transaction('amazon_payment_services', ['merchant_identifier' => 'm', 'access_code' => 'a', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'resp']);
        $uuid = $transaction->checkoutSession->session_uuid;
        $payload = ['merchant_reference' => 'psp-tx-1', 'response_code' => '14000', 'status' => '02', 'fort_id' => 'fort-1'];

        $this->postJson("/api/v1/payments/aps/callback?session={$uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'wrong')])->assertUnauthorized();
        $this->assertUnchanged($transaction);

        // APS signs its own fields only, not the session we put on the return URL.
        $this->postJson("/api/v1/payments/aps/callback?session={$uuid}", [...$payload, 'signature' => self::apsSignature([...$payload, 'session' => $uuid], 'resp')])->assertUnauthorized();
        $this->assertUnchanged($transaction);

        $this->postJson("/api/v1/payments/aps/callback?session={$uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')])->assertOk();
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $transaction->fresh()->status);
    }

    public function test_aps_nested_fields_are_rejected_without_an_error(): void
    {
        $transaction = $this->transaction('amazon_payment_services', ['merchant_identifier' => 'm', 'access_code' => 'a', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'resp']);
        $uuid = $transaction->checkoutSession->session_uuid;
        $payload = ['merchant_reference' => 'psp-tx-1', 'response_code' => '14000', 'status' => '02', 'fort_id' => 'fort-1'];

        $this->postJson("/api/v1/payments/aps/callback?session={$uuid}", [...$payload, 'fort_id' => ['fort-1'], 'signature' => self::apsSignature($payload, 'resp')])->assertUnauthorized();
        $this->postJson("/api/v1/payments/aps/callback?session={$uuid}", [...$payload, 'signature' => [self::apsSignature($payload, 'resp')]])->assertUnauthorized();
        $this->postJson('/api/v1/payments/aps/callback?session[]=x', [...$payload, 'signature' => self::apsSignature($payload, 'resp')])->assertStatus(400);
        $this->assertUnchanged($transaction);
    }

    /* ---- Stripe (platform subscription billing) ---- */

    public function test_stripe_webhook_without_a_signing_secret_is_rejected(): void
    {
        config(['services.stripe.webhook_secret' => null]);
        $payload = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'customer.subscription.deleted', 'data' => ['object' => ['id' => 'sub_1']]]);
        $time = time();
        $signature = "t={$time},v1=".hash_hmac('sha256', "{$time}.{$payload}", '');

        $this->call('POST', '/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $signature], $payload)
            ->assertStatus(400);
    }
}
