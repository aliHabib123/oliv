<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentGatewayResource;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Filament\Resources\PaymentGatewayResource\Pages\TestPayment;
use App\Models\PaymentGateway;
use App\Models\PaymentTestRun;
use App\Models\Tenant;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 5.2: "Test payment" on a sandbox provider's row and edit page creates the payment and opens
 * its status page, which client and staff can load and refresh; other clients cannot.
 */
class PaymentTestPaymentActionTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Mine', 'status' => 'active']);

        // setUpPortal() fakes every request with an empty answer; these tests need Tabby's.
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([
            'api.tabby.ai/api/v2/checkout' => Http::response([
                'payment' => ['id' => 'tabby-pay-1'],
                'configuration' => ['available_products' => ['installments' => [['web_url' => 'https://checkout.tabby.ai/pay/1']]]],
            ]),
            'api.tabby.ai/api/v2/payments/*' => Http::response(['status' => 'CREATED']),
        ]);
    }

    private function gateway(string $type = 'tabby', bool $testMode = true, array $config = ['public_key' => 'pk_test_1', 'secret_key' => 'sk_test_portal_1']): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => $testMode,
            'config' => $config,
        ]);
    }

    private function statusUrl(PaymentTestRun $run): string
    {
        return PaymentGatewayResource::getUrl('test-payment', ['record' => $run->payment_gateway_id, 'run' => $run->uuid]);
    }

    public function test_a_client_creates_a_test_payment_and_lands_on_its_status_page(): void
    {
        $gateway = $this->gateway();
        $this->actingAs($this->makeClient($this->tenant));

        $page = Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
            ->callAction('testPayment', ['currency' => 'SAR']);

        $run = PaymentTestRun::sole();
        $page->assertRedirect($this->statusUrl($run));
        $this->assertSame('SAR', $run->currency);
        $this->assertSame(PaymentTestRun::STATUS_WAITING, $run->status);

        $this->get($this->statusUrl($run))
            ->assertOk()
            ->assertSee('Open payment page')
            ->assertSee('https://checkout.tabby.ai/pay/1')
            ->assertSee('wire:poll', false);
    }

    public function test_staff_start_it_from_the_list_row_and_can_check_now(): void
    {
        $gateway = $this->gateway();
        $this->actingAs($this->makeStaff());

        Livewire::test(ListPaymentGateways::class)
            ->callAction(TestAction::make('testPayment')->table($gateway), ['currency' => 'AED']);

        $run = PaymentTestRun::sole();
        $this->get($this->statusUrl($run))->assertOk()->assertSee('Webhook from Tabby');

        Livewire::test(TestPayment::class, ['record' => $gateway->getRouteKey(), 'run' => $run->uuid])
            ->call('checkNow')
            ->assertSee('Waiting');

        $this->assertNotNull($run->fresh()->checked_at);
    }

    public function test_the_button_is_hidden_in_live_mode_and_for_providers_without_a_hosted_test(): void
    {
        $live = $this->gateway(testMode: false, config: ['public_key' => 'pk_1', 'secret_key' => 'sk_live_1']);
        $stripe = $this->gateway('stripe', config: ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_1']);
        $this->actingAs($this->makeStaff());

        foreach ([$live, $stripe] as $gateway) {
            Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()])
                ->assertActionHidden('testPayment');
            Livewire::test(ListPaymentGateways::class)
                ->assertActionHidden(TestAction::make('testPayment')->table($gateway));
        }
    }

    private function apsRun(): PaymentTestRun
    {
        $aps = $this->gateway('amazon_payment_services', config: ['merchant_identifier' => 'm1', 'access_code' => 'aps-access-1', 'sha_request_phrase' => 'req-phrase-1', 'sha_type' => 'SHA-256']);

        return PaymentTestRun::create(['tenant_id' => $this->tenant->id, 'payment_gateway_id' => $aps->id, 'gateway_type' => 'amazon_payment_services', 'amount' => '10.00', 'currency' => 'AED', 'status' => PaymentTestRun::STATUS_WAITING]);
    }

    public function test_another_clients_user_cannot_see_the_status_page(): void
    {
        $run = $this->apsRun();
        $this->actingAs($this->makeClient(Tenant::create(['name' => 'Other', 'status' => 'active'])));

        $this->get($this->statusUrl($run))->assertNotFound();
    }

    public function test_another_clients_user_cannot_open_the_aps_form(): void
    {
        $run = $this->apsRun();
        $this->actingAs($this->makeClient(Tenant::create(['name' => 'Other', 'status' => 'active'])));

        $this->get(route('payments.test-run.open', ['run' => $run]))->assertForbidden();
    }

    public function test_the_client_opens_the_aps_payment_page_through_a_signed_form(): void
    {
        $run = $this->apsRun();
        $this->actingAs($this->makeClient($this->tenant));

        $this->get($this->statusUrl($run))->assertOk()->assertSee(route('payments.test-run.open', ['run' => $run]));
        $this->get(route('payments.test-run.open', ['run' => $run]))
            ->assertOk()
            ->assertSee('https://sbcheckout.payfort.com/FortAPI/paymentPage')
            ->assertSee($run->merchant_reference);
    }

    public function test_the_aps_form_is_gone_once_the_gateway_leaves_test_mode(): void
    {
        $run = $this->apsRun();
        $run->gateway->update(['is_test_mode' => false]);
        $this->actingAs($this->makeClient($this->tenant));

        $this->get(route('payments.test-run.open', ['run' => $run]))->assertNotFound();
    }
}
