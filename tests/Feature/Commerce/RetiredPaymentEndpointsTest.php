<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 3.13: the old wallet endpoints (no lock, no one-payment rule) and the APS hosted payment
 * page with its token charge are gone; wallets go through POST /v1/checkout/wallet-pay, APS cards
 * through the SDK (sdk-token).
 */
class RetiredPaymentEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public static function retiredEndpoints(): array
    {
        return [
            'tap apple pay' => ['/api/v1/payments/tap/apple-pay'],
            'aps apple pay' => ['/api/v1/payments/aps/apple-pay'],
            'aps apple pay session' => ['/api/v1/payments/aps/apple-pay/session'],
            'aps hosted page' => ['/api/v1/payments/aps/initialize'],
            'aps hosted page charge' => ['/api/v1/payments/aps/charge'],
        ];
    }

    #[DataProvider('retiredEndpoints')]
    public function test_the_endpoint_is_gone(string $path): void
    {
        $tenant = Tenant::create(['name' => 'Sahara Studio', 'status' => 'active']);
        Http::fake();

        $this->postJson($path, ['session_id' => 'any'], ['X-App-Key' => $tenant->app_key])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_the_openapi_docs_no_longer_list_them(): void
    {
        $paths = array_keys(json_decode(file_get_contents(storage_path('api-docs/api-docs.json')), true)['paths']);

        foreach (self::retiredEndpoints() as [$path]) {
            $this->assertNotContains(substr($path, 4), $paths);
        }

        $this->assertContains('/v1/checkout/wallet-pay', $paths);
    }
}
