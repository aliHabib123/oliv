<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use App\Services\StaffAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.6: APS system errors are retryable, never a decline; a PSP refusing our credentials
 * alerts staff once per gateway per window.
 */
class PspErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    private const APS_CONFIG = ['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'resp'];

    private Tenant $tenant;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        Role::create(['name' => 'super_admin']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $this->staff->assignRole('super_admin');
    }

    private function checkoutSession(string $psp, array $config, ?Tenant $tenant = null, string $pspId = 'fort-1'): CheckoutSession
    {
        $tenant ??= $this->tenant;
        PaymentGateway::firstOrCreate(
            ['tenant_id' => $tenant->id, 'gateway_type' => $psp === 'aps' ? 'amazon_payment_services' : $psp],
            ['is_enabled' => true, 'is_test_mode' => true, 'config' => $config],
        );

        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'psp_type' => $psp,
            'amount' => '100.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);

        PaymentTransaction::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => $psp === 'aps' ? 'amazon_payment_services' : $psp,
            'psp_transaction_id' => $pspId,
            'status' => PaymentTransaction::STATUS_PENDING,
            'amount' => '100.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        return $session;
    }

    private function confirm(CheckoutSession $session, ?Tenant $tenant = null)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => ($tenant ?? $this->tenant)->app_key]);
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

    private function apsCallback(CheckoutSession $session, array $payload)
    {
        return $this->postJson("/api/v1/payments/aps/callback?session={$session->session_uuid}", [...$payload, 'signature' => self::apsSignature($payload, 'resp')]);
    }

    /* ---- APS system errors ---- */

    public function test_aps_response_code_classification(): void
    {
        $this->assertTrue(AmazonPaymentService::isSystemError('12006'));
        $this->assertTrue(AmazonPaymentService::isSystemError('14777'));
        $this->assertTrue(AmazonPaymentService::isSystemError('00778'));
        $this->assertFalse(AmazonPaymentService::isSystemError('14000'));
        $this->assertFalse(AmazonPaymentService::isSystemError('14016'));
        $this->assertFalse(AmazonPaymentService::isSystemError('006'));
        $this->assertTrue(AmazonPaymentService::isCredentialError('12008'));
        $this->assertFalse(AmazonPaymentService::isCredentialError('12006'));
    }

    public static function apsSystemErrors(): array
    {
        return [
            'technical problem' => ['12006'],
            'processed but no confirmation' => ['12777'],
            'session timed out' => ['12778'],
        ];
    }

    #[DataProvider('apsSystemErrors')]
    public function test_aps_check_status_system_error_is_retryable_on_confirm(string $code): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG);
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => $code, 'response_message' => 'Technical problem']))]);

        $this->confirm($session)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertJson(['ok' => false, 'error' => 'psp_unavailable']);

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    public static function apsCallbackSystemErrors(): array
    {
        return [
            'technical problem' => ['14006'],
            'processed but no confirmation' => ['14777'],
        ];
    }

    #[DataProvider('apsCallbackSystemErrors')]
    public function test_aps_callback_system_error_leaves_the_payment_open(string $code): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG, pspId: 'fort-1');

        $this->apsCallback($session, ['response_code' => $code, 'status' => '00', 'response_message' => 'Technical problem'])->assertOk();

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $transaction = $session->paymentTransactions()->sole();
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $transaction->status);
        $this->assertSame('fort-1', $transaction->psp_transaction_id, 'No fort_id in the callback keeps the one we have.');

        // A later CHECK_STATUS settles it.
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14'], amount: '100.00', apsReference: 'fort-1'))]);
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_aps_callback_decline_still_fails_the_payment(): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG);

        $this->apsCallback($session, ['response_code' => '14016', 'status' => '13', 'fort_id' => 'fort-1', 'response_message' => 'Invalid card number'])->assertOk();

        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->fresh()->status);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $session->paymentTransactions()->sole()->status);
    }

    public function test_aps_charge_system_error_returns_503_and_keeps_the_fort_id(): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG);
        $session->paymentTransactions()->update(['psp_transaction_id' => 'ORD-'.$session->session_uuid]);
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '14777', 'fort_id' => 'fort-777', 'response_message' => 'No confirmation']))]);

        $this->postJson('/api/v1/payments/aps/charge', ['session_id' => $session->session_uuid, 'token_name' => 'tok'], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(503)
            ->assertJson(['ok' => false, 'error' => 'psp_unavailable']);

        $transaction = $session->paymentTransactions()->sole();
        $this->assertSame('fort-777', $transaction->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $transaction->status);
    }

    public function test_aps_charge_decline_is_still_502(): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG);
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '14016', 'response_message' => 'Invalid card number']))]);

        $this->postJson('/api/v1/payments/aps/charge', ['session_id' => $session->session_uuid, 'token_name' => 'tok'], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(502);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    /* ---- Credentials rejected: staff alert ---- */

    public static function credentialRejections(): array
    {
        return [
            'tabby 401' => ['tabby', ['secret_key' => 'sk_wrong'], fn () => Http::response(['error' => 'unauthorized'], 401)],
            'tamara 401' => ['tamara', ['api_token' => 'wrong'], fn () => Http::response(['message' => 'Unauthorized'], 401)],
            'tap 403' => ['tap', ['secret_key' => 'sk_wrong'], fn () => Http::response(['errors' => []], 403)],
            'aps signature mismatch' => ['aps', self::APS_CONFIG, fn () => Http::response(PspAnswer::with(['response_code' => '12008', 'response_message' => 'Signature mismatch']))],
            'aps invalid access code' => ['aps', self::APS_CONFIG, fn () => Http::response(PspAnswer::with(['response_code' => '12010', 'response_message' => 'Invalid access code']))],
        ];
    }

    #[DataProvider('credentialRejections')]
    public function test_rejected_credentials_alert_staff_once_per_gateway(string $psp, array $config, \Closure $answer): void
    {
        $first = $this->checkoutSession($psp, $config);
        $second = $this->checkoutSession($psp, $config);
        Http::fake(fn () => $answer());
        Log::spy();

        $this->confirm($first)->assertStatus(502)->assertJson(['error' => 'psp_error']);
        $this->confirm($first)->assertStatus(502);
        $this->confirm($second)->assertStatus(502);

        $this->assertSame(1, $this->staff->notifications()->count());
        $alert = $this->staff->notifications()->first()->data;
        $this->assertSame('Payment provider rejected our credentials', $alert['title']);
        $this->assertStringContainsString('Acme', $alert['body']);
        $this->assertStringNotContainsString($config['secret_key'] ?? $config['api_token'] ?? $config['access_code'], $alert['body']);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'rejected our credentials'))->once();

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $first->fresh()->status);
    }

    public function test_credential_alert_is_per_client_gateway_and_repeats_after_the_window(): void
    {
        $other = Tenant::create(['name' => 'Bazaar', 'status' => 'active', 'commerce_platform' => 'fake']);
        $acme = $this->checkoutSession('tabby', ['secret_key' => 'sk_wrong']);
        $bazaar = $this->checkoutSession('tabby', ['secret_key' => 'sk_wrong_too'], $other);
        Http::fake(fn () => Http::response([], 401));

        $this->confirm($acme)->assertStatus(502);
        $this->confirm($bazaar, $other)->assertStatus(502);
        $this->assertSame(2, $this->staff->notifications()->count());

        $this->travel(StaffAlerts::CREDENTIALS_WINDOW_SECONDS - 60)->seconds();
        $this->confirm($acme)->assertStatus(502);
        $this->assertSame(2, $this->staff->notifications()->count());

        $this->travel(120)->seconds();
        $this->confirm($acme)->assertStatus(502);
        $this->assertSame(3, $this->staff->notifications()->count());
    }

    public function test_reconciler_keeps_a_session_open_when_credentials_are_rejected(): void
    {
        $session = $this->checkoutSession('tabby', ['secret_key' => 'sk_wrong']);
        $session->update(['expires_at' => now()->subMinute()]);
        Http::fake(fn () => Http::response([], 401));

        Artisan::call('checkout:expire-sessions');
        Artisan::call('checkout:expire-sessions');

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(2, $session->reconcile_attempts);
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_psp_outage_does_not_alert_about_credentials(): void
    {
        $session = $this->checkoutSession('tabby', ['secret_key' => 'sk_test']);
        Http::fake(fn () => Http::response([], 500));

        $this->confirm($session)->assertStatus(503);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    /* ---- APS: server-chosen merchant reference, CHECK_STATUS by reference (QA 3.6) ---- */

    private function apsPendingSession(): CheckoutSession
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG);
        $session->paymentTransactions()->delete();
        $session->update(['status' => CheckoutSession::STATUS_PENDING, 'psp_type' => null]);

        return $session;
    }

    private function sdkToken(CheckoutSession $session, array $extra = [])
    {
        return $this->postJson('/api/v1/payments/aps/sdk-token', ['session_id' => $session->session_uuid, 'device_id' => 'device-1', ...$extra], ['X-App-Key' => $this->tenant->app_key]);
    }

    public function test_sdk_token_records_a_server_merchant_reference(): void
    {
        $session = $this->apsPendingSession();
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '22000', 'sdk_token' => 'tok']))]);

        $first = $this->sdkToken($session)->assertOk()->json('merchant_reference');
        $second = $this->sdkToken($session)->assertOk()->json('merchant_reference');

        $this->assertMatchesRegularExpression('/^yc_[0-9a-f]{32}$/', $first);
        $this->assertNotSame($first, $second, 'APS refuses a reused reference, so every attempt gets its own.');
        $this->assertSame([$first, $second], $session->paymentTransactions()->orderBy('id')->pluck('psp_transaction_id')->all());
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
    }

    public function test_sdk_token_still_accepts_the_apps_own_reference(): void
    {
        $session = $this->apsPendingSession();
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '22000', 'sdk_token' => 'tok']))]);

        $this->sdkToken($session, ['merchant_reference' => 'app_1764000000_42'])->assertOk()->assertJson(['merchant_reference' => 'app_1764000000_42']);
        $this->sdkToken($session, ['merchant_reference' => 'bad reference!'])->assertStatus(422);

        $this->assertSame('app_1764000000_42', $session->paymentTransactions()->sole()->psp_transaction_id);
    }

    public function test_reconciler_asks_aps_by_merchant_reference_when_the_app_never_confirmed(): void
    {
        $session = $this->apsPendingSession();
        Http::fake(function ($request) {
            return str_contains($request->body(), 'SDK_TOKEN')
                ? Http::response(PspAnswer::with(['response_code' => '22000', 'sdk_token' => 'tok']))
                : Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14'], amount: '100.00', apsReference: $request['merchant_reference']));
        });
        $reference = $this->sdkToken($session)->json('merchant_reference');
        $session->update(['expires_at' => now()->subMinute()]);

        Artisan::call('checkout:expire-sessions');

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        Http::assertSent(fn ($request) => ($request['query_command'] ?? null) === 'CHECK_STATUS'
            && $request['merchant_reference'] === $reference
            && ! isset($request['fort_id']));
    }

    public function test_abandoned_aps_payment_unknown_to_aps_expires(): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG, pspId: 'ORD-abandoned');
        $session->update(['expires_at' => now()->subMinute()]);
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '12036', 'response_message' => 'Order not found']))]);

        Artisan::call('checkout:expire-sessions');

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertNull($session->fresh()->needs_review_at);
        Http::assertSent(fn ($request) => $request['merchant_reference'] === 'ORD-abandoned' && ! isset($request['fort_id']));
    }

    public function test_numeric_fort_id_is_queried_by_fort_id(): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG, pspId: '169996200000158270');
        $session->paymentTransactions()->sole()->update(['psp_session_data' => ['merchant_reference' => 'yc_sdk_ref']]);
        Http::fake(['*payfort.com/*' => Http::response(PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14', 'fort_id' => '169996200000158270'], amount: '100.00', apsReference: 'yc_sdk_ref'))]);

        $this->confirm($session)->assertOk();

        Http::assertSent(fn ($request) => $request['fort_id'] === '169996200000158270' && ! isset($request['merchant_reference']));
    }

    public function test_aps_callback_updates_the_attempt_it_reports_on(): void
    {
        $session = $this->checkoutSession('aps', self::APS_CONFIG, pspId: 'yc_first');
        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'amazon_payment_services',
            'psp_transaction_id' => 'yc_second', 'status' => PaymentTransaction::STATUS_PENDING, 'amount' => '100.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $payload = ['response_code' => '14000', 'status' => '02', 'fort_id' => '1700000000001', 'merchant_reference' => 'yc_first'];

        $this->apsCallback($session, $payload)->assertOk();

        $first = PaymentTransaction::where('checkout_session_id', $session->id)->orderBy('id')->first();
        $this->assertSame('1700000000001', $first->psp_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $first->status);
    }
}
