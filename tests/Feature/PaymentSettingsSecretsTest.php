<?php

namespace Tests\Feature;

use App\Enums\PaymentGatewayType;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.11: /v1/payment-settings and the APS SDK token answer go to every phone, so they carry no PSP secret. Every gateway
 * is configured with every field; the answer is pinned in tests/Fixtures/payment-settings.
 *
 * Re-record only on purpose: UPDATE_SNAPSHOTS=1 php artisan test --filter PaymentSettingsSecretsTest
 */
class PaymentSettingsSecretsTest extends TestCase
{
    use RefreshDatabase;

    /** The audited public fields (card 3.11). Adding one needs a reason it is safe on a phone. */
    private const PUBLIC_FIELDS = [
        'tabby' => ['public_key', 'merchant_code'],
        'tamara' => ['merchant_url'],
        'stripe' => ['publishable_key'],
        'paypal' => ['client_id'],
        'telr' => ['store_id'],
        'amazon_payment_services' => ['merchant_identifier'],
        'tap' => ['public_key', 'merchant_id'],
    ];

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        foreach (PaymentGatewayType::cases() as $i => $type) {
            PaymentGateway::create([
                'tenant_id' => $this->tenant->id,
                'gateway_type' => $type->value,
                'is_enabled' => true,
                'sort_order' => $i,
                'config' => collect($type->getFieldDefinitions())->mapWithKeys(fn ($def, $field) => [$field => "{$type->value}.{$field}"])->all(),
                'apple_pay_enabled' => $type->supportsApplePay(),
                'google_pay_enabled' => $type->supportsGooglePay(),
                'wallet_config' => collect([...$type->getApplePayFields(), ...$type->getGooglePayFields()])
                    ->mapWithKeys(fn ($def, $field) => [$field => "{$type->value}.{$field}"])->all() ?: null,
            ]);
        }
    }

    private function paymentSettings(): string
    {
        return $this->getJson('/api/v1/payment-settings', ['X-App-Key' => $this->tenant->app_key])->assertOk()->getContent();
    }

    public function test_only_the_audited_fields_are_public(): void
    {
        $public = collect(PaymentGatewayType::cases())->mapWithKeys(fn ($type) => [$type->value => $type->getPublicFields()])->all();

        $this->assertSame(self::PUBLIC_FIELDS, $public);
    }

    public function test_no_server_side_credential_reaches_the_app(): void
    {
        // Card 9.1: providers follow the currency, so a dirham store and a dollar store between them serve every one.
        $body = $this->paymentSettings();
        $this->store->settings = new StoreSettings('USD', 'US');
        Cache::forget("payment_settings:{$this->tenant->id}");
        CachingCommerceProvider::forget($this->tenant);
        $body .= $this->paymentSettings();

        foreach (PaymentGatewayType::cases() as $type) {
            $this->assertStringContainsString("\"type\":\"{$type->value}\"", $body);
        }

        foreach (PaymentGatewayType::cases() as $type) {
            foreach ($type->getPrivateFields() as $field) {
                $this->assertStringNotContainsString("{$type->value}.{$field}", $body, "{$type->value} {$field} is server-side only");
            }
            foreach (['apple_pay_certificate', 'apple_pay_key', 'apple_pay_domain'] as $field) {
                $this->assertStringNotContainsString("{$type->value}.{$field}", $body);
            }
        }

        foreach (['tamara.api_token', 'amazon_payment_services.access_code', 'amazon_payment_services.sha_request_phrase', 'tabby.secret_key', 'tap.secret_key', 'stripe.secret_key'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertStringNotContainsString('api_token', $body);
        $this->assertStringNotContainsString('merchant_token', $body);
        $this->assertStringNotContainsString('access_code', $body);
    }

    public function test_aps_sdk_token_answer_carries_no_access_code(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = [$e->message, $e->context];
        });
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '149.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000001',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);
        $echo = ['access_code' => 'amazon_payment_services.access_code', 'signature' => 'signed', 'merchant_identifier' => 'amazon_payment_services.merchant_identifier'];
        Http::fakeSequence('sbcheckout.payfort.com/*')
            ->push(['response_code' => '22000', 'sdk_token' => 'sdk-token-1', ...$echo])
            ->push(['response_code' => '00016', 'response_message' => 'Signature mismatch', ...$echo]);
        $request = fn () => $this->postJson('/api/v1/payments/aps/sdk-token', ['session_id' => $session->session_uuid, 'device_id' => 'device-1'], ['X-App-Key' => $this->tenant->app_key]);

        $answer = $request()->assertOk()->json();
        // Card 3.6 adds the server-chosen merchant reference; nothing else, and never the access code.
        $this->assertMatchesRegularExpression('/^yc_[0-9a-f]{32}$/', $answer['merchant_reference'] ?? '');
        unset($answer['merchant_reference']);
        $this->assertSame(['merchant_identifier' => 'amazon_payment_services.merchant_identifier', 'ok' => true, 'sdk_token' => 'sdk-token-1'], collect($answer)->sortKeys()->all());

        $failed = $request()->assertStatus(502)->getContent();
        $this->assertStringNotContainsString('amazon_payment_services.access_code', $failed);
        $this->assertStringContainsString('APS SDK token error response', json_encode($logged));
        $this->assertStringNotContainsString('amazon_payment_services.access_code', json_encode($logged));
        $this->assertStringNotContainsString('signed', json_encode($logged));
    }

    public function test_answer_snapshot(): void
    {
        $actual = json_decode($this->paymentSettings(), true);
        $path = base_path('tests/Fixtures/payment-settings/all-gateways.json');

        if (env('UPDATE_SNAPSHOTS')) {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        }

        $this->assertSame(json_decode(file_get_contents($path), true), $actual);
    }
}
