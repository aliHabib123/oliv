<?php

namespace Tests\Feature;

use App\Filament\Resources\ShopperDataRequestResource\Pages\ListShopperDataRequests;
use App\Jobs\ProcessShopperDataRequest;
use App\Models\Cart;
use App\Models\CartEvent;
use App\Models\CheckoutEvent;
use App\Models\CheckoutSession;
use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\PaymentGateway;
use App\Models\PaymentTransaction;
use App\Models\PushSend;
use App\Models\ShopifyOrderMapping;
use App\Models\ShopperDataRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\Privacy\ShopperData;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Card 3.14: Shopify's mandatory compliance webhooks. Signed like every Shopify webhook (3.8),
 * the client comes from the shop domain, the work is queued, and nothing personal is logged.
 */
class ShopifyComplianceWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'shpss_test_secret';

    private const SHOP = 'acme.myshopify.com';

    private Tenant $tenant;

    private User $staff;

    /** @var list<string> every log line, as JSON */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.shopify.client_secret' => self::SECRET]);
        Mail::fake();

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $this->staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.test', 'password' => 'secret']);
        $this->staff->assignRole('super_admin');

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => self::SHOP,
            'shopify_admin_token' => 'shpat_acme',
            'shopify_storefront_token' => 'sft_acme',
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = json_encode([$event->message, $event->context]);
        });
    }

    private function deliver(string $topic, array $payload, array $headers = [], string $secret = self::SECRET, string $shop = self::SHOP): TestResponse
    {
        $body = json_encode($payload);
        $server = ['CONTENT_TYPE' => 'application/json'];
        $headers += [
            'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'X-Shopify-Shop-Domain' => $shop,
            'X-Shopify-Topic' => $topic,
            'X-Shopify-Webhook-Id' => (string) Str::uuid(),
        ];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', "/api/webhooks/shopify/{$topic}", [], [], [], $server, $body);
    }

    private static function customerPayload(int $id = 191167, string $email = 'Sara@Example.com', array $extra = []): array
    {
        return [
            'shop_id' => 954889,
            'shop_domain' => self::SHOP,
            'customer' => ['id' => $id, 'email' => $email, 'phone' => '+971500000001'],
        ] + $extra;
    }

    /**
     * Everything YottoCode can hold about one shopper.
     */
    private function seedShopper(Tenant $tenant, int $id, string $email, string $phone): CheckoutSession
    {
        $gid = "gid://shopify/Customer/{$id}";

        KnownCustomer::create(['tenant_id' => $tenant->id, 'customer_id' => $gid, 'email' => $email, 'first_name' => 'Sara', 'last_name' => 'Ali', 'last_seen_at' => now()]);
        $token = CustomerToken::create(['tenant_id' => $tenant->id, 'token_hash' => hash('sha256', Str::random()), 'customer_id' => $gid, 'platform_token' => 'shcat_'.$id, 'expires_at' => now()->addDay()]);
        WishlistItem::create(['tenant_id' => $tenant->id, 'customer_id' => $gid, 'product_id' => 'gid://shopify/Product/1']);
        DeviceToken::create(['tenant_id' => $tenant->id, 'customer_id' => $gid, 'customer_token_id' => $token->id, 'push_token' => 'push-'.Str::random(), 'platform' => 'ios']);
        DeviceToken::create(['tenant_id' => $tenant->id, 'push_token' => 'anon-'.Str::random(), 'platform' => 'android']);
        Cart::create(['tenant_id' => $tenant->id, 'customer_id' => $gid, 'device_id' => "device-{$id}", 'shopify_cart_id' => 'gid://shopify/Cart/'.$id]);
        Cart::create(['tenant_id' => $tenant->id, 'shopify_customer_id' => (string) $id, 'device_id' => "legacy-{$id}"]);
        CartEvent::create(['tenant_id' => $tenant->id, 'shopify_customer_id' => $gid, 'customer_email' => $email, 'device_id' => "device-{$id}", 'event_type' => 'add', 'product_id' => 'p1', 'quantity' => 1]);
        CheckoutEvent::create(['tenant_id' => $tenant->id, 'customer_email' => $email, 'device_id' => "device-{$id}", 'checkout_id' => 'c1', 'checkout_url' => 'https://x/c1', 'event_type' => 'checkout_created']);
        PushSend::create(['tenant_id' => $tenant->id, 'target' => 'customer', 'target_options' => ['customer_id' => $gid], 'title' => 'Hi', 'message' => 'Hello', 'status' => PushSend::STATUS_SENT]);

        $session = $this->checkoutSession($tenant, ['customer_id' => $gid, 'customer_email' => $email, 'customer_phone' => $phone]);
        $transaction = PaymentTransaction::create([
            'tenant_id' => $tenant->id, 'checkout_session_id' => $session->id, 'psp_type' => 'tap', 'psp_transaction_id' => 'chg_'.$id,
            'psp_session_data' => ['merchant_reference' => 'ref-'.$id, 'customer' => ['email' => $email, 'phone' => $phone]],
            'status' => PaymentTransaction::STATUS_CAPTURED, 'amount' => '25.750', 'currency' => 'KWD', 'idempotency_key' => (string) Str::uuid(),
        ]);
        ShopifyOrderMapping::create(['tenant_id' => $tenant->id, 'checkout_session_id' => $session->id, 'payment_transaction_id' => $transaction->id, 'shopify_order_id' => 'gid://shopify/Order/'.($id + 1), 'shopify_order_name' => '#100'.$id]);

        return $session;
    }

    private function checkoutSession(Tenant $tenant, array $attributes): CheckoutSession
    {
        return CheckoutSession::create($attributes + [
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'psp_type' => 'tap',
            'amount' => '25.750',
            'currency' => 'KWD',
            'customer_email' => 'someone@example.com',
            'customer_phone' => '+96550000000',
            'shipping_address' => ['first_name' => 'Sara', 'address1' => '1 Road', 'city' => 'Kuwait City', 'country_code' => 'KW'],
            'line_items' => [['variant_id' => 'v1', 'quantity' => 1]],
        ]);
    }

    private function assertNothingPersonalLogged(string ...$values): void
    {
        $this->assertNotSame([], $this->logged);

        foreach ($this->logged as $line) {
            foreach ($values as $value) {
                $this->assertStringNotContainsStringIgnoringCase($value, $line);
            }
        }
    }

    private static function counts(Tenant $tenant, string $gid): array
    {
        return [
            'known' => KnownCustomer::where('tenant_id', $tenant->id)->where('customer_id', $gid)->count(),
            'tokens' => CustomerToken::where('tenant_id', $tenant->id)->where('customer_id', $gid)->count(),
            'wishlist' => WishlistItem::where('tenant_id', $tenant->id)->where('customer_id', $gid)->count(),
            'devices' => DeviceToken::where('tenant_id', $tenant->id)->where('customer_id', $gid)->count(),
            'carts' => Cart::where('tenant_id', $tenant->id)->where(fn ($q) => $q->where('customer_id', $gid)->orWhere('shopify_customer_id', Str::afterLast($gid, '/')))->count(),
            'cart_events' => CartEvent::where('tenant_id', $tenant->id)->where('shopify_customer_id', $gid)->count(),
            'sessions' => CheckoutSession::where('tenant_id', $tenant->id)->where('customer_id', $gid)->count(),
            'pushes' => PushSend::where('tenant_id', $tenant->id)->where('target_options->customer_id', $gid)->count(),
        ];
    }

    public static function topics(): array
    {
        return [
            'customers/data_request' => ['customers/data_request'],
            'customers/redact' => ['customers/redact'],
            'shop/redact' => ['shop/redact'],
        ];
    }

    #[DataProvider('topics')]
    public function test_an_unsigned_or_wrongly_signed_request_is_rejected(string $topic): void
    {
        $this->deliver($topic, self::customerPayload(), ['X-Shopify-Hmac-Sha256' => ''])->assertUnauthorized();
        $this->deliver($topic, self::customerPayload(), [], 'another-secret')->assertUnauthorized();

        $this->assertSame(0, ShopperDataRequest::count());
    }

    #[DataProvider('topics')]
    public function test_the_request_is_answered_at_once_and_handled_in_the_queue(string $topic): void
    {
        Queue::fake();

        $this->deliver($topic, self::customerPayload(extra: ['data_request' => ['id' => 9999]]))->assertOk()->assertJson(['ok' => true]);

        $request = ShopperDataRequest::sole();
        $this->assertSame(ShopperDataRequest::STATUS_PENDING, $request->status);
        $this->assertSame($this->tenant->id, $request->tenant_id);
        Queue::assertPushed(ProcessShopperDataRequest::class, fn (ProcessShopperDataRequest $job) => $job->requestId === $request->id);

        // Who it is about is stored encrypted, and the job carries only the request id.
        $this->assertStringNotContainsStringIgnoringCase('sara@example.com', (string) ShopperDataRequest::query()->toBase()->value('subject'));
    }

    public function test_a_retried_delivery_is_recorded_once(): void
    {
        Queue::fake();
        $headers = ['X-Shopify-Webhook-Id' => 'b54557e4-bdd9-4b37-8a5f-bf7d70bcd043'];

        $this->deliver('customers/redact', self::customerPayload(), $headers)->assertOk();
        $this->deliver('customers/redact', self::customerPayload(), $headers)->assertOk();

        $this->assertSame(1, ShopperDataRequest::count());
        Queue::assertPushed(ProcessShopperDataRequest::class, 1);
    }

    public function test_a_shop_without_a_client_gets_a_200_and_nothing_is_recorded(): void
    {
        $this->deliver('shop/redact', ['shop_id' => 1, 'shop_domain' => 'gone.myshopify.com'], shop: 'gone.myshopify.com')->assertOk();

        $this->assertSame(0, ShopperDataRequest::count());
    }

    public function test_customers_redact_erases_that_shopper_only(): void
    {
        $session = $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $guest = $this->checkoutSession($this->tenant, ['customer_email' => 'SARA@example.com']);
        $ordered = $this->checkoutSession($this->tenant, ['customer_email' => 'gift@example.com']);
        $orderTx = PaymentTransaction::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $ordered->id, 'psp_type' => 'tap', 'status' => 'captured', 'amount' => '1.000', 'currency' => 'KWD', 'idempotency_key' => (string) Str::uuid()]);
        ShopifyOrderMapping::create(['tenant_id' => $this->tenant->id, 'checkout_session_id' => $ordered->id, 'payment_transaction_id' => $orderTx->id, 'shopify_order_id' => 'gid://shopify/Order/555', 'shopify_order_name' => '#555']);
        $fallback = $this->checkoutSession($this->tenant, ['customer_email' => 'sara@example.com', 'customer_email_is_guest_fallback' => true]);

        $this->seedShopper($this->tenant, 222, 'omar@example.com', '+971500000002');
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'shopify_shop_domain' => 'other.myshopify.com']);
        $this->seedShopper($other, 191167, 'sara@example.com', '+971500000001');

        $before = [self::counts($this->tenant, 'gid://shopify/Customer/222'), self::counts($other, 'gid://shopify/Customer/191167')];

        $this->deliver('customers/redact', self::customerPayload(extra: ['orders_to_redact' => [555]]))->assertOk();

        $this->assertSame(array_fill_keys(array_keys($before[0]), 0), self::counts($this->tenant, 'gid://shopify/Customer/191167'));
        $this->assertSame($before, [self::counts($this->tenant, 'gid://shopify/Customer/222'), self::counts($other, 'gid://shopify/Customer/191167')]);

        // Checkouts stay as financial records with the personal fields emptied.
        foreach ([$session, $guest, $ordered] as $erased) {
            $erased->refresh();
            $this->assertSame(['', '', null, []], [$erased->customer_email, $erased->customer_phone, $erased->customer_id, $erased->shipping_address]);
            $this->assertSame('25.750', $erased->amount);
            $this->assertNotEmpty($erased->line_items);
        }
        $this->assertSame(['merchant_reference' => 'ref-191167'], $session->paymentTransactions()->sole()->psp_session_data);
        $this->assertSame('#100191167', $session->shopifyOrderMapping->shopify_order_name);
        $this->assertSame('sara@example.com', $fallback->refresh()->customer_email, 'A guest fallback address is the client\'s, not the shopper\'s.');

        // Anonymous activity is kept without who did it; the anonymous device stays.
        $this->assertSame(0, CheckoutEvent::where('tenant_id', $this->tenant->id)->where('customer_email', 'sara@example.com')->count());
        $this->assertSame(1, CheckoutEvent::where('tenant_id', $this->tenant->id)->where('device_id', ShopperData::ERASED_DEVICE_ID)->count());
        $this->assertSame(2, DeviceToken::where('tenant_id', $this->tenant->id)->whereNull('customer_id')->count());
        $this->assertSame(1, PushSend::where('tenant_id', $this->tenant->id)->whereNull('target_options')->count());

        $request = ShopperDataRequest::sole();
        $this->assertSame(ShopperDataRequest::STATUS_COMPLETED, $request->status);
        $this->assertNull($request->subject);
        $this->assertSame(3, $request->summary['checkout_sessions']);

        $this->assertNothingPersonalLogged('sara@example.com', '191167', '+971500000001');
    }

    public function test_customers_data_request_stores_an_export_for_staff_without_emailing(): void
    {
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $this->seedShopper($this->tenant, 222, 'omar@example.com', '+971500000002');

        $this->deliver('customers/data_request', self::customerPayload(extra: ['orders_requested' => [191168], 'data_request' => ['id' => 9999]]))->assertOk();

        $request = ShopperDataRequest::sole();
        $this->assertSame([ShopperDataRequest::STATUS_COMPLETED, '9999', null], [$request->status, $request->platform_request_id, $request->subject]);

        $export = $request->export;
        $this->assertSame('sara@example.com', $export['profile'][0]['email']);
        $this->assertSame('gid://shopify/Product/1', $export['wishlist'][0]['product_id']);
        $this->assertCount(1, $export['devices']);
        $this->assertCount(2, $export['carts']);
        $this->assertCount(1, $export['checkouts']);
        $this->assertSame('+971500000001', $export['checkouts'][0]['customer_phone']);
        $this->assertSame('#100191167', $export['checkouts'][0]['order']);
        $this->assertSame('Hello', $export['push_messages'][0]['message']);
        $this->assertStringNotContainsString('omar@example.com', json_encode($export));
        $this->assertStringNotContainsString('shcat_', json_encode($export));
        $this->assertSame(1, $request->summary['checkouts']);

        // Nothing was erased.
        $this->assertSame(1, KnownCustomer::where('customer_id', 'gid://shopify/Customer/191167')->count());

        $this->assertSame('Customer data request ready', $this->staff->notifications()->sole()->data['title']);
        $this->assertStringNotContainsString('sara@example.com', json_encode($this->staff->notifications()->sole()->data));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();

        $this->assertNothingPersonalLogged('sara@example.com', '191167', '+971500000001');
    }

    public function test_erasing_a_customer_also_drops_their_earlier_export(): void
    {
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');

        $this->deliver('customers/data_request', self::customerPayload())->assertOk();
        $this->assertNotNull(ShopperDataRequest::sole()->export);

        $this->deliver('customers/redact', self::customerPayload())->assertOk();

        $this->assertNull(ShopperDataRequest::where('type', ShopperDataRequest::TYPE_EXPORT)->sole()->export);
    }

    public function test_shop_redact_erases_the_clients_shopper_data_and_keeps_the_client(): void
    {
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $this->seedShopper($this->tenant, 222, 'omar@example.com', '+971500000002');
        PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => 'sk', 'public_key' => 'pk']]);
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'shopify_shop_domain' => 'other.myshopify.com']);
        $this->seedShopper($other, 191167, 'sara@example.com', '+971500000001');

        // Shopify sends shop/redact 48 hours after the app is removed: the client may be suspended by then.
        $this->tenant->update(['status' => 'suspended']);

        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();

        foreach ([KnownCustomer::class, CustomerToken::class, WishlistItem::class, DeviceToken::class, Cart::class, CartEvent::class, CheckoutEvent::class] as $model) {
            $this->assertSame(0, $model::where('tenant_id', $this->tenant->id)->count(), $model);
            $this->assertGreaterThan(0, $model::where('tenant_id', $other->id)->count(), $model);
        }

        $this->assertSame(2, CheckoutSession::where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(0, CheckoutSession::where('tenant_id', $this->tenant->id)->where('customer_email', '!=', '')->count());
        $this->assertSame(0, PushSend::where('tenant_id', $this->tenant->id)->whereNotNull('target_options')->count());
        $this->assertSame(2, PushSend::where('tenant_id', $this->tenant->id)->count());

        $tenant = $this->tenant->refresh();
        $this->assertSame(['Acme', self::SHOP, 'shpat_acme', 'sft_acme'], [$tenant->name, $tenant->shopify_shop_domain, $tenant->shopify_admin_token, $tenant->shopify_storefront_token]);
        $this->assertSame(1, $tenant->paymentGateways()->count());

        $this->assertSame(ShopperDataRequest::TYPE_ERASE_CLIENT, ShopperDataRequest::sole()->type);
        $this->assertSame(ShopperDataRequest::STATUS_COMPLETED, ShopperDataRequest::sole()->status);
    }

    /**
     * QA: a client that sets its domain to another client's shop and signs shop/redact with its
     * own app secret only erases itself. The platform secret doesn't reach a client with its own.
     */
    public static function signers(): array
    {
        return [
            'signed with the intruder\'s own secret' => ['intruder-secret', 'intruder'],
            'signed with the platform secret' => [self::SECRET, 'victim'],
        ];
    }

    #[DataProvider('signers')]
    public function test_shop_redact_reaches_only_the_client_the_secret_belongs_to(string $secret, string $erased): void
    {
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $intruder = Tenant::create(['name' => 'Intruder', 'status' => 'active', 'shopify_client_secret' => 'intruder-secret']);
        $intruder->forceFill(['shopify_shop_domain' => self::SHOP])->save();
        $this->seedShopper($intruder, 333, 'own@example.com', '+971500000003');

        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP], secret: $secret)->assertOk();

        $erasedTenant = $erased === 'victim' ? $this->tenant : $intruder;
        $keptTenant = $erased === 'victim' ? $intruder : $this->tenant;

        $this->assertSame([$erasedTenant->id], ShopperDataRequest::pluck('tenant_id')->all());
        $this->assertSame(0, KnownCustomer::where('tenant_id', $erasedTenant->id)->count());
        $this->assertSame(1, KnownCustomer::where('tenant_id', $keptTenant->id)->count());
    }

    public function test_a_replayed_shop_redact_is_skipped_until_the_client_reconnects(): void
    {
        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');

        // Same signed body, new webhook id: skipped, data written since is untouched.
        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();
        $this->assertSame(ShopperDataRequest::STATUS_SKIPPED, ShopperDataRequest::latest('id')->first()->status);
        $this->assertSame(1, KnownCustomer::where('tenant_id', $this->tenant->id)->count());
        $this->assertStringContainsString('Privacy request skipped', implode("\n", $this->logged));

        // After 30 days without a connect time, a new one runs.
        $this->travel(31)->days();
        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();
        $this->assertSame(ShopperDataRequest::STATUS_COMPLETED, ShopperDataRequest::latest('id')->first()->status);
        $this->assertSame(0, KnownCustomer::where('tenant_id', $this->tenant->id)->count());
    }

    public function test_a_shop_redact_after_a_reconnect_runs_again(): void
    {
        $this->tenant->forceFill(['shopify_connected_at' => now()->subDay()])->save();
        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();

        // Before a reconnect a repeat is skipped, even long after.
        $this->travel(60)->days();
        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();
        $this->assertSame(ShopperDataRequest::STATUS_SKIPPED, ShopperDataRequest::latest('id')->first()->status);

        // The client reconnects, shoppers use the app, then the store removes the app again.
        $this->tenant->forceFill(['shopify_connected_at' => now()])->save();
        $this->travel(1)->hour();
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $this->deliver('shop/redact', ['shop_id' => 954889, 'shop_domain' => self::SHOP])->assertOk();

        $this->assertSame(ShopperDataRequest::STATUS_COMPLETED, ShopperDataRequest::latest('id')->first()->status);
        $this->assertSame(0, KnownCustomer::where('tenant_id', $this->tenant->id)->count());
    }

    public function test_a_failed_request_is_marked_and_staff_are_told(): void
    {
        $request = ShopperDataRequest::create(['tenant_id' => $this->tenant->id, 'type' => ShopperDataRequest::TYPE_ERASE_CUSTOMER, 'subject' => ['email' => 'sara@example.com']]);

        (new ProcessShopperDataRequest($request->id))->failed(new \RuntimeException('SQLSTATE: where email = sara@example.com'));

        $this->assertSame(ShopperDataRequest::STATUS_FAILED, $request->refresh()->status);
        $this->assertSame(['email' => 'sara@example.com'], $request->subject, 'Kept so staff can retry.');
        $this->assertSame('Privacy request failed', $this->staff->notifications()->sole()->data['title']);
        $this->assertNothingPersonalLogged('sara@example.com');
    }

    public function test_staff_download_an_export(): void
    {
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $this->deliver('customers/data_request', self::customerPayload())->assertOk();
        $request = ShopperDataRequest::sole();

        $this->withoutVite();
        $this->actingAs($this->staff)->get('/admin/privacy-requests')->assertOk()->assertSee('Customer data request');

        Livewire::test(ListShopperDataRequests::class)
            ->callAction(TestAction::make('download')->table($request))
            ->assertFileDownloaded("privacy-request-{$request->id}.json");
    }

    public function test_staff_retry_a_failed_request(): void
    {
        $this->seedShopper($this->tenant, 191167, 'sara@example.com', '+971500000001');
        $request = ShopperDataRequest::create(['tenant_id' => $this->tenant->id, 'type' => ShopperDataRequest::TYPE_ERASE_CUSTOMER, 'status' => ShopperDataRequest::STATUS_FAILED, 'subject' => ['customer_ids' => ['gid://shopify/Customer/191167']]]);

        $this->withoutVite();
        $this->actingAs($this->staff);

        Livewire::test(ListShopperDataRequests::class)
            ->callAction(TestAction::make('retry')->table($request));

        $this->assertSame(ShopperDataRequest::STATUS_COMPLETED, $request->refresh()->status);
        $this->assertSame(0, KnownCustomer::where('customer_id', 'gid://shopify/Customer/191167')->count());
    }

    public function test_clients_cannot_open_privacy_requests(): void
    {
        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);
        $owner = User::create(['tenant_id' => $this->tenant->id, 'name' => 'Owner', 'email' => 'owner@acme.test', 'password' => 'secret']);
        $owner->assignRole('owner');

        $this->withoutVite();
        $this->actingAs($owner)->get('/admin/privacy-requests')->assertForbidden();
    }
}
