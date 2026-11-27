<?php

namespace Tests\Feature\Commerce;

use App\Exceptions\InvalidStateTransitionException;
use App\Jobs\CreateShopifyOrderJob;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Checkout\CheckoutReconciler;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Payment\AmazonPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\Commerce\PspAnswer;
use Tests\TestCase;

/**
 * Card 3.6: checkout:expire-sessions asks the PSP before expiring a stale session. Paid → one
 * order; declined → expired; unreachable or unclear → kept open, retried, then flagged for staff.
 */
class CheckoutReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const CONFIGS = [
        'tabby' => ['tabby', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']],
        'tamara' => ['tamara', ['api_token' => 'tamara_test_token']],
        'tap' => ['tap', ['public_key' => 'pk_test', 'secret_key' => 'sk_test_secret']],
        'aps' => ['amazon_payment_services', ['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'request-phrase', 'sha_response_phrase' => 'response-phrase']],
    ];

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeader('X-Device-ID', 'test-device-1');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        Role::create(['name' => 'super_admin']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.com', 'password' => 'secret-pass']);
        $this->staff->assignRole('super_admin');
    }

    private function staleSession(string $psp = 'tabby', string $status = CheckoutSession::STATUS_PAYMENT_INITIATED, bool $withTransaction = true): CheckoutSession
    {
        [$type, $config] = self::CONFIGS[$psp];
        PaymentGateway::firstOrCreate(
            ['tenant_id' => $this->tenant->id, 'gateway_type' => $type],
            ['is_enabled' => true, 'is_test_mode' => true, 'config' => $config],
        );

        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'psp_type' => $psp,
            'amount' => '298.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'fake-product-1-v1', 'quantity' => 2]],
            'expires_at' => now()->subMinute(),
        ]);

        if ($withTransaction) {
            PaymentTransaction::create([
                'tenant_id' => $this->tenant->id,
                'checkout_session_id' => $session->id,
                'psp_type' => $psp,
                'psp_transaction_id' => 'psp-tx-1',
                // APS: the merchant reference the server issued (sdk-token), as PspAnswer echoes it.
                'psp_session_data' => in_array($psp, ['aps', 'amazon_payment_services'], true) ? [AmazonPaymentService::SERVER_REFERENCE => 'psp-tx-1'] : null,
                'status' => PaymentTransaction::STATUS_PENDING,
                'amount' => '298.00',
                'currency' => 'AED',
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }

        return $session;
    }

    private static function answer(string $psp, string $status): array
    {
        return $psp === 'aps'
            ? ['response_code' => '12000', 'transaction_status' => $status]
            : ['status' => $status];
    }

    private function expireSessions(): void
    {
        $this->assertSame(0, Artisan::call('checkout:expire-sessions'));
    }

    private function alertBodies(): string
    {
        return $this->staff->notifications()->get()->map(fn ($notification) => $notification->data['body'])->implode("\n");
    }

    private function confirm(CheckoutSession $session)
    {
        return $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], ['X-App-Key' => $this->tenant->app_key]);
    }

    public static function paidAnswers(): array
    {
        return [
            'tabby authorized' => ['tabby', 'AUTHORIZED', PaymentTransaction::STATUS_AUTHORIZED],
            'tabby closed' => ['tabby', 'CLOSED', PaymentTransaction::STATUS_CAPTURED],
            'tamara approved' => ['tamara', 'approved', PaymentTransaction::STATUS_AUTHORIZED],
            'tap captured' => ['tap', 'CAPTURED', PaymentTransaction::STATUS_CAPTURED],
            'aps purchase success' => ['aps', '14', PaymentTransaction::STATUS_CAPTURED],
        ];
    }

    #[DataProvider('paidAnswers')]
    public function test_paid_at_expiry_places_the_order_once(string $psp, string $answer, string $transactionStatus): void
    {
        $session = $this->staleSession($psp);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(PspAnswer::with(self::answer($psp, $answer)))));

        $this->expireSessions();
        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->status);
        $this->assertSame($transactionStatus, $session->paymentTransactions()->sole()->status);
        $this->assertSame('fake-order-2', ShopifyOrderMapping::sole()->shopify_order_id);
        $this->assertSame(['fake-order-2'], $this->store->paidOrderIds);
        $this->assertCount(2, $this->store->orders);
        // One status call; Tamara's approved order is also authorised, once (card 3.13).
        Http::assertSentCount($psp === 'tamara' ? 2 : 1);

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-2']);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    public function test_paid_order_clears_the_shoppers_cart(): void
    {
        $cart = $this->store->createCart();
        $this->store->addCartLines($cart->id, [new CartLineInput('fake-product-1-v1', 1)]);
        $session = $this->staleSession();
        $session->update(['shopify_cart_id' => $cart->id]);
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'AUTHORIZED'])));

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame([], $this->store->cart($cart->id)->lines);
    }

    public static function declinedAnswers(): array
    {
        return [
            'tabby rejected' => ['tabby', 'REJECTED'],
            'tamara declined' => ['tamara', 'declined'],
            'tap declined' => ['tap', 'DECLINED'],
            'aps authorization failed' => ['aps', '03'],
        ];
    }

    #[DataProvider('declinedAnswers')]
    public function test_declined_at_expiry_expires_the_session(string $psp, string $answer): void
    {
        $session = $this->staleSession($psp);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(PspAnswer::with(self::answer($psp, $answer)))));

        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->status);
        $this->assertSame(PaymentTransaction::STATUS_FAILED, $session->paymentTransactions()->sole()->status);
        $this->assertNull($session->needs_review_at);
        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    public function test_payment_unknown_to_the_psp_expires_the_session(): void
    {
        $session = $this->staleSession();
        Http::fake(fn () => Http::response(['error' => 'not found'], 404));

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
    }

    public function test_session_without_a_payment_expires_without_asking_the_psp(): void
    {
        $session = $this->staleSession(withTransaction: false);
        Http::fake();

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_session_not_yet_expired_is_left_alone(): void
    {
        $session = $this->staleSession();
        $session->update(['expires_at' => now()->addMinutes(5)]);
        Http::fake();

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_psp_down_keeps_the_session_open_retries_then_flags_it_for_staff(): void
    {
        $session = $this->staleSession();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        for ($run = 1; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            $this->expireSessions();
            $session->refresh();
            $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
            $this->assertSame($run, $session->reconcile_attempts);
            $this->assertNull($session->needs_review_at);
        }

        $this->assertSame(0, $this->staff->notifications()->count());

        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status, 'Never expired silently.');
        $this->assertNotNull($session->needs_review_at);
        $this->assertSame(CheckoutSession::REVIEW_PSP_UNREACHABLE, $session->review_reason);
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString($session->session_uuid, $this->staff->notifications()->first()->data['body']);

        // Flagged sessions are left to staff: no more PSP calls, no second alert.
        Http::fake();
        $this->expireSessions();
        Http::assertNothingSent();
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertSame(0, ShopifyOrderMapping::count());
    }

    public function test_psp_back_after_an_outage_places_the_order(): void
    {
        $session = $this->staleSession();
        $reachable = false;
        Http::fake(function () use (&$reachable) {
            if (! $reachable) {
                return Http::response([], 503);
            }

            return Http::response(PspAnswer::with(['status' => 'CLOSED']));
        });

        $this->expireSessions();
        $this->expireSessions();
        $this->assertSame(2, $session->fresh()->reconcile_attempts);

        $reachable = true;
        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    public function test_unclear_psp_answer_is_retried_then_flagged_not_expired(): void
    {
        $session = $this->staleSession('tap');
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'UNKNOWN'])));

        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            $this->expireSessions();
        }

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PSP_UNCLEAR, $session->review_reason);
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_pending_payment_is_asked_again_then_flagged_never_expired(): void
    {
        $session = $this->staleSession();
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'CREATED'])));

        for ($run = 1; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            $this->expireSessions();
            $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        }

        $this->assertSame(0, $this->staff->notifications()->count());

        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PSP_STILL_PENDING, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('still reports the payment as pending', $this->staff->notifications()->first()->data['body']);
    }

    public function test_pending_payment_that_completes_after_flagging_gets_its_order_on_confirm(): void
    {
        $session = $this->staleSession();
        $status = 'CREATED';
        Http::fake(function () use (&$status) {
            return Http::response(PspAnswer::with(['status' => $status]));
        });

        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            $this->expireSessions();
        }
        $this->assertNotNull($session->fresh()->needs_review_at);

        $status = 'AUTHORIZED';
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(1, ShopifyOrderMapping::count());

        $session->refresh();
        $this->assertNull($session->needs_review_at);
        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_FLAG, $session->review_reason);
        $this->assertSame(2, $this->staff->notifications()->count());
        $this->assertStringContainsString('do not create it by hand', $this->alertBodies());
    }

    public function test_pending_payment_that_completes_later_gets_its_order(): void
    {
        $session = $this->staleSession();
        $status = 'CREATED';
        Http::fake(function () use (&$status) {
            return Http::response(PspAnswer::with(['status' => $status]));
        });

        $this->expireSessions();
        $status = 'AUTHORIZED';
        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
    }

    public function test_aps_system_error_is_retried_not_expired(): void
    {
        $session = $this->staleSession('aps');
        Http::fake(fn () => Http::response(PspAnswer::with(['response_code' => '12006', 'response_message' => 'Technical problem'])));

        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->status);
        $this->assertSame(1, $session->reconcile_attempts);
        $this->assertSame(PaymentTransaction::STATUS_PENDING, $session->paymentTransactions()->sole()->status);
    }

    public function test_paid_session_nobody_confirmed_gets_its_order(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        Http::fake();

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        Http::assertNothingSent();
    }

    public function test_store_order_failure_is_retried_then_flagged(): void
    {
        $session = $this->staleSession('tabby', CheckoutSession::STATUS_AUTHORIZED);
        $this->store->onCreateOrder = fn () => throw new \RuntimeException('Store down');

        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS; $run++) {
            $this->expireSessions();
        }

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_ORDER_FAILED, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertStringStartsWith('Shopify order creation failed', $session->failure_reason);
        $this->assertSame(1, $this->staff->notifications()->count());

        // Staff were told to create the order by hand: confirm tells the shopper, nothing places an order.
        $this->store->onCreateOrder = null;
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_PENDING]);
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'AUTHORIZED'])));
        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'order_with_store']);
        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->fresh()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
        Http::assertNothingSent();
    }

    /* ---- Concurrency with confirm ---- */

    public function test_confirm_finishing_while_the_reconciler_asks_the_psp_leaves_one_order(): void
    {
        $session = $this->staleSession();
        $nested = false;
        Http::fake(function () use ($session, &$nested) {
            if (! $nested) {
                $nested = true;
                // The shopper's app confirms while the reconciler waits for the PSP.
                $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
            }

            return Http::response(PspAnswer::with(['status' => 'AUTHORIZED']));
        });

        $this->assertSame(CheckoutReconciler::IN_PROGRESS, app(CheckoutReconciler::class)->reconcile($session));

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertCount(2, $this->store->orders);
    }

    public function test_reconciler_finishing_while_confirm_asks_the_psp_leaves_one_order(): void
    {
        $session = $this->staleSession();
        $nested = false;
        Http::fake(function () use (&$nested) {
            if (! $nested) {
                $nested = true;
                $this->expireSessions();
            }

            return Http::response(PspAnswer::with(['status' => 'AUTHORIZED']));
        });

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertCount(2, $this->store->orders);
    }

    public function test_order_being_placed_by_confirm_is_left_to_confirm(): void
    {
        $session = $this->staleSession('tabby', CheckoutSession::STATUS_AUTHORIZED);
        $lock = Cache::lock("checkout:place-order:{$session->id}", CheckoutSessionService::PLACE_ORDER_LOCK_SECONDS);
        $lock->get();

        $this->assertSame(CheckoutReconciler::IN_PROGRESS, app(CheckoutReconciler::class)->reconcile($session));

        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);
        $this->assertSame(0, $session->fresh()->reconcile_attempts);
        $this->assertSame(0, ShopifyOrderMapping::count());

        $lock->release();
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    public function test_session_moved_on_by_confirm_is_not_expired(): void
    {
        $session = $this->staleSession();
        Http::fake(function () use ($session) {
            // Confirm saw the payment authorized just before the PSP voided it.
            CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_AUTHORIZED]);

            return Http::response(PspAnswer::with(['status' => 'REJECTED']));
        });

        $this->assertSame(CheckoutReconciler::IN_PROGRESS, app(CheckoutReconciler::class)->reconcile($session));
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);
    }

    public function test_paid_answer_for_a_session_closed_meanwhile_places_the_order_and_alerts_staff(): void
    {
        $session = $this->staleSession();
        Http::fake(function () use ($session) {
            CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_EXPIRED]);

            return Http::response(PspAnswer::with(['status' => 'CLOSED']));
        });

        $this->assertSame(CheckoutReconciler::ORDER_CREATED, app(CheckoutReconciler::class)->reconcile($session));

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_CLOSE, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    /* ---- Paid after the session closed (QA 3.6) ---- */

    private function expiredSession(string $psp = 'tabby'): CheckoutSession
    {
        $session = $this->staleSession($psp);
        $session->update(['status' => CheckoutSession::STATUS_EXPIRED]);

        return $session;
    }

    public function test_confirm_on_an_expired_session_that_was_paid_places_the_order(): void
    {
        $session = $this->expiredSession();
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'AUTHORIZED'])));

        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-2']);
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created', 'order_id' => 'fake-order-2']);

        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('was placed', $this->staff->notifications()->first()->data['body']);
    }

    public function test_paid_on_a_closed_session_whose_order_fails_is_retried_by_the_reconciler(): void
    {
        $session = $this->expiredSession();
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'CLOSED'])));
        $this->store->onCreateOrder = fn () => throw new \RuntimeException('Store down');

        $this->confirm($session)->assertStatus(202);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        $this->assertNull($session->fresh()->needs_review_at);
        $this->assertStringContainsString('could not be placed yet', $this->staff->notifications()->first()->data['body']);

        $this->store->onCreateOrder = null;
        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
    }

    public function test_record_payment_on_a_session_expired_meanwhile_places_the_order(): void
    {
        $session = $this->staleSession('tabby', withTransaction: false);
        Http::fake(function () use ($session) {
            CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_EXPIRED]);

            return Http::response(PspAnswer::with(['status' => 'AUTHORIZED']));
        });

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => $session->session_uuid, 'psp_type' => 'tabby', 'psp_transaction_id' => 'pay-late'], ['X-App-Key' => $this->tenant->app_key])
            ->assertOk();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public static function lateWebhooks(): array
    {
        return [
            'tabby authorized' => ['tabby', ['secret_key' => 'sk_test_secret', 'public_key' => 'pk'], '/api/webhooks/tabby', ['id' => 'psp-tx-1', 'status' => 'authorized'], 'X-Tabby-Signature', 'sk_test_secret'],
            'tamara approved' => ['tamara', ['api_token' => 'tk', 'notification_webhook_id' => 'tamara-secret'], '/api/webhooks/tamara', ['order_id' => 'psp-tx-1', 'event_type' => 'order_approved'], 'X-Tamara-Signature', 'tamara-secret'],
        ];
    }

    public static function lateTabbyWebhook(): array
    {
        return ['tabby authorized' => self::lateWebhooks()['tabby authorized']];
    }

    /** Tamara only takes the payment once authorised: on an expired session it isn't (card 3.16, TamaraAuthoriseTest). */
    #[DataProvider('lateTabbyWebhook')]
    public function test_authorized_webhook_on_an_expired_session_places_the_order(string $psp, array $config, string $uri, array $payload, string $header, string $secret): void
    {
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => $psp, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $config]);
        $session = $this->expiredSession($psp);
        // Tamara's notification has no amount: the webhook reads the order's (card 3.12).
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(['status' => 'approved', 'total_amount' => ['amount' => 298, 'currency' => 'AED']])));

        $this->postJson($uri, $payload, [$header => hash_hmac('sha256', json_encode($payload), $secret)])->assertOk();
        $this->postJson($uri, $payload, [$header => hash_hmac('sha256', json_encode($payload), $secret)])->assertOk();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_late_rejection_of_an_older_payment_does_not_fail_a_paid_session(): void
    {
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tabby', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => 'sk_tabby', 'public_key' => 'pk']]);
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $tabby = $session->paymentTransactions()->sole();
        $tabby->update(['psp_type' => 'tabby', 'psp_transaction_id' => 'tabby-old']);
        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_new',
            'status' => PaymentTransaction::STATUS_CAPTURED, 'amount' => '298.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $payload = ['id' => 'tabby-old', 'status' => 'rejected'];

        $this->postJson('/api/webhooks/tabby', $payload, ['X-Tabby-Signature' => hash_hmac('sha256', json_encode($payload), 'sk_tabby')])->assertOk();

        $this->assertSame(PaymentTransaction::STATUS_FAILED, $tabby->fresh()->status);
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
    }

    public function test_rejection_of_the_latest_payment_still_fails_the_session(): void
    {
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tabby', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => 'sk_tabby', 'public_key' => 'pk']]);
        $session = $this->staleSession();
        $payload = ['id' => 'psp-tx-1', 'status' => 'rejected'];

        $this->postJson('/api/webhooks/tabby', $payload, ['X-Tabby-Signature' => hash_hmac('sha256', json_encode($payload), 'sk_tabby')])->assertOk();

        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->fresh()->status);
    }

    public function test_fail_only_moves_the_state_it_read(): void
    {
        $session = $this->staleSession();
        $stale = $session->fresh();
        CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_AUTHORIZED]);

        app(CheckoutSessionService::class)->fail($stale, 'late decline');

        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->fresh()->status);
    }

    public function test_reconciler_query_loads_clients_once(): void
    {
        $this->staleSession(withTransaction: false);
        $this->staleSession(withTransaction: false);
        $this->staleSession(withTransaction: false);
        \DB::enableQueryLog();

        $this->expireSessions();

        $tenantQueries = collect(\DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "tenants"'));
        $this->assertCount(1, $tenantQueries);
    }

    /* ---- Logging ---- */

    public function test_every_outcome_is_logged(): void
    {
        $paid = $this->staleSession();
        $declined = $this->staleSession('tap');
        $down = $this->staleSession('tamara');
        Http::fake([
            'api.tabby.ai/*' => Http::response(PspAnswer::with(['status' => 'AUTHORIZED'])),
            'api.tap.company/*' => Http::response(PspAnswer::with(['status' => 'DECLINED'])),
            '*' => Http::response([], 500),
        ]);
        Log::spy();

        $this->expireSessions();

        foreach ([[$paid, 'order_created'], [$declined, 'expired'], [$down, 'retrying']] as [$session, $outcome]) {
            Log::shouldHaveReceived(in_array($outcome, ['retrying'], true) ? 'warning' : 'info')
                ->withArgs(fn (string $message, array $context = []) => $message === "Reconcile: {$outcome}" && ($context['session_uuid'] ?? null) === $session->session_uuid)
                ->once();
        }
    }

    public function test_command_reports_counts_per_outcome(): void
    {
        $this->staleSession();
        $this->staleSession(withTransaction: false);
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'AUTHORIZED'])));

        Artisan::call('checkout:expire-sessions');
        $output = Artisan::output();

        $this->assertStringContainsString('order_created: 1', $output);
        $this->assertStringContainsString('expired: 1', $output);
    }

    /* ---- Flagged sessions paid later (re-QA 3.6, A) ---- */

    private function flaggedSession(string $psp = 'tabby', string $reason = CheckoutSession::REVIEW_PSP_STILL_PENDING): CheckoutSession
    {
        $session = $this->staleSession($psp);
        $session->update(['needs_review_at' => now(), 'review_reason' => $reason, 'reconcile_attempts' => CheckoutReconciler::MAX_ATTEMPTS]);

        return $session;
    }

    #[DataProvider('lateWebhooks')]
    public function test_paid_webhook_on_a_flagged_session_places_the_order_and_alerts_staff(string $psp, array $config, string $uri, array $payload, string $header, string $secret): void
    {
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => $psp, 'is_enabled' => true, 'is_test_mode' => true, 'config' => $config]);
        $session = $this->flaggedSession($psp);
        Http::fake(PspAnswer::withTamaraAuthorise(fn () => Http::response(PspAnswer::with(['status' => 'approved']))));

        $this->postJson($uri, $payload, [$header => hash_hmac('sha256', json_encode($payload), $secret)])->assertOk();
        $this->postJson($uri, $payload, [$header => hash_hmac('sha256', json_encode($payload), $secret)])->assertOk();
        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_FLAG, $session->review_reason);
        $this->assertNull($session->needs_review_at);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('do not create it by hand', $this->staff->notifications()->first()->data['body']);
    }

    public function test_paid_webhook_on_a_flagged_session_with_the_store_down_is_finished_by_the_reconciler(): void
    {
        $session = $this->flaggedSession('tabby');
        $this->store->onCreateOrder = fn () => throw new \RuntimeException('Store down');
        $payload = ['id' => 'psp-tx-1', 'status' => 'authorized'];

        $this->postJson('/api/webhooks/tabby', $payload, ['X-Tabby-Signature' => hash_hmac('sha256', json_encode($payload), 'sk_test_secret')])->assertOk();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_AUTHORIZED, $session->status);
        $this->assertNull($session->needs_review_at);
        $this->assertSame(0, $session->reconcile_attempts);

        $this->store->onCreateOrder = null;
        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_reconciler_places_the_order_for_a_flagged_session_paid_since(): void
    {
        $session = $this->flaggedSession('tap', CheckoutSession::REVIEW_PSP_UNREACHABLE);
        $session->update(['status' => CheckoutSession::STATUS_CAPTURED]);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        Http::fake();

        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_PAID_AFTER_FLAG, $session->review_reason);
        $this->assertSame(1, $this->staff->notifications()->count());
    }

    public function test_flagged_session_still_open_is_left_to_staff(): void
    {
        $this->flaggedSession();
        Http::fake();

        $this->expireSessions();

        Http::assertNothingSent();
    }

    /* ---- Order handed to staff (re-QA 3.6, B) ---- */

    public function test_failed_order_job_hands_the_session_to_staff_and_later_payments_only_alert(): void
    {
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tabby', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => 'sk_test_secret', 'public_key' => 'pk']]);
        $session = $this->staleSession('tabby', CheckoutSession::STATUS_AUTHORIZED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_AUTHORIZED]);

        (new CreateShopifyOrderJob($session->id))->failed(new \RuntimeException('Store down'));

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_ORDER_FAILED, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertSame(1, $this->staff->notifications()->count());

        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'CLOSED'])));
        $payload = ['id' => 'psp-tx-1', 'status' => 'closed'];
        $this->postJson('/api/webhooks/tabby', $payload, ['X-Tabby-Signature' => hash_hmac('sha256', json_encode($payload), 'sk_test_secret')])->assertOk();
        $this->confirm($session)->assertStatus(409);
        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_FAILED, $session->fresh()->status);
        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertSame(2, $this->staff->notifications()->count());
        $this->assertStringContainsString('will not place it', $this->alertBodies());
    }

    public function test_failed_order_job_flags_an_order_not_marked_paid_without_failing_the_session(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $this->store->markPaidFailures = 1;
        $ordersBefore = count($this->store->orders);
        try {
            app(CheckoutSessionService::class)->placeOrder($session, $session->paymentTransactions()->sole());
        } catch (\Throwable) {
        }

        (new CreateShopifyOrderJob($session->id))->failed(new \RuntimeException('Store down'));

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_MARK_PAID_FAILED, $session->review_reason);
        $this->assertNotNull($session->needs_review_at);
        $this->assertStringContainsString('mark the order paid', $this->alertBodies());

        // A later confirm only repeats mark-paid on the same order.
        $this->confirm($session)->assertOk()->assertJson(['status' => 'order_created']);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertCount($ordersBefore + 1, $this->store->orders);
    }

    public function test_order_not_marked_paid_at_the_cap_is_flagged_for_staff(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $this->store->markPaidFailures = 1000;

        for ($run = 0; $run < CheckoutReconciler::MAX_ATTEMPTS + 2; $run++) {
            $this->expireSessions();
        }

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->status);
        $this->assertSame(CheckoutSession::REVIEW_MARK_PAID_FAILED, $session->review_reason);
        $this->assertSame(1, ShopifyOrderMapping::count());
        $this->assertSame(1, $this->staff->notifications()->count());
        $this->assertStringContainsString('could not be marked paid', $this->alertBodies());
    }

    public function test_failed_order_job_leaves_a_finished_order_alone(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        app(CheckoutSessionService::class)->placeOrder($session, $session->paymentTransactions()->sole());

        (new CreateShopifyOrderJob($session->id))->failed(new \RuntimeException('late'));

        $this->assertSame(CheckoutSession::STATUS_CAPTURED, $session->fresh()->status);
        $this->assertNull($session->fresh()->review_reason);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    /* ---- Re-QA 3.6 round 3 ---- */

    public function test_session_handed_to_staff_after_the_status_read_gets_no_store_order(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $stale = $session->fresh();
        $ordersBefore = count($this->store->orders);
        $this->assertSame(CheckoutSession::REVIEW_ORDER_FAILED, app(CheckoutSessionService::class)->handOrderToStaff($session, 'Shopify order creation failed after retries: down'));

        try {
            app(CheckoutSessionService::class)->placeOrder($stale, $stale->paymentTransactions()->sole());
            $this->fail('placeOrder should refuse a session handed to staff');
        } catch (InvalidStateTransitionException) {
        }

        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertCount($ordersBefore, $this->store->orders);
    }

    public function test_confirm_handed_over_while_clearing_the_cart_places_no_order(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->update(['shopify_cart_id' => 'cart-1']);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        $ordersBefore = count($this->store->orders);
        $this->store->onCart = fn () => app(CheckoutSessionService::class)->handOrderToStaff($session->fresh(), 'Shopify order creation failed after retries: down');

        $this->confirm($session)->assertStatus(409)->assertJson(['error' => 'order_with_store']);

        $this->assertSame(0, ShopifyOrderMapping::count());
        $this->assertCount($ordersBefore, $this->store->orders);
    }

    public function test_confirm_on_a_session_handed_to_staff_tells_the_shopper_the_store_completes_it(): void
    {
        $session = $this->staleSession('tap', CheckoutSession::STATUS_CAPTURED);
        $session->paymentTransactions()->update(['status' => PaymentTransaction::STATUS_CAPTURED]);
        app(CheckoutSessionService::class)->handOrderToStaff($session, 'Shopify order creation failed after retries: down');

        $this->confirm($session)->assertStatus(409)->assertJson([
            'ok' => false,
            'error' => 'order_with_store',
            'message' => 'Your payment was received; the store is completing your order.',
            'current_status' => CheckoutSession::STATUS_FAILED,
        ]);
    }

    public function test_each_transaction_is_verified_with_its_own_psp(): void
    {
        $session = $this->staleSession('tabby');
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true, 'config' => self::CONFIGS['tap'][1]]);
        $tabby = $session->paymentTransactions()->sole();
        $this->addTransaction($session, 'chg_new')->update(['psp_type' => 'tap']);
        $session->update(['psp_type' => 'tap']);
        Http::fake([
            'api.tabby.ai/*' => Http::response(PspAnswer::with(['status' => 'CLOSED'])),
            'api.tap.company/*' => Http::response(PspAnswer::with(['status' => 'INITIATED'])),
            '*' => Http::response([], 404),
        ]);

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->fresh()->status);
        $this->assertSame($tabby->id, ShopifyOrderMapping::sole()->payment_transaction_id);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.tabby.ai') && str_ends_with($request->url(), 'psp-tx-1'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.tap.company') && str_ends_with($request->url(), 'psp-tx-1'));
    }

    public function test_flag_skips_a_session_that_moved_on(): void
    {
        $session = $this->staleSession();
        $session->update(['reconcile_attempts' => CheckoutReconciler::MAX_ATTEMPTS - 1]);
        Http::fake(function () use ($session) {
            CheckoutSession::whereKey($session->id)->update(['status' => CheckoutSession::STATUS_AUTHORIZED]);

            return Http::response(PspAnswer::with(['status' => 'CREATED']));
        });

        $this->assertSame(CheckoutReconciler::IN_PROGRESS, app(CheckoutReconciler::class)->reconcile($session));

        $this->assertNull($session->fresh()->needs_review_at);
        $this->assertSame(0, $this->staff->notifications()->count());
    }

    /* ---- Every open transaction is asked (re-QA 3.6, C) ---- */

    private function addTransaction(CheckoutSession $session, string $pspId): PaymentTransaction
    {
        return PaymentTransaction::create([
            'tenant_id' => $this->tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => $session->psp_type, 'psp_transaction_id' => $pspId,
            'status' => PaymentTransaction::STATUS_PENDING, 'amount' => '298.00', 'currency' => 'AED', 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public function test_charged_earlier_aps_attempt_gets_its_order(): void
    {
        $session = $this->staleSession('aps');
        $charged = $session->paymentTransactions()->sole();
        $charged->update(['psp_transaction_id' => 'yc_'.str_repeat('a', 32), 'psp_session_data' => [AmazonPaymentService::SERVER_REFERENCE => 'yc_'.str_repeat('a', 32)]]);
        $this->addTransaction($session, 'yc_'.str_repeat('b', 32))->update(['psp_session_data' => [AmazonPaymentService::SERVER_REFERENCE => 'yc_'.str_repeat('b', 32)]]);
        Http::fake(fn ($request) => Http::response($request['merchant_reference'] === $charged->psp_transaction_id
            ? PspAnswer::with(['response_code' => '12000', 'transaction_status' => '14'], apsReference: $charged->psp_transaction_id)
            : ['response_code' => '12036', 'response_message' => 'Invalid merchant reference']));

        $this->expireSessions();

        $session->refresh();
        $this->assertSame(CheckoutSession::STATUS_ORDER_CREATED, $session->status);
        $this->assertSame($charged->id, ShopifyOrderMapping::sole()->payment_transaction_id);
        $this->assertSame(PaymentTransaction::STATUS_CAPTURED, $charged->fresh()->status);
    }

    public function test_pending_earlier_attempt_keeps_the_session_open(): void
    {
        $session = $this->staleSession();
        $this->addTransaction($session, 'pay-new');
        Http::fake(fn ($request) => Http::response(PspAnswer::with(['status' => str_ends_with($request->url(), 'psp-tx-1') ? 'CREATED' : 'REJECTED'])));

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_PAYMENT_INITIATED, $session->fresh()->status);
        $this->assertSame(1, $session->fresh()->reconcile_attempts);
    }

    public function test_session_expires_once_every_attempt_is_declined(): void
    {
        $session = $this->staleSession();
        $this->addTransaction($session, 'pay-new');
        Http::fake(fn () => Http::response(PspAnswer::with(['status' => 'REJECTED'])));

        $this->expireSessions();

        $this->assertSame(CheckoutSession::STATUS_EXPIRED, $session->fresh()->status);
        $this->assertSame(2, $session->paymentTransactions()->where('status', PaymentTransaction::STATUS_FAILED)->count());
        Http::assertSentCount(2);
    }
}
