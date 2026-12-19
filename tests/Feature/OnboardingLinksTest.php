<?php

namespace Tests\Feature;

use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Http\Controllers\Onboarding\BrandingController;
use App\Http\Controllers\Onboarding\CategoriesController;
use App\Http\Controllers\Onboarding\ShopifyOnboardingController;
use App\Http\Controllers\Onboarding\StoreInfoController;
use App\Http\Controllers\Onboarding\TemplateController;
use App\Models\AppConfiguration;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Shopify\ShopifyAdminService;
use App\Support\Onboarding\OnboardingLink;
use Database\Seeders\StarterPresetSeeder;
use Filament\Notifications\Livewire\Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\ChoosesTemplate;
use Tests\Support\StoresAppAssets;
use Tests\TestCase;

/**
 * Card S1, item 1: onboarding links. Every step's GET and POST is a temporary signed link bound
 * to one client; a connected client can't have its Shopify store replaced from a link (only its
 * signed-in owner may reconnect); completed onboarding is locked.
 */
class OnboardingLinksTest extends TestCase
{
    use ChoosesTemplate;
    use RefreshDatabase;
    use StoresAppAssets;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(StarterPresetSeeder::class);

        config()->set('services.shopify.client_id', 'test-client-id');
        config()->set('services.shopify.client_secret', 'test-secret');
        config()->set('services.shopify.api_version', '2025-10');
        config()->set('services.shopify.scopes', 'read_products,write_orders');

        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->tenant = Tenant::create(['name' => 'Victim Store', 'status' => 'active']);
        $this->seedConfig($this->tenant);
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
            'finish' => ['get', 'onboarding.finish.show'],
        ];
    }

    #[DataProvider('steps')]
    public function test_unsigned_requests_are_refused(string $method, string $route): void
    {
        $this->{$method}(route($route, $this->tenant))->assertForbidden();
    }

    #[DataProvider('steps')]
    public function test_tampered_links_are_refused(string $method, string $route): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $mine = OnboardingLink::to($route, $this->tenant);

        // Another client's id in a valid link, and an edited signature.
        $this->{$method}(str_replace('/onboarding/'.$this->tenant->id.'/', '/onboarding/'.$other->id.'/', $mine))->assertForbidden();
        $this->{$method}(preg_replace('/signature=[0-9a-f]{4}/', 'signature=0000', $mine))->assertForbidden();
        // A permanent (non-expiring) signature is not accepted as a different link either.
        $this->{$method}(str_replace('expires=', 'expires=1', $mine))->assertForbidden();
    }

    #[DataProvider('steps')]
    public function test_expired_links_are_refused(string $method, string $route): void
    {
        $link = OnboardingLink::to($route, $this->tenant);

        $this->travel(73)->hours();

        $this->{$method}($link)->assertForbidden();
    }

    public function test_links_expire_after_the_configured_hours(): void
    {
        config()->set('onboarding.link_ttl_hours', 2);
        $link = ShopifyOnboardingController::signedShowUrl($this->tenant);

        $this->assertStringContainsString('expires=', $link);

        $this->travel(1)->hours();
        $this->get($link)->assertOk();

        $this->travel(2)->hours();
        $this->get($link)->assertForbidden();
    }

    public function test_every_form_posts_to_a_signed_link(): void
    {
        $this->connect($this->tenant);
        $this->mock(ShopifyAdminService::class, fn (MockInterface $mock) => $mock->shouldReceive('getCollections')->andReturn([]));
        Http::fake(['*' => Http::response(['data' => ['shop' => ['name' => 'Store']]])]);

        foreach ([
            TemplateController::signedShowUrl($this->tenant),
            BrandingController::signedShowUrl($this->tenant),
            CategoriesController::signedShowUrl($this->tenant),
            StoreInfoController::signedShowUrl($this->tenant),
        ] as $page) {
            $action = $this->formAction($this->get($page)->assertOk()->getContent());

            $this->assertStringContainsString('expires=', $action, $page);
            $this->assertStringContainsString('signature=', $action, $page);
        }

        $this->tenant->update(['shopify_admin_token' => null]);
        $action = $this->formAction($this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))->getContent());
        $this->assertStringContainsString('signature=', $action);
    }

    // ---------- Shopify takeover ----------

    public function test_connecting_a_connected_client_is_refused(): void
    {
        $this->connect($this->tenant);

        $this->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'attacker'])
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/shopify')
            ->assertSessionHasErrors(['shop_domain' => ShopifyOnboardingController::ALREADY_CONNECTED]);

        $this->assertNull(session('shopify_oauth'));
        $this->assertSame('victim.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
    }

    public function test_connected_page_hides_reconnect_from_anyone_but_the_owner(): void
    {
        $this->connect($this->tenant);

        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertDontSee('Connect a different store')
            ->assertSee('sign in to the portal as the client\'s owner', false);

        $this->actingAs($this->user('owner', $this->tenant))
            ->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertSee('Connect a different store');
    }

    public function test_callback_for_a_connected_client_is_refused(): void
    {
        Http::fake();
        $this->connect($this->tenant);

        // The attacker started OAuth (in their own session) before the victim connected.
        $this->withSession(['shopify_oauth' => [
            'state' => 'state123',
            'tenant_id' => $this->tenant->id,
            'shop' => 'attacker.myshopify.com',
        ]])->get($this->callbackUrl('attacker.myshopify.com', 'auth-code', 'state123'))
            ->assertSessionHasErrors(['shop_domain' => ShopifyOnboardingController::ALREADY_CONNECTED]);

        $tenant = $this->tenant->fresh();
        $this->assertSame('victim.myshopify.com', $tenant->shopify_shop_domain);
        $this->assertSame('shpat_victim', $tenant->shopify_admin_token);
        Http::assertNothingSent();
    }

    public function test_the_signed_in_owner_may_reconnect(): void
    {
        $this->connect($this->tenant);

        $this->actingAs($this->user('owner', $this->tenant))
            ->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'newstore'])
            ->assertRedirectContains('https://newstore.myshopify.com/admin/oauth/authorize');
    }

    public function test_staff_may_reconnect(): void
    {
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => [
                'storefrontAccessToken' => ['accessToken' => 'sft_new'],
                'userErrors' => [],
            ]]]),
        ]);
        $this->connect($this->tenant);
        $this->seedConfig($this->tenant->id, ['onboarding' => ['completed_at' => now()->toIso8601String()]]);
        $this->actingAs($this->user('super_admin'));

        $this->get(ShopifyOnboardingController::signedShowUrl($this->tenant))->assertOk()->assertSee('Connect a different store');
        $this->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'newstore'])
            ->assertRedirectContains('https://newstore.myshopify.com/admin/oauth/authorize');

        $this->get($this->callbackUrl('newstore.myshopify.com', 'auth-code', session('shopify_oauth')['state']))
            ->assertSessionHasNoErrors();

        $this->assertSame('newstore.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
        $this->assertSame('shpat_new', $this->tenant->fresh()->shopify_admin_token);
    }

    public function test_other_users_may_not_reconnect(): void
    {
        $this->connect($this->tenant);
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);

        foreach ([
            $this->user('owner', $other),
            $this->user('admin', $this->tenant),
            $this->user('editor', $this->tenant),
        ] as $user) {
            $this->actingAs($user)
                ->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'attacker'])
                ->assertSessionHasErrors('shop_domain');
        }

        $this->assertSame('victim.myshopify.com', $this->tenant->fresh()->shopify_shop_domain);
    }

    // ---------- Completed onboarding ----------

    public function test_completed_onboarding_redirects_to_the_portal_and_saves_nothing(): void
    {
        $this->connect($this->tenant);
        $this->seedConfig($this->tenant->id, ['basic' => ['app_name' => 'Live App'], 'onboarding' => ['completed_at' => now()->toIso8601String()]]);
        $theme = $this->tenant->fresh()->theme_id;

        foreach ([
            ShopifyOnboardingController::signedShowUrl($this->tenant),
            BrandingController::signedShowUrl($this->tenant),
            CategoriesController::signedShowUrl($this->tenant),
            StoreInfoController::signedShowUrl($this->tenant),
        ] as $page) {
            $this->get($page)->assertRedirect('/admin');
        }

        $this->post(ShopifyOnboardingController::signedConnectUrl($this->tenant), ['shop_domain' => 'attacker'])->assertRedirect('/admin');
        $this->post(BrandingController::signedSaveUrl($this->tenant), ['app_name' => 'Hijacked'])->assertRedirect('/admin');
        $this->post(CategoriesController::signedSaveUrl($this->tenant), ['selected_ids' => ['x']])->assertRedirect('/admin');
        $this->post(StoreInfoController::signedSaveUrl($this->tenant), ['contact' => ['email' => 'evil@example.com']])->assertRedirect('/admin');

        $config = AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config;
        $this->assertSame('Live App', $config['basic']['app_name']);
        $this->assertArrayNotHasKey('contact', $config);
        $this->assertSame($theme, $this->tenant->fresh()->theme_id);
        $this->assertNull(session('shopify_oauth'));
    }

    public function test_the_owner_may_still_open_the_shopify_step_after_completion(): void
    {
        $this->connect($this->tenant);
        $this->seedConfig($this->tenant->id, ['onboarding' => ['completed_at' => now()->toIso8601String()]]);

        $this->actingAs($this->user('owner', $this->tenant))
            ->get(ShopifyOnboardingController::signedShowUrl($this->tenant))
            ->assertOk()
            ->assertSee('Connect a different store');
    }

    // ---------- Happy path ----------

    public function test_onboarding_end_to_end(): void
    {
        Http::fake([
            '*/admin/oauth/access_token' => Http::response(['access_token' => 'shpat_new', 'scope' => config('services.shopify.scopes'), 'expires_in' => 3600, 'refresh_token' => 'shprt_new']),
            '*/admin/api/*/graphql.json' => Http::response(['data' => ['storefrontAccessTokenCreate' => [
                'storefrontAccessToken' => ['accessToken' => 'sft_new'],
                'userErrors' => [],
            ]]]),
            '*/api/*/graphql.json' => Http::response(['data' => ['shop' => ['name' => 'My Store']]]),
        ]);
        $collections = [['id' => 'gid://shopify/Collection/1', 'title' => 'Shoes', 'handle' => 'shoes', 'image_url' => null]];
        $this->mock(ShopifyAdminService::class, function (MockInterface $mock) use ($collections) {
            $mock->shouldReceive('getCollections')->andReturn($collections);
            $mock->shouldReceive('upsertFlutterMenu')->once();
            // Card 3.14: connecting subscribes the store to the webhooks YottoCode handles.
            $mock->shouldReceive('syncWebhookSubscriptions')->once()->andReturn([]);
            // Card 8.12: the store's sign-in is checked on connect.
            $mock->shouldReceive('customerAccountsVersion')->once()->andReturn(['id' => 'gid://shopify/Shop/1', 'version' => 'CLASSIC']);
        });

        // A client who has not chosen a template yet.
        AppConfiguration::where('tenant_id', $this->tenant->id)->delete();

        // Staff picked the template on the Client form; the Template step (card 6.13) preselects it.
        $this->tenant->update(['theme_id' => Theme::where('key', 'grocery')->value('id')]);

        // Step 1: the signup link, then OAuth.
        $page = $this->get(OnboardingLink::start($this->tenant))->assertOk()->assertSee('Connect your Shopify store');
        $this->post($this->formAction($page->getContent()), ['shop_domain' => 'mystore'])
            ->assertRedirectContains('https://mystore.myshopify.com/admin/oauth/authorize');
        $state = session('shopify_oauth')['state'];

        $next = $this->get($this->callbackUrl('mystore.myshopify.com', 'auth-code', $state))->headers->get('Location');
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/template', $next);

        // Steps 2–5, following each page's own form and redirect: the preselected template is the staff-set theme's.
        $page = $this->get($next)->assertOk()->getContent();
        $grocery = Preset::where('theme_id', $this->tenant->theme_id)->orderBy('id')->firstOrFail();
        $this->assertMatchesRegularExpression('/name="template" value="'.$grocery->id.'"\s+class="yc-picker-input"\s+data-template-choice\s+checked/', $page);
        $next = $this->post($this->formAction($page), ['template' => $grocery->id])->headers->get('Location');
        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/branding', $next);
        Storage::fake('public');
        $next = $this->post($this->formAction($this->get($next)->assertOk()->getContent()), ['app_name' => 'My App', ...self::appAssetUploads()])->headers->get('Location');
        $next = $this->post($this->formAction($this->get($next)->assertOk()->getContent()), ['selected_ids' => ['gid://shopify/Collection/1']])->headers->get('Location');
        $next = $this->post($this->formAction($this->get($next)->assertOk()->getContent()), ['contact' => ['email' => 'shop@example.com']])->headers->get('Location');

        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/finish', $next);
        $this->get($next)->assertOk();

        $tenant = $this->tenant->fresh();
        $config = AppConfiguration::where('tenant_id', $tenant->id)->sole()->config;
        $this->assertSame('mystore.myshopify.com', $tenant->shopify_shop_domain);
        $this->assertSame('grocery', $tenant->theme->key);
        $this->assertSame('My App', $config['basic']['app_name']);
        $this->assertSame(['gid://shopify/Collection/1'], $config['categories']['collection_ids']);
        $this->assertSame('shop@example.com', $config['contact']['email']);
        $this->assertTrue(OnboardingLink::isCompleted($tenant));
    }

    // ---------- Staff issue a fresh link ----------

    public function test_staff_issue_a_fresh_link_from_the_client_page(): void
    {
        Http::fake();
        $this->actingAs($this->user('super_admin'));

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionVisible('onboardingLink')
            ->callAction('onboardingLink');

        $notifications = new Notifications;
        $notifications->mount();
        $this->assertCount(1, $notifications->notifications);
        $link = $notifications->notifications->last()->getBody();

        $this->assertStringContainsString('/onboarding/'.$this->tenant->id.'/shopify', $link);
        $this->assertStringContainsString('expires=', $link);
        $this->get($link)->assertOk();
    }

    public function test_clients_cannot_issue_links(): void
    {
        Http::fake();
        $this->actingAs($this->user('owner', $this->tenant));

        Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
            ->assertActionHidden('onboardingLink');
    }

    // ---------- Helpers ----------

    private function connect(Tenant $tenant): void
    {
        $tenant->update([
            'shopify_shop_domain' => 'victim.myshopify.com',
            'shopify_admin_token' => 'shpat_victim',
            'shopify_storefront_token' => 'sft_victim',
        ]);
    }

    private function user(string $role, ?Tenant $tenant = null): User
    {
        $user = User::create([
            'tenant_id' => $tenant?->id,
            'name' => ucfirst($role),
            'email' => $role.uniqid().'@example.test',
            'password' => 'secret',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function formAction(string $html): string
    {
        $this->assertSame(1, preg_match('/<form method="POST" action="([^"]+)"/', $html, $match));

        return html_entity_decode($match[1]);
    }

    private function callbackUrl(string $shop, string $code, string $state): string
    {
        $params = ['shop' => $shop, 'code' => $code, 'state' => $state, 'timestamp' => '1700000000'];
        ksort($params);
        $params['hmac'] = hash_hmac('sha256', urldecode(http_build_query($params)), config('services.shopify.client_secret'));

        return route('onboarding.shopify.callback', $params);
    }
}
