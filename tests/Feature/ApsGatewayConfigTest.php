<?php

namespace Tests\Feature;

use App\Enums\PaymentGatewayType;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Services\Payment\PaymentConnectionTester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 6.3: APS has no SHA response phrase field; a phrase left in a saved config is ignored.
 */
class ApsGatewayConfigTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
    }

    private function gateway(array $config): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'amazon_payment_services',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => $config,
        ]);
    }

    public function test_aps_has_no_sha_response_phrase_field(): void
    {
        $type = PaymentGatewayType::AMAZON_PAYMENT_SERVICES;

        $this->assertSame(['merchant_identifier', 'access_code', 'sha_request_phrase', 'sha_type'], array_keys($type->getFieldDefinitions()));
        $this->assertSame(['merchant_identifier', 'access_code', 'sha_request_phrase'], $type->getRequiredFields());
    }

    public function test_a_gateway_without_a_sha_response_phrase_is_fully_configured(): void
    {
        $gateway = $this->gateway(['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req']);

        $this->assertTrue($gateway->hasValidConfig());
    }

    public function test_a_saved_sha_response_phrase_is_ignored_and_never_exposed(): void
    {
        $gateway = $this->gateway(['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'old-response-phrase']);

        $this->assertTrue($gateway->hasValidConfig());
        $this->assertSame(['merchant_identifier' => 'merchant'], $gateway->getPublicConfig());

        Http::fake(['sbcheckout.payfort.com/*' => Http::response(['response_code' => '12036', 'response_message' => 'Order not found'])]);

        $result = app(PaymentConnectionTester::class)->test($gateway);
        $this->assertTrue($result->ok, $result->message);
        Http::assertSent(function (Request $request) {
            $signed = collect($request->data())->except('signature')->sortKeys()->map(fn ($value, $key) => "{$key}={$value}")->implode('');

            return $request->data()['signature'] === hash('sha256', 'req'.$signed.'req')
                && ! str_contains($request->body(), 'old-response-phrase');
        });
    }

    public function test_the_edit_page_opens_and_saves_a_gateway_with_a_leftover_response_phrase(): void
    {
        $gateway = $this->gateway(['merchant_identifier' => 'merchant', 'access_code' => 'access', 'sha_request_phrase' => 'req', 'sha_response_phrase' => 'old-response-phrase']);
        $this->setUpPortal();
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->assertOk()
            ->assertDontSee('old-response-phrase')
            ->assertDontSee('SHA Response Phrase')
            ->fillForm(['config.merchant_identifier' => 'merchant-2'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('merchant-2', $gateway->fresh()->getServerConfig()['merchant_identifier']);
    }
}
