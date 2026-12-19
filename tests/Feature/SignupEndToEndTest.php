<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Setup;
use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Http\Controllers\Onboarding\TemplateController;
use App\Mail\WelcomeEmail;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\AppConfiguration;
use App\Models\Country;
use App\Models\HomeTab;
use App\Models\Package;
use App\Models\PackagePricing;
use App\Models\Preset;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use App\Services\Shopify\ShopifyAdminService;
use App\Support\Onboarding\OnboardingLink;
use Database\Seeders\StarterPresetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Stripe\Checkout\Session as StripeSession;
use Tests\Support\SignsStripeWebhooks;
use Tests\Support\StoresAppAssets;
use Tests\TestCase;

/**
 * Card 6.8, item 4: registration validation, and one sign-up from registration through Stripe
 * payment, the welcome email and every onboarding step to Finish and the portal sign-in.
 */
class SignupEndToEndTest extends TestCase
{
    use RefreshDatabase;
    use SignsStripeWebhooks;
    use StoresAppAssets;

    private Package $package;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(StarterPresetSeeder::class);
        Mail::fake();

        config()->set('services.stripe.webhook_secret', 'whsec_test');
        config()->set('services.shopify.client_id', 'test-client-id');
        config()->set('services.shopify.client_secret', 'test-secret');
        config()->set('services.shopify.api_version', '2025-10');
        config()->set('services.shopify.scopes', 'read_products,write_orders');

        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true]);
        $this->package = Package::create(['name' => 'YottoCode', 'description' => 'All in', 'features' => [], 'is_active' => true]);
        PackagePricing::create(['package_id' => $this->package->id, 'country_code' => 'AE', 'monthly_price' => 1299, 'yearly_price' => 10999, 'setup_fee' => 1500, 'is_active' => true]);
    }

    public function test_registration_creates_a_client_waiting_for_payment(): void
    {
        $addon = Addon::create(['name' => 'Loyalty', 'description' => 'Points', 'is_active' => true]);
        AddonPricing::create(['addon_id' => $addon->id, 'country_code' => 'AE', 'monthly_price' => 99, 'yearly_price' => 990, 'is_active' => true]);

        $response = $this->post(route('subscriptions.subscribe'), $this->registration(['selected_addons' => [$addon->id => 1]]));

        $tenant = Tenant::where('name', 'Acme Store')->sole();
        $subscription = Subscription::where('tenant_id', $tenant->id)->sole();
        $owner = User::where('email', 'owner@acme.test')->sole();

        $this->assertAuthenticatedAs($owner);
        $response->assertRedirectContains(route('subscriptions.payment', ['tenant' => $tenant->id, 'subscription' => $subscription->id]).'?expires=');
        $this->assertSame('pending_payment', $tenant->status);
        $this->assertSame('owner@acme.test', $tenant->email);
        $this->assertSame('+971501234567', $tenant->phone);
        $this->assertSame('https://acme.test', $tenant->website);
        $this->assertSame($tenant->id, $owner->tenant_id);
        $this->assertTrue($owner->hasRole('owner'));
        $this->assertTrue(Hash::check('secret-password', $owner->password));
        $this->assertSame('pending_payment', $subscription->status);
        $this->assertSame('AE', $subscription->country_code);
        $this->assertSame([['addon_id' => $addon->id, 'quantity' => 1]], $subscription->selected_addons);
    }

    public static function invalidRegistrations(): array
    {
        return [
            'no plan' => [['package_id' => null], 'package_id'],
            'unknown plan' => [['package_id' => 999], 'package_id'],
            'no name' => [['full_name' => ''], 'full_name'],
            'no email' => [['email' => ''], 'email'],
            'bad email' => [['email' => 'not-an-email'], 'email'],
            'no phone' => [['phone' => ''], 'phone'],
            'no dialling code' => [['country_code' => ''], 'country_code'],
            'no company' => [['company_name' => ''], 'company_name'],
            'short password' => [['password' => 'short'], 'password'],
            'bad billing period' => [['billing_period' => 'weekly'], 'billing_period'],
            'no pricing country' => [['pricing_country' => ''], 'pricing_country'],
            'unknown pricing country' => [['pricing_country' => 'ZZ'], 'pricing_country'],
        ];
    }

    #[DataProvider('invalidRegistrations')]
    public function test_invalid_registration_is_refused(array $overrides, string $field): void
    {
        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), $this->registration($overrides))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::count());
    }

    public function test_an_email_already_signed_up_is_refused(): void
    {
        User::create(['name' => 'Someone', 'email' => 'owner@acme.test', 'password' => Hash::make('x')]);

        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), $this->registration())
            ->assertSessionHasErrors('email');

        $this->assertSame(0, Tenant::count());
    }

    public function test_sign_up_to_finished_onboarding_and_portal(): void
    {
        // 1. Register.
        $paymentPage = $this->post(route('subscriptions.subscribe'), $this->registration())->headers->get('Location');
        $tenant = Tenant::where('name', 'Acme Store')->sole();
        $subscription = Subscription::where('tenant_id', $tenant->id)->sole();
        $owner = User::where('email', 'owner@acme.test')->sole();

        // 2. The payment page opens a Stripe Checkout session carrying our ids.
        $checkout = null;
        $this->mock(StripeBilling::class, function (MockInterface $mock) use (&$checkout): void {
            $mock->shouldReceive('createCheckoutSession')->once()->andReturnUsing(function (array $params) use (&$checkout) {
                $checkout = $params;

                return StripeSession::constructFrom(['id' => 'cs_test_1', 'object' => 'checkout.session']);
            });
        });

        $this->get($paymentPage)->assertOk();

        $ids = ['subscription_id' => $subscription->id, 'tenant_id' => $tenant->id];
        $this->assertSame('owner@acme.test', $checkout['customer_email']);
        $this->assertSame('subscription', $checkout['mode']);
        $this->assertSame($ids, array_intersect_key($checkout['metadata'], $ids));
        $this->assertSame($ids, $checkout['subscription_data']['metadata']);

        // Before Stripe confirms, onboarding waits.
        $this->get(OnboardingLink::start($tenant))->assertSee('We\'re confirming your payment', false);

        // 3. Stripe confirms the payment.
        $this->postStripeWebhook('checkout.session.completed', [
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'status' => 'complete',
            'payment_status' => 'paid',
            'subscription' => 'sub_1',
            'metadata' => array_map('strval', $checkout['metadata']),
        ])->assertOk();

        $this->assertSame('active', $tenant->fresh()->status);

        // 4. The welcome email opens step 1.
        $welcome = null;
        Mail::assertQueued(WelcomeEmail::class, function (WelcomeEmail $mail) use (&$welcome): bool {
            $welcome = $mail;

            return $mail->hasTo('owner@acme.test');
        });
        preg_match('#href="([^"]+/onboarding/'.$tenant->id.'/shopify\?[^"]+)"#', $welcome->render(), $match);
        $step1 = html_entity_decode($match[1]);

        $this->get($step1)->assertOk()->assertSee('Connect');

        // 5. Connect Shopify (OAuth).
        $connect = $this->post(ShopifyOnboardingController::signedConnectUrl($tenant), ['shop_domain' => 'acme']);
        $connect->assertRedirectContains('https://acme.myshopify.com/admin/oauth/authorize');
        $state = session('shopify_oauth')['state'];

        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => [
                'storefrontAccessTokenCreate' => ['storefrontAccessToken' => ['accessToken' => 'sft_new'], 'userErrors' => []],
                'shop' => ['name' => 'Acme Store'],
            ]]),
            '*' => Http::response(['data' => ['shop' => ['name' => 'Acme Store']]]),
        ]);

        $this->get($this->shopifyCallbackUrl('acme.myshopify.com', $state))
            ->assertRedirectContains('/onboarding/'.$tenant->id.'/template');

        // 5b. Template: one is always chosen; the Home screen starts filled in.
        $this->post(TemplateController::signedSaveUrl($tenant), ['template' => Preset::orderBy('id')->value('id')])
            ->assertSessionHasNoErrors()
            ->assertRedirectContains('/onboarding/'.$tenant->id.'/branding');
        $this->assertNotEmpty(HomeTab::where('tenant_id', $tenant->id)->default()->sole()->sections);

        // 6. Branding, with the app icon and splash (card 8.2).
        Storage::fake('public');
        $this->post(BrandingController::signedSaveUrl($tenant), ['app_name' => 'Acme App', 'primary_color' => '#112233', 'secondary_color' => '#445566', 'logo' => UploadedFile::fake()->image('logo.png', 200, 200), ...self::appAssetUploads()])
            ->assertSessionHasNoErrors()
            ->assertRedirectContains('/onboarding/'.$tenant->id.'/categories');

        // 7. Categories.
        $this->mock(ShopifyAdminService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getCollections')->andReturn([
                ['id' => 'gid://shopify/Collection/1', 'title' => 'Shoes', 'handle' => 'shoes', 'image_url' => null],
            ]);
            $mock->shouldReceive('upsertFlutterMenu')->andReturn(['menu_id' => 'gid://shopify/Menu/1']);
        });

        $this->post(CategoriesController::signedSaveUrl($tenant), ['selected_ids' => ['gid://shopify/Collection/1']])
            ->assertSessionHasNoErrors()
            ->assertRedirectContains('/onboarding/'.$tenant->id.'/store-info');

        // 8. Store info completes onboarding; Finish shows.
        $finish = $this->post(StoreInfoController::signedSaveUrl($tenant), [])
            ->assertRedirectContains('/onboarding/'.$tenant->id.'/finish');

        $this->get($finish->headers->get('Location'))->assertOk();
        $this->assertNotNull(AppConfiguration::where('tenant_id', $tenant->id)->first()->config['onboarding']['completed_at'] ?? null);

        // 9. Sign-up signed the owner in, so the portal opens without a login prompt. Store info was
        // left empty, so the portal waits on Setup (card 8.2) with that step needing attention.
        $this->assertAuthenticatedAs($owner);
        $this->assertStringContainsString('href="/admin"', $this->get($finish->headers->get('Location'))->getContent());
        $this->get('/admin')->assertRedirect(Setup::getUrl());
        $this->get(Setup::getUrl())->assertOk()
            ->assertSee('data-step="branding" data-state="done"', false)
            ->assertSee('data-step="store_details" data-state="needs_attention" data-current="true"', false);

        Mail::assertQueuedCount(1);
    }

    public function test_an_owner_who_never_paid_is_sent_to_the_payment_page_from_the_portal(): void
    {
        $this->post(route('subscriptions.subscribe'), $this->registration());
        $tenant = Tenant::where('name', 'Acme Store')->sole();

        $this->assertAuthenticatedAs(User::where('email', 'owner@acme.test')->sole());
        $this->get('/admin')->assertRedirectContains('/onboarding/'.$tenant->id.'/shopify?');
    }

    public function test_the_wizard_link_works_in_a_fresh_browser_and_finish_leads_to_login(): void
    {
        $this->post(route('subscriptions.subscribe'), $this->registration());
        $tenant = Tenant::where('name', 'Acme Store')->sole();
        $tenant->forceFill(['status' => 'active', 'shopify_shop_domain' => 'acme.myshopify.com', 'shopify_admin_token' => 'shpat_new'])->save();
        Subscription::where('tenant_id', $tenant->id)->update(['status' => 'active']);
        AppConfiguration::updateOrCreate(['tenant_id' => $tenant->id], ['config' => ['onboarding' => ['completed_at' => now()->toIso8601String()]]]);

        // A different browser: no session.
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->assertGuest();
        $finish = OnboardingLink::to('onboarding.finish.show', $tenant);
        $this->get($finish)->assertOk()->assertSee('href="/admin"', false);
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_the_payment_page_needs_its_signed_link(): void
    {
        $paymentPage = $this->post(route('subscriptions.subscribe'), $this->registration())->headers->get('Location');
        $subscription = Subscription::sole();
        $other = Subscription::create(['tenant_id' => Tenant::create(['name' => 'Other', 'status' => 'pending_payment'])->id, 'package_id' => $this->package->id, 'billing_period' => 'monthly', 'status' => 'pending_payment', 'subscribed_at' => now()]);

        $this->mock(StripeBilling::class, fn (MockInterface $mock) => $mock->shouldReceive('createCheckoutSession')->never());

        // Bare ids, someone else's ids in a signed link, and an expired link are all refused.
        $this->get(route('subscriptions.payment', ['tenant' => $subscription->tenant_id, 'subscription' => $subscription->id]))->assertForbidden();
        $this->get(str_replace('/'.$subscription->tenant_id.'/'.$subscription->id.'?', '/'.$other->tenant_id.'/'.$other->id.'?', $paymentPage))->assertForbidden();
        $this->travel(73)->hours();
        $this->get($paymentPage)->assertForbidden();
    }

    public function test_sign_up_is_rate_limited(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->post(route('subscriptions.subscribe'), $this->registration(['email' => "owner{$attempt}@acme.test"]))->assertRedirect();
        }

        $this->post(route('subscriptions.subscribe'), $this->registration(['email' => 'owner11@acme.test']))->assertStatus(429);
    }

    public function test_signing_in_at_sign_up_does_not_reset_the_rate_limit(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->post(route('subscriptions.subscribe'), $this->registration(['email' => "owner{$attempt}@acme.test"]))->assertRedirect();
            $this->assertAuthenticated();
        }

        $this->post(route('subscriptions.subscribe'), $this->registration(['email' => 'owner11@acme.test']))->assertStatus(429);
    }

    public function test_signing_up_while_signed_in_replaces_the_session_user(): void
    {
        $staff = User::create(['name' => 'Staff', 'email' => 'staff@acme.test', 'password' => Hash::make('x')]);
        $this->actingAs($staff);

        $this->post(route('subscriptions.subscribe'), $this->registration())->assertRedirect();

        $this->assertAuthenticatedAs(User::where('email', 'owner@acme.test')->sole());
    }

    public function test_a_failed_sign_up_shows_a_generic_error_and_saves_nothing(): void
    {
        Role::where('name', 'owner')->delete();

        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), $this->registration())
            ->assertRedirect(route('subscriptions.index'))
            ->assertSessionHasErrors(['error' => 'We couldn\'t create your account. Please try again or contact us.']);

        $this->assertStringNotContainsString('owner', session('errors')->first('error'));
        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::count());
    }

    private function registration(array $overrides = []): array
    {
        return array_replace([
            'package_id' => $this->package->id,
            'full_name' => 'Ali Owner',
            'email' => 'owner@acme.test',
            'country_code' => '+971',
            'phone' => '501234567',
            'company_name' => 'Acme Store',
            'website' => 'https://acme.test',
            'password' => 'secret-password',
            'billing_period' => 'monthly',
            'selected_addons' => [],
            'pricing_country' => 'AE',
        ], $overrides);
    }

    private function shopifyCallbackUrl(string $shop, string $state): string
    {
        $params = ['shop' => $shop, 'code' => 'auth-code', 'state' => $state, 'timestamp' => (string) time()];
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), config('services.shopify.client_secret'));

        return route('onboarding.shopify.callback', $params);
    }
}
