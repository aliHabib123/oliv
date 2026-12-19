<?php

namespace Tests\Feature;

use App\Exceptions\PspApiException;
use App\Models\AppConfiguration;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Payment\PaymentReturnUrls;
use App\Services\Payment\TabbyService;
use App\Services\Payment\TamaraService;
use App\Services\Payment\TapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 3.5: PSP return pages on our domain, built from APP_URL, served in /v1/app-config
 * (checkout.return_urls) and used by the server-side Tabby, Tamara and Tap calls.
 */
class PaymentReturnPagesTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = [
        'tabby' => [
            'success' => 'https://yottocode.com/payments/tabby/success',
            'cancel' => 'https://yottocode.com/payments/tabby/cancel',
            'failure' => 'https://yottocode.com/payments/tabby/failure',
        ],
        'tamara' => [
            'success' => 'https://yottocode.com/payments/tamara/success',
            'cancel' => 'https://yottocode.com/payments/tamara/cancel',
            'failure' => 'https://yottocode.com/payments/tamara/failure',
        ],
        'tap' => [
            'redirect' => 'https://yottocode.com/payments/tap/redirect',
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://yottocode.com']);
    }

    public function test_urls_are_built_from_app_url(): void
    {
        $this->assertSame(self::EXPECTED, PaymentReturnUrls::all());

        config(['app.url' => 'http://yottocode.test/']);
        $this->assertSame('http://yottocode.test/payments/tamara/cancel', PaymentReturnUrls::url('tamara', 'cancel'));
        $this->assertSame('http://yottocode.test/api/webhooks/tamara', PaymentReturnUrls::webhook('tamara'));
    }

    public function test_urls_ignore_the_host_of_the_current_request(): void
    {
        $tenant = Tenant::create(['name' => 'Shop', 'status' => 'active']);

        $this->getJson('http://portal.example.org/api/v1/app-config', ['X-App-Key' => $tenant->app_key])
            ->assertOk()
            ->assertJsonPath('config.checkout.return_urls', self::EXPECTED);
    }

    public function test_app_config_serves_the_return_urls_with_or_without_client_checkout_settings(): void
    {
        $plain = Tenant::create(['name' => 'Plain', 'status' => 'active']);
        $grocery = Tenant::create(['name' => 'Grocery', 'status' => 'active']);
        AppConfiguration::create(['tenant_id' => $grocery->id, 'config' => ['checkout' => ['currency' => 'AED', 'minimum_order_amount' => 6000]]]);

        $this->getJson('/api/v1/app-config', ['X-App-Key' => $plain->app_key])
            ->assertOk()
            ->assertJsonPath('config.checkout.return_urls', self::EXPECTED);

        $checkout = $this->getJson('/api/v1/app-config', ['X-App-Key' => $grocery->app_key])->assertOk()->json('config.checkout');
        $this->assertSame(['currency', 'minimum_order_amount', 'guest_email', 'return_urls'], array_keys($checkout));
        $this->assertSame(6000, $checkout['minimum_order_amount']);
    }

    public static function pages(): array
    {
        return collect(self::EXPECTED)
            ->flatMap(fn (array $urls, string $psp) => collect($urls)->mapWithKeys(fn ($url, $outcome) => ["{$psp} {$outcome}" => [$psp, $outcome]]))
            ->all();
    }

    #[DataProvider('pages')]
    public function test_each_page_answers_without_an_app_key_or_session(string $psp, string $outcome): void
    {
        $response = $this->get("/payments/{$psp}/{$outcome}?orderId=abc&paymentStatus=approved");

        $response->assertOk()
            ->assertSee("data-outcome=\"{$outcome}\"", false)
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([], $response->headers->getCookies(), 'No session or cookie is started.');
    }

    public function test_pages_never_echo_the_query_string(): void
    {
        $this->get('/payments/tamara/success?orderId=%3Cscript%3Ealert(1)%3C/script%3E&tap_id=chg_secret')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('alert(1)', false)
            ->assertDontSee('chg_secret', false);
    }

    public function test_unknown_psp_or_outcome_is_not_found(): void
    {
        foreach (['/payments/tap/success', '/payments/tabby/redirect', '/payments/paypal/failure', '/payments/telr/success', '/payments/tamara/approved', '/payments/tamara'] as $path) {
            $this->get($path)->assertNotFound();
        }

        $this->post('/payments/tamara/success')->assertStatus(405);
    }

    private function checkoutSession(): CheckoutSession
    {
        $tenant = Tenant::create(['name' => 'Shop', 'status' => 'active']);

        return CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => '100.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Market St', 'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000'],
            'line_items' => [['variant_id' => '1', 'quantity' => 1, 'price' => 100]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    /** The PSP is faked to refuse, so only the request we sent matters. */
    private function sentPayload(string $type, array $config, callable $call): array
    {
        $session = $this->checkoutSession();
        $gateway = PaymentGateway::create(['tenant_id' => $session->tenant_id, 'gateway_type' => $type, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $config]);

        Http::fake(['*' => Http::response(['error' => 'no'], 400)]);

        try {
            $call($session, $gateway);
        } catch (PspApiException) {
        }

        $payload = null;
        Http::assertSent(function (Request $request) use (&$payload) {
            $payload = $request->data();

            return true;
        });

        return $payload;
    }

    public function test_server_side_tabby_session_returns_to_our_pages(): void
    {
        $payload = $this->sentPayload('tabby', ['secret_key' => 'sk_test', 'public_key' => 'pk_test', 'merchant_code' => 'shop'], fn ($s, $g) => app(TabbyService::class)->initializePayment($s, $g));

        $this->assertSame(self::EXPECTED['tabby'], $payload['merchant_urls']);
    }

    public function test_server_side_tamara_order_returns_to_our_pages_and_notifies_the_api_webhook(): void
    {
        $payload = $this->sentPayload('tamara', ['api_token' => 'tk_test'], fn ($s, $g) => app(TamaraService::class)->initializePayment($s, $g));

        $this->assertEquals([
            ...self::EXPECTED['tamara'],
            'notification' => 'https://yottocode.com/api/webhooks/tamara',
        ], $payload['merchant_url']);
        $this->assertSame('api/webhooks/tamara', app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/api/webhooks/tamara', 'POST'))->uri(), 'The notification URL is a real route.');
    }

    public function test_server_side_tap_charge_redirects_to_our_page_and_posts_to_the_callback(): void
    {
        $session = null;
        $payload = $this->sentPayload('tap', ['secret_key' => 'sk_test', 'public_key' => 'pk_test'], function ($s, $g) use (&$session) {
            $session = $s;
            app(TapService::class)->initializePayment($s, $g);
        });

        $this->assertSame(self::EXPECTED['tap']['redirect'], $payload['redirect']['url']);
        $this->assertSame("https://yottocode.com/api/v1/payments/tap/callback?session={$session->session_uuid}", $payload['post']['url']);
    }
}
