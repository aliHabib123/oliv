<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.11: the deploy forgets every client's cached /v1/payment-settings, which may hold
 * credentials that are no longer public, and nothing else.
 */
class ForgetCachedPaymentSettingsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_07_100000_forget_cached_payment_settings.php';

    public function test_every_clients_cached_payment_settings_are_forgotten_and_nothing_else(): void
    {
        $tenants = collect(['Acme', 'Bravo', 'Cedar'])->map(fn ($name) => Tenant::create(['name' => $name, 'status' => 'active']));
        foreach ($tenants as $tenant) {
            Cache::put("payment_settings:{$tenant->id}", ['payment_methods' => [['type' => 'tamara', 'config' => ['api_token' => 'leaked']]]], 300);
        }
        Cache::put('app_config:'.$tenants[0]->id, 'kept', 300);
        Cache::put('payment_settings:unrelated', 'kept', 300);

        $migration = require base_path(self::MIGRATION);
        $migration->up();

        foreach ($tenants as $tenant) {
            $this->assertNull(Cache::get("payment_settings:{$tenant->id}"));
        }
        $this->assertSame('kept', Cache::get('app_config:'.$tenants[0]->id));
        $this->assertSame('kept', Cache::get('payment_settings:unrelated'));

        $migration->up();
        $migration->down();
        $this->assertSame('kept', Cache::get('payment_settings:unrelated'));
    }

    public function test_the_next_request_rebuilds_payment_settings_without_the_secret(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $store);
        PaymentGateway::create(['tenant_id' => $tenant->id, 'gateway_type' => 'tamara', 'is_enabled' => true, 'config' => ['api_token' => 'tamara-secret']]);
        Cache::put("payment_settings:{$tenant->id}", ['payment_methods' => [['type' => 'tamara', 'config' => ['api_token' => 'tamara-secret']]]], 300);

        (require base_path(self::MIGRATION))->up();

        $body = $this->getJson('/api/v1/payment-settings', ['X-App-Key' => $tenant->app_key])->assertOk()->getContent();
        $this->assertStringNotContainsString('tamara-secret', $body);
        $this->assertStringContainsString('"type":"tamara"', $body);
    }
}
