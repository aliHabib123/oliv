<?php

namespace Tests\Feature\Filament;

use App\Enums\PaymentGatewayType;
use App\Filament\Guides\Guide;
use App\Filament\Pages\Setup;
use App\Filament\Pages\SetupGuides;
use App\Filament\Pages\YourApp;
use App\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use App\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 5.5: setup guides, linked next to the forms they explain, readable by the same people as
 * those forms. Screenshot places are marked until Ali adds the images.
 */
class SetupGuidesTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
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

    /** Every guide, read by staff and by a client's owner. */
    public static function guidesAndReaders(): array
    {
        $sets = [];

        foreach (Guide::cases() as $guide) {
            foreach (['staff', 'owner'] as $reader) {
                $sets["{$guide->value} as {$reader}"] = [$guide, $reader];
            }
        }

        return $sets;
    }

    #[DataProvider('guidesAndReaders')]
    public function test_each_guide_renders_with_marked_screenshot_places(Guide $guide, string $reader): void
    {
        // One user per test: the panel's session guard signs out a second user in the same test.
        $user = $reader === 'staff' ? $this->makeStaff() : $this->makeClient($this->tenant);

        $this->actingAs($user)
            ->get($guide->url())
            ->assertOk()
            ->assertSee($guide->title())
            ->assertSee('data-guide="'.$guide->value.'"', false)
            ->assertSee('Screenshot to come')
            ->assertSee('data-screenshot-placeholder', false)
            ->assertSee('All guides')
            ->assertDontSee('Oliv');
    }

    public function test_payment_guides_name_the_fields_the_payments_form_shows(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        foreach (Guide::cases() as $guide) {
            $gateway = $guide->gateway();

            if ($gateway === null) {
                continue;
            }

            $response = $this->get($guide->url())->assertOk();

            // Every credential field of the provider is explained, by the label the form shows.
            foreach (array_keys($gateway->getFieldDefinitions()) as $field) {
                $response->assertSee('<strong class="yc-guide-field">'.e($gateway->getFieldDefinitions()[$field]['label']).'</strong>', false);
            }

            if ($gateway->supportsApplePay()) {
                $response->assertSee('id="apple-pay"', false)
                    ->assertSee('certificate signing request')
                    ->assertSee(config('guides.support_email'))
                    ->assertSee(e($gateway->getApplePayFields()['apple_pay_merchant_id']['label']), false);
            }
        }

        $this->assertSame(
            ['tabby', 'tamara', 'tap', 'amazon_payment_services', 'stripe', 'paypal'],
            array_values(array_filter(array_map(fn (Guide $guide) => $guide->gateway()?->value, Guide::cases()))),
        );
    }

    public function test_a_field_the_payments_form_does_not_have_breaks_the_guide(): void
    {
        $this->expectException(ViewException::class);
        $this->expectExceptionMessage('Tabby has no Payments field "nope"');

        Blade::render('<x-guide.field gateway="tabby" name="nope" />');
    }

    public function test_the_list_shows_every_guide_by_group(): void
    {
        $response = $this->actingAs($this->makeClient($this->tenant))->get(SetupGuides::getUrl())->assertOk();

        $response->assertSeeInOrder(['Your store', 'Payments', 'Your app in the stores']);

        foreach (Guide::cases() as $guide) {
            $response->assertSee($guide->title())->assertSee('data-guide="'.$guide->value.'"', false);
        }
    }

    public function test_an_admin_reads_what_their_forms_allow(): void
    {
        $this->actingAs($this->member('admin'));

        foreach (Guide::cases() as $guide) {
            $this->get($guide->url())->assertOk();
        }
    }

    public function test_an_editor_reads_no_guide_because_they_open_none_of_these_forms(): void
    {
        $this->actingAs($this->member('editor'));

        $this->get(SetupGuides::getUrl())->assertForbidden();

        foreach (Guide::cases() as $guide) {
            $this->assertFalse($guide->canRead(), $guide->value);
            $this->get($guide->url())->assertForbidden();
        }
    }

    public function test_guests_are_sent_to_sign_in_and_unknown_guides_are_not_found(): void
    {
        $this->get(Guide::Tabby->url())->assertRedirect();

        $this->actingAs($this->makeClient($this->tenant))
            ->get(SetupGuides::getUrl(['guide' => 'telr']))
            ->assertNotFound();
    }

    public function test_the_payments_form_links_the_chosen_providers_guide(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->assertDontSee('guides?guide=')
            ->fillForm(['gateway_type' => 'tamara'])
            ->assertSee(e(Guide::Tamara->url()), false)
            ->assertSee('How to set this up')
            ->fillForm(['gateway_type' => 'tap', 'apple_pay_enabled' => true])
            ->assertSee(e(Guide::Tap->url()), false)
            ->assertSee(e(Guide::Tap->url('apple-pay')), false)
            ->assertSee('How to set up Apple Pay')
            // A provider without a guide links none.
            ->fillForm(['gateway_type' => 'stripe'])
            ->assertSee(e(Guide::Stripe->url()), false)
            ->fillForm(['gateway_type' => 'telr'])
            ->assertDontSee('guides?guide=');
    }

    public function test_the_payments_form_still_saves_with_the_guide_link(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(CreatePaymentGateway::class)
            ->fillForm([
                'gateway_type' => 'tabby',
                'config' => ['public_key' => 'pk_test_public', 'secret_key' => 'sk_test_secret'],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $gateway = PaymentGateway::where('tenant_id', $this->tenant->id)->sole();

        $this->assertSame('tabby', $gateway->gateway_type);
        $this->assertSame(['public_key' => 'pk_test_public', 'secret_key' => 'sk_test_secret'], array_intersect_key($gateway->config, array_flip(['public_key', 'secret_key'])));
    }

    public function test_payments_list_links_the_payment_guides(): void
    {
        $this->actingAs($this->makeClient($this->tenant));

        Livewire::test(ListPaymentGateways::class)
            ->assertActionVisible('setup-guides')
            ->assertSee(e(SetupGuides::getUrl().'#payments'), false);
    }

    public function test_the_home_screen_editor_links_its_guide(): void
    {
        $this->actingAs($this->makeClient($this->tenant))
            ->get('/admin/home-screen')
            ->assertOk()
            ->assertSee(e(Guide::HomeScreen->url()), false)
            ->assertSee('How to set this up');
    }

    public function test_your_app_links_the_store_account_guides_and_setup_links_the_step_guides(): void
    {
        // Card 10.11: the guides moved from the Overview to the "Your app" page's side panel.
        $this->actingAs($this->makeClient($this->tenant))
            ->get(YourApp::getUrl())
            ->assertOk()
            ->assertSee('Before we can publish your app')
            ->assertSee(e(Guide::DeveloperAccounts->url()), false)
            ->assertSee(e(Guide::Firebase->url()), false);

        // Card 8.2: the Setup list took over the Ready to publish lines and their guides.
        $this->get(Setup::getUrl())
            ->assertOk()
            ->assertSee(e(Guide::Shopify->url()), false)
            ->assertSee(e(Guide::HomeScreen->url()), false)
            ->assertSee(e(SetupGuides::getUrl().'#payments'), false);
    }

    public function test_an_editor_overview_and_your_app_have_no_guide_links(): void
    {
        $this->actingAs($this->member('editor'))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('Before we can publish your app')
            ->assertDontSee('admin/guides', false);

        $this->get(YourApp::getUrl())
            ->assertOk()
            ->assertDontSee('Before we can publish your app')
            ->assertDontSee('admin/guides', false);
    }

    public function test_a_live_app_no_longer_shows_the_store_account_guides(): void
    {
        $this->tenant->forceFill(['app_status' => 'live'])->save();

        $this->actingAs($this->makeClient($this->tenant))
            ->get(YourApp::getUrl())
            ->assertOk()
            ->assertDontSee('Before we can publish your app');
    }

    public function test_staff_client_form_links_the_guides_to_send_the_client(): void
    {
        $this->actingAs($this->makeStaff());

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertSee('Guide for the client')
            ->assertSee(e(Guide::Firebase->url()), false)
            ->assertSee(e(Guide::DeveloperAccounts->url()), false)
            ->assertSee(e(Guide::Shopify->url()), false);
    }

    public function test_the_onboarding_shopify_step_has_the_sales_channel_help(): void
    {
        config()->set('guides.shopify_channel', 'YottoCode');

        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Help connecting your store')
            ->assertSee('Products or collections don’t show in your app')
            ->assertSee('sales channel')
            ->assertSee('<strong>YottoCode</strong> sales channel', false)
            ->assertSee('data-screenshot-placeholder', false);

        $this->tenant->update(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_token']);

        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Products not showing in your app?');
    }

    public function test_every_gateway_with_a_guide_is_one_of_the_four_named_providers(): void
    {
        $this->assertSame(Guide::Tap, Guide::forGateway('tap'));
        $this->assertSame(Guide::AmazonPaymentServices, Guide::forGateway(PaymentGatewayType::AMAZON_PAYMENT_SERVICES));
        $this->assertSame(Guide::Stripe, Guide::forGateway('stripe'));
        $this->assertSame(Guide::PayPal, Guide::forGateway('paypal'));
        $this->assertNull(Guide::forGateway('telr'));
        $this->assertNull(Guide::forGateway(null));
    }
}
