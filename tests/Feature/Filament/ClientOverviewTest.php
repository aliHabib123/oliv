<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\HomeScreen;
use App\Filament\Widgets\ClientLiveContent;
use App\Filament\Widgets\ClientOrdersChart;
use App\Filament\Widgets\ClientSalesStats;
use App\Filament\Widgets\StaffClientsNeedingAttention;
use App\Filament\Widgets\StaffClientStats;
use App\Filament\Widgets\StaffOnboardingFunnel;
use App\Models\AppConfiguration;
use App\Models\Cart;
use App\Models\CheckoutSession;
use App\Models\HomeTab;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Overview\ClientOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 3.3: the client's Overview. Sales tiles and the orders chart count only orders the
 * app placed (shopify_orders_mapping), for the signed-in client only.
 */
class ClientOverviewTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
        $this->owner = $this->makeClient($this->tenant);
        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function order(float $amount, string $at, string $currency = 'AED', ?Tenant $tenant = null): ShopifyOrderMapping
    {
        $tenant ??= $this->tenant;

        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => 'shopper@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => [],
            'line_items' => [],
        ]);
        $payment = PaymentTransaction::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tap',
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => $amount,
            'currency' => $currency,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $mapping = ShopifyOrderMapping::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'payment_transaction_id' => $payment->id,
            'shopify_order_id' => 'gid://shopify/Order/'.$session->id,
            'marked_paid_at' => Carbon::parse($at),
        ]);
        DB::table('shopify_orders_mapping')->where('id', $mapping->id)->update(['created_at' => Carbon::parse($at)]);

        return $mapping;
    }

    private function cart(int $quantity, string $lastActivity, ?Tenant $tenant = null): void
    {
        Cart::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'device_id' => (string) Str::uuid(),
            'shopify_cart_id' => 'cart-'.Str::random(6),
            'cart_data' => ['id' => 'c', 'lines' => [], 'total_quantity' => $quantity],
            'last_activity_at' => Carbon::parse($lastActivity),
        ]);
    }

    private function sales(int $days = 7): array
    {
        Cache::forget(ClientOverview::salesKey($this->tenant->id, $days));

        return app(ClientOverview::class)->sales($this->tenant, $days);
    }

    // ---------- Page ----------

    public function test_owner_opens_the_overview_with_the_client_widgets(): void
    {
        $this->get('/admin')
            ->assertOk()
            ->assertSeeLivewire(ClientSalesStats::class)
            ->assertSeeLivewire(ClientOrdersChart::class)
            ->assertSeeLivewire(ClientLiveContent::class)
            ->assertDontSeeLivewire(StaffClientStats::class)
            ->assertDontSeeLivewire(StaffOnboardingFunnel::class)
            ->assertDontSeeLivewire(StaffClientsNeedingAttention::class)
            ->assertSee('Last 30 days');
    }

    public function test_period_switch_changes_the_tiles(): void
    {
        $this->order(100, '2026-12-08 10:00');
        $this->order(50, '2026-11-20 10:00');

        Livewire::test(Dashboard::class)
            ->assertSet('filters.period', '7')
            ->set('filters.period', '30')
            ->assertSet('filters.period', '30');

        Livewire::test(ClientSalesStats::class, ['pageFilters' => ['period' => '7']])
            ->assertSee('Last 7 days, compared with the 7 days before')
            ->assertSee('AED 100.00');

        Livewire::test(ClientSalesStats::class, ['pageFilters' => ['period' => '30']])
            ->assertSee('Last 30 days, compared with the 30 days before')
            ->assertSee('AED 150.00');

        // Anything else falls back to 7 days.
        Livewire::test(ClientSalesStats::class, ['pageFilters' => ['period' => '365']])
            ->assertSee('Last 7 days');
    }

    // ---------- Tiles ----------

    public function test_tiles_on_seeded_orders_with_change_against_the_previous_period(): void
    {
        // Last 7 days: 3 orders, AED 600.
        $this->order(100, '2026-12-04 13:00');
        $this->order(200, '2026-12-08 09:00');
        $this->order(300, '2026-12-10 11:59');
        // The 7 days before: 2 orders, AED 200.
        $this->order(100, '2026-12-01 10:00');
        $this->order(100, '2026-11-27 08:00');
        // Older than 14 days: outside both 7-day periods.
        $this->order(999, '2026-11-20 10:00');
        // Another client's order never counts.
        $this->order(5000, '2026-12-09 10:00', tenant: Tenant::create(['name' => 'Other', 'status' => 'active']));

        $sales = $this->sales(7);

        $this->assertSame(['current' => 3, 'previous' => 2], $sales['orders']);
        $this->assertSame(['current' => '600.00', 'previous' => '200.00'], $sales['revenue']);
        $this->assertSame(['current' => '200.00', 'previous' => '100.00'], $sales['average']);
        $this->assertSame('AED', $sales['currency']);

        Livewire::test(ClientSalesStats::class, ['pageFilters' => ['period' => '7']])
            ->assertSeeInOrder(['App orders', '3', '+50% vs previous 7 days'])
            ->assertSeeInOrder(['App revenue', 'AED 600.00', '+200% vs previous 7 days'])
            ->assertSeeInOrder(['Average order value', 'AED 200.00', '+100% vs previous 7 days'])
            ->assertDontSee('5,000');

        // 30 days: all six of this client's orders; the 30 days before had none.
        $sales = $this->sales(30);
        $this->assertSame(['current' => 6, 'previous' => 0], $sales['orders']);
        $this->assertSame('1799.00', $sales['revenue']['current']);
        $this->assertSame('299.83', $sales['average']['current']);
    }

    public function test_a_drop_is_shown_in_red_and_more_abandoned_carts_too(): void
    {
        $this->order(100, '2026-12-09 10:00');
        $this->order(100, '2026-12-01 10:00');
        $this->order(100, '2026-12-01 11:00');

        $this->assertSame('−50% vs previous 7 days', ClientSalesStats::changeText(1, 2, 7));
        $this->assertSame('Same as the previous 7 days', ClientSalesStats::changeText(2, 2, 7));
        $this->assertSame('None in the previous 7 days', ClientSalesStats::changeText(2, 0, 7));
        $this->assertSame('No change from the previous 7 days', ClientSalesStats::changeText(0, 0, 7));

        Livewire::test(ClientSalesStats::class)
            ->assertSee('−50% vs previous 7 days')
            ->assertSeeHtml('fi-color-danger');
    }

    public function test_revenue_is_in_the_store_currency_and_other_currencies_are_left_out(): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['checkout' => ['currency' => 'KWD']]]);

        $this->order(10.5, '2026-12-09 10:00', 'KWD');
        $this->order(4.25, '2026-12-09 11:00', 'KWD');
        $this->order(80, '2026-12-09 12:00', 'USD');

        $sales = $this->sales(7);

        $this->assertSame('KWD', $sales['currency']);
        $this->assertSame(3, $sales['orders']['current']);
        $this->assertSame('14.750', $sales['revenue']['current']);
        $this->assertSame('7.375', $sales['average']['current']);
        $this->assertSame(1, $sales['other_currency_orders']);

        Livewire::test(ClientSalesStats::class)
            ->assertSee('KWD 14.750')
            ->assertSee('KWD 7.375')
            ->assertSee("Revenue is in KWD: 1 order in another currency isn't counted");
    }

    public function test_zero_data_shows_zeros_and_no_errors(): void
    {
        $sales = $this->sales(7);

        $this->assertSame(['current' => 0, 'previous' => 0], $sales['orders']);
        $this->assertSame(['current' => '0.00', 'previous' => '0.00'], $sales['revenue']);
        $this->assertSame(['current' => null, 'previous' => null], $sales['average']);
        $this->assertSame(['current' => 0, 'previous' => 0], $sales['abandoned_carts']);

        Livewire::test(ClientSalesStats::class)
            ->assertOk()
            ->assertSee('AED 0.00')
            ->assertSee('No app orders yet in this period')
            ->assertSee('No change from the previous 7 days');

        Livewire::test(ClientOrdersChart::class)
            ->assertOk()
            ->assertSee('No app orders in the last 14 days yet');

        Livewire::test(ClientLiveContent::class)
            ->assertOk()
            ->assertSee('Nothing with an end date is showing right now.')
            ->assertSee('Nothing starts in the next 14 days.');
    }

    public function test_abandoned_carts_have_items_and_sat_idle_for_a_day(): void
    {
        $this->cart(2, '2026-12-08 10:00');   // idle 2 days: abandoned this week
        $this->cart(1, '2026-12-04 13:00');   // idle 6 days: abandoned this week
        $this->cart(3, '2026-12-10 09:00');   // touched 3 hours ago: still shopping
        $this->cart(0, '2026-12-08 10:00');   // empty (e.g. after checkout)
        $this->cart(1, '2026-12-01 10:00');   // abandoned the week before
        $this->cart(4, '2026-11-01 10:00');   // too old for either week
        $this->cart(5, '2026-12-08 10:00', Tenant::create(['name' => 'Other', 'status' => 'active']));

        $this->assertSame(['current' => 2, 'previous' => 1], $this->sales(7)['abandoned_carts']);
        // 30 days: the three recent ones; the 30 days before hold the 1 Nov cart.
        $this->assertSame(['current' => 3, 'previous' => 1], $this->sales(30)['abandoned_carts']);

        Livewire::test(ClientSalesStats::class)
            ->assertSeeInOrder(['Abandoned carts', '2', '+100% vs previous 7 days'])
            ->assertSeeHtml('fi-color-danger');
    }

    public function test_abandoned_cart_windows_are_equal_and_shifted_back_a_day(): void
    {
        // Now is 10 Dec 12:00. 7 days: current [2 Dec 12:00, 9 Dec 12:00), previous [25 Nov 12:00, 2 Dec 12:00).
        $this->cart(1, '2026-12-09 12:00:00');  // idle exactly 24 h: not yet abandoned
        $this->cart(1, '2026-12-09 11:59:59');  // current, newest edge
        $this->cart(1, '2026-12-02 12:00:00');  // current, oldest edge
        $this->cart(1, '2026-12-02 11:59:59');  // previous, newest edge
        $this->cart(1, '2026-11-25 12:00:00');  // previous, oldest edge
        $this->cart(1, '2026-11-25 11:59:59');  // before both

        $this->assertSame(['current' => 2, 'previous' => 2], $this->sales(7)['abandoned_carts']);

        // 30 days: current [9 Nov 12:00, 9 Dec 12:00), previous [10 Oct 12:00, 9 Nov 12:00).
        $this->cart(1, '2026-11-09 11:59:59');
        $this->cart(1, '2026-10-10 12:00:00');
        $this->cart(1, '2026-10-10 11:59:59');

        $this->assertSame(['current' => 5, 'previous' => 2], $this->sales(30)['abandoned_carts']);
    }

    // ---------- Chart ----------

    public function test_chart_buckets_app_orders_into_the_last_14_days(): void
    {
        $this->order(10, '2026-12-10 00:00');  // today, first second
        $this->order(10, '2026-12-10 11:00');  // today
        $this->order(10, '2026-12-09 23:59');  // yesterday
        $this->order(10, '2026-11-27 00:00');  // 13 days ago: first bucket
        $this->order(10, '2026-11-26 23:59');  // 14 days ago: outside
        $this->order(10, '2026-12-10 10:00', tenant: Tenant::create(['name' => 'Other', 'status' => 'active']));

        $days = app(ClientOverview::class)->ordersPerDay($this->tenant);

        $this->assertCount(14, $days);
        $this->assertSame(['date' => '2026-11-27', 'orders' => 1], $days[0]);
        $this->assertSame(['date' => '2026-12-09', 'orders' => 1], $days[12]);
        $this->assertSame(['date' => '2026-12-10', 'orders' => 2], $days[13]);
        $this->assertSame(4, array_sum(array_column($days, 'orders')));
        $this->assertSame(0, $days[5]['orders']);

        Livewire::test(ClientOrdersChart::class)
            ->assertSee('Last 14 days, 4 orders in total.')
            ->assertSee('27 Nov')
            ->assertSee('10 Dec');
    }

    // ---------- Live now / Coming up ----------

    private static function promo(string $id, string $title, ?string $startsAt, ?string $endsAt, bool $visible = true): array
    {
        return [
            'id' => $id,
            'type' => 'promo_banner',
            'version' => 1,
            'visible' => $visible,
            'schedule' => ['starts_at' => $startsAt, 'ends_at' => $endsAt],
            'props' => [
                'image' => ['url' => 'https://cdn.example.com/promo.jpg', 'ratio' => 'banner'],
                'title' => ['en' => $title, 'ar' => null],
            ],
        ];
    }

    private function tab(array $sections, ?string $category = null, bool $published = true, ?array $draft = null): HomeTab
    {
        return HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => $category === null,
            'category_handle' => $category,
            'category_title' => $category ? ucfirst($category) : null,
            'name' => $category ?? 'Default tab',
            'status' => 'active',
            'sections' => $sections,
            'draft_sections' => $draft,
            'sections_source' => HomeTab::SOURCE_V2,
            'published_at' => $published ? now() : null,
        ]);
    }

    public function test_live_now_and_coming_up_come_from_published_schedules(): void
    {
        $this->tab([
            [
                'id' => 'sec_announce', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true,
                'props' => ['messages' => [['text' => ['en' => 'Free delivery this week', 'ar' => null]]], 'rotate_seconds' => 5],
            ],
            ['id' => 'sec_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => ['slides' => []]],
            self::promo('sec_live', 'Black Friday', '2026-12-01T00:00:00Z', '2026-12-12T18:00:00Z'),
            self::promo('sec_live_late', 'Winter sale', null, '2026-12-20T00:00:00Z'),
            self::promo('sec_soon', 'Gift guide', '2026-12-13T09:00:00Z', '2026-12-25T00:00:00Z'),
            self::promo('sec_later', 'New year', '2026-12-30T00:00:00Z', null),
            self::promo('sec_over', 'Old sale', '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z'),
            self::promo('sec_hidden', 'Hidden sale', null, '2026-12-15T00:00:00Z', visible: false),
            ['id' => 'sec_rail', 'type' => 'banner_grid', 'version' => 1, 'visible' => true, 'schedule' => ['starts_at' => null, 'ends_at' => '2026-12-15T00:00:00Z'], 'props' => ['title' => ['en' => 'Not in fashion', 'ar' => null]]],
        ], draft: [self::promo('sec_draft', 'Draft only', null, '2026-12-15T00:00:00Z')]);
        $this->tab([self::promo('sec_women', 'Women week', null, '2026-12-14T00:00:00Z')], 'women');
        $this->tab([self::promo('sec_unpublished', 'Unpublished tab', null, '2026-12-14T00:00:00Z')], 'men', published: false);
        $welcome = json_decode((string) file_get_contents(base_path('contracts/fixtures/welcome-v1/single-hero.json')), true);
        unset($welcome['ok']);
        $this->tenant->forceFill(['welcome_screens' => $welcome])->save();

        $content = app(ClientOverview::class)->liveContent($this->tenant);

        $this->assertSame(['Black Friday', 'Women week', 'Winter sale'], array_column($content['live'], 'name'));
        $this->assertSame(['Gift guide'], array_column($content['coming_up'], 'name'));
        $this->assertSame('2026-12-12T18:00:00Z', $content['live'][0]['ends_at']);
        $this->assertSame(['Default tab', 'Women', 'Default tab'], array_column($content['live'], 'tab'));
        $this->assertSame('Promo banner', $content['live'][0]['type']);
        $this->assertSame('live', $content['announcement']['status']);
        $this->assertSame('Free delivery this week', $content['announcement']['text']);
        $this->assertTrue($content['welcome_on']);

        $html = Livewire::test(ClientLiveContent::class)
            ->assertSeeInOrder(['Live now', 'Black Friday', 'Ends 12 Dec, 22:00', 'Women week', 'Winter sale', 'Coming up', 'Gift guide', 'Starts 13 Dec, 13:00'])
            ->assertSee('“Free delivery this week”', false)
            ->assertDontSee('Old sale')
            ->assertDontSee('Hidden sale')
            ->assertDontSee('Draft only')
            ->assertDontSee('Unpublished tab')
            ->assertDontSee('New year')
            ->assertDontSee('Not in fashion')
            ->html();

        $this->assertStringContainsString('href="'.HomeScreen::getUrl().'"', $html);
        $this->assertStringContainsString('href="'.e(HomeScreen::getUrl(['tab' => 'women'])).'"', $html);
        $this->assertStringContainsString('/admin/welcome-screens', $html);
        $this->assertMatchesRegularExpression('/data-row="welcome">(?:(?!<\/li>).)*>\s*On\s*</s', $html);
    }

    public function test_sections_over_the_theme_cap_are_not_listed(): void
    {
        $hero = fn (string $id, string $title, ?string $startsAt, ?string $endsAt): array => [
            'id' => $id, 'type' => 'hero', 'version' => 1, 'visible' => true,
            'schedule' => ['starts_at' => $startsAt, 'ends_at' => $endsAt],
            'props' => ['slides' => [['image' => ['url' => 'https://cdn.example.com/h.jpg', 'ratio' => 'hero'], 'title' => ['en' => $title, 'ar' => null]]]],
        ];
        $announcement = fn (string $id, string $text, ?string $startsAt): array => [
            'id' => $id, 'type' => 'announcement_bar', 'version' => 1, 'visible' => true,
            'schedule' => ['starts_at' => $startsAt, 'ends_at' => null],
            'props' => ['messages' => [['text' => ['en' => $text, 'ar' => null]]], 'rotate_seconds' => 5],
        ];

        // Fashion shows at most 1 hero and 1 announcement bar per tab.
        $this->tab([
            $hero('h1', 'First hero', null, '2026-12-12T00:00:00Z'),
            $hero('h2', 'Second hero', null, '2026-12-12T00:00:00Z'),
            $hero('h3', 'Hero after the first ends', '2026-12-12T00:00:00Z', null),
            $announcement('a1', 'Running bar', null),
            $announcement('a2', 'Bar that never shows', '2026-12-11T00:00:00Z'),
        ]);

        $content = app(ClientOverview::class)->liveContent($this->tenant);

        $this->assertSame(['First hero'], array_column($content['live'], 'name'));
        $this->assertSame(['Hero after the first ends'], array_column($content['coming_up'], 'name'));
        $this->assertSame('Running bar', $content['announcement']['text']);
    }

    public function test_announcement_bar_and_welcome_screens_off(): void
    {
        $this->tab([self::promo('sec_soon', 'Gift guide', '2026-12-13T09:00:00Z', null)]);

        $content = app(ClientOverview::class)->liveContent($this->tenant);

        $this->assertSame('off', $content['announcement']['status']);
        $this->assertFalse($content['welcome_on']);

        Livewire::test(ClientLiveContent::class)
            ->assertSeeInOrder(['Welcome screens', 'Off', 'Announcement bar', 'Off']);
    }

    public function test_scheduled_announcement_bar_shows_when_it_starts(): void
    {
        $this->tab([[
            'id' => 'sec_announce', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true,
            'schedule' => ['starts_at' => '2026-12-11T08:00:00Z', 'ends_at' => null],
            'props' => ['messages' => [['text' => ['en' => 'Holiday hours', 'ar' => null]]], 'rotate_seconds' => 5],
        ]]);

        Livewire::test(ClientLiveContent::class)->assertSee(['Starts 11 Dec, 12:00', 'Times in Dubai (GMT+4)']);
    }

    public function test_home_screen_link_opens_the_tab(): void
    {
        Http::fake(['*/graphql.json' => Http::response(['data' => ['menu' => ['items' => [
            ['id' => 'gid://shopify/MenuItem/1', 'title' => 'Women', 'type' => 'COLLECTION', 'url' => 'https://shop.example.com/collections/women', 'resource' => ['id' => 'gid://shopify/Collection/1', 'handle' => 'women', 'title' => 'Women']],
        ]]]])]);
        $this->tenant->forceFill(['shopify_shop_domain' => 'acme.myshopify.com', 'shopify_storefront_token' => 'token'])->save();
        $this->tab([], 'women');

        Livewire::withQueryParams(['tab' => 'women'])->test(HomeScreen::class)->assertSet('activeTab', 'women');
        Livewire::withQueryParams(['tab' => 'unknown'])->test(HomeScreen::class)->assertSet('activeTab', null);
    }

    // ---------- Scoping and roles ----------

    public function test_each_client_sees_only_their_own_numbers(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $this->order(111, '2026-12-09 10:00');
        $this->order(222, '2026-12-09 10:00', tenant: $other);
        $this->order(333, '2026-12-09 11:00', tenant: $other);

        Livewire::test(ClientSalesStats::class)->assertSee('AED 111.00')->assertDontSee('AED 555.00');

        $this->actingAs($this->makeClient($other));

        Livewire::test(ClientSalesStats::class)->assertSee('AED 555.00')->assertDontSee('AED 111.00');
        Livewire::test(ClientOrdersChart::class)->assertSee('2 orders in total');

        $this->assertTrue(Cache::has(ClientOverview::salesKey($this->tenant->id, 7)));
        $this->assertTrue(Cache::has(ClientOverview::salesKey($other->id, 7)));
    }

    public function test_admin_sees_sales_and_editor_sees_live_content_without_edit_links(): void
    {
        $this->owner->syncRoles(['admin']);
        $this->get('/admin')->assertOk()->assertSeeLivewire(ClientSalesStats::class);

        $this->owner->syncRoles(['editor']);
        $this->tab([self::promo('sec_live', 'Black Friday', null, '2026-12-12T18:00:00Z')]);

        $this->get('/admin')
            ->assertOk()
            ->assertDontSeeLivewire(ClientSalesStats::class)
            ->assertDontSeeLivewire(ClientOrdersChart::class)
            ->assertSeeLivewire(ClientLiveContent::class)
            ->assertDontSee('Last 30 days');

        $html = Livewire::test(ClientLiveContent::class)->assertSee('Black Friday')->html();
        $this->assertStringNotContainsString('/admin/home-screen', $html);
        $this->assertStringNotContainsString('/admin/welcome-screens', $html);

        Livewire::test(ClientSalesStats::class)->assertForbidden();
        Livewire::test(ClientOrdersChart::class)->assertForbidden();
    }

    public function test_staff_and_unlinked_accounts_get_no_client_widgets(): void
    {
        $this->actingAs($this->makeStaff());

        foreach ([ClientSalesStats::class, ClientOrdersChart::class, ClientLiveContent::class] as $widget) {
            $this->assertFalse($widget::canView());
            Livewire::test($widget)->assertForbidden();
        }

        $unlinked = User::create(['name' => 'Nobody', 'email' => 'nobody@owner.test', 'password' => 'secret']);
        $unlinked->assignRole('owner');
        $this->actingAs($unlinked);

        $this->get('/admin')->assertOk()->assertDontSeeLivewire(ClientSalesStats::class)->assertDontSeeLivewire(ClientLiveContent::class);
    }

    // ---------- Caching ----------

    public function test_numbers_are_cached_per_client_for_five_minutes(): void
    {
        $overview = app(ClientOverview::class);
        $this->order(100, '2026-12-09 10:00');

        $this->assertSame(1, $overview->sales($this->tenant, 7)['orders']['current']);
        $this->assertSame(1, $overview->ordersPerDay($this->tenant)[12]['orders']);

        $this->order(100, '2026-12-09 11:00');

        $this->assertSame(1, $overview->sales($this->tenant, 7)['orders']['current']);
        $this->assertSame(1, $overview->ordersPerDay($this->tenant)[12]['orders']);
        $this->assertSame(2, $overview->sales($this->tenant, 30)['orders']['current'], '30 days has its own key');

        $this->travel(ClientOverview::TTL + 1)->seconds();

        $this->assertSame(2, $overview->sales($this->tenant, 7)['orders']['current']);
        $this->assertSame(2, $overview->ordersPerDay($this->tenant)[12]['orders']);
    }

    public function test_chart_cache_is_kept_per_day(): void
    {
        $overview = app(ClientOverview::class);

        $this->travelTo(Carbon::parse('2026-12-10 23:58:00'));
        $this->order(100, '2026-12-10 10:00');
        $this->assertSame('2026-12-10', $overview->ordersPerDay($this->tenant)[13]['date']);
        $this->assertTrue(Cache::has(ClientOverview::chartKey($this->tenant->id, '2026-12-10')));

        // Two minutes later it's a new day: a new 14 days, not the cached ones.
        $this->travelTo(Carbon::parse('2026-12-11 00:00:30'));
        $days = $overview->ordersPerDay($this->tenant);
        $this->assertSame('2026-12-11', $days[13]['date']);
        $this->assertSame(['date' => '2026-12-10', 'orders' => 1], $days[12]);
        $this->assertSame(ClientOverview::chartKey($this->tenant->id, '2026-12-11'), ClientOverview::chartKey($this->tenant->id));
    }

    public function test_publishing_and_welcome_changes_refresh_live_content(): void
    {
        $overview = app(ClientOverview::class);
        $tab = $this->tab([]);

        $this->assertSame([], $overview->liveContent($this->tenant)['live']);
        $this->assertTrue(Cache::has(ClientOverview::liveKey($this->tenant->id)));

        $otherTenant = Tenant::create(['name' => 'Other', 'status' => 'active']);
        Cache::put(ClientOverview::liveKey($otherTenant->id), ['kept'], 300);

        $tab->update(['sections' => [self::promo('sec_live', 'Black Friday', null, '2026-12-12T18:00:00Z')]]);

        $this->assertFalse(Cache::has(ClientOverview::liveKey($this->tenant->id)));
        $this->assertSame(['Black Friday'], array_column($overview->liveContent($this->tenant)['live'], 'name'));

        // A draft save changes nothing shoppers see: the cached list stays.
        $tab->update(['draft_sections' => [], 'draft_updated_at' => now()]);
        $this->assertTrue(Cache::has(ClientOverview::liveKey($this->tenant->id)));

        $this->tenant->forceFill(['welcome_screens' => ['version' => 1, 'enabled' => false, 'preset' => null, 'screens' => []]])->save();
        $this->assertFalse(Cache::has(ClientOverview::liveKey($this->tenant->id)));

        $this->assertSame(['kept'], Cache::get(ClientOverview::liveKey($otherTenant->id)), 'other clients keep their entry');
    }
}
