<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Checkout\CheckoutReconciler;
use App\Services\Commerce\CommerceManager;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.13: an approved Tamara order is authorised (POST /orders/{id}/authorise) before it counts
 * as paid, once per order. Not authorised: no order; asked again, then flagged for staff.
 */
class TamaraAuthoriseTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER_URL = 'https://api-sandbox.tamara.co/orders/tam-order-1';

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tamara',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['api_token' => 'tamara_token', 'notification_webhook_id' => 'tamara-secret'],
        ]);
    }

    private function tamaraSession(bool $stale = false): CheckoutSession
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'psp_type' => 'tamara',
            'amount' => '298.00',
            'currency' => 'SAR',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+966500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Riyadh', 'country_code' => 'SA'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => $stale ? now()->subMinute() : now()->addMinutes(20),
        ]);

        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tamara',
            'psp_transaction_id' => 'tam-order-1',
            'status' => PaymentTransaction::STATUS_PENDING,
            'amount' => '298.00',
            'currency' => 'SAR',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        return $session;
    }

    /**
     * @param  Closure|null  $authorise  answers POST /authorise; default: authorised
     */
    private function fakeTamara(string $orderStatus = 'approved', ?Closure $authorise = null, string $amount = '298.00'): void
    {
        $this->calls = [];
        $authorise ??= fn () => Http::response(['order_id' => 'tam-order-1', 'status' => 'authorised', 'auto_captured' => false, 'authorized_amount' => ['amount' => (float) $amount, 'currency' => 'SAR']]);

        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) use (&$orderStatus, $authorise, $amount) {
            if ($request->url() === self::ORDER_URL.'/authorise' && $request->method() === 'POST') {
                $this->calls[] = 'authorise';
                $response = $authorise($request);

                // Like Tamara: an authorised order reads as such afterwards.
                $answer = $response->wait();
                $answered = json_decode((string) $answer->getBody(), true)['status'] ?? null;

                if ($answer->getStatusCode() < 300 && in_array($answered, ['authorised', 'fully_captured'], true)) {
                    $orderStatus = $answered;
                }

                return $response;
            }

            if ($request->url() === self::ORDER_URL && $request->method() === 'GET') {
                $this->calls[] = 'get';

                return Http::response(['order_id' => 'tam-order-1', 'status' => $orderStatus, 'total_amount' => ['amount' => (float) $amount, 'currency' => 'SAR']]);
            }

            $this->fail('Unexpected request '.$request->method().' '.$request->url());
        });
    }

    private function confirm(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    private function webhook(string $event = 'order_approved')
    {
        $payload = ['order_id' => 'tam-order-1', 'event_type' => $event];

        return $this->postJson('/api/webhooks/tamara', $payload, ['X-Tamara-Signature' => hash_hmac('sha256', json_encode($payload), 'tamara-secret')]);
    }

    public function test_confirm_authorises_an_approved_order_once_then_places_the_order(): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara();

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);

        $this->assertSame(['get', 'authorise'], $this->calls);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $session->paymentTransactions()->sole()->status);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/authorise') && $request->header('Authorization')[0] === 'Bearer tamara_token');

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(['get', 'authorise'], $this->calls, 'A finished checkout never asks Tamara again.');
        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    public function test_an_order_tamara_already_reports_authorised_is_not_authorised_again(): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara('authorised', fn () => $this->fail('Already authorised'));

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(['get'], $this->calls);
    }

    public function test_an_auto_captured_order_is_recorded_captured(): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara(authorise: fn () => Http::response(['order_id' => 'tam-order-1', 'status' => 'fully_captured', 'auto_captured' => true, 'capture_id' => 'cap-1', 'authorized_amount' => ['amount' => 298, 'currency' => 'SAR']]));

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $session->paymentTransactions()->sole()->status);
    }

    public function test_the_approved_webhook_authorises_the_order(): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara();

        $this->webhook()->assertOk();

        $this->assertSame(['get', 'authorise'], $this->calls);
        $this->assertSame(PaymentTransaction::STATUS_AUTHORIZED, $session->paymentTransactions()->sole()->status);
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);

        // Tamara repeats the notification: the order reads authorised, so it is not authorised again.
        $this->webhook()->assertOk();
        $this->assertSame(['get', 'authorise', 'get'], $this->calls);
    }

    public static function refusedAuthorisations(): array
    {
        return [
            'refused' => [fn () => Http::response(['errors' => [['error_code' => 'order_status_not_allowed']]], 400)],
            'unexpected status' => [fn () => Http::response(['order_id' => 'tam-order-1', 'status' => 'approved'])],
        ];
    }

    #[DataProvider('refusedAuthorisations')]
    public function test_an_order_tamara_will_not_authorise_places_no_order_and_is_asked_again(Closure $authorise): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara(authorise: $authorise);

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_pending']);
        $this->webhook()->assertStatus(503);

        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public static function unreachableAuthorisations(): array
    {
        return [
            'timeout' => [fn () => throw new ConnectionException('timed out')],
            'server error' => [fn () => Http::response('', 502)],
        ];
    }

    #[DataProvider('unreachableAuthorisations')]
    public function test_tamara_unreachable_on_authorise_is_retried(Closure $authorise): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara(authorise: $authorise);

        $this->confirm($session)->assertStatus(503)->assertJson(['error' => 'psp_unavailable']);
        $this->webhook()->assertStatus(503);
        $this->assertSame(0, ShopifyOrderMapping::count());

        $this->fakeTamara();
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
    }

    public function test_the_reconciler_authorises_and_places_the_order(): void
    {
        $session = $this->tamaraSession(stale: true);
        $this->fakeTamara();

        Artisan::call('checkout:expire-sessions');

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(['get', 'authorise'], $this->calls);
    }

    public function test_the_reconciler_flags_an_order_that_keeps_failing_to_authorise(): void
    {
        $session = $this->tamaraSession(stale: true);
        $this->fakeTamara(authorise: fn () => Http::response(['errors' => [['error_code' => 'order_status_not_allowed']]], 400));

        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            Artisan::call('checkout:expire-sessions');
        }

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PSP_UNCLEAR, $session->review_reason);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_an_order_for_another_amount_is_not_authorised_and_is_flagged(): void
    {
        $session = $this->tamaraSession();
        $this->fakeTamara(authorise: fn () => $this->fail('Never authorise an order for another amount'), amount: '29.80');

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'payment_review']);

        $this->assertSame(['get'], $this->calls);
        $this->assertSame(CheckoutSession::REVIEW_AMOUNT_MISMATCH, $session->fresh()->review_reason);
        $this->assertSame(0, ShopifyOrderMapping::count());
    }
}
