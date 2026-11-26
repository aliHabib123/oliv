<?php

namespace Tests\Feature\Filament;

use App\Filament\Widgets\CartEventsChart;
use App\Filament\Widgets\CartStatsOverview;
use App\Filament\Widgets\RecentCheckoutsTable;
use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Overview\ClientOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 3.7: the cart analytics widgets count native checkouts (checkout_sessions) and app orders
 * (shopify_orders_mapping, as on the Overview) now that the web checkout is gone.
 */
class CheckoutDashboardsTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Carbon::setTestNow('2026-11-26 12:00:00');

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->actingAs($this->makeClient($this->tenant));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function checkoutSession(string $at, float $amount = 100, string $currency = 'AED', string $status = CheckoutSession::STATUS_PENDING, bool $guest = false, ?Tenant $tenant = null): CheckoutSession
    {
        $session = CheckoutSession::create([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'customer_email' => $guest ? 'info@yottocode.com' : 'sara@example.com',
            'customer_email_is_guest_fallback' => $guest,
            'customer_phone' => '+971500000000',
            'shipping_address' => [],
            'line_items' => [],
        ]);
        DB::table('checkout_sessions')->where('id', $session->id)->update(['created_at' => Carbon::parse($at)]);

        return $session->fresh();
    }

    private function order(CheckoutSession $session, string $at): void
    {
        $session->update(['status' => CheckoutSession::STATUS_ORDER_CREATED]);
        $payment = PaymentTransaction::create([
            'tenant_id' => $session->tenant_id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tap',
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => $session->amount,
            'currency' => $session->currency,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $mapping = ShopifyOrderMapping::create([
            'tenant_id' => $session->tenant_id,
            'checkout_session_id' => $session->id,
            'payment_transaction_id' => $payment->id,
            'shopify_order_id' => 'order-'.$session->id,
        ]);
        DB::table('shopify_orders_mapping')->where('id', $mapping->id)->update(['created_at' => Carbon::parse($at)]);
    }

    public function test_stats_count_sessions_and_match_the_overview(): void
    {
        $this->order($this->checkoutSession('2026-11-20 10:00', 120), '2026-11-20 10:05');
        $this->order($this->checkoutSession('2026-11-25 09:00', 80.5), '2026-11-25 09:02');
        $this->order($this->checkoutSession('2026-11-25 11:00', 50, 'USD'), '2026-11-25 11:01');
        $this->checkoutSession('2026-11-24 08:00');
        $this->checkoutSession('2026-10-01 08:00');
        $this->order($this->checkoutSession('2026-11-25 09:00', 999, tenant: Tenant::create(['name' => 'Other', 'status' => 'active'])), '2026-11-25 09:01');

        $sales = app(ClientOverview::class)->sales($this->tenant, 30);
        $this->assertSame(3, $sales['orders']['current']);
        $this->assertSame('200.50', $sales['revenue']['current']);

        Livewire::test(CartStatsOverview::class)
            ->assertSeeInOrder(['Checkouts Created', '4', 'Orders Completed', '3', 'Conversion rate: 75%', 'Total Order Value', 'AED 200.50', '1 order in other currencies not included']);
    }

    public function test_chart_counts_checkouts_and_orders_per_day(): void
    {
        $this->order($this->checkoutSession('2026-11-25 09:00'), '2026-11-26 01:00');
        $this->checkoutSession('2026-11-25 10:00');
        $this->checkoutSession('2026-11-26 10:00');

        $data = (new \ReflectionMethod(CartEventsChart::class, 'getData'))->invoke(new CartEventsChart);
        $series = array_column($data['datasets'], 'data', 'label');

        $this->assertSame([0, 0, 0, 0, 0, 2, 1], $series['Checkouts']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 1], $series['Orders']);
    }

    public function test_recent_checkouts_list_sessions_with_their_order(): void
    {
        $placed = $this->checkoutSession('2026-11-25 09:00');
        $this->order($placed, '2026-11-25 09:05');
        $guest = $this->checkoutSession('2026-11-26 09:00', guest: true);
        $failed = $this->checkoutSession('2026-11-26 10:00', status: CheckoutSession::STATUS_FAILED);

        Livewire::test(RecentCheckoutsTable::class)
            ->assertCanSeeTableRecords([$failed, $guest, $placed], inOrder: true)
            ->assertTableColumnFormattedStateSet('status', 'Order created', $placed)
            ->assertTableColumnFormattedStateSet('status', 'Failed', $failed)
            ->assertTableColumnFormattedStateSet('status', 'In progress', $guest)
            ->assertTableColumnFormattedStateSet('customer_email', 'Guest', $guest)
            ->assertTableColumnFormattedStateSet('customer_email', 'sara@example.com', $placed)
            ->assertDontSee('info@yottocode.com');
    }
}
