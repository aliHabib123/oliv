<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Checkout\CheckoutReconciler;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Commerce\CommerceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 10.8: a payment found paid only after its checkout expired (confirm said pending or unclear,
 * the reconciler kept asking) still gets its order, but the app may already have let the shopper pay
 * again on a new checkout: staff get "Paid after expiry", naming the shopper's other paid checkouts.
 */
class PaidAfterExpiryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->withHeader('X-Device-ID', 'expiry-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $store);

        Role::create(['name' => 'super_admin']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $this->staff->assignRole('super_admin');

        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tabby', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']]);
    }

    private function checkout(array $overrides = [], bool $withPayment = true): CheckoutSession
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'psp_type' => 'tabby',
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shopify_cart_id' => 'cart-1',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => now()->subMinute(),
            ...$overrides,
        ]);

        if ($withPayment) {
            PaymentTransaction::create([
                'tenant_id' => $this->tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => 'tabby',
                'psp_transaction_id' => 'tabby-'.$session->id,
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => '298.00',
                'currency' => 'AED',
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }

        return $session;
    }

    private function alerts(): array
    {
        return $this->staff->notifications()->get()->map(fn ($n) => $n->data['title'].' | '.$n->data['body'])->all();
    }

    public function test_the_reconciler_places_the_order_and_names_the_shoppers_other_paid_checkout(): void
    {
        // The shopper paid again on a new checkout (another cart, same phone) while the first was pending.
        $second = $this->checkout(['status' => CheckoutSession::STATUS_ORDER_CREATED, 'expires_at' => now()->addMinutes(20), 'shopify_cart_id' => 'cart-2']);
        ShopifyOrderMapping::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $second->id, 'payment_transaction_id' => $second->paymentTransactions()->sole()->id, 'shopify_order_id' => 'order-2', 'shopify_order_name' => '#1002']);
        $unrelated = $this->checkout(['status' => CheckoutSession::STATUS_ORDER_CREATED, 'customer_phone' => '+971599999999', 'customer_email' => 'other@example.com', 'shopify_cart_id' => 'cart-9'], withPayment: false);
        $first = $this->checkout();
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'CLOSED']))]);

        $this->assertSame(CheckoutReconciler::ORDER_CREATED, app(CheckoutReconciler::class)->reconcile($first));

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $first->fresh()->status);
        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringStartsWith('Paid after expiry — check for a second order from the same shopper', $alerts[0]);
        $this->assertStringContainsString($first->session_uuid, $alerts[0]);
        $this->assertStringContainsString("{$second->session_uuid} (298.00 AED, order #1002)", $alerts[0]);
        $this->assertStringNotContainsString($unrelated->session_uuid, $alerts[0]);
    }

    public function test_confirm_after_expiry_alerts_even_without_another_checkout(): void
    {
        $session = $this->checkout();
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'AUTHORIZED']))]);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('No other paid checkout from the same shopper was found', $alerts[0]);
    }

    public function test_a_webhook_after_expiry_alerts_too(): void
    {
        $session = $this->checkout();
        $transaction = $session->paymentTransactions()->sole();
        $transaction->update(['status' => PaymentTransaction::STATUS_CAPTURED]);

        app(CheckoutSessionService::class)->captureFromPsp($session, $transaction, 'Tabby webhook');

        $this->assertStringStartsWith('Paid after expiry', $this->alerts()[0]);
        $this->assertStringContainsString('Tabby webhook reports', $this->alerts()[0]);
    }

    public function test_paid_in_time_sends_no_alert(): void
    {
        $session = $this->checkout(['expires_at' => now()->addMinutes(10)]);
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'AUTHORIZED']))]);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $this->assertSame([], $this->alerts());
    }

    public function test_a_flagged_session_paid_later_gets_one_alert_naming_the_other_checkout(): void
    {
        $second = $this->checkout(['status' => CheckoutSession::STATUS_CAPTURED, 'expires_at' => now()->addMinutes(20)], withPayment: false);
        $first = $this->checkout(['needs_review_at' => now(), 'review_reason' => CheckoutSession::REVIEW_PSP_STILL_PENDING]);
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'CLOSED']))]);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $first->session_uuid], ['X-App-Key' => $this->tenant->app_key])->assertOk();

        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $this->assertStringStartsWith('Flagged checkout is now paid', $alerts[0]);
        $this->assertStringContainsString('Paid after expiry', $alerts[0]);
        $this->assertStringContainsString($second->session_uuid, $alerts[0]);
    }

    public function test_a_closed_session_paid_later_names_the_other_checkout(): void
    {
        $second = $this->checkout(['status' => CheckoutSession::STATUS_ORDER_CREATED, 'expires_at' => now()->addMinutes(20)], withPayment: false);
        $first = $this->checkout(['status' => CheckoutSession::STATUS_EXPIRED]);
        Http::fake(['*' => Http::response(PspAnswer::with(['status' => 'CLOSED']))]);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $first->session_uuid], ['X-App-Key' => $this->tenant->app_key]);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $first->fresh()->status);
        $this->assertStringContainsString($second->session_uuid, implode("\n", $this->alerts()));
    }
}
