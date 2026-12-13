<?php

namespace Tests\Feature;

use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use App\Services\Payment\TapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 3.14: a Tap refund goes out in the charge's own currency, with that currency's
 * decimals, instead of a hard-coded SAR. The mobile API no longer offers refunds.
 */
class TapRefundCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private PaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->gateway = PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => 'sk_test_tap', 'public_key' => 'pk_test_tap']]);
    }

    private function charge(string $chargeId, string $amount, string $currency, ?Tenant $tenant = null): PaymentTransaction
    {
        $tenant ??= $this->tenant;

        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'psp_type' => 'tap',
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+96550000000',
            'shipping_address' => ['city' => 'Kuwait City', 'country_code' => 'KW'],
            'line_items' => [['variant_id' => 'v1', 'quantity' => 1]],
        ]);

        return PaymentTransaction::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tap',
            'psp_transaction_id' => $chargeId,
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => $amount,
            'currency' => $currency,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    private function refund(PaymentTransaction $transaction, string $amount): array
    {
        return app(TapService::class)->createRefund($transaction, $amount, $this->gateway);
    }

    public static function currencies(): array
    {
        return [
            'KWD, 3 decimals' => ['KWD', '25.750', '10.5', '10.500'],
            'BHD, 3 decimals' => ['BHD', '25.750', '0.125', '0.125'],
            'AED, 2 decimals' => ['AED', '118.00', '10.5', '10.50'],
            'SAR, 2 decimals' => ['SAR', '118.00', '118', '118.00'],
        ];
    }

    #[DataProvider('currencies')]
    public function test_the_refund_uses_the_charges_currency_and_decimals(string $currency, string $charged, string $amount, string $sent): void
    {
        Http::fake(['api.tap.company/v2/refunds' => Http::response(['id' => 're_1', 'status' => 'PENDING'])]);

        $result = $this->refund($this->charge('chg_1', $charged, $currency), $amount);

        $this->assertSame(['refund_id' => 're_1', 'status' => 'pending'], array_intersect_key($result, ['refund_id' => 1, 'status' => 1]));

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.tap.company/v2/refunds'
            && $request->header('Authorization') === ['Bearer sk_test_tap']
            && $request['charge_id'] === 'chg_1'
            && $request['currency'] === $currency
            && $request['amount'] === $sent);
    }

    public function test_a_tap_error_is_a_psp_exception(): void
    {
        Http::fake(['api.tap.company/v2/refunds' => Http::response(['errors' => [['code' => '1108']]], 400)]);

        $this->expectException(PspApiException::class);

        $this->refund($this->charge('chg_1', '25.750', 'KWD'), '1');
    }

    public function test_a_charge_of_another_client_or_psp_is_refused(): void
    {
        Http::fake();
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $tabby = $this->charge('pay_1', '10.00', 'AED');
        $tabby->forceFill(['psp_type' => 'tabby'])->save();

        foreach ([$this->charge('chg_other', '10.00', 'AED', $other), $tabby] as $transaction) {
            try {
                $this->refund($transaction, '1');
                $this->fail('Expected the refund to be refused.');
            } catch (\InvalidArgumentException) {
            }
        }

        Http::assertNothingSent();
    }

    /**
     * Refunds are for staff (a future portal action), never the mobile app.
     */
    public function test_the_public_refund_endpoint_is_gone(): void
    {
        Http::fake();
        $this->charge('chg_1', '25.750', 'KWD');

        $this->withHeaders(['X-App-Key' => $this->tenant->app_key])
            ->postJson('/api/v1/payments/tap/refund', ['charge_id' => 'chg_1', 'amount' => 1])
            ->assertNotFound();

        Http::assertNothingSent();
    }
}
