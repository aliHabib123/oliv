<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyShopifyWebhook;
use App\Models\CheckoutEvent;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 3.8: every inbound Shopify webhook is checked against X-Shopify-Hmac-Sha256 (base64
 * HMAC-SHA256 of the raw body with the Shopify app's client secret) before anything else, and
 * fails closed. The client comes from X-Shopify-Shop-Domain, only once the signature is valid.
 */
class ShopifyWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'shpss_test_secret';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.shopify.client_secret' => self::SECRET]);

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'shopify_shop_domain' => 'acme.myshopify.com']);

        CheckoutEvent::create([
            'tenant_id' => $this->tenant->id,
            'device_id' => 'device-1',
            'checkout_id' => 'gid://shopify/Checkout/abc123',
            'checkout_url' => 'https://acme.myshopify.com/checkouts/abc123',
            'event_type' => 'checkout_created',
        ]);
    }

    private static function sign(string $body, string $secret = self::SECRET): string
    {
        return base64_encode(hash_hmac('sha256', $body, $secret, true));
    }

    private function deliver(string $path, string $body, array $headers): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', "/api/webhooks/shopify/{$path}", [], [], [], $server, $body);
    }

    private function orderBody(): string
    {
        return json_encode(['id' => 450789469, 'checkout_id' => 'abc123', 'total_price' => '10.505']);
    }

    private function assertNotProcessed(): void
    {
        $this->assertNull(CheckoutEvent::sole()->completed_at);
    }

    public static function topics(): array
    {
        return [
            'checkouts/create' => ['checkouts/create'],
            'checkouts/update' => ['checkouts/update'],
            'orders/create' => ['orders/create'],
        ];
    }

    #[DataProvider('topics')]
    public function test_a_signed_webhook_is_processed_for_the_shop(string $topic): void
    {
        $body = $this->orderBody();

        $this->deliver($topic, $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com', 'X-Shopify-Topic' => $topic])
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    public function test_a_signed_order_marks_the_checkout_completed(): void
    {
        $body = $this->orderBody();

        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'ACME.myshopify.com'])
            ->assertOk();

        $event = CheckoutEvent::sole();
        $this->assertNotNull($event->completed_at);
        $this->assertSame('order_completed', $event->event_type);
    }

    public static function badSignatures(): array
    {
        $body = json_encode(['id' => 450789469, 'checkout_id' => 'abc123', 'total_price' => '10.505']);

        return [
            'missing' => [null],
            'empty' => [''],
            'wrong secret' => [self::sign($body, 'another-secret')],
            'other body' => [self::sign(json_encode(['id' => 1, 'checkout_id' => 'abc123']))],
            'hex instead of base64' => [hash_hmac('sha256', $body, self::SECRET)],
            'truncated' => [substr(self::sign($body), 0, 20)],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_a_missing_or_invalid_signature_is_rejected_before_processing(?string $signature): void
    {
        Log::spy();

        foreach (array_keys(self::topics()) as $topic) {
            $headers = ['X-Shopify-Shop-Domain' => 'acme.myshopify.com', 'X-Shopify-Topic' => $topic];

            if ($signature !== null) {
                $headers['X-Shopify-Hmac-Sha256'] = $signature;
            }

            $this->deliver($topic, $this->orderBody(), $headers)->assertUnauthorized();
        }

        $this->assertNotProcessed();
        Log::shouldHaveReceived('warning')->with('Shopify webhook rejected: missing or invalid signature', \Mockery::any())->times(3);
    }

    public function test_no_secret_configured_rejects_everything(): void
    {
        config(['services.shopify.client_secret' => null]);
        $body = $this->orderBody();

        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body, ''), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertUnauthorized();

        $this->assertNotProcessed();
    }

    public function test_an_app_key_does_not_stand_in_for_the_signature(): void
    {
        $this->deliver('orders/create', $this->orderBody(), ['X-App-Key' => $this->tenant->app_key, 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertUnauthorized();

        $this->assertNotProcessed();
    }

    public function test_the_shop_domain_picks_the_client_only_after_a_valid_signature(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active', 'shopify_shop_domain' => 'other.myshopify.com']);
        $body = $this->orderBody();

        // Signed, but for a shop with no matching checkout: Acme's checkout is untouched.
        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'other.myshopify.com'])
            ->assertOk();
        $this->assertNotProcessed();

        foreach (['unknown.myshopify.com', 'acme.example.com', ''] as $shop) {
            $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => $shop])
                ->assertNotFound();
        }

        $other->update(['status' => 'suspended']);
        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'other.myshopify.com'])
            ->assertNotFound();

        $this->assertNotProcessed();
    }

    /**
     * Card 3.14: a client on its own Shopify custom app signs with that app's secret, set on the
     * client by staff. Its webhooks then need that secret: the platform app's no longer speaks for it.
     */
    public function test_a_clients_own_app_secret_verifies_its_webhooks(): void
    {
        $this->tenant->update(['shopify_client_secret' => 'client-own-secret']);
        $body = $this->orderBody();

        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertNotFound();
        $this->assertNotProcessed();

        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body, 'client-own-secret'), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertOk();
        $this->assertNotNull(CheckoutEvent::sole()->completed_at);
    }

    public function test_a_clients_secret_only_signs_for_its_own_shop(): void
    {
        Tenant::create(['name' => 'Other', 'status' => 'active', 'shopify_shop_domain' => 'other.myshopify.com', 'shopify_client_secret' => 'other-secret']);
        $body = $this->orderBody();

        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body, 'other-secret'), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertUnauthorized();
        $this->assertNotProcessed();
    }

    /**
     * Card 3.14 QA: two clients on one shop domain, one with its own app secret. Each signature
     * reaches only the client it belongs to.
     */
    public function test_two_clients_on_one_shop_each_get_only_their_own_webhooks(): void
    {
        // Acme (platform app) is active; the intruder set its domain to Acme's shop and has its own secret.
        $intruder = Tenant::create(['name' => 'Intruder', 'status' => 'active', 'shopify_client_secret' => 'intruder-secret']);
        $intruder->forceFill(['shopify_shop_domain' => 'acme.myshopify.com'])->save();
        CheckoutEvent::create(['tenant_id' => $intruder->id, 'device_id' => 'device-2', 'checkout_id' => 'gid://shopify/Checkout/abc123', 'checkout_url' => 'https://x', 'event_type' => 'checkout_created']);
        $body = $this->orderBody();
        $completed = fn (Tenant $tenant) => CheckoutEvent::where('tenant_id', $tenant->id)->whereNotNull('completed_at')->count();

        // Signed with the intruder's own secret: only the intruder's data is touched.
        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body, 'intruder-secret'), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertOk();
        $this->assertSame([0, 1], [$completed($this->tenant), $completed($intruder)]);

        // Signed with the platform secret: only Acme, which has no secret of its own.
        CheckoutEvent::query()->update(['completed_at' => null]);
        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertOk();
        $this->assertSame([1, 0], [$completed($this->tenant), $completed($intruder)]);
    }

    public function test_a_clients_secret_works_without_a_platform_secret(): void
    {
        config(['services.shopify.client_secret' => null]);
        $this->tenant->update(['shopify_client_secret' => 'client-own-secret']);
        $body = $this->orderBody();

        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body, 'client-own-secret'), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertOk();
        $this->deliver('orders/create', $body, ['X-Shopify-Hmac-Sha256' => self::sign($body, ''), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'])
            ->assertUnauthorized();
    }

    /** Card 6.9: a past-due client's app works through the billing grace, and so do its shop's webhooks. */
    public function test_a_past_due_client_gets_its_webhooks_until_the_grace_ends(): void
    {
        config(['yottocode.billing_grace_days' => 7]);
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->tenant->update(['status' => 'past_due']);
        $body = $this->orderBody();
        $headers = ['X-Shopify-Hmac-Sha256' => self::sign($body), 'X-Shopify-Shop-Domain' => 'acme.myshopify.com'];

        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->deliver('orders/create', $body, $headers)->assertOk();
        $this->assertNotNull(CheckoutEvent::sole()->completed_at);

        CheckoutEvent::query()->update(['completed_at' => null]);
        Carbon::setTestNow('2026-12-18 10:00:00');
        $this->deliver('orders/create', $body, $headers)->assertNotFound();
        $this->assertNotProcessed();

        Carbon::setTestNow();
    }

    /**
     * Card 6.9: clients sharing a shop: an active one wins over one in its billing grace; between
     * clients in their grace, the one that went past due last; a client past its grace never.
     */
    public function test_a_shared_shop_picks_one_live_client_deterministically(): void
    {
        config(['yottocode.billing_grace_days' => 7]);
        $shop = fn (string $name, string $status, ?string $since) => tap(Tenant::create(['name' => $name, 'status' => $status]), function (Tenant $tenant) use ($since): void {
            $tenant->forceFill(['shopify_shop_domain' => 'shared.myshopify.com'])->save();
            Tenant::whereKey($tenant->id)->update(['past_due_since' => $since]);
        });

        Carbon::setTestNow('2026-12-10 10:00:00');
        $shop('Expired', 'past_due', '2026-12-01 10:00:00');
        $shop('Older grace', 'past_due', '2026-12-05 10:00:00');
        $newer = $shop('Newer grace', 'past_due', '2026-12-08 10:00:00');
        $live = fn () => VerifyShopifyWebhook::liveClient(Tenant::where('shopify_shop_domain', 'shared.myshopify.com')->get()->shuffle())?->id;

        $this->assertSame($newer->id, $live());

        $active = $shop('Active', 'active', null);
        $this->assertSame($active->id, $live());

        $active->update(['status' => 'suspended']);
        Carbon::setTestNow('2026-12-13 10:00:00'); // Older grace ended on the 12th.
        $this->assertSame($newer->id, $live());

        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->assertNull($live());

        Carbon::setTestNow();
    }
}
