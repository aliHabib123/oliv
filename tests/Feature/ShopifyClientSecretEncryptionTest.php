<?php

namespace Tests\Feature;

use App\Models\CheckoutEvent;
use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Card 6.3: tenants.shopify_client_secret is stored encrypted; existing plaintext values are
 * encrypted by a migration that is safe to re-run.
 */
class ShopifyClientSecretEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'acme.myshopify.com';

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_17_100000_encrypt_shopify_client_secret_on_tenants_table.php');
    }

    private function raw(Tenant $tenant): ?string
    {
        return DB::table('tenants')->where('id', $tenant->id)->value('shopify_client_secret');
    }

    private function storeRaw(Tenant $tenant, ?string $value): void
    {
        DB::table('tenants')->where('id', $tenant->id)->update(['shopify_client_secret' => $value]);
    }

    public function test_the_secret_round_trips_and_is_stored_encrypted(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'shopify_client_secret' => 'shpss_own_secret']);

        $this->assertSame('shpss_own_secret', $tenant->fresh()->shopify_client_secret);
        $this->assertNotSame('shpss_own_secret', $this->raw($tenant));
        $this->assertSame('shpss_own_secret', Crypt::decryptString($this->raw($tenant)));
    }

    public function test_the_column_holds_long_ciphertext(): void
    {
        $this->assertSame('text', Schema::getColumnType('tenants', 'shopify_client_secret'));

        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'shopify_client_secret' => str_repeat('s', 255)]);

        $this->assertSame(str_repeat('s', 255), $tenant->fresh()->shopify_client_secret);
    }

    public function test_the_migration_encrypts_plaintext_and_is_safe_to_rerun(): void
    {
        $plain = Tenant::create(['name' => 'Plain', 'status' => 'active']);
        $encrypted = Tenant::create(['name' => 'Encrypted', 'status' => 'active', 'shopify_client_secret' => 'already-encrypted']);
        $empty = Tenant::create(['name' => 'Empty', 'status' => 'active']);
        $none = Tenant::create(['name' => 'None', 'status' => 'active']);
        $this->storeRaw($plain, 'plain-secret');
        $this->storeRaw($empty, '');
        $ciphertext = $this->raw($encrypted);

        $this->migration()->up();

        $this->assertSame('plain-secret', $plain->fresh()->shopify_client_secret);
        $this->assertNotSame('plain-secret', $this->raw($plain));
        $this->assertSame($ciphertext, $this->raw($encrypted));
        $this->assertSame('', $this->raw($empty));
        $this->assertNull($this->raw($none));

        $once = $this->raw($plain);
        $this->migration()->up();

        $this->assertSame($once, $this->raw($plain));
        $this->assertSame('plain-secret', $plain->fresh()->shopify_client_secret);
    }

    public function test_the_migration_down_decrypts(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'shopify_client_secret' => 'own-secret']);
        $empty = Tenant::create(['name' => 'Empty', 'status' => 'active']);
        $this->storeRaw($empty, '');

        $this->migration()->down();

        $this->assertSame('own-secret', $this->raw($tenant));
        $this->assertSame('', $this->raw($empty));

        $this->migration()->up();

        $this->assertSame('own-secret', $tenant->fresh()->shopify_client_secret);
    }

    public function test_a_webhook_signed_with_the_encrypted_secret_is_verified(): void
    {
        config(['services.shopify.client_secret' => 'platform-secret']);
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'shopify_shop_domain' => self::SHOP, 'shopify_client_secret' => 'client-own-secret']);
        CheckoutEvent::create(['tenant_id' => $tenant->id, 'device_id' => 'device-1', 'checkout_id' => 'gid://shopify/Checkout/abc123', 'checkout_url' => 'https://x', 'event_type' => 'checkout_created']);
        $this->assertNotSame('client-own-secret', $this->raw($tenant));

        $body = json_encode(['id' => 450789469, 'checkout_id' => 'abc123', 'total_price' => '10.505']);
        $deliver = fn (string $secret) => $this->call('POST', '/api/webhooks/shopify/orders/create', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => self::SHOP,
        ], $body);

        $deliver($this->raw($tenant))->assertUnauthorized();
        $deliver('client-own-secret')->assertOk();
        $this->assertNotNull(CheckoutEvent::sole()->completed_at);
    }
}
