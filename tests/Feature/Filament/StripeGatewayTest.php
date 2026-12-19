<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Models\CountrySettings;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 10.7: a client adds Stripe with its own keys (Test Mode keys first), tests the connection
 * and picks the countries it is shown in (the app side per country: PaymentProvidersPerCountryTest).
 */
class StripeGatewayTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Maison Nour', 'status' => 'active']);
        CountrySettings::saveFor($this->tenant, [
            'store_countries' => [
                ['code' => 'AE', 'name' => ['en' => 'United Arab Emirates'], 'currency' => 'AED', 'currency_symbol' => 'د.إ'],
                ['code' => 'DE', 'name' => ['en' => 'Germany'], 'currency' => 'EUR', 'currency_symbol' => '€'],
            ],
            'store_default_country' => 'AE',
            'offered_countries' => ['AE', 'DE'],
        ]);
    }

    public function test_a_client_adds_stripe_with_test_keys_tests_it_and_shows_it_in_one_country(): void
    {
        Http::fake(['api.stripe.com/v1/payment_intents*' => Http::response(['object' => 'list', 'data' => []])]);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->fillForm([
                'gateway_type' => 'stripe',
                'is_test_mode' => true,
                'config' => ['publishable_key' => 'pk_test_maison', 'secret_key' => 'sk_test_maison_secret', 'webhook_secret' => 'whsec_maison'],
            ])
            ->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)
            ->set('data.show_in_countries', ['DE'])
            ->assertDontSee('usually doesn&#039;t support', false)
            ->call('create')
            ->assertHasNoFormErrors();

        $stripe = PaymentGateway::where('tenant_id', $this->tenant->id)->where('gateway_type', 'stripe')->sole();
        $this->assertTrue($stripe->is_test_mode);
        $this->assertSame(['DE'], $stripe->show_in_countries);
        $this->assertSame('sk_test_maison_secret', $stripe->getServerConfig()['secret_key']);
        $this->assertSame(['publishable_key' => 'pk_test_maison'], $stripe->getPublicConfig());

        Livewire::test(EditPaymentGateway::class, ['record' => $stripe->getRouteKey()])
            ->assertActionVisible('testConnection')
            ->assertActionHidden('testPayment')
            ->callAction('testConnection')
            ->assertNotified('Connection OK');

        $this->assertTrue($stripe->fresh()->passedConnectionTest());
        $this->assertTrue($stripe->isShownIn('DE'));
        $this->assertFalse($stripe->isShownIn('AE'));
    }

    public function test_the_webhook_signing_secret_is_required(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->fillForm([
                'gateway_type' => 'stripe',
                'is_test_mode' => true,
                'config' => ['publishable_key' => 'pk_test_maison', 'secret_key' => 'sk_test_maison_secret'],
            ])
            ->call('create')
            ->assertHasFormErrors(['config.webhook_secret']);

        $this->assertSame(0, PaymentGateway::count());
    }

    public function test_apple_pay_through_stripe_needs_only_the_apple_merchant_id(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->fillForm([
                'gateway_type' => 'stripe',
                'is_test_mode' => true,
                'config' => ['publishable_key' => 'pk_test_maison', 'secret_key' => 'sk_test_maison_secret', 'webhook_secret' => 'whsec_maison'],
                'apple_pay_enabled' => true,
                'google_pay_enabled' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['wallet_config.apple_pay_merchant_id'])
            ->fillForm(['wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.maison']])
            ->call('create')
            ->assertHasNoFormErrors();

        $stripe = PaymentGateway::where('tenant_id', $this->tenant->id)->where('gateway_type', 'stripe')->sole();
        $this->assertSame(['apple_pay_merchant_id' => 'merchant.com.maison'], $stripe->getPublicWalletConfig());
    }
}
