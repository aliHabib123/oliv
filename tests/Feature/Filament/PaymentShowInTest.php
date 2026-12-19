<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Models\CountrySettings;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 9.5: "Show in" on each payment provider: all countries, only some, or all except some, picked
 * from the client's countries. The currencies a provider usually takes only warn, never block.
 */
class PaymentShowInTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const TABBY_WARNING = 'Tabby usually doesn&#039;t support USD or EUR — check your Tabby account.';

    private Tenant $tenant;

    private PaymentGateway $tabby;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create(['name' => 'Maison Nour', 'status' => 'active']);
        CountrySettings::saveFor($this->tenant, [
            'store_countries' => [
                ['code' => 'AE', 'name' => ['en' => 'United Arab Emirates'], 'currency' => 'AED', 'currency_symbol' => 'د.إ'],
                ['code' => 'SA', 'name' => ['en' => 'Saudi Arabia'], 'currency' => 'SAR', 'currency_symbol' => 'ر.س'],
                ['code' => 'LB', 'name' => ['en' => 'Lebanon'], 'currency' => 'USD', 'currency_symbol' => '$'],
                ['code' => 'DE', 'name' => ['en' => 'Germany'], 'currency' => 'EUR', 'currency_symbol' => '€'],
                ['code' => 'FR', 'name' => ['en' => 'France'], 'currency' => 'EUR', 'currency_symbol' => '€'],
            ],
            'store_default_country' => 'AE',
            'offered_countries' => ['AE', 'SA', 'LB', 'DE'],
        ]);
        $this->tabby = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['public_key' => 'pk_tabby', 'secret_key' => 'sk_tabby', 'merchant_code' => 'MC1'],
        ]);
    }

    private function member(string $role): User
    {
        $user = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => Str::random(8).'@'.$role.'.test',
            'password' => 'secret',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function edit(?PaymentGateway $gateway = null): Testable
    {
        return Livewire::test(EditPaymentGateway::class, ['record' => ($gateway ?? $this->tabby)->getRouteKey()]);
    }

    public function test_a_provider_is_shown_in_all_countries_by_default(): void
    {
        $this->assertSame(PaymentGateway::SHOW_IN_ALL, $this->tabby->fresh()->show_in);
        $this->actingAs($this->member('admin'));

        $this->get("/admin/payment-gateways/{$this->tabby->id}/edit")
            ->assertOk()
            ->assertSee('Show in')
            ->assertSee('All countries')
            ->assertSee('Only these countries')
            ->assertSee('All countries except');

        $this->edit()->assertSet('data.show_in', PaymentGateway::SHOW_IN_ALL)->assertFormFieldIsHidden('show_in_countries');
    }

    public function test_only_these_countries_picks_from_the_clients_countries(): void
    {
        $this->actingAs($this->member('admin'));
        Cache::put("payment_settings:{$this->tenant->id}", ['stale' => true], 300);

        $this->edit()
            ->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)
            ->assertFormFieldIsVisible('show_in_countries')
            ->assertSee('Countries where it&#039;s shown', false)
            ->assertSee('United Arab Emirates (AED)')
            ->assertSee('Lebanon (USD)')
            // France is a store country the client doesn't offer.
            ->assertDontSee('France')
            ->set('data.show_in_countries', ['AE', 'SA'])
            ->call('save')
            ->assertHasNoFormErrors();

        $tabby = $this->tabby->fresh();
        $this->assertSame(PaymentGateway::SHOW_IN_ONLY, $tabby->show_in);
        $this->assertSame(['AE', 'SA'], $tabby->show_in_countries);
        $this->assertNull(Cache::get("payment_settings:{$this->tenant->id}"));
    }

    public function test_all_except_hides_it_in_the_picked_countries(): void
    {
        $this->tabby->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE', 'SA']]);
        $this->actingAs($this->member('owner'));

        $this->edit()
            ->assertSet('data.show_in_countries', ['AE', 'SA'])
            // The same list would mean the opposite: it starts again.
            ->set('data.show_in', PaymentGateway::SHOW_IN_EXCEPT)
            ->assertSet('data.show_in_countries', [])
            ->assertSee('Countries where it&#039;s hidden', false)
            ->set('data.show_in_countries', ['DE', 'LB'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(PaymentGateway::SHOW_IN_EXCEPT, $this->tabby->fresh()->show_in);
        $this->assertSame(['DE', 'LB'], $this->tabby->fresh()->show_in_countries);

        // Back to all countries: the list goes.
        $this->edit()->set('data.show_in', PaymentGateway::SHOW_IN_ALL)->call('save')->assertHasNoFormErrors();
        $this->assertSame(PaymentGateway::SHOW_IN_ALL, $this->tabby->fresh()->show_in);
        $this->assertNull($this->tabby->fresh()->show_in_countries);
    }

    public function test_a_list_needs_at_least_one_offered_country(): void
    {
        $this->actingAs($this->member('admin'));

        $this->edit()
            ->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)
            ->set('data.show_in_countries', [])
            ->call('save')
            ->assertHasFormErrors(['show_in_countries' => 'required']);

        $this->edit()
            ->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)
            ->set('data.show_in_countries', ['FR'])
            ->call('save')
            ->assertHasFormErrors(['show_in_countries']);

        $this->edit()->set('data.show_in', 'nowhere')->call('save')->assertHasFormErrors(['show_in']);

        $this->assertSame(PaymentGateway::SHOW_IN_ALL, $this->tabby->fresh()->show_in);
    }

    public function test_a_country_the_client_stopped_offering_is_ignored_and_dropped_on_save(): void
    {
        $this->tabby->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE', 'FR']]);
        $this->actingAs($this->member('admin'));

        $this->edit()->assertSet('data.show_in_countries', ['AE'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['AE'], $this->tabby->fresh()->show_in_countries);
    }

    public function test_the_currency_warning_shows_but_does_not_block(): void
    {
        $this->actingAs($this->member('admin'));

        // Shown everywhere: Lebanon pays in dollars and Germany in euros (store order), which Tabby usually doesn't take.
        $this->get("/admin/payment-gateways/{$this->tabby->id}/edit")->assertOk()->assertSee(self::TABBY_WARNING, false);

        $this->edit()
            ->assertSee(self::TABBY_WARNING, false)
            ->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)
            ->set('data.show_in_countries', ['AE', 'DE'])
            ->assertSee('Tabby usually doesn&#039;t support EUR — check your Tabby account.', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['AE', 'DE'], $this->tabby->fresh()->show_in_countries);

        $this->edit()
            ->set('data.show_in_countries', ['AE', 'SA'])
            ->assertDontSee('usually doesn&#039;t support', false)
            ->set('data.show_in', PaymentGateway::SHOW_IN_EXCEPT)
            ->set('data.show_in_countries', ['DE', 'LB'])
            ->assertDontSee('usually doesn&#039;t support', false);

        // Stripe takes any currency: no warning.
        $stripe = PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'stripe', 'is_enabled' => true, 'config' => ['publishable_key' => 'pk', 'secret_key' => 'sk']]);
        $this->edit($stripe)->assertDontSee('usually doesn&#039;t support', false);
    }

    public function test_a_new_provider_starts_on_all_countries(): void
    {
        $this->actingAs($this->member('owner'));
        Cache::put("payment_settings:{$this->tenant->id}", ['stale' => true], 300);

        Livewire::test(CreatePaymentGateway::class)
            ->set('data.gateway_type', 'tamara')
            ->assertSet('data.show_in', PaymentGateway::SHOW_IN_ALL)
            ->set('data.config.api_token', 'tamara-token')
            ->set('data.config.notification_token', 'n')
            ->set('data.config.merchant_url', 'https://acme.test')
            ->set('data.show_in', PaymentGateway::SHOW_IN_EXCEPT)
            ->set('data.show_in_countries', ['LB'])
            ->call('create')
            ->assertHasNoFormErrors();

        $tamara = PaymentGateway::where('tenant_id', $this->tenant->id)->where('gateway_type', 'tamara')->first();
        $this->assertSame(PaymentGateway::SHOW_IN_EXCEPT, $tamara->show_in);
        $this->assertSame(['LB'], $tamara->show_in_countries);
        $this->assertNull(Cache::get("payment_settings:{$this->tenant->id}"));
    }

    public function test_without_countries_read_only_all_countries_can_be_picked(): void
    {
        CountrySettings::where('tenant_id', $this->tenant->id)->delete();
        $this->actingAs($this->member('admin'));

        $this->get("/admin/payment-gateways/{$this->tabby->id}/edit")
            ->assertOk()
            ->assertSee('Your store&#039;s countries haven&#039;t been read yet.', false)
            ->assertDontSee('usually doesn&#039;t support', false);

        $this->edit()->set('data.show_in', PaymentGateway::SHOW_IN_ONLY)->call('save')->assertHasFormErrors(['show_in']);
    }

    public function test_the_list_shows_where_each_provider_is_shown(): void
    {
        $this->tabby->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE', 'SA']]);
        $this->actingAs($this->member('admin'));

        $this->get('/admin/payment-gateways')->assertOk()->assertSee('Shown in')->assertSee('Only AE, SA');
    }

    public function test_saving_or_deleting_a_provider_clears_the_apps_payment_settings(): void
    {
        $key = PaymentGateway::settingsCacheKey($this->tenant->id);
        $tamara = PaymentGateway::create(['tenant_id' => $this->tenant->id, 'gateway_type' => 'tamara', 'config' => ['api_token' => 't']]);

        Cache::put($key, ['stale' => true], 300);
        $this->tabby->update(['display_name' => 'Pay later']);
        $this->assertNull(Cache::get($key));

        Cache::put($key, ['stale' => true], 300);
        $tamara->delete();
        $this->assertNull(Cache::get($key));

        // Bulk delete on the list.
        $this->actingAs($this->member('owner'));
        Cache::put($key, ['stale' => true], 300);
        Livewire::test(ListPaymentGateways::class)->callTableBulkAction(DeleteBulkAction::class, [$this->tabby]);
        $this->assertFalse(PaymentGateway::whereKey($this->tabby->id)->exists());
        $this->assertNull(Cache::get($key));
    }

    public function test_a_provider_shown_in_none_of_the_clients_countries_is_flagged(): void
    {
        // France was picked, then the client stopped offering it: Tabby stays hidden, and is flagged.
        $this->tabby->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['FR']]);
        $owner = $this->member('owner');
        $this->actingAs($owner);

        $this->assertSame([$this->tabby->id], PaymentGateway::shownNowhere($this->tenant)->modelKeys());
        $this->get('/admin/payment-gateways')->assertOk()->assertSee('Shown in no country you sell to');
        $this->edit()->assertSee('Shown in no country you sell to: shoppers won&#039;t see this payment method.', false);

        $this->get('/admin')->assertOk()
            ->assertSee('A payment method needs your attention')
            ->assertSee('Tabby isn&#039;t shown in any of your countries.', false)
            ->assertSee("/admin/payment-gateways/{$this->tabby->id}/edit", false);
        $this->get('/admin/setup')->assertOk()->assertSee('Tabby isn&#039;t shown in any of your countries.', false);

        // "All except" every country is flagged too; a switched-off provider isn't an attention item.
        $this->tabby->update(['show_in' => PaymentGateway::SHOW_IN_EXCEPT, 'show_in_countries' => ['AE', 'SA', 'LB', 'DE']]);
        $this->assertCount(1, PaymentGateway::shownNowhere($this->tenant));
        $this->tabby->update(['is_enabled' => false]);
        $this->assertCount(0, PaymentGateway::shownNowhere($this->tenant));
        $this->get('/admin/payment-gateways')->assertSee('Shown in no country you sell to');
        $this->get('/admin')->assertDontSee('isn&#039;t shown in any of your countries', false);

        // Shown somewhere: no flag.
        $this->tabby->update(['is_enabled' => true, 'show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['AE']]);
        $this->get('/admin/payment-gateways')->assertDontSee('Shown in no country you sell to');
        $this->edit()->assertDontSee('Shown in no country you sell to');
        $this->get('/admin')->assertDontSee('isn&#039;t shown in any of your countries', false);
    }

    public function test_an_editor_sees_the_flag_without_a_link_to_payments(): void
    {
        $this->tabby->update(['show_in' => PaymentGateway::SHOW_IN_ONLY, 'show_in_countries' => ['FR']]);
        $this->actingAs($this->member('editor'));

        $this->get('/admin')->assertOk()
            ->assertSee('Tabby isn&#039;t shown in any of your countries.', false)
            ->assertDontSee("/admin/payment-gateways/{$this->tabby->id}/edit", false);
    }
}
