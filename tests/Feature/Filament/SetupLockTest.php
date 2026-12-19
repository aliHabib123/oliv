<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use App\Filament\Pages\Setup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Setup\SetupLock;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Filament\Concerns\CompletesSetup;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 8.2: until a client's critical setup steps are done, the rest of the portal waits. Locked
 * sidebar items are disabled with "Finish setup first", a direct URL redirects to Setup, the pages
 * Setup's buttons open stay reachable, and staff are never locked.
 */
class SetupLockTest extends TestCase
{
    use CompletesSetup;
    use MakesPortalUsers;
    use RefreshDatabase;

    /** Client pages that wait for setup. */
    private const LOCKED_PAGES = [
        '/admin',
        '/admin/home-screen',
        '/admin/welcome-screens',
        '/admin/landing-pages',
        '/admin/send-notification',
        '/admin/notifications',
        '/admin/cart-analytics',
        '/admin/checkout-options',
        '/admin/payment-gateways',
        '/admin/card-brands',
        '/admin/users',
    ];

    /** Open while locked: Setup and what its buttons open. */
    private const OPEN_PAGES = ['/admin/setup', '/admin/branding', '/admin/store-details', '/admin/guides', '/admin/extras'];

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpPortal();
        $this->holdOnSetup();
        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->owner = $this->makeClient($this->tenant);
    }

    /** @return array<string, array{locked: bool, href: string}> sidebar label => state */
    private function sidebarItems(TestResponse $response): array
    {
        preg_match_all('/<li[^>]*class="[^"]*fi-sidebar-item\b[^"]*"[^>]*>.*?<\/li>/s', $response->getContent(), $items);

        $result = [];
        foreach ($items[0] as $item) {
            preg_match('/fi-sidebar-item-label[^>]*>\s*(.*?)\s*</s', $item, $label);
            preg_match('/href="([^"]+)"/', $item, $href);
            $result[html_entity_decode(trim($label[1] ?? ''))] = [
                'locked' => str_contains($item, 'data-setup-locked="true"'),
                'title' => str_contains($item, 'title="Finish setup first"'),
                'href' => $href[1] ?? '',
            ];
        }

        return $result;
    }

    public function test_every_other_page_redirects_to_setup_with_a_notice(): void
    {
        $this->actingAs($this->owner);

        foreach (self::LOCKED_PAGES as $url) {
            $this->get($url)->assertRedirect(Setup::getUrl());
        }

        $this->get('/admin/payment-gateways')->assertRedirect(Setup::getUrl());
        $this->get(Setup::getUrl())->assertOk()->assertSee(SetupLock::MESSAGE);
    }

    public function test_setup_and_the_pages_its_buttons_open_stay_reachable(): void
    {
        $this->actingAs($this->owner);

        foreach (self::OPEN_PAGES as $url) {
            $this->get($url)->assertOk();
        }

        // The wizard (and Shopify reconnect, its first step) lives outside the portal.
        $this->get(OnboardingLink::start($this->tenant))->assertOk();

        // Signing out always works.
        $this->post(route('filament.admin.auth.logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_the_sidebar_shows_other_items_disabled_with_the_reason(): void
    {
        $items = $this->sidebarItems($this->actingAs($this->owner)->get(Setup::getUrl())->assertOk());

        foreach (['Setup', 'Branding', 'Store details', 'Extras'] as $open) {
            $this->assertFalse($items[$open]['locked'], "{$open} stays open");
        }

        foreach (['Overview', 'Home screen', 'Welcome screens', 'Landing pages', 'Push notifications', 'In-app messages', 'Cart & checkout', 'Checkout options', 'Payments', 'Card brands', 'Team'] as $locked) {
            $this->assertTrue($items[$locked]['locked'], "{$locked} is locked");
            $this->assertTrue($items[$locked]['title'], "{$locked} says why");
            $this->assertSame(Setup::getUrl(), html_entity_decode($items[$locked]['href']), "{$locked} leads to Setup");
        }
    }

    public function test_the_lock_holds_until_the_last_critical_step_in_order(): void
    {
        $this->actingAs($this->owner);

        foreach (['connectShopify', 'chooseTemplate', 'brandingBasics', 'appAssets', 'chooseCategories'] as $step) {
            $this->{$step}($this->tenant->fresh());
            $this->get('/admin/home-screen')->assertRedirect(Setup::getUrl());
        }

        $this->storeDetails($this->tenant);

        $this->get('/admin/home-screen')->assertOk();
        $this->get('/admin')->assertOk();
    }

    public function test_after_critical_setup_everything_opens_and_setup_shows_its_progress_ring(): void
    {
        $this->completeCriticalSetup($this->tenant);
        $this->actingAs($this->owner);

        foreach ([...self::LOCKED_PAGES, ...self::OPEN_PAGES] as $url) {
            $this->get($url)->assertOk();
        }

        $response = $this->get('/admin')->assertOk()->assertDontSee('data-setup-locked', false);
        $this->assertContains('Setup', $this->sidebar($response));
        $response->assertSee('class="yc-setup-ring"', false)
            ->assertSee('data-done="5" data-total="8"', false)
            ->assertSee('5/8');

        // On Setup itself (the active item) too.
        $this->get(Setup::getUrl())->assertOk()->assertSee('class="yc-setup-ring"', false);
    }

    public function test_a_live_app_is_never_locked_and_setup_leaves_the_sidebar(): void
    {
        $this->tenant->forceFill(['app_status' => AppStatus::Live->value])->save();
        $this->actingAs($this->owner);

        $response = $this->get('/admin/home-screen')->assertOk();
        $this->assertNotContains('Setup', $this->sidebar($response));
        $response->assertDontSee('data-setup-locked', false);
    }

    public function test_editors_and_admins_are_locked_too(): void
    {
        foreach (['admin', 'editor'] as $role) {
            $user = $this->makeClient($this->tenant);
            $user->syncRoles([$role]);

            $this->flushSession();
            $this->actingAs($user)->get('/admin')->assertRedirect(Setup::getUrl());
        }
    }

    public function test_staff_are_never_locked(): void
    {
        $staff = $this->makeStaff();
        $this->actingAs($staff);

        foreach (['/admin', '/admin/clients', '/admin/presets', '/admin/plans', '/admin/users'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('data-setup-locked', false);
        }

        $this->assertFalse(SetupLock::isLocked());
    }

    public function test_pages_a_client_can_never_open_keep_their_403(): void
    {
        $this->actingAs($this->owner);

        foreach (['/admin/plans', '/admin/presets', '/admin/reset-clients'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_a_livewire_call_to_a_locked_page_is_refused(): void
    {
        $this->actingAs($this->owner)
            ->get('/admin/home-screen', ['X-Livewire' => 'true'])
            ->assertForbidden();
    }
}
