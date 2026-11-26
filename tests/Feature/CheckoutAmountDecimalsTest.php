<?php

namespace Tests\Feature;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\TabbyService;
use App\Services\Payment\TamaraService;
use App\Services\Payment\TapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.8: KWD, BHD and OMR amounts keep their 3 ISO 4217 decimals end to end (session,
 * payment record, PSP calls); 2-decimal currencies are unchanged.
 */
class CheckoutAmountDecimalsTest extends TestCase
{
    use RefreshDatabase;

    private const PSP_RESPONSE = [
        'id' => 'chg_1', 'transaction' => ['url' => 'https://psp.test/pay'], 'payment' => ['id' => 'pay_1'],
        'checkout_url' => 'https://psp.test/pay', 'order_id' => 'ord_1',
        'response_code' => '14000', 'status' => '14', 'fort_id' => 'fort_1',
    ];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());
    }

    private function createSession(string|float $amount, string $currency)
    {
        return $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 1]],
            'customer' => ['email' => 'sara@example.com', 'phone' => '+96550000000'],
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Gulf Rd', 'city' => 'Kuwait City', 'country_code' => 'KW'],
            'amount' => $amount,
            'currency' => $currency,
        ], ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1', 'Idempotency-Key' => (string) Str::uuid()]);
    }

    private function checkoutSession(string $amount, string $currency, array $lineItems = []): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+96550000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Gulf Rd', 'city' => 'Kuwait City', 'country_code' => 'KW'],
            'line_items' => $lineItems ?: [['variant_id' => '1', 'quantity' => 1]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    private function gateway(string $type, array $config): PaymentGateway
    {
        return PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => $type, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $config]);
    }

    /** @return array<string, mixed> The JSON body of the one request sent to the PSP. */
    private function sentPayload(): array
    {
        $sent = Http::recorded()->map(fn (array $pair) => $pair[0])->all();
        $this->assertCount(1, $sent);

        return $sent[0] instanceof Request ? $sent[0]->data() : [];
    }

    public static function sessionAmounts(): array
    {
        return [
            'KWD 3 decimals' => ['10.505', 'KWD', '10.505'],
            'BHD padded to 3' => ['7.5', 'BHD', '7.500'],
            'OMR whole' => ['12', 'omr', '12.000'],
            'AED unchanged' => ['10.50', 'AED', '10.50'],
            'AED trailing zero is not a decimal' => ['10.500', 'AED', '10.50'],
            'SAR whole' => ['99', 'SAR', '99.00'],
        ];
    }

    #[DataProvider('sessionAmounts')]
    public function test_session_keeps_the_currency_decimals(string $amount, string $currency, string $expected): void
    {
        $this->createSession($amount, $currency)
            ->assertCreated()
            ->assertJsonPath('amount', $expected);

        $session = CheckoutSession::sole();
        $this->assertSame($expected, $session->amount);
        $this->assertSame($expected, $session->fresh()->amount, 'Read back from the database.');
        $this->assertEquals((float) $expected, (float) DB::table('checkout_sessions')->value('amount'));
    }

    public static function tooManyDecimals(): array
    {
        return [
            'AED with 3' => ['10.505', 'AED'],
            'KWD with 4' => ['10.5051', 'KWD'],
            'JPY with any' => ['100.5', 'JPY'],
            'AED with 3 as a JSON number' => [10.505, 'AED'],
        ];
    }

    #[DataProvider('tooManyDecimals')]
    public function test_amount_with_more_decimals_than_the_currency_is_rejected_not_rounded(string|float $amount, string $currency): void
    {
        $this->createSession($amount, $currency)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount' => 'more decimals than '.strtoupper($currency)]);

        $this->assertSame(0, CheckoutSession::count());
    }

    public function test_recorded_payment_keeps_the_session_amount(): void
    {
        Http::fake(['*' => Http::response(['status' => 'pending'])]);
        $this->gateway('tabby', ['secret_key' => 'sk_test', 'public_key' => 'pk_test']);
        $session = $this->checkoutSession('10.505', 'KWD');

        $this->postJson('/api/v1/checkout/record-payment', [
            'session_id' => $session->session_uuid,
            'psp_type' => 'tabby',
            'psp_transaction_id' => 'pay_1',
        ], ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-1'])->assertOk();

        $this->assertSame('10.505', PaymentTransaction::sole()->fresh()->amount);
    }

    public static function apsAmounts(): array
    {
        return [
            'KWD in fils' => ['10.505', 'KWD', '10505'],
            'BHD' => ['0.1', 'BHD', '100'],
            'AED in fils' => ['10.50', 'AED', '1050'],
            'AED no float drift' => ['19.99', 'AED', '1999'],
        ];
    }

    #[DataProvider('apsAmounts')]
    public function test_aps_sends_minor_units_by_currency(string $amount, string $currency, string $minor): void
    {
        Http::fake(['*' => Http::response(self::PSP_RESPONSE)]);
        $gateway = $this->gateway('amazon_payment_services', [
            'merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'res',
        ]);

        app(AmazonPaymentService::class)->chargeApplePay($this->checkoutSession($amount, $currency), $gateway, [
            'paymentData' => ['data' => 'd', 'signature' => 's', 'header' => ['transactionId' => 't', 'ephemeralPublicKey' => 'e', 'publicKeyHash' => 'h']],
        ], 'yc_test');

        $payload = $this->sentPayload();
        $this->assertSame($minor, $payload['amount']);
        $this->assertSame(strtoupper($currency), $payload['currency']);
    }

    public static function decimalAmounts(): array
    {
        return [
            'KWD' => ['10.505', 'KWD', '10.505', '2.250'],
            'OMR' => ['4.5', 'OMR', '4.500', '2.250'],
            'AED unchanged' => ['10.50', 'AED', '10.50', '2.25'],
        ];
    }

    #[DataProvider('decimalAmounts')]
    public function test_tap_charge_amounts_are_major_units_in_the_currency_decimals(string $amount, string $currency, string $expected, string $unitPrice): void
    {
        Http::fake(['*' => Http::response(self::PSP_RESPONSE)]);
        $gateway = $this->gateway('tap', ['secret_key' => 'sk_test', 'public_key' => 'pk_test']);

        app(TapService::class)->initializePayment($this->checkoutSession($amount, $currency, [['variant_id' => '1', 'quantity' => 2, 'price' => 2.25]]), $gateway);

        $payload = $this->sentPayload();
        $this->assertSame($expected, $payload['amount']);
        $this->assertSame($unitPrice, $payload['products'][0]['amount']);
    }

    public function test_tap_sdk_hash_formats_the_amount_with_the_currency_decimals(): void
    {
        $gateway = $this->gateway('tap', ['secret_key' => 'sk_test', 'public_key' => 'pk_test']);
        $hash = fn (string $amount, string $currency) => app(TapService::class)->generateHash($amount, $currency, 'ref_1', '', $gateway);
        $expected = fn (string $amount, string $currency) => hash_hmac('sha256', "x_publickeypk_testx_amount{$amount}x_currency{$currency}x_transactionref_1x_post", 'sk_test');

        $this->assertSame($expected('10.505', 'KWD'), $hash('10.505', 'KWD'));
        $this->assertSame($expected('10.500', 'KWD'), $hash('10.5', 'KWD'));
        $this->assertSame($expected('118.00', 'AED'), $hash('118', 'AED'), '2-decimal currencies unchanged.');
    }

    #[DataProvider('decimalAmounts')]
    public function test_tabby_amounts_use_the_currency_decimals(string $amount, string $currency, string $expected, string $unitPrice): void
    {
        Http::fake(['*' => Http::response(self::PSP_RESPONSE)]);
        $gateway = $this->gateway('tabby', ['secret_key' => 'sk_test', 'public_key' => 'pk_test']);

        app(TabbyService::class)->initializePayment($this->checkoutSession($amount, $currency, [['variant_id' => '1', 'quantity' => 2, 'price' => 2.25]]), $gateway);

        $payment = $this->sentPayload()['payment'];
        $this->assertSame($expected, $payment['amount']);
        $this->assertSame($unitPrice, $payment['order']['items'][0]['unit_price']);
    }

    #[DataProvider('decimalAmounts')]
    public function test_tamara_amounts_use_the_currency_decimals(string $amount, string $currency, string $expected, string $unitPrice): void
    {
        Http::fake(['*' => Http::response(self::PSP_RESPONSE)]);
        $gateway = $this->gateway('tamara', ['api_token' => 'tk_test', 'notification_webhook_id' => 'secret']);

        app(TamaraService::class)->initializePayment($this->checkoutSession($amount, $currency, [['variant_id' => '1', 'quantity' => 2, 'price' => 2.25]]), $gateway);

        // Tamara takes amounts as JSON numbers (card 3.11): the currency's decimals must survive, not be rounded to 2.
        $payload = $this->sentPayload();
        $this->assertSame((float) $expected, $payload['total_amount']['amount']);
        $this->assertSame($currency, $payload['total_amount']['currency']);
        $itemsTotal = array_sum(array_map(fn (array $item) => $item['total_amount']['amount'], $payload['items']));
        $this->assertEqualsWithDelta((float) $expected, $itemsTotal + ($payload['shipping_amount']['amount'] ?? 0) - ($payload['discount']['amount']['amount'] ?? 0), 0.0001);
    }
}
