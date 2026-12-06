<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CardBrandResource\Pages\EditCardBrand;
use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Models\CardBrand;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card S1, item 4: a client's editor could open Payments and Card brands and read the PSP
 * secret keys. Only staff and the client's owner or admin reach them now.
 */
class PaymentSettingsAccessTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private PaymentGateway $gateway;

    private CardBrand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create(['name' => 'Mine', 'status' => 'active']);
        $this->gateway = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_live_very_secret_123'],
        ]);
        $this->brand = CardBrand::create(['tenant_id' => $this->tenant->id, 'name' => 'Visa', 'slug' => 'visa', 'is_enabled' => true]);
    }

    private function member(string $role, ?Tenant $tenant = null): User
    {
        $user = User::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'name' => ucfirst($role),
            'email' => Str::random(8).'@'.$role.'.test',
            'password' => 'secret',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function pages(): array
    {
        return [
            '/admin/payment-gateways',
            '/admin/payment-gateways/create',
            "/admin/payment-gateways/{$this->gateway->id}/edit",
            '/admin/card-brands',
            '/admin/card-brands/create',
            "/admin/card-brands/{$this->brand->id}/edit",
        ];
    }

    public function test_editor_gets_403_on_payments_and_card_brands(): void
    {
        $editor = $this->member('editor');
        $this->actingAs($editor);

        foreach ($this->pages() as $url) {
            $this->get($url)->assertForbidden()->assertDontSee('sk_live_very_secret_123');
        }

        $this->assertFalse($editor->can('viewAny', PaymentGateway::class));
        $this->assertFalse($editor->can('update', $this->gateway));
        $this->assertFalse($editor->can('viewAny', CardBrand::class));
        $this->assertFalse($editor->can('update', $this->brand));

        Livewire::test(EditPaymentGateway::class, ['record' => $this->gateway->getRouteKey()])->assertForbidden();
        Livewire::test(CreatePaymentGateway::class)->assertForbidden();
        Livewire::test(EditCardBrand::class, ['record' => $this->brand->getRouteKey()])->assertForbidden();
    }

    public function test_editor_does_not_see_them_in_the_sidebar(): void
    {
        $sidebar = $this->sidebar($this->actingAs($this->member('editor'))->get('/admin')->assertOk());

        $this->assertNotContains('Payments', $sidebar);
        $this->assertNotContains('Card brands', $sidebar);
    }

    public static function managers(): array
    {
        return [['owner'], ['admin']];
    }

    #[DataProvider('managers')]
    public function test_owner_and_admin_keep_access(string $role): void
    {
        $user = $this->member($role);
        $this->actingAs($user);

        foreach ($this->pages() as $url) {
            // Card 6.4: adding a provider means entering its secret keys, which only the owner may.
            $this->get($url)->assertStatus($role === 'admin' && $url === '/admin/payment-gateways/create' ? 403 : 200);
        }

        $this->assertContains('Payments', $this->sidebar($this->get('/admin')));
        $this->assertTrue($user->can('update', $this->gateway));
        $this->assertTrue($user->can('update', $this->brand));
    }

    public function test_owner_of_another_client_cannot_open_these_records(): void
    {
        $owner = $this->member('owner', Tenant::create(['name' => 'Other', 'status' => 'active']));
        $this->actingAs($owner);

        $this->get("/admin/payment-gateways/{$this->gateway->id}/edit")->assertNotFound();
        $this->get("/admin/card-brands/{$this->brand->id}/edit")->assertNotFound();
        $this->assertFalse($owner->can('update', $this->gateway));
        $this->assertFalse($owner->can('update', $this->brand));
    }

    public function test_staff_keep_access(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/payment-gateways')->assertOk();
        $this->get("/admin/payment-gateways/{$this->gateway->id}/edit")->assertOk();
        $this->get('/admin/card-brands')->assertOk();
        $this->get("/admin/card-brands/{$this->brand->id}/edit")->assertOk();
    }
}
