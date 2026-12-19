<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Setup;
use App\Mail\WelcomeEmail;
use App\Models\Addon;
use App\Models\AppConfiguration;
use App\Models\Country;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use App\Support\Onboarding\OnboardingLink;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Stripe\Checkout\Session as StripeSession;
use Stripe\Subscription as StripeSubscription;
use Tests\Support\SignsStripeWebhooks;
use Tests\TestCase;

/**
 * Card 6.8, items 1-2: onboarding opens only once Stripe confirms the payment (success page and
 * webhook activate the sign-up once, whichever comes first), and a paid owner always finds their
 * way back in (welcome email with a fresh link, portal sign-in resumes the current step).
 */
class SignupPaymentFlowTest extends TestCase
{
    use RefreshDatabase;
    use SignsStripeWebhooks;

    private const WEBHOOK_SECRET = 'whsec_test';

    private Tenant $tenant;

    private Subscription $subscription;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Mail::fake();

        config()->set('services.stripe.webhook_secret', self::WEBHOOK_SECRET);
        config()->set('services.shopify.client_id', 'test-client-id');
        config()->set('services.shopify.client_secret', 'test-secret');

        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true]);
        $package = Package::create(['name' => 'YottoCode', 'description' => 'All in', 'features' => [], 'is_active' => true]);

        $this->tenant = Tenant::create(['name' => 'Acme Store', 'email' => 'owner@acme.test', 'status' => 'pending_payment']);
        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Ali Owner',
            'email' => 'owner@acme.test',
            'password' => Hash::make('secret-password'),
        ]);
        $this->owner->assignRole('owner');

        $this->subscription = Subscription::create([
            'tenant_id' => $this->tenant->id,
            'package_id' => $package->id,
            'billing_period' => 'monthly',
            'country_code' => 'AE',
            'selected_addons' => [],
            'status' => 'pending_payment',
            'subscribed_at' => now(),
        ]);
    }

    public function test_sign_up_keeps_the_clients_contact_details(): void
    {
        $this->assertSame('owner@acme.test', $this->tenant->fresh()->email);
    }

    public function test_paid_session_activates_once_and_opens_onboarding(): void
    {
        $this->stripeReturns($this->checkoutSession());

        $this->get(route('subscriptions.success', ['session_id' => 'cs_test_1']))
            ->assertOk()
            ->assertSee('Payment Successful!')
            ->assertSee('/onboarding/'.$this->tenant->id.'/shopify?expires=', false);

        $this->assertSame('active', $this->tenant->fresh()->status);
        $this->assertSame('active', $this->subscription->fresh()->status);
        $this->assertSame('sub_1', $this->subscription->fresh()->stripe_subscription_id);
        Mail::assertQueued(WelcomeEmail::class, fn (WelcomeEmail $mail) => $mail->hasTo('owner@acme.test'));

        // Reloading the page doesn't welcome the client again.
        $this->get(route('subscriptions.success', ['session_id' => 'cs_test_1']))->assertOk();
        Mail::assertQueuedCount(1);
    }

    public function test_unpaid_session_does_not_open_onboarding(): void
    {
        $this->stripeReturns($this->checkoutSession(['status' => 'open', 'payment_status' => 'unpaid']));

        $this->get(route('subscriptions.success', ['session_id' => 'cs_test_1']))
            ->assertOk()
            ->assertSee('Your payment isn\'t complete', false)
            ->assertSee(route('subscriptions.payment', ['tenant' => $this->tenant->id, 'subscription' => $this->subscription->id]))
            ->assertDontSee('/onboarding/', false);

        $this->assertSame('pending_payment', $this->tenant->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_completed_session_still_being_paid_waits_and_refreshes(): void
    {
        $this->stripeReturns($this->checkoutSession(['payment_status' => 'unpaid']));

        $this->get(route('subscriptions.success', ['session_id' => 'cs_test_1']))
            ->assertOk()
            ->assertSee('We\'re confirming your payment', false)
            ->assertSee('http-equiv="refresh"', false)
            ->assertDontSee('/onboarding/', false);

        $this->assertSame('pending_payment', $this->tenant->fresh()->status);
    }

    public function test_unknown_session_points_to_the_portal(): void
    {
        $this->mock(StripeBilling::class, fn (MockInterface $mock) => $mock->shouldReceive('checkoutSession')->andThrow(new \RuntimeException('No such session')));

        $this->get(route('subscriptions.success', ['session_id' => 'cs_nope']))
            ->assertOk()
            ->assertSee('We couldn\'t find this payment', false)
            ->assertDontSee('/onboarding/', false);
    }

    public function test_webhook_retries_and_success_page_send_one_welcome(): void
    {
        $session = $this->checkoutSession();
        $this->stripeReturns($session);

        $this->postStripeWebhook('checkout.session.completed', $session->toArray())->assertOk();
        $this->postStripeWebhook('checkout.session.completed', $session->toArray())->assertOk();
        // A second event for the same session (not just a retry) doesn't activate twice either.
        $this->postStripeWebhook('checkout.session.completed', $session->toArray(), 'evt_2')->assertOk();
        $this->get(route('subscriptions.success', ['session_id' => 'cs_test_1']))
            ->assertOk()
            ->assertSee('/onboarding/'.$this->tenant->id.'/shopify?expires=', false);

        $this->assertSame('active', $this->tenant->fresh()->status);
        Mail::assertQueuedCount(1);
    }

    public function test_webhook_for_an_unpaid_session_activates_nothing(): void
    {
        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession(['payment_status' => 'unpaid'])->toArray())->assertOk();

        $this->assertSame('pending_payment', $this->tenant->fresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_webhook_with_a_bad_signature_is_refused(): void
    {
        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession()->toArray(), secret: 'whsec_wrong')->assertStatus(400);

        $this->assertSame('pending_payment', $this->tenant->fresh()->status);
    }

    public function test_activation_records_add_ons_with_their_stripe_items(): void
    {
        $addon = Addon::create(['name' => 'Loyalty', 'description' => 'Points', 'is_active' => true]);
        $this->subscription->update(['selected_addons' => [['addon_id' => $addon->id, 'quantity' => 1]]]);

        $this->mock(StripeBilling::class, function (MockInterface $mock) use ($addon): void {
            $mock->shouldReceive('subscription')->with('sub_1')->andReturn(StripeSubscription::constructFrom([
                'id' => 'sub_1',
                'items' => ['data' => [
                    ['id' => 'si_plan', 'price' => ['product' => ['id' => 'prod_plan', 'metadata' => []]]],
                    ['id' => 'si_loyalty', 'price' => ['product' => ['id' => 'prod_loyalty', 'metadata' => ['addon_id' => (string) $addon->id]]]],
                ]],
            ]));
            $mock->shouldReceive('checkoutLineItems')->andReturn([]);
        });

        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession()->toArray())->assertOk();
        $this->postStripeWebhook('checkout.session.completed', $this->checkoutSession()->toArray(), 'evt_2')->assertOk();

        $this->assertSame(['si_loyalty'], TenantAddon::where('tenant_id', $this->tenant->id)->pluck('stripe_subscription_item_id')->all());
    }

    public static function steps(): array
    {
        return [
            'shopify show' => ['get', 'onboarding.shopify.show'],
            'shopify connect' => ['post', 'onboarding.shopify.connect'],
            'template show' => ['get', 'onboarding.template.show'],
            'template save' => ['post', 'onboarding.template.save'],
            'branding show' => ['get', 'onboarding.branding.show'],
            'branding save' => ['post', 'onboarding.branding.save'],
            'categories show' => ['get', 'onboarding.categories.show'],
            'categories save' => ['post', 'onboarding.categories.save'],
            'store info show' => ['get', 'onboarding.store-info.show'],
            'store info save' => ['post', 'onboarding.store-info.save'],
        ];
    }

    #[DataProvider('steps')]
    public function test_steps_wait_for_the_payment(string $method, string $route): void
    {
        $response = $this->{$method}(OnboardingLink::to($route, $this->tenant))
            ->assertStatus($method === 'get' ? 200 : 409)
            ->assertSee('We\'re confirming your payment', false)
            ->assertSee(route('subscriptions.payment', ['tenant' => $this->tenant->id, 'subscription' => $this->subscription->id]));

        if ($method === 'get') {
            $response->assertSee('http-equiv="refresh"', false);
        }

        $this->assertNull(AppConfiguration::where('tenant_id', $this->tenant->id)->first());
    }

    public function test_steps_open_once_paid(): void
    {
        $link = OnboardingLink::start($this->tenant);
        $this->get($link)->assertSee('We\'re confirming your payment', false);

        $this->stripeReturns($this->checkoutSession());
        $this->get(route('subscriptions.success', ['session_id' => 'cs_test_1']));

        $this->get($link)->assertOk()->assertDontSee('We\'re confirming your payment', false);
    }

    public function test_staff_created_clients_onboard_without_a_subscription(): void
    {
        $client = Tenant::create(['name' => 'Staff Made', 'status' => 'active']);

        $this->get(OnboardingLink::start($client))
            ->assertOk()
            ->assertDontSee('We\'re confirming your payment', false);
    }

    public function test_welcome_email_links_to_the_current_step_on_a_fresh_link(): void
    {
        $this->paid();
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_x'])->save();

        $this->travel(5)->days();
        $html = (new WelcomeEmail($this->tenant->fresh(), 'Ali Owner'))->render();

        $this->assertStringContainsString('Hi Ali Owner,', $html);
        $this->assertStringContainsString('Acme Store', $html);
        $this->assertStringContainsString('sign in to your dashboard', $html);
        $this->assertMatchesRegularExpression('#href="([^"]+/onboarding/'.$this->tenant->id.'/template\?expires=[^"]+)"#', $html);

        preg_match('#href="([^"]+/onboarding/'.$this->tenant->id.'/template\?expires=[^"]+)"#', $html, $match);
        $this->assertSame(OnboardingLink::to('onboarding.template.show', $this->tenant), html_entity_decode($match[1]));
        $this->assertSame('Welcome to YottoCode: let\'s set up your app', (new WelcomeEmail($this->tenant, 'Ali Owner'))->envelope()->subject);
    }

    /** Card 8.2: sign-in lands on Setup, whose current step opens the wizard step they stopped at. */
    public function test_owner_signing_in_before_finishing_onboarding_lands_on_setup_with_their_step(): void
    {
        $this->paid();
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => 1]], 'basic' => ['app_name' => 'Acme']]]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_x'])->save();

        $this->signIn('owner@acme.test')->assertRedirect(Setup::getUrl());
        $this->actingAs($this->owner)->get(Setup::getUrl())
            ->assertOk()
            ->assertSee('data-step="branding" data-state="needs_attention" data-current="true"', false)
            ->assertSee('/onboarding/'.$this->tenant->id.'/branding?expires=', false);
    }

    public function test_expired_link_recovers_through_the_portal_sign_in(): void
    {
        $this->paid();
        $old = OnboardingLink::start($this->tenant);

        $this->travel(73)->hours();
        $this->get($old)->assertForbidden();

        $this->signIn('owner@acme.test')->assertRedirect(Setup::getUrl());

        // Setup's first step opens the wizard on a fresh link.
        $html = $this->actingAs($this->owner)->get(Setup::getUrl())->assertOk()->getContent();
        $this->assertSame(1, preg_match('#href="([^"]+/onboarding/'.$this->tenant->id.'/shopify\?expires=[^"]+)"#', $html, $match));
        $this->get(html_entity_decode($match[1]))->assertOk();
    }

    public function test_owner_still_waiting_for_payment_signs_in_to_the_holding_page(): void
    {
        $this->signIn('owner@acme.test')->assertRedirect(Setup::getUrl());
        $this->actingAs($this->owner)->get(Setup::getUrl())->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify?expires=');

        $portal = $this->actingAs($this->owner)->get(Filament::getUrl());
        $portal->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify?expires=');
        $this->get($portal->headers->get('Location'))
            ->assertOk()
            ->assertSee('We\'re confirming your payment', false)
            ->assertSee('http-equiv="refresh"', false);
    }

    public function test_never_paid_owner_can_sign_out(): void
    {
        $this->get(OnboardingLink::start($this->tenant))->assertDontSee('Sign out');

        $this->actingAs($this->owner)->get(OnboardingLink::start($this->tenant))
            ->assertSee('Sign out')
            ->assertSee(route('filament.admin.auth.logout'), false);

        $this->post(route('filament.admin.auth.logout'))->assertRedirect();

        $this->assertGuest();
        $this->get(Filament::getPanel('admin')->getLoginUrl())->assertOk();
    }

    public function test_abandoned_sign_up_can_neither_onboard_nor_use_the_portal(): void
    {
        // Stripe gives up on the unpaid subscription: the sign-up is cancelled, never activated.
        $this->postStripeWebhook('customer.subscription.deleted', [
            'id' => 'sub_1', 'object' => 'subscription', 'status' => 'incomplete_expired',
            'metadata' => ['tenant_id' => (string) $this->tenant->id, 'subscription_id' => (string) $this->subscription->id],
        ])->assertOk();
        $this->assertSame('cancelled', $this->tenant->fresh()->status);

        $this->assertHeldFromOnboarding('Your subscription isn\'t active');
        $this->get(OnboardingLink::start($this->tenant))->assertDontSee('http-equiv="refresh"', false);

        $this->signIn('owner@acme.test')->assertRedirect(Setup::getUrl());
        $this->actingAs($this->owner)->get(Setup::getUrl())
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify?expires=');
        $this->get(Filament::getUrl())
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify?expires=');
    }

    public function test_client_cancelled_after_paying_keeps_the_portal_but_not_onboarding(): void
    {
        $this->paid();
        $this->subscription->update(['status' => 'cancelled']);
        $this->tenant->update(['status' => 'cancelled']);

        $this->assertHeldFromOnboarding('Your subscription isn\'t active');

        $this->signIn('owner@acme.test')->assertRedirect(Setup::getUrl());
        $this->actingAs($this->owner)->get(Setup::getUrl())->assertOk();
        $this->actingAs($this->owner)->get(Filament::getUrl())->assertRedirect(Setup::getUrl()); // card 8.2: setup comes first
    }

    public function test_past_due_client_keeps_the_portal_but_not_onboarding(): void
    {
        $this->paid();
        $this->subscription->update(['status' => 'past_due']);
        $this->tenant->update(['status' => 'past_due']);

        $this->assertHeldFromOnboarding('Your subscription isn\'t active');
        $this->actingAs($this->owner)->get(Filament::getUrl())->assertRedirect(Setup::getUrl()); // card 8.2: setup comes first
    }

    public function test_paid_owner_opens_the_portal(): void
    {
        $this->paid();
        $this->actingAs($this->owner)->get(Filament::getUrl())->assertRedirect(Setup::getUrl()); // card 8.2: setup comes first
    }

    public function test_staff_open_the_portal_whatever_the_clients_status(): void
    {
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.test', 'password' => Hash::make('secret-password')]);
        $staff->assignRole('super_admin');
        $this->actingAs($staff)->get(Filament::getUrl())->assertOk();
    }

    public function test_staff_created_client_owner_signs_in_to_setup(): void
    {
        $client = Tenant::create(['name' => 'Staff Made', 'status' => 'active']);
        $owner = User::create(['tenant_id' => $client->id, 'name' => 'Staff Made Owner', 'email' => 'owner@staffmade.test', 'password' => Hash::make('secret-password')]);
        $owner->assignRole('owner');

        // Onboarding never completed: Setup (card 8.2), whose buttons open the wizard's steps.
        $this->signIn('owner@staffmade.test')->assertRedirect(Setup::getUrl());
        $this->actingAs($owner)->get(Setup::getUrl())->assertOk()->assertSee('/onboarding/'.$client->id.'/shopify?expires=', false);
        $this->actingAs($owner)->get(Filament::getUrl())->assertRedirect(Setup::getUrl()); // card 8.2: setup comes first
        $this->assertNotNull(OnboardingLink::resume($client));
    }

    public function test_welcome_email_without_an_active_subscription_links_to_the_portal(): void
    {
        $this->paid();
        $this->subscription->update(['status' => 'cancelled']);

        $html = (new WelcomeEmail($this->tenant->fresh(), 'Ali Owner'))->render();

        $this->assertStringNotContainsString('/onboarding/', $html);
        $this->assertStringContainsString(Filament::getPanel('admin')->getLoginUrl(), $html);
    }

    public function test_owner_with_onboarding_complete_but_setup_steps_left_signs_in_to_setup(): void
    {
        $this->paid();
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['completed_at' => now()->toIso8601String()]]]);

        $this->signIn('owner@acme.test')->assertRedirect(Setup::getUrl());
    }

    public function test_staff_sign_in_to_the_portal(): void
    {
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@yottocode.test', 'password' => Hash::make('secret-password')]);
        $staff->assignRole('super_admin');

        $this->signIn('staff@yottocode.test')->assertRedirect(Filament::getUrl());
    }

    private function checkoutSession(array $overrides = []): StripeSession
    {
        return StripeSession::constructFrom(array_replace([
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'status' => 'complete',
            'payment_status' => 'paid',
            'subscription' => 'sub_1',
            'metadata' => [
                'tenant_id' => (string) $this->tenant->id,
                'subscription_id' => (string) $this->subscription->id,
            ],
        ], $overrides));
    }

    private function stripeReturns(StripeSession $session): void
    {
        $this->mock(StripeBilling::class, fn (MockInterface $mock) => $mock->shouldReceive('checkoutSession')->andReturn($session));
    }

    private function paid(): void
    {
        $this->subscription->update(['status' => 'active', 'stripe_subscription_id' => 'sub_1', 'activated_at' => now()]);
        $this->tenant->update(['status' => 'active']);
    }

    private function assertHeldFromOnboarding(string $heading): void
    {
        foreach (self::steps() as [$method, $route]) {
            $this->{$method}(OnboardingLink::to($route, $this->tenant))
                ->assertStatus($method === 'get' ? 200 : 409)
                ->assertSee($heading, false);
        }

        $this->assertNull(OnboardingLink::resume($this->tenant->fresh()));
    }

    private function signIn(string $email)
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return Livewire::test(Login::class)
            ->fillForm(['email' => $email, 'password' => 'secret-password'])
            ->call('authenticate')
            ->assertHasNoFormErrors();
    }
}
