<?php

namespace Tests\Feature\Filament;

use App\Filament\Guides\Guide;
use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Models\CountrySettings;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 10.8: a client adds PayPal with its own PayPal app (Sandbox first), tests the connection and
 * picks the countries it is shown in; PayPal's currencies only warn. Nothing of it reaches the app.
 */
class PayPalGatewayTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        config(['app.url' => 'https://portal.yottocode.com']);
        $this->tenant = Tenant::create(['name' => 'Maison Nour', 'status' => 'active']);
        CountrySettings::saveFor($this->tenant, [
            'store_countries' => [
                ['code' => 'AE', 'name' => ['en' => 'United Arab Emirates'], 'currency' => 'AED', 'currency_symbol' => 'د.إ'],
                ['code' => 'US', 'name' => ['en' => 'United States'], 'currency' => 'USD', 'currency_symbol' => '$'],
            ],
            'store_default_country' => 'AE',
            'offered_countries' => ['AE', 'US'],
        ]);
    }

    public function test_a_client_adds_paypal_tests_it_and_shows_it_where_paypal_takes_the_currency(): void
    {
        // setUpPortal() fakes every request with an empty answer; PayPal's answers matter here.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'A21-token', 'expires_in' => 32400]),
            'api-m.sandbox.paypal.com/v1/notifications/webhooks/*' => Http::response([
                'id' => 'WH-1',
                'url' => 'https://portal.yottocode.com/api/webhooks/paypal',
                'event_types' => [['name' => '*']],
            ]),
        ]);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->fillForm([
                'gateway_type' => 'paypal',
                'is_test_mode' => true,
                'config' => ['client_id' => 'paypal-client-1', 'client_secret' => 'paypal-secret-1'],
            ])
            ->assertSee(e(Guide::PayPal->url()), false)
            ->assertSee('PayPal usually doesn&#039;t support AED', false)
            ->call('create')
            ->assertHasFormErrors(['config.webhook_id'])
            ->fillForm(['config' => ['client_id' => 'paypal-client-1', 'client_secret' => 'paypal-secret-1', 'webhook_id' => 'WH-1']])
            ->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)
            ->set('data.show_in_countries', ['US'])
            ->assertDontSee('usually doesn&#039;t support', false)
            ->call('create')
            ->assertHasNoFormErrors();

        $paypal = PaymentGateway::where('tenant_id', $this->tenant->id)->where('gateway_type', 'paypal')->sole();
        $this->assertSame([], $paypal->getPublicConfig());
        $this->assertTrue($paypal->isShownIn('US'));
        $this->assertFalse($paypal->isShownIn('AE'));

        Livewire::test(EditPaymentGateway::class, ['record' => $paypal->getRouteKey()])
            ->assertActionVisible('testConnection')
            ->assertActionHidden('testPayment')
            ->callAction('testConnection')
            ->assertNotified('Connection OK');

        $this->assertTrue($paypal->fresh()->passedConnectionTest());
    }

    public function test_the_guide_names_the_webhook_url_and_events(): void
    {
        $this->actingAs($this->makeClient($this->tenant))
            ->get(Guide::PayPal->url())
            ->assertOk()
            ->assertSee('https://portal.yottocode.com/api/webhooks/paypal')
            ->assertSee('CHECKOUT.ORDER.APPROVED')
            ->assertSee('PAYMENT.CAPTURE.DENIED');
    }
}
