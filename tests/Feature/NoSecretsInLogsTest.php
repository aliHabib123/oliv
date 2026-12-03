<?php

namespace Tests\Feature;

use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Payment\AmazonPaymentService;
use App\Services\Payment\TapService;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Shopify\ShopifyOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\Support\FakesFirebase;
use Tests\TestCase;

/**
 * Card 3.14: no token, secret, key or signature, whole or in part, is written to the logs.
 */
class NoSecretsInLogsTest extends TestCase
{
    use FakesFirebase;
    use RefreshDatabase;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = json_encode([$event->message, $event->context]);
        });
    }

    private function assertNotLogged(string ...$secrets): void
    {
        $this->assertNotSame([], $this->logged, 'Expected the call to log something.');
        $lines = implode("\n", $this->logged);

        foreach ($secrets as $secret) {
            // Prefixes too: the old Shopify log kept the first 10 characters of the token.
            $this->assertStringNotContainsString(substr($secret, 0, 8), $lines, "Part of [{$secret}] was logged.");
        }
    }

    private function checkoutSession(Tenant $tenant): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_PAYMENT_INITIATED,
            'amount' => '100.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => 'gid://shopify/ProductVariant/2001', 'quantity' => 1]],
        ]);
    }

    public function test_shopify_admin_calls_log_no_part_of_the_token(): void
    {
        ShopifyFixtures::fake();
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_0123456789abcdef']);

        app(CommerceManager::class)->forTenant($tenant)->createOrder($this->checkoutSession($tenant));

        $this->assertStringContainsString('Shopify Admin API request', implode("\n", $this->logged));
        $this->assertNotLogged('shpat_0123456789abcdef');
    }

    public function test_a_failed_storefront_token_creation_does_not_log_a_returned_token(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::response(['data' => ['storefrontAccessTokenCreate' => [
            'storefrontAccessToken' => ['accessToken' => 'sfat_9876543210fedcba'],
            'userErrors' => [['field' => ['title'], 'message' => 'Title is too long']],
        ]]])]);

        $this->assertNull(app(ShopifyOAuthService::class)->createStorefrontToken('acme.myshopify.com', 'shpat_admin_secret_token'));

        $this->assertStringContainsString('Title is too long', implode("\n", $this->logged));
        $this->assertNotLogged('sfat_9876543210fedcba', 'shpat_admin_secret_token');
    }

    public function test_a_failed_oauth_exchange_logs_shopifys_error_not_the_body(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::response(['refresh_token' => 'shprt_abcdef0123456789', 'error' => 'invalid_request'])]);

        $this->assertNull(app(ShopifyOAuthService::class)->exchangeCodeForToken('acme.myshopify.com', 'code'));

        $this->assertStringContainsString('invalid_request', implode("\n", $this->logged));
        $this->assertNotLogged('shprt_abcdef0123456789');
    }

    public function test_tap_hash_generation_logs_no_key(): void
    {
        $gateway = PaymentGateway::create(['tenant_id' => Tenant::create(['name' => 'Acme', 'status' => 'active'])->id, 'gateway_type' => 'tap', 'is_enabled' => true, 'is_test_mode' => true, 'config' => ['secret_key' => 'sk_test_secret_value', 'public_key' => 'pk_test_public_value']]);

        app(TapService::class)->generateHash('10.00', 'AED', 'ref-1', 'https://example.com/post', $gateway);

        $this->assertNotLogged('pk_test_public_value', 'sk_test_secret_value');
    }

    public function test_an_aps_error_response_is_logged_without_its_echoed_credentials(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $gateway = PaymentGateway::create(['tenant_id' => $tenant->id, 'gateway_type' => 'amazon_payment_services', 'is_enabled' => true, 'is_test_mode' => true, 'config' => [
            'merchant_identifier' => 'merchant-id', 'access_code' => 'accesscode0123456789', 'sha_request_phrase' => 'reqphrase012345', 'sha_response_phrase' => 'respphrase012345',
        ]]);
        Http::fake(['*' => Http::response(['response_code' => '00016', 'response_message' => 'Invalid card number', 'access_code' => 'accesscode0123456789', 'signature' => 'signature0123456789abcdef', 'sdk_token' => 'sdktoken0123456789'])]);

        try {
            app(AmazonPaymentService::class)->generateSdkToken($this->checkoutSession($tenant), $gateway, 'device-1');
            $this->fail('Expected a PSP error.');
        } catch (PspApiException) {
        }

        $this->assertStringContainsString('Invalid card number', implode("\n", $this->logged));
        $this->assertNotLogged('accesscode0123456789', 'signature0123456789abcdef', 'sdktoken0123456789', 'reqphrase012345');
    }

    /**
     * The pattern removed here: a slice of a credential in a log context.
     */
    public function test_no_code_logs_a_slice_of_a_credential(): void
    {
        $found = [];

        foreach (File::allFiles(app_path()) as $file) {
            if (preg_match('/(substr|Str::limit|mb_substr)\(\$\w*(token|secret|key|signature|password)\w*/i', $file->getContents())
                || preg_match('/[\'"]\w*_preview[\'"]\s*=>/', $file->getContents())) {
                $found[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $found);
    }

    /**
     * Middle parts of the service account's private key (its first characters are the PEM header).
     *
     * @return list<string>
     */
    private static function privateKeyParts(): array
    {
        $body = str_replace(["\n", '-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----'], '', self::privateKey());

        return [substr($body, 0, 16), substr($body, 200, 16), substr($body, -24, 16)];
    }

    public function test_a_refused_firebase_key_logs_no_part_of_the_key_or_the_signed_request(): void
    {
        $this->fakeFirebase();
        $this->oauthRespond = fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400);
        $tenant = $this->withFirebase(Tenant::create(['name' => 'Acme', 'status' => 'active']));

        app(FirebaseMessaging::class)->send($tenant, ['device-token-0123456789'], 'Sale', 'Today');

        $this->assertStringContainsString('Invalid JWT Signature', implode("\n", $this->logged));
        $this->assertNotLogged(...self::privateKeyParts());
        $this->assertStringNotContainsString('eyJ', implode("\n", $this->logged), 'No JWT was logged.');
    }

    public function test_fcm_errors_log_no_access_token_or_key(): void
    {
        $this->fakeFirebase();
        $tenant = $this->withFirebase(Tenant::create(['name' => 'Acme', 'status' => 'active']));

        foreach ([
            fn () => self::fcmError(401, 'THIRD_PARTY_AUTH_ERROR', 'Request had invalid authentication credentials.'),
            fn () => self::fcmError(400, 'INVALID_ARGUMENT', 'Invalid value at message.data'),
        ] as $respond) {
            $this->fcmRespond = $respond;
            app(FirebaseMessaging::class)->send($tenant, ['device-token-0123456789'], 'Sale', 'Today');
        }

        $this->assertStringContainsString('THIRD_PARTY_AUTH_ERROR', implode("\n", $this->logged));
        $this->assertStringContainsString('INVALID_ARGUMENT', implode("\n", $this->logged));
        $this->assertNotLogged('ya29.test-1', 'ya29.test-2', ...self::privateKeyParts());
        $this->assertStringNotContainsString('ya29', implode("\n", $this->logged));
    }
}
