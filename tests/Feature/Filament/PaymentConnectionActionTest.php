<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 4.2: "Test connection" on a payment provider's row and edit page shows OK or the
 * provider's error as a notification.
 */
class PaymentConnectionActionTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Mine', 'status' => 'active']);
    }

    private function tabby(string $secretKey): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['public_key' => 'pk_test_public', 'secret_key' => $secretKey],
        ]);
    }

    public function test_the_edit_page_tests_the_saved_keys_and_says_ok(): void
    {
        $gateway = $this->tabby('sk_test_portal_secret_1');
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction('testConnection')
            ->assertNotified('Connection OK');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.tabby.ai/api/v2/payments?limit=1');
    }

    public function test_the_list_row_shows_the_error_in_plain_words(): void
    {
        $gateway = $this->tabby('sk_live_portal_secret_1');
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(ListPaymentGateways::class)
            ->callAction(TestAction::make('testConnection')->table($gateway))
            ->assertNotified('Connection failed');

        Http::assertNothingSent();
    }

    public function test_providers_without_a_test_have_no_button(): void
    {
        $stripe = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'stripe',
            'config' => ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_1'],
        ]);
        $this->actingAs($this->makeStaff());

        Livewire::test(EditPaymentGateway::class, ['record' => $stripe->getRouteKey()])
            ->assertActionHidden('testConnection');
        Livewire::test(ListPaymentGateways::class)
            ->assertActionHidden(TestAction::make('testConnection')->table($stripe));
    }
}
