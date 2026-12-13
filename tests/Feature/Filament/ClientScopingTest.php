<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CardBrandResource\Pages\CreateCardBrand;
use App\Filament\Resources\CardBrandResource\Pages\ListCardBrands;
use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Widgets\RecentCheckoutsTable;
use App\Models\CardBrand;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * The panel has no Filament tenancy, so filament()->getTenant() is always null. Card 2.3 found
 * Payments (gateway credentials) unscoped for clients; these tests pin every client-owned
 * resource to the signed-in user's client, while staff keep seeing everything.
 */
class ClientScopingTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $mine;

    private Tenant $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->mine = Tenant::create(['name' => 'Mine', 'status' => 'active']);
        $this->other = Tenant::create(['name' => 'Other', 'status' => 'active']);
    }

    private function gateway(Tenant $tenant, string $type = 'tabby'): PaymentGateway
    {
        return PaymentGateway::create([
            'tenant_id' => $tenant->id,
            'gateway_type' => $type,
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['public_key' => 'pk_'.$tenant->id, 'secret_key' => 'sk_'.$tenant->id],
        ]);
    }

    private function cardBrand(Tenant $tenant, string $slug = 'visa'): CardBrand
    {
        return CardBrand::create(['tenant_id' => $tenant->id, 'name' => ucfirst($slug), 'slug' => $slug, 'is_enabled' => true]);
    }

    private function unlinkedOwner(): User
    {
        $user = User::create(['name' => 'Loose', 'email' => 'loose@owner.test', 'password' => 'secret']);
        $user->assignRole('owner');

        return $user;
    }

    // ---------- Payments (PaymentGatewayResource) ----------

    public function test_client_sees_only_their_own_gateways(): void
    {
        $own = $this->gateway($this->mine);
        $foreign = $this->gateway($this->other);

        $this->actingAs($this->makeClient($this->mine));

        Livewire::test(ListPaymentGateways::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$foreign]);

        $this->get("/admin/payment-gateways/{$own->id}/edit")->assertOk();
        $this->get("/admin/payment-gateways/{$foreign->id}/edit")->assertNotFound();
    }

    public function test_client_bulk_delete_never_touches_another_clients_gateway(): void
    {
        $own = $this->gateway($this->mine);
        $foreign = $this->gateway($this->other);

        $this->actingAs($this->makeClient($this->mine));

        Livewire::test(ListPaymentGateways::class)
            ->selectTableRecords([$own->getKey(), $foreign->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertModelMissing($own);
        $this->assertModelExists($foreign);
    }

    public function test_gateway_create_uses_the_clients_own_tenant_even_if_another_is_posted(): void
    {
        $this->actingAs($this->makeClient($this->mine));

        Livewire::test(CreatePaymentGateway::class)
            ->set('data.tenant_id', $this->other->id)
            ->fillForm([
                'gateway_type' => 'tabby',
                'config' => ['public_key' => 'pk_new', 'secret_key' => 'sk_new'],
            ])
            ->set('data.tenant_id', $this->other->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $gateway = PaymentGateway::sole();

        $this->assertSame($this->mine->id, $gateway->tenant_id);
        $this->assertSame(0, PaymentGateway::where('tenant_id', $this->other->id)->count());
    }

    public function test_staff_see_every_clients_gateways(): void
    {
        $own = $this->gateway($this->mine);
        $foreign = $this->gateway($this->other);

        $this->actingAs($this->makeStaff());

        Livewire::test(ListPaymentGateways::class)->assertCanSeeTableRecords([$own, $foreign]);

        $this->get("/admin/payment-gateways/{$foreign->id}/edit")->assertOk();
    }

    public function test_account_without_a_client_sees_no_gateways(): void
    {
        $this->gateway($this->mine);

        $this->actingAs($this->unlinkedOwner());

        Livewire::test(ListPaymentGateways::class)->assertCountTableRecords(0);
    }

    // ---------- Card brands (CardBrandResource) ----------

    public function test_client_sees_only_their_own_card_brands(): void
    {
        $own = $this->cardBrand($this->mine);
        $foreign = $this->cardBrand($this->other);

        $this->actingAs($this->makeClient($this->mine));

        Livewire::test(ListCardBrands::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$foreign]);

        $this->get("/admin/card-brands/{$foreign->id}/edit")->assertNotFound();
    }

    public function test_card_brand_create_uses_the_clients_own_tenant_even_if_another_is_posted(): void
    {
        $this->actingAs($this->makeClient($this->mine));

        Livewire::test(CreateCardBrand::class)
            ->fillForm(['slug' => 'mada'])
            ->set('data.tenant_id', $this->other->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($this->mine->id, CardBrand::sole()->tenant_id);
    }

    public function test_staff_see_every_clients_card_brands(): void
    {
        $own = $this->cardBrand($this->mine);
        $foreign = $this->cardBrand($this->other);

        $this->actingAs($this->makeStaff());

        Livewire::test(ListCardBrands::class)->assertCanSeeTableRecords([$own, $foreign]);
    }

    public function test_account_without_a_client_sees_no_card_brands(): void
    {
        $this->cardBrand($this->mine);

        $this->actingAs($this->unlinkedOwner());

        Livewire::test(ListCardBrands::class)->assertCountTableRecords(0);
    }

    // ---------- Users (UserResource) ----------

    public function test_owner_sees_only_their_own_clients_users(): void
    {
        $owner = $this->makeClient($this->mine);
        $foreignUser = $this->makeClient($this->other);
        $staff = $this->makeStaff();

        $this->actingAs($owner);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$owner])
            ->assertCanNotSeeTableRecords([$foreignUser, $staff]);

        $this->get("/admin/users/{$foreignUser->id}/edit")->assertNotFound();
        $this->get("/admin/users/{$staff->id}/edit")->assertNotFound();
    }

    public function test_owner_without_a_client_does_not_see_staff_accounts(): void
    {
        $staff = $this->makeStaff();

        $this->actingAs($this->unlinkedOwner());

        Livewire::test(ListUsers::class)->assertCountTableRecords(0);

        $this->get("/admin/users/{$staff->id}/edit")->assertNotFound();
    }

    public function test_staff_see_every_user(): void
    {
        $owner = $this->makeClient($this->mine);
        $foreignUser = $this->makeClient($this->other);

        $this->actingAs($this->makeStaff());

        Livewire::test(ListUsers::class)->assertCanSeeTableRecords([$owner, $foreignUser]);
    }

    // ---------- Recent checkouts widget ----------

    private function checkout(Tenant $tenant, string $id): CheckoutSession
    {
        return CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => $id,
            'status' => CheckoutSession::STATUS_PENDING,
            'amount' => 10,
            'currency' => 'AED',
            'customer_email' => $id.'@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => ['first_name' => 'Sara', 'address1' => '1 Market St', 'city' => 'Dubai', 'country_code' => 'AE'],
            'line_items' => [['variant_id' => '1', 'quantity' => 1, 'price' => 10]],
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    public function test_recent_checkouts_show_only_the_clients_own(): void
    {
        $own = $this->checkout($this->mine, 'own-checkout');
        $foreign = $this->checkout($this->other, 'foreign-checkout');

        $this->actingAs($this->makeClient($this->mine));

        Livewire::test(RecentCheckoutsTable::class)
            ->assertCanSeeTableRecords([$own])
            ->assertCanNotSeeTableRecords([$foreign]);
    }

    public function test_recent_checkouts_are_empty_for_an_account_without_a_client(): void
    {
        $this->checkout($this->mine, 'own-checkout');

        $this->actingAs($this->unlinkedOwner());

        Livewire::test(RecentCheckoutsTable::class)->assertCountTableRecords(0);
    }

    public function test_staff_see_every_recent_checkout(): void
    {
        $own = $this->checkout($this->mine, 'own-checkout');
        $foreign = $this->checkout($this->other, 'foreign-checkout');

        $this->actingAs($this->makeStaff());

        Livewire::test(RecentCheckoutsTable::class)->assertCanSeeTableRecords([$own, $foreign]);
    }
}
