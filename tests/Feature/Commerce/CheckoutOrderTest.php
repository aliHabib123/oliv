<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\OrderPlacementInProgressException;
use App\Jobs\CreateShopifyOrderJob;
use App\Models\Cart;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Overview\ClientOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

class CheckoutOrderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        // Cart and checkout routes need the shopper's device id (card S1).
        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();

        app(CommerceManager::class)->extend('fake', fn () => $this->store);
    }

    private function paidSession(?string $cartId = null, string $status = CheckoutSession::STATUS_AUTHORIZED): CheckoutSession
    {
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'shopify_cart_id' => $cartId,
        ]);

        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tabby',
            'status' => PaymentTransaction::STATUS_AUTHORIZED,
            'amount' => '298.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        return $session;
    }

    public function test_confirm_creates_the_order_through_the_provider_and_clears_the_cart(): void
    {
        $cart = $this->store->createCart([new CartLineInput('fake-product-1-v1', 2)]);
        $session = $this->paidSession($cart->id);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'status' => 'order_created',
                'order_id' => 'fake-order-2',
                'order_number' => '#1002',
            ])
            ->assertJsonMissingPath('shopify_order_id')
            ->assertJsonMissingPath('shopify_order_name');

        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertSame([], $this->store->cart($cart->id)->lines);
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);

        $mapping = ShopifyOrderMapping::sole();
        $this->assertSame('fake-order-2', $mapping->shopify_order_id);
        $this->assertSame(['amount' => 29800, 'currency' => 'AED'], $mapping->shopify_order_data['total']);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertJson(['ok' => true, 'order_id' => 'fake-order-2', 'order_number' => '#1002'])
            ->assertJsonMissingPath('shopify_order_name');
        $this->assertCount(2, $this->store->orders);
    }

    public function test_a_cart_checked_out_in_the_app_is_not_counted_as_abandoned(): void
    {
        $checkedOut = $this->store->createCart([new CartLineInput('fake-product-1-v1', 2)]);
        $leftBehind = $this->store->createCart([new CartLineInput('fake-product-1-v1', 1)]);

        foreach ([$checkedOut, $leftBehind] as $index => $storeCart) {
            Cart::create([
                'tenant_id' => $this->tenant->id,
                'device_id' => 'device-'.$index,
                'shopify_cart_id' => $storeCart->id,
                'cart_data' => $storeCart->toArray(),
                'last_activity_at' => now(),
            ]);
        }

        $session = $this->paidSession($checkedOut->id);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created']);

        $local = Cart::where('shopify_cart_id', $checkedOut->id)->sole();
        $this->assertSame(0, $local->cart_data['total_quantity']);
        $this->assertSame([], $local->cart_data['lines']);

        $this->travel(25)->hours();

        // Only the cart nobody checked out is abandoned.
        $sales = app(ClientOverview::class)->sales($this->tenant, 7);
        $this->assertSame(1, $sales['abandoned_carts']['current']);
        $this->assertSame(1, $sales['orders']['current']);
    }

    public function test_retry_job_creates_the_order_through_the_provider(): void
    {
        $session = $this->paidSession();

        (new CreateShopifyOrderJob($session->id))->handle(app(CheckoutSessionService::class));

        $this->assertSame('fake-order-2', ShopifyOrderMapping::sole()->shopify_order_id);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
    }

    public function test_confirm_finishes_a_session_already_captured(): void
    {
        $session = $this->paidSession(status: CheckoutSession::STATUS_CAPTURED);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertCount(2, $this->store->orders);
    }

    public function test_retry_job_finishes_a_session_already_captured(): void
    {
        $session = $this->paidSession(status: CheckoutSession::STATUS_CAPTURED);

        (new CreateShopifyOrderJob($session->id))->handle(app(CheckoutSessionService::class));

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
    }

    public function test_transition_to_the_current_state_is_a_no_op(): void
    {
        $session = $this->paidSession(status: CheckoutSession::STATUS_CAPTURED);

        $result = app(CheckoutSessionService::class)->transition($session, CheckoutSession::STATUS_CAPTURED);

        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $result->status);
    }

    public function test_failed_mark_paid_is_retried_without_creating_a_second_order(): void
    {
        Queue::fake();
        $this->store->markPaidFailures = 1;
        $session = $this->paidSession();

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(202)
            ->assertJson(['ok' => true, 'status' => 'processing']);

        $mapping = ShopifyOrderMapping::sole();
        $this->assertSame('fake-order-2', $mapping->shopify_order_id);
        $this->assertFalse($mapping->isMarkedPaid());
        $this->assertSame([], $this->store->paidOrderIds);
        Queue::assertPushed(CreateShopifyOrderJob::class);

        (new CreateShopifyOrderJob($session->id))->handle(app(CheckoutSessionService::class));

        $this->assertCount(2, $this->store->orders);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertTrue(ShopifyOrderMapping::sole()->isMarkedPaid());
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['ok' => true, 'status' => 'order_created', 'order_id' => 'fake-order-2', 'order_number' => '#1002']);
    }

    public function test_retry_job_keeps_retrying_mark_paid_on_the_same_order(): void
    {
        $this->store->markPaidFailures = 2;
        $session = $this->paidSession();
        $job = new CreateShopifyOrderJob($session->id);

        foreach (range(1, 2) as $attempt) {
            try {
                $job->handle(app(CheckoutSessionService::class));
                $this->fail('Expected mark-paid to fail.');
            } catch (UnavailableException) {
            }
        }

        $job->handle(app(CheckoutSessionService::class));

        $this->assertCount(2, $this->store->orders);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertSame('fake-order-2', ShopifyOrderMapping::sole()->shopify_order_id);
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
    }

    public function test_confirm_retries_mark_paid_on_the_existing_order(): void
    {
        Queue::fake();
        $this->store->markPaidFailures = 1;
        $session = $this->paidSession();

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(202);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertCount(2, $this->store->orders);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
    }

    public function test_concurrent_place_order_creates_one_order(): void
    {
        $session = $this->paidSession();
        $transaction = $session->paymentTransactions()->sole();
        $service = app(CheckoutSessionService::class);
        $concurrent = null;

        $this->store->onCreateOrder = function () use ($service, $session, $transaction, &$concurrent) {
            try {
                $service->placeOrder($session->fresh(), $transaction);
            } catch (OrderPlacementInProgressException $e) {
                $concurrent = $e;
            }
        };

        $service->placeOrder($session, $transaction);

        $this->assertInstanceOf(OrderPlacementInProgressException::class, $concurrent);
        $this->assertCount(2, $this->store->orders);
        $this->assertSame('fake-order-2', ShopifyOrderMapping::sole()->shopify_order_id);
    }

    public function test_confirm_while_the_order_is_being_placed_returns_processing_without_a_retry_job(): void
    {
        Queue::fake();
        $session = $this->paidSession();
        $lock = Cache::lock("checkout:place-order:{$session->id}", CheckoutSessionService::PLACE_ORDER_LOCK_SECONDS);
        $lock->get();

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertStatus(202)
            ->assertJson(['ok' => true, 'status' => 'processing']);

        $this->assertCount(1, $this->store->orders);
        Queue::assertNothingPushed();

        $lock->release();

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-2']);
    }

    public function test_retry_job_is_released_while_the_order_is_being_placed(): void
    {
        $session = $this->paidSession();
        Cache::lock("checkout:place-order:{$session->id}", CheckoutSessionService::PLACE_ORDER_LOCK_SECONDS)->get();

        $job = (new CreateShopifyOrderJob($session->id))->withFakeQueueInteractions();
        $job->handle(app(CheckoutSessionService::class));

        $job->assertReleased(30);
        $this->assertCount(1, $this->store->orders);
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);
    }

    public function test_mapping_written_by_another_caller_is_kept_and_no_retry_is_queued(): void
    {
        Queue::fake();
        $session = $this->paidSession();
        $transaction = $session->paymentTransactions()->sole();

        $this->store->onCreateOrder = function () use ($session, $transaction) {
            $this->store->onCreateOrder = null;
            ShopifyOrderMapping::create([
                'tenant_id' => $session->tenant_id,
                'checkout_session_id' => $session->id,
                'payment_transaction_id' => $transaction->id,
                'shopify_order_id' => 'fake-order-1',
                'shopify_order_name' => '#1001',
            ]);
        };

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-1']);

        Queue::assertNothingPushed();
        $this->assertSame(['fake-order-1'], $this->store->paidOrderIds);
        $this->assertSame('fake-order-1', ShopifyOrderMapping::sole()->shopify_order_id);
    }

    public function test_missing_order_number_is_stored_as_null(): void
    {
        $this->store = new class extends FakeCommerceProvider
        {
            public function createOrder(CheckoutSession $session): Order
            {
                return $this->orders['fake-order-x'] = new Order('fake-order-x', total: new Money(29800, 'AED'));
            }
        };
        $session = $this->paidSession();

        app(CheckoutSessionService::class)->placeOrder($session, $session->paymentTransactions()->sole());

        $this->assertNull(ShopifyOrderMapping::sole()->shopify_order_name);
    }

    public function test_session_from_cart_reads_lines_through_the_provider(): void
    {
        $cart = $this->store->createCart([new CartLineInput('fake-product-2-v1', 3)]);

        $this->postJson('/api/v1/checkout/session', [
            'cart_id' => $cart->id,
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'shipping_address' => ['first_name' => 'Sara', 'last_name' => 'H', 'address1' => 'Marina', 'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000'],
            'amount' => '268.50',
            'currency' => 'AED',
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        $session = CheckoutSession::sole();
        $this->assertSame([['variant_id' => 'fake-product-2-v1', 'quantity' => 3]], $session->line_items);
        $this->assertSame($cart->id, $session->shopify_cart_id);
    }
}
