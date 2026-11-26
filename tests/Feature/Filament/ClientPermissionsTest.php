<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CardBrandResource\Pages\EditCardBrand;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Resources\TenantResource\Pages\ListTenants;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\CardBrand;
use App\Models\Tenant;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 2.3 QA: a client's owner could reactivate a suspended client, change its Shopify
 * secrets, and delete the client or co-owners through bulk actions (no policies, so Filament
 * allowed every bulk action). TenantPolicy and UserPolicy now drive single and bulk actions.
 */
class ClientPermissionsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create([
            'name' => 'Mine',
            'status' => 'suspended',
            'shopify_shop_domain' => 'mine.myshopify.com',
            'shopify_storefront_token' => 'storefront-secret-123',
            'shopify_client_secret' => 'client-secret-456',
            'shopify_admin_token' => 'admin-token-789',
            'shopify_admin_refresh_token' => 'refresh-token-000',
        ]);
    }

    private function bulkDelete(): TestAction
    {
        return TestAction::make('delete')->table()->bulk();
    }

    // ---------- Clients ----------

    public function test_owner_cannot_see_or_change_status_or_shopify_secrets(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        $this->get("/admin/clients/{$this->tenant->id}/edit")
            ->assertOk()
            ->assertDontSee('storefront-secret-123')
            ->assertDontSee('client-secret-456')
            ->assertDontSee('admin-token-789')
            ->assertDontSee('refresh-token-000')
            ->assertSee('managed by YottoCode');

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertFormFieldHidden('status')
            ->assertFormFieldHidden('shopify_storefront_token')
            ->assertFormFieldHidden('shopify_admin_token')
            ->assertFormFieldHidden('shopify_client_secret')
            ->fillForm(['name' => 'Mine renamed'])
            ->set('data.status', 'active')
            ->set('data.shopify_client_secret', 'hijacked')
            ->set('data.shopify_storefront_token', 'hijacked')
            ->call('save')
            ->assertHasNoFormErrors();

        $tenant = $this->tenant->fresh();

        $this->assertSame('Mine renamed', $tenant->name, 'Owners still edit what they may.');
        $this->assertSame('suspended', $tenant->status);
        $this->assertSame('client-secret-456', $tenant->shopify_client_secret);
        $this->assertSame('storefront-secret-123', $tenant->shopify_storefront_token);
    }

    /**
     * Card 3.14 QA: the shop domain decides which client a signed Shopify webhook (shop/redact
     * included) applies to, so only staff change it.
     */
    public function test_owner_cannot_change_the_shop_domain(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertFormFieldDisabled('shopify_shop_domain')
            ->set('data.shopify_shop_domain', 'victim.myshopify.com')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('mine.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
    }

    public function test_no_two_active_clients_share_a_shop_domain(): void
    {
        Tenant::create(['name' => 'Victim', 'status' => 'active', 'shopify_shop_domain' => 'victim.myshopify.com']);
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->fillForm(['status' => 'active', 'shopify_shop_domain' => 'Victim.myshopify.com'])
            ->call('save')
            ->assertHasFormErrors(['shopify_shop_domain']);
        $this->assertSame('mine.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);

        // Staff can still save a suspended client on the domain, e.g. while untangling a duplicate.
        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->fillForm(['status' => 'suspended', 'shopify_shop_domain' => 'victim.myshopify.com'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('victim.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
    }

    public function test_owner_cannot_delete_their_client(): void
    {
        $owner = $this->makeClient($this->tenant);
        $this->actingAs($owner);

        $this->assertFalse($owner->can('delete', $this->tenant));
        $this->assertFalse($owner->can('deleteAny', Tenant::class));

        Livewire::test(ListTenants::class)
            ->assertCanSeeTableRecords([$this->tenant])
            ->assertActionHidden($this->bulkDelete())
            ->selectTableRecords([$this->tenant->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertModelExists($this->tenant);
    }

    public function test_staff_change_status_and_secrets_and_delete_clients(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $staff = $this->makeStaff();
        $this->actingAs($staff);

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertFormFieldVisible('status')
            ->assertFormFieldVisible('shopify_client_secret')
            ->fillForm(['status' => 'active', 'shopify_client_secret' => 'rotated'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('active', $this->tenant->fresh()->status);
        $this->assertSame('rotated', $this->tenant->fresh()->shopify_client_secret);
        $this->assertTrue($staff->can('delete', $this->tenant));

        Livewire::test(ListTenants::class)
            ->selectTableRecords([$this->tenant->getKey(), $other->getKey()])
            ->callAction($this->bulkDelete());

        $this->assertModelMissing($this->tenant);
        $this->assertModelMissing($other);
    }

    public function test_client_cannot_open_another_clients_record(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $owner = $this->makeClient($this->tenant);

        $this->assertFalse($owner->can('update', $other));
        $this->assertFalse($owner->can('view', $other));
        $this->assertTrue($owner->can('update', $this->tenant));

        $this->actingAs($owner)->get("/admin/clients/{$other->id}/edit")->assertNotFound();
    }

    // ---------- Users ----------

    public function test_owner_cannot_bulk_delete_users(): void
    {
        $owner = $this->makeClient($this->tenant);
        $coOwner = $this->makeClient($this->tenant);

        $this->actingAs($owner);

        $this->assertFalse($owner->can('delete', $coOwner));
        $this->assertFalse($owner->can('deleteAny', User::class));
        $this->assertTrue($owner->can('update', $coOwner));

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$owner, $coOwner])
            ->assertActionHidden($this->bulkDelete())
            ->selectTableRecords([$coOwner->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction');

        $this->assertModelExists($coOwner);
    }

    public function test_staff_can_bulk_delete_users(): void
    {
        $owner = $this->makeClient($this->tenant);

        $this->actingAs($this->makeStaff());

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$owner->getKey()])
            ->callAction($this->bulkDelete());

        $this->assertModelMissing($owner);
    }

    // ---------- Card brands ----------

    public function test_duplicate_check_uses_the_brands_client_when_staff_edit(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);

        $visa = CardBrand::create(['tenant_id' => $this->tenant->id, 'name' => 'Visa', 'slug' => 'visa', 'is_enabled' => true]);
        CardBrand::create(['tenant_id' => $this->tenant->id, 'name' => 'Mada', 'slug' => 'mada', 'is_enabled' => true]);
        CardBrand::create(['tenant_id' => $other->id, 'name' => 'Amex', 'slug' => 'amex', 'is_enabled' => true]);

        $this->actingAs($this->makeStaff());

        // Same client already has mada: rejected.
        Livewire::test(EditCardBrand::class, ['record' => $visa->getRouteKey()])
            ->fillForm(['slug' => 'mada'])
            ->call('save')
            ->assertHasFormErrors(['slug' => 'unique']);

        // Only another client has amex: allowed.
        Livewire::test(EditCardBrand::class, ['record' => $visa->getRouteKey()])
            ->fillForm(['slug' => 'amex'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('amex', $visa->fresh()->slug);
    }
}
