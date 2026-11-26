<?php

namespace Tests\Feature\Push;

use App\Filament\Pages\SendNotification;
use App\Models\Cart;
use App\Models\CheckoutSession;
use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\PaymentTransaction;
use App\Models\PushSend;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OneSignal\OneSignalService;
use App\Services\Push\PushAudience;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 3.10: the Send push page targets all devices, one customer or a customer segment,
 * always within the signed-in user's client, and records every send.
 */
class SendPushPageTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $mine;

    private Tenant $other;

    private User $owner;

    /** @var list<list<string>> player ids of each OneSignal call */
    private array $sent = [];

    /** @var list<int> 1-based OneSignal calls that answer with an error */
    private array $failCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        foreach (['super_admin', 'owner', 'admin', 'editor'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        config(['services.onesignal.app_id' => 'app-id', 'services.onesignal.api_key' => 'api-key']);
        Http::preventStrayRequests();
        Http::fake(['onesignal.com/*' => function (Request $request) {
            $this->sent[] = $request['include_player_ids'];

            if (in_array(count($this->sent), $this->failCalls, true)) {
                return Http::response(['errors' => ['Rate limit exceeded']], 429);
            }

            return Http::response(['id' => 'notification-'.count($this->sent), 'recipients' => count($request['include_player_ids'])]);
        }]);

        $this->mine = Tenant::create(['name' => 'Mine', 'status' => 'active']);
        $this->other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $this->owner = $this->makeClient($this->mine);
    }

    private function customer(Tenant $tenant, string $customerId, string $email, string $first = 'Sara', string $last = 'Ali'): KnownCustomer
    {
        return KnownCustomer::create([
            'tenant_id' => $tenant->id, 'customer_id' => $customerId, 'email' => $email,
            'first_name' => $first, 'last_name' => $last, 'last_seen_at' => now(),
        ]);
    }

    private function device(Tenant $tenant, string $pushToken, ?string $customerId = null, bool $active = true): DeviceToken
    {
        $token = $customerId === null ? null : CustomerToken::create([
            'tenant_id' => $tenant->id,
            'token_hash' => hash('sha256', Str::random(40)),
            'customer_id' => $customerId,
            'platform_token' => 'store-session',
            'expires_at' => $active ? now()->addDays(14) : now()->subMinute(),
        ]);

        return DeviceToken::registerToken(tenantId: $tenant->id, pushToken: $pushToken, customerToken: $token);
    }

    private function order(Tenant $tenant, string $customerId, int $daysAgo): void
    {
        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'amount' => '100.00',
            'currency' => 'AED',
            'customer_id' => $customerId,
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
            'amount' => '100.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $mapping = ShopifyOrderMapping::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'payment_transaction_id' => $payment->id,
            'shopify_order_id' => 'gid://shopify/Order/'.$session->id,
        ]);
        DB::table('shopify_orders_mapping')->where('id', $mapping->id)->update(['created_at' => now()->subDays($daysAgo)]);
    }

    private function cart(Tenant $tenant, ?string $customerId, int $quantity, int $idleHours): void
    {
        Cart::create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customerId,
            'device_id' => Str::random(12),
            'shopify_cart_id' => 'cart-'.Str::random(6),
            'cart_data' => ['lines' => [], 'total_quantity' => $quantity],
            'last_activity_at' => now()->subHours($idleHours),
        ]);
    }

    private function sendFrom(array $form)
    {
        $this->actingAs($this->owner);

        return Livewire::test(SendNotification::class)
            ->fillForm($form + ['title' => 'Hello', 'message' => 'Sale today'])
            ->call('send');
    }

    private function sentTo(): array
    {
        $ids = array_merge(...$this->sent ?: [[]]);
        sort($ids);

        return $ids;
    }

    public function test_all_devices_still_reaches_every_device_of_the_client(): void
    {
        $this->device($this->mine, 'guest');
        $this->device($this->mine, 'sara', 'c-sara');
        $this->device($this->other, 'other-guest');

        $this->sendFrom(['target' => PushAudience::ALL_DEVICES])->assertHasNoFormErrors()->assertNotified('Notification sent successfully');

        $this->assertSame(['guest', 'sara'], $this->sentTo());
        $send = PushSend::sole();
        $this->assertSame([$this->mine->id, $this->owner->id, PushAudience::ALL_DEVICES, 2, 2, PushSend::STATUS_SENT], [
            $send->tenant_id, $send->user_id, $send->target, $send->device_count, $send->recipients, $send->status,
        ]);
    }

    public function test_one_customer_reaches_only_that_customers_signed_in_devices(): void
    {
        $this->customer($this->mine, 'c-sara', 'sara@example.com');
        $this->device($this->mine, 'sara-phone', 'c-sara');
        $this->device($this->mine, 'sara-old-phone', 'c-sara', active: false);
        $this->device($this->mine, 'omar-phone', 'c-omar');
        $this->device($this->mine, 'guest');

        $this->sendFrom(['target' => PushAudience::CUSTOMER, 'customer_id' => 'c-sara'])->assertHasNoFormErrors()->assertNotified('Notification sent successfully');

        $this->assertSame(['sara-phone'], $this->sentTo());
        $send = PushSend::sole();
        $this->assertSame(['customer_id' => 'c-sara'], $send->target_options);
        $this->assertSame([1, 1], [$send->customer_count, $send->device_count]);
    }

    public function test_a_customer_of_another_client_cannot_be_targeted(): void
    {
        $this->customer($this->other, 'c-foreign', 'foreign@example.com');
        $this->device($this->other, 'foreign-phone', 'c-foreign');

        $this->sendFrom(['target' => PushAudience::CUSTOMER, 'customer_id' => 'c-foreign'])->assertHasFormErrors(['customer_id']);

        $this->assertSame([], $this->sent);
        $this->assertSame(0, PushSend::count());
    }

    public function test_customer_search_only_finds_the_clients_own_customers(): void
    {
        $this->customer($this->mine, 'c-sara', 'sara@example.com');
        $this->customer($this->mine, 'c-omar', 'omar@example.com', 'Omar', 'Haddad');
        $this->customer($this->other, 'c-foreign', 'sara@other.example', 'Sara', 'Other');

        $this->assertSame(['c-sara' => 'Sara Ali <sara@example.com>'], KnownCustomer::search($this->mine, 'sara'));
        $this->assertSame(['c-omar' => 'Omar Haddad <omar@example.com>'], KnownCustomer::search($this->mine, 'HADDAD'));
        $this->assertSame([], KnownCustomer::search($this->mine, 'other.example'));
        $this->assertSame([], KnownCustomer::search($this->mine, '  '));
        $this->assertSame(['c-foreign'], array_keys(KnownCustomer::search($this->other, 'sara')));
    }

    public function test_all_signed_in_customers(): void
    {
        $this->device($this->mine, 'sara', 'c-sara');
        $this->device($this->mine, 'sara-tablet', 'c-sara');
        $this->device($this->mine, 'omar', 'c-omar');
        $this->device($this->mine, 'expired', 'c-expired', active: false);
        $this->device($this->mine, 'guest');
        $this->device($this->other, 'other', 'c-other');

        $this->sendFrom(['target' => PushAudience::SIGNED_IN])->assertHasNoFormErrors();

        $this->assertSame(['omar', 'sara', 'sara-tablet'], $this->sentTo());
        $this->assertSame([2, 3], [PushSend::sole()->customer_count, PushSend::sole()->device_count]);
    }

    public function test_customers_who_ordered_in_the_last_n_days(): void
    {
        $this->device($this->mine, 'recent', 'c-recent');
        $this->device($this->mine, 'old', 'c-old');
        $this->device($this->mine, 'never', 'c-never');
        $this->device($this->other, 'other', 'c-other');
        $this->order($this->mine, 'c-recent', 3);
        $this->order($this->mine, 'c-old', 40);
        $this->order($this->other, 'c-other', 1);
        // A shopper of the other client with the same store id as one of ours.
        $this->order($this->other, 'c-never', 1);

        $this->sendFrom(['target' => PushAudience::ORDERED_RECENTLY, 'days' => 7])->assertHasNoFormErrors();

        $this->assertSame(['recent'], $this->sentTo());
        $this->assertSame(['days' => 7], PushSend::sole()->target_options);

        $this->sent = [];
        $this->sendFrom(['target' => PushAudience::ORDERED_RECENTLY, 'days' => 60])->assertHasNoFormErrors();
        $this->assertSame(['old', 'recent'], $this->sentTo());
    }

    public function test_days_must_be_in_range(): void
    {
        $this->sendFrom(['target' => PushAudience::ORDERED_RECENTLY, 'days' => 0])->assertHasFormErrors(['days']);
        $this->sendFrom(['target' => PushAudience::ORDERED_RECENTLY, 'days' => PushAudience::MAX_DAYS + 1])->assertHasFormErrors(['days']);

        $this->assertSame([], $this->sent);
    }

    public function test_customers_with_an_abandoned_cart(): void
    {
        $this->device($this->mine, 'abandoned', 'c-abandoned');
        $this->device($this->mine, 'fresh', 'c-fresh');
        $this->device($this->mine, 'empty', 'c-empty');
        $this->device($this->mine, 'stale', 'c-stale');
        $this->device($this->mine, 'guest-cart');
        $this->device($this->other, 'other', 'c-other');
        $this->cart($this->mine, 'c-abandoned', 2, idleHours: 30);
        $this->cart($this->mine, 'c-fresh', 1, idleHours: 2);
        $this->cart($this->mine, 'c-empty', 0, idleHours: 30);
        $this->cart($this->mine, 'c-stale', 1, idleHours: 24 * 45);
        $this->cart($this->mine, null, 3, idleHours: 30);
        $this->cart($this->other, 'c-other', 1, idleHours: 30);
        // The other client's abandoned cart for a store id that is signed in here.
        $this->cart($this->other, 'c-fresh', 1, idleHours: 30);

        $this->sendFrom(['target' => PushAudience::ABANDONED_CART])->assertHasNoFormErrors();

        $this->assertSame(['abandoned'], $this->sentTo());
    }

    public function test_a_target_without_devices_is_recorded_and_nothing_is_sent(): void
    {
        $this->device($this->mine, 'guest');

        $this->sendFrom(['target' => PushAudience::SIGNED_IN])->assertNotified('Failed to send notification');

        $this->assertSame([], $this->sent);
        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_NO_DEVICES, 0, 0], [$send->status, $send->device_count, $send->recipients]);
    }

    public function test_the_recipient_summary_follows_the_target(): void
    {
        $this->customer($this->mine, 'c-sara', 'sara@example.com');
        $this->device($this->mine, 'sara', 'c-sara');
        $this->device($this->mine, 'guest');
        $this->actingAs($this->owner);

        Livewire::test(SendNotification::class)
            ->assertSee('2 device(s) will receive this notification')
            ->fillForm(['target' => PushAudience::SIGNED_IN])
            ->assertSee('1 customer(s) on 1 device(s) will receive this notification')
            ->fillForm(['target' => PushAudience::CUSTOMER])
            ->assertSee('Pick a customer');
    }

    private function guestDevices(Tenant $tenant, int $count): void
    {
        foreach (array_chunk(range(1, $count), 500) as $numbers) {
            DeviceToken::insert(array_map(fn (int $i) => [
                'tenant_id' => $tenant->id, 'push_token' => "player-{$tenant->id}-{$i}", 'provider' => 'onesignal',
                'created_at' => now(), 'updated_at' => now(),
            ], $numbers));
        }
    }

    public function test_large_audiences_are_sent_in_batches(): void
    {
        $this->guestDevices($this->mine, OneSignalService::MAX_PLAYER_IDS + 5);
        $this->guestDevices($this->other, 3);

        $this->sendFrom(['target' => PushAudience::ALL_DEVICES])->assertNotified('Notification sent successfully');

        $this->assertSame([OneSignalService::MAX_PLAYER_IDS, 5], array_map('count', $this->sent));
        $this->assertSame(OneSignalService::MAX_PLAYER_IDS + 5, count(array_unique($this->sentTo())));
        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_SENT, OneSignalService::MAX_PLAYER_IDS + 5, OneSignalService::MAX_PLAYER_IDS + 5, 0], [
            $send->status, $send->device_count, $send->recipients, $send->failed_count,
        ]);
    }

    public function test_a_partly_failed_send_is_recorded_and_reported(): void
    {
        $this->guestDevices($this->mine, OneSignalService::MAX_PLAYER_IDS + 5);
        $this->failCalls = [2];

        $this->sendFrom(['target' => PushAudience::ALL_DEVICES])->assertNotified(
            Notification::make()
                ->title('Notification partly sent')
                ->body('Sent to '.OneSignalService::MAX_PLAYER_IDS.' device(s). 5 of '.(OneSignalService::MAX_PLAYER_IDS + 5).' device(s) failed: Rate limit exceeded')
                ->warning()
        );

        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_PARTIAL, OneSignalService::MAX_PLAYER_IDS, 5, 'Rate limit exceeded'], [
            $send->status, $send->recipients, $send->failed_count, $send->error,
        ]);
    }

    public function test_a_send_where_every_batch_fails_is_recorded_as_failed(): void
    {
        $this->device($this->mine, 'guest');
        $this->failCalls = [1];

        $this->sendFrom(['target' => PushAudience::ALL_DEVICES])->assertNotified('Failed to send notification');

        $send = PushSend::sole();
        $this->assertSame([PushSend::STATUS_FAILED, 0, 1], [$send->status, $send->recipients, $send->failed_count]);
    }

    public function test_the_recipient_count_is_counted_in_the_database(): void
    {
        $this->device($this->mine, 'sara', 'c-sara');
        $this->device($this->mine, 'sara-tablet', 'c-sara');
        $this->device($this->mine, 'guest');

        DB::enableQueryLog();
        $count = app(PushAudience::class)->count($this->mine, PushAudience::SIGNED_IN);
        $queries = array_column(DB::getQueryLog(), 'query');

        $this->assertSame(['customers' => 1, 'devices' => 2], $count);
        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('count(', strtolower($query));
        }
    }
}
