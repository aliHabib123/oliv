<?php

namespace Tests\Feature;

use App\Enums\PaymentGatewayType;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Card 4.1: the APS SHA response phrase only verified the removed APS callback, so it is optional.
 */
class ApsGatewayConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sha_response_phrase_is_optional(): void
    {
        $fields = PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getFieldDefinitions();

        $this->assertFalse($fields['sha_response_phrase']['required']);
        $this->assertSame(['merchant_identifier', 'access_code', 'sha_request_phrase'], PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getRequiredFields());
    }

    public function test_a_gateway_without_a_sha_response_phrase_is_fully_configured(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);

        $gateway = PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'gateway_type' => 'amazon_payment_services',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req'],
        ]);

        $this->assertTrue($gateway->hasValidConfig());
    }
}
