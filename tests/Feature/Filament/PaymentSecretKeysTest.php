<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 6.4: a payment provider's secret keys (the non-public PaymentGatewayType fields) reach
 * only staff and the client's owner. A client admin edits the other settings and runs the
 * tests, but the secrets never reach the page and their saves keep the stored secrets.
 */
class PaymentSecretKeysTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const SECRET = 'sk_test_very_secret_6_4';

    private const APPLE_PAY_KEY = 'apple-pay-private-key-6-4';

    private Tenant $tenant;

    private PaymentGateway $tabby;

    private PaymentGateway $aps;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->tenant = Tenant::create(['name' => 'Mine', 'status' => 'active']);
        $this->tabby = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'tabby',
            'is_enabled' => true,
            'is_test_mode' => true,
            'config' => ['public_key' => 'pk_test_public_6_4', 'secret_key' => self::SECRET, 'merchant_code' => 'MC1'],
        ]);
        $this->aps = PaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'gateway_type' => 'amazon_payment_services',
            'is_test_mode' => true,
            'apple_pay_enabled' => true,
            'config' => ['merchant_identifier' => 'MID1', 'access_code' => 'aps-access-6-4', 'sha_request_phrase' => 'aps-phrase-6-4', 'sha_type' => 'sha256'],
            'wallet_config' => ['apple_pay_merchant_id' => 'merchant.com.mine', 'apple_pay_key' => self::APPLE_PAY_KEY],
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

    private function edit(PaymentGateway $gateway): Testable
    {
        return Livewire::test(EditPaymentGateway::class, ['record' => $gateway->getRouteKey()]);
    }

    /** Everything a component hands the browser: its rendered HTML (with the wire:snapshot) and its state. */
    private function payload(Testable $component): string
    {
        return $component->html().json_encode($component->get('data'));
    }

    public function test_admin_page_and_livewire_state_hold_no_secret(): void
    {
        $this->actingAs($this->member('admin'));

        $this->get("/admin/payment-gateways/{$this->tabby->id}/edit")
            ->assertOk()
            ->assertSee('pk_test_public_6_4')
            ->assertSee('Saved. Only the account owner can see or change it.')
            ->assertDontSee(self::SECRET);

        $this->get("/admin/payment-gateways/{$this->aps->id}/edit")
            ->assertOk()
            ->assertSee('merchant.com.mine')
            ->assertDontSee('aps-access-6-4')
            ->assertDontSee('aps-phrase-6-4')
            ->assertDontSee(self::APPLE_PAY_KEY)
            ->assertSee('Not added. Only the account owner can add it.');

        $tabby = $this->edit($this->tabby);
        $this->assertStringNotContainsString(self::SECRET, $this->payload($tabby));
        $this->assertSame('pk_test_public_6_4', $tabby->get('data.config.public_key'));
        $tabby->assertFormFieldIsDisabled('config.secret_key')->assertFormFieldIsEnabled('config.public_key');

        $aps = $this->edit($this->aps);
        foreach (['aps-access-6-4', 'aps-phrase-6-4', self::APPLE_PAY_KEY] as $secret) {
            $this->assertStringNotContainsString($secret, $this->payload($aps));
        }
    }

    public function test_admin_save_keeps_the_stored_secrets_and_cannot_set_them(): void
    {
        $this->actingAs($this->member('admin'));

        $this->edit($this->tabby)
            ->set('data.display_name', 'Pay later')
            ->set('data.config.public_key', 'pk_test_new')
            ->set('data.config.secret_key', 'sk_injected_by_admin')
            ->call('save')
            ->assertHasNoFormErrors();

        $tabby = $this->tabby->fresh();
        $this->assertSame('Pay later', $tabby->display_name);
        $this->assertEquals(['public_key' => 'pk_test_new', 'secret_key' => self::SECRET, 'merchant_code' => 'MC1'], $tabby->config);

        $this->edit($this->aps)
            ->set('data.wallet_config.apple_pay_merchant_id', 'merchant.com.new')
            ->call('save')
            ->assertHasNoFormErrors();

        $aps = $this->aps->fresh();
        $this->assertSame('aps-access-6-4', $aps->config['access_code']);
        $this->assertSame('aps-phrase-6-4', $aps->config['sha_request_phrase']);
        $this->assertSame(['apple_pay_merchant_id' => 'merchant.com.new', 'apple_pay_key' => self::APPLE_PAY_KEY], $aps->wallet_config);
    }

    public function test_admin_still_runs_test_connection_without_the_secret(): void
    {
        Http::fake(['api.tabby.ai/*' => Http::response(['payments' => []])]);
        $this->actingAs($this->member('admin'));

        $component = $this->edit($this->tabby)->callAction('testConnection')->assertNotified('Connection OK');

        $this->assertStringNotContainsString(self::SECRET, $this->payload($component));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.self::SECRET));
    }

    public function test_admin_cannot_add_a_provider(): void
    {
        $admin = $this->member('admin');
        $this->actingAs($admin);

        $this->assertFalse($admin->can('create', PaymentGateway::class));
        $this->get('/admin/payment-gateways/create')->assertForbidden();
        Livewire::test(CreatePaymentGateway::class)->assertForbidden();
        $this->assertTrue($this->member('owner')->can('create', PaymentGateway::class));
    }

    public function test_owner_sees_and_changes_the_secrets_masked_by_default(): void
    {
        $this->actingAs($this->member('owner'));

        $component = $this->edit($this->tabby)
            ->assertSet('data.config.secret_key', self::SECRET)
            ->assertFormFieldIsEnabled('config.secret_key')
            ->assertDontSee('Only the account owner');
        $this->assertStringContainsString('isPasswordRevealed: false', $component->html(), 'masked until revealed');

        $component->set('data.config.secret_key', 'sk_test_rotated')->call('save')->assertHasNoFormErrors();

        $this->assertSame('sk_test_rotated', $this->tabby->fresh()->config['secret_key']);
    }

    public function test_staff_see_and_change_the_secrets(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get("/admin/payment-gateways/{$this->aps->id}/edit")->assertOk()->assertSee(self::APPLE_PAY_KEY);

        $this->edit($this->aps)
            ->assertSet('data.config.access_code', 'aps-access-6-4')
            ->set('data.config.access_code', 'aps-access-new')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('aps-access-new', $this->aps->fresh()->config['access_code']);
        $this->assertSame(self::APPLE_PAY_KEY, $this->aps->fresh()->wallet_config['apple_pay_key']);
    }
}
