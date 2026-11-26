<?php

namespace Tests\Feature;

use App\Models\CheckoutEvent;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
