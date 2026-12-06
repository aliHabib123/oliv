<?php

namespace Tests\Feature\Filament;

use App\Enums\PaymentGatewayType;
use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 6.2: Stripe, PayPal and Telr can't be added any more (they have no "Test connection");
 * gateways already saved with them keep working and stay editable.
 */
class PaymentProviderChoiceTest extends TestCase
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

    /** @return array<string, array{string, array<string, string>}> */
    public static function hiddenProviders(): array
    {
        return [
            'stripe' => ['stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_1']],
            'paypal' => ['paypal', ['client_id' => 'client-1', 'client_secret' => 'secret-1']],
            'telr' => ['telr', ['store_id' => 'store-1', 'auth_key' => 'auth-1']],
        ];
    }

    private function existing(string $type, array $config): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => $config,
        ]);
    }

    public function test_adding_a_provider_offers_only_the_ones_with_a_test_connection(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->assertOk()
            ->assertFormFieldExists('gateway_type', function (Select $field): bool {
                $this->assertSame(
                    ['tabby' => 'Tabby', 'tamara' => 'Tamara', 'amazon_payment_services' => 'Amazon Payment Services', 'tap' => 'Tap Payments'],
                    $field->getOptions(),
                );

                return true;
            });
    }

    #[DataProvider('hiddenProviders')]
    public function test_a_hidden_provider_cannot_be_added(string $type, array $config): void
    {
        $this->assertFalse(PaymentGatewayType::from($type)->canBeAdded());
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->fillForm(['gateway_type' => $type, 'config' => $config])
            ->call('create')
            ->assertHasFormErrors(['gateway_type']);

        $this->assertSame(0, PaymentGateway::count());
    }

    #[DataProvider('hiddenProviders')]
    public function test_an_existing_hidden_provider_stays_editable_without_a_test_connection(string $type, array $config): void
    {
        Http::fake();
        $gateway = $this->existing($type, $config);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->assertOk()
            ->assertFormSet(['gateway_type' => $type])
            ->assertFormFieldExists('gateway_type', fn (Select $field): bool => $field->getOptions()[$type] === PaymentGatewayType::from($type)->getLabel())
            ->assertActionHidden('testConnection')
            ->fillForm(['display_name' => 'Card payments'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Card payments', $gateway->fresh()->display_name);
        $this->assertSame($config, array_filter($gateway->fresh()->config), 'the saved keys are kept');

        Livewire::test(ListPaymentGateways::class)
            ->assertCanSeeTableRecords([$gateway])
            ->assertActionHidden(TestAction::make('testConnection')->table($gateway));

        Http::assertNothingSent();
    }

    /** @return array<string, array{string, array<string, string>, string}> */
    public static function providerSwaps(): array
    {
        return [
            'stripe posted as tabby' => ['stripe', ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_1'], 'tabby'],
            'tabby posted as stripe' => ['tabby', ['public_key' => 'pk_test_1', 'secret_key' => 'sk_test_1'], 'stripe'],
            'tap posted as tamara' => ['tap', ['public_key' => 'pk_test_1', 'secret_key' => 'sk_test_1'], 'tamara'],
        ];
    }

    #[DataProvider('providerSwaps')]
    public function test_editing_a_gateway_never_changes_its_provider(string $type, array $config, string $posted): void
    {
        $gateway = $this->existing($type, $config);
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->assertFormFieldIsDisabled('gateway_type')
            ->set('data.gateway_type', $posted)
            ->set('data.display_name', 'Renamed')
            ->call('save')
            ->assertHasNoFormErrors();

        $gateway->refresh();
        $this->assertSame('Renamed', $gateway->display_name, 'the rest of the form saved');
        $this->assertSame($type, $gateway->gateway_type);
        $this->assertSame($config, array_filter($gateway->config));
    }

    #[DataProvider('hiddenProviders')]
    public function test_an_existing_hidden_provider_still_reaches_the_app(string $type, array $config): void
    {
        $this->existing($type, $config);

        $types = collect($this->getJson('/api/v1/payment-settings', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json())
            ->flatten()
            ->all();

        $this->assertContains($type, $types);
    }
}
