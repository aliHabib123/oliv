<?php

namespace Tests\Feature\Filament;

use App\Enums\AppStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 2.3: clients and staff get their own sidebars (brief: "client sidebar" / "staff sidebar"),
 * built only from pages that exist today.
 */
class PortalSidebarTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    /** Card 10.12: Overview and Messages on top, then the "Your app" group first. */
    private const CLIENT_SIDEBAR = [
        'Overview',
        'Messages', // card 10.6
        '# Your app',
        'Setup', // card 8.2, until the app is live
        'Progress', // card 10.11, the "Your app" page
        'Store listing', // card 10.9, optional
        '# Storefront',
        'Home screen',
        'Welcome screens',
        'Landing pages',
        '# Marketing',
        'Push notifications',
        'In-app messages',
        '# Insights',
        'Cart & checkout',
        '# Settings',
        'Branding',
        'Store details',
        'Checkout options',
        'Payments',
        'Analytics',
        'Card brands',
        'Extras',
        'Sign-in options',
        'Languages',
        'Team',
    ];

    private const STAFF_SIDEBAR = [
        'Overview',
        'Clients',
        'Apps',
        'Setup rules',
        '# Content library',
        'Industries',
        'Presets',
        'Design system',
        '# Billing',
        'Plans',
        'Add-ons',
        'Plan pricing',
        'Add-on pricing',
        'Sign-up page',
        '# System',
        'Users',
        'Privacy requests',
        'Reset clients',
        'APS logs',
    ];

    /** Client-only pages; staff are sent to the Clients list instead. */
    private const CLIENT_PAGES = [
        '/admin/setup',
        '/admin/home-screen',
        '/admin/welcome-screens',
        '/admin/landing-pages',
        '/admin/cart-analytics',
        '/admin/branding',
        '/admin/store-details',
        '/admin/checkout-options',
        '/admin/analytics',
        '/admin/sign-in-options',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
    }

    public function test_client_sidebar(): void
    {
        $response = $this->actingAs($this->makeClient())->get('/admin')->assertOk();

        $this->assertSame(self::CLIENT_SIDEBAR, $this->sidebar($response));
    }

    /** Card 10.12: Setup keeps its progress ring inside the "Your app" group. */
    public function test_your_app_group_keeps_the_setup_ring(): void
    {
        $response = $this->actingAs($this->makeClient())->get('/admin')->assertOk();

        $this->assertSame(['Overview', 'Messages', '# Your app', 'Setup', 'Progress', 'Store listing', '# Storefront'], array_slice($this->sidebar($response), 0, 7));
        $response->assertSee('class="yc-setup-ring"', false);
    }

    /** Card 10.12: once the app is live the group holds Progress and Store listing. */
    public function test_your_app_group_drops_setup_once_live(): void
    {
        $user = $this->makeClient();
        $user->tenant->forceFill(['app_status' => AppStatus::Live->value])->save();
        $this->actingAs($user);

        $this->assertSame(
            ['Overview', 'Messages', '# Your app', 'Progress', 'Store listing', '# Storefront'],
            array_slice($this->sidebar($this->get('/admin')->assertOk()), 0, 6),
        );
    }

    public function test_admin_role_gets_the_client_sidebar_without_team(): void
    {
        $user = $this->makeClient();
        $user->syncRoles(['admin']);

        $response = $this->actingAs($user)->get('/admin')->assertOk();

        $this->assertSame(
            array_values(array_diff(self::CLIENT_SIDEBAR, ['Team'])),
            $this->sidebar($response),
        );
    }

    public function test_staff_sidebar(): void
    {
        $response = $this->actingAs($this->makeStaff())->get('/admin')->assertOk();

        $this->assertSame(self::STAFF_SIDEBAR, $this->sidebar($response));
    }

    public function test_client_sidebar_has_no_staff_items(): void
    {
        $response = $this->actingAs($this->makeClient())->get('/admin/branding')->assertOk();

        $sidebar = $this->sidebar($response);

        foreach (['Clients', '# Content library', 'Industries', 'Presets', 'Design system', '# Billing', 'Plans', 'Plan pricing', 'Add-on pricing', '# System', 'Privacy requests', 'Reset clients', 'APS logs'] as $staffItem) {
            $this->assertNotContains($staffItem, $sidebar);
        }
    }

    public function test_client_cannot_open_staff_pages(): void
    {
        $this->actingAs($this->makeClient());

        // /admin/clients stays open to owners: it lists only their own Client record (unchanged).
        foreach (['/admin/plans', '/admin/addons', '/admin/plan-pricing', '/admin/addon-pricings', '/admin/presets', '/admin/design-system', '/admin/privacy-requests', '/admin/reset-clients', '/admin/aps-logs', '/admin/apps'] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_client_opens_every_page_in_their_sidebar(): void
    {
        $this->actingAs($this->makeClient());

        foreach ([...self::CLIENT_PAGES, '/admin', '/admin/send-notification', '/admin/notifications', '/admin/extras', '/admin/payment-gateways', '/admin/card-brands', '/admin/users'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_staff_opens_every_page_in_their_sidebar(): void
    {
        $this->actingAs($this->makeStaff());

        foreach (['/admin', '/admin/clients', '/admin/presets', '/admin/design-system', '/admin/plans', '/admin/addons', '/admin/plan-pricing', '/admin/addon-pricings', '/admin/users', '/admin/privacy-requests', '/admin/reset-clients', '/admin/aps-logs', '/admin/apps'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_staff_on_a_client_page_is_sent_to_clients(): void
    {
        $this->actingAs($this->makeStaff());

        foreach (self::CLIENT_PAGES as $url) {
            $this->get($url)->assertRedirect('/admin/clients');
        }

        // Card 8.10: staff send a client's pushes from that client's page (?client=), so without one they go to Clients.
        $this->get('/admin/send-notification')->assertRedirect('/admin/clients');
        // Extras is closed to staff.
        $this->get('/admin/extras')->assertForbidden();
    }

    public function test_client_team_pages_say_team(): void
    {
        $this->actingAs($this->makeClient());

        $this->get('/admin/users')->assertOk()
            ->assertSeeInOrder(['<title>', 'Team', '</title>'], false)
            ->assertSee('New team member')
            ->assertDontSee('New user');
        $this->get('/admin/users/create')->assertOk()->assertSee('Create Team Member');
    }

    public function test_staff_keep_users(): void
    {
        $this->actingAs($this->makeStaff());

        $this->get('/admin/users')->assertOk()->assertSeeInOrder(['<title>', 'Users', '</title>'], false)->assertSee('New user');
    }

    public function test_old_app_settings_url_redirects_to_branding(): void
    {
        $this->get('/admin/app-settings')->assertStatus(301)->assertRedirect('/admin/branding');
        $this->get('/admin/app-settings?tab=contact')->assertStatus(301)->assertRedirect('/admin/branding?tab=contact');
    }
}
