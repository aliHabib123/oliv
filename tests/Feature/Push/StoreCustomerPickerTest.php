<?php

namespace Tests\Feature\Push;

use App\Filament\Pages\SendNotification;
use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Push\PushAudience;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.15: the one-customer picker searches the client's whole store customer list (not
 * only shoppers seen in the app), marks customers with no signed-in device, and stays
 * scoped to the client.
 */
class StoreCustomerPickerTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $mine;

    private Tenant $other;

    private FakeCommerceProvider $store;

    private FakeCommerceProvider $otherStore;

    private User $owner;

    /** @var list<list<string>> */
    private array $sent = [];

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

            return Http::response(['id' => 'notification-1', 'recipients' => count($request['include_player_ids'])]);
        }]);

        $this->mine = Tenant::create(['name' => 'Mine', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->other = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->store = FakeCommerceProvider::withSampleCatalog();
        $this->otherStore = FakeCommerceProvider::withSampleCatalog();
        $stores = [$this->mine->id => $this->store, $this->other->id => $this->otherStore];
        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $stores[$tenant->id]);

        $this->owner = $this->makeClient($this->mine);
    }

    private function device(Tenant $tenant, string $pushToken, string $customerId): void
    {
        $token = CustomerToken::create([
            'tenant_id' => $tenant->id,
            'token_hash' => hash('sha256', Str::random(40)),
            'customer_id' => $customerId,
            'platform_token' => 'store-session',
            'expires_at' => now()->addDays(14),
        ]);

        DeviceToken::registerToken(tenantId: $tenant->id, pushToken: $pushToken, customerToken: $token);
    }

    private function page(): Testable
    {
        $this->actingAs($this->owner);

        return Livewire::test(SendNotification::class)->fillForm(['target' => PushAudience::CUSTOMER]);
    }

    private function search(Testable $page, string $term): array
    {
        $select = collect($page->instance()->form->getFlatFields())->first(fn ($field) => $field->getStatePath() === 'data.customer_id');

        $page->call('callSchemaComponentMethod', $select->getKey(), 'getSearchResultsForJs', ['search' => $term]);

        return collect($page->effects['returns'] ?? [])->last() ?? [];
    }

    private function labels(array $results): array
    {
        return collect($results)->mapWithKeys(fn (array $option) => [$option['value'] => $option['label']])->all();
    }

    public function test_the_picker_finds_store_customers_who_never_used_the_app(): void
    {
        $sara = $this->store->seedCustomer('sara@example.com', attributes: ['first_name' => 'Sara', 'last_name' => 'Ali']);
        $saraTwo = $this->store->seedCustomer('sara.k@example.com', attributes: ['first_name' => 'Sara', 'last_name' => 'Khan']);
        $this->store->seedCustomer('omar@example.com', attributes: ['first_name' => 'Omar']);
        $this->device($this->mine, 'sara-phone', $sara);

        $labels = $this->labels($this->search($this->page(), 'sara'));

        $this->assertSame([
            $saraTwo => 'Sara Khan <sara.k@example.com> (no device)',
            $sara => 'Sara Ali <sara@example.com>',
        ], $labels);
        $this->assertSame(['sara'], $this->store->customerSearches);
        $this->assertSame(0, KnownCustomer::count());
    }

    public function test_the_picker_never_shows_another_clients_customers(): void
    {
        $this->otherStore->seedCustomer('sara@other.example', attributes: ['first_name' => 'Sara']);
        $mine = $this->store->seedCustomer('sara@example.com', attributes: ['first_name' => 'Sara']);
        KnownCustomer::create(['tenant_id' => $this->other->id, 'customer_id' => 'c-foreign', 'email' => 'sara@foreign.example', 'last_seen_at' => now()]);

        $this->assertSame([$mine], array_keys($this->labels($this->search($this->page(), 'sara'))));
        $this->assertSame([], $this->otherStore->customerSearches);
    }

    public function test_sending_to_a_store_customer_with_devices(): void
    {
        $sara = $this->store->seedCustomer('sara@example.com', attributes: ['first_name' => 'Sara']);
        $this->device($this->mine, 'sara-phone', $sara);
        $this->device($this->other, 'other-phone', $sara);

        $page = $this->page();
        $this->search($page, 'sara');
        $page->fillForm(['customer_id' => $sara, 'title' => 'Hello', 'message' => 'Sale today'])
            ->call('send')
            ->assertHasNoFormErrors()
            ->assertNotified('Notification sent successfully');

        $this->assertSame([['sara-phone']], $this->sent);
        $this->assertSame(['customer_id' => $sara], PushSend::sole()->target_options);
    }

    public function test_sending_to_a_customer_without_a_device_is_a_clear_no_op(): void
    {
        $omar = $this->store->seedCustomer('omar@example.com', attributes: ['first_name' => 'Omar']);

        $page = $this->page();
        $this->search($page, 'omar');
        $page->fillForm(['customer_id' => $omar])
            ->assertSee('This customer isn&#039;t signed in to the app on any device, so nothing will be sent', false)
            ->fillForm(['title' => 'Hello', 'message' => 'Sale today'])
            ->call('send')
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()->title('Nothing sent')->body('This customer isn\'t signed in to the app on any device.')->warning());

        $this->assertSame([], $this->sent);
        $this->assertSame([PushSend::STATUS_NO_DEVICES, 0], [PushSend::sole()->status, PushSend::sole()->recipients]);
    }

    public function test_a_customer_id_the_search_did_not_return_cannot_be_picked(): void
    {
        $foreign = $this->otherStore->seedCustomer('foreign@example.com');
        $this->device($this->mine, 'collision', $foreign);

        $page = $this->page();
        $this->search($page, 'foreign');
        $page->fillForm(['customer_id' => $foreign, 'title' => 'Hello', 'message' => 'Sale today'])
            ->call('send')
            ->assertHasFormErrors(['customer_id']);

        $this->assertSame([], $this->sent);
        $this->assertSame(0, PushSend::count());
    }

    public function test_the_found_customers_cannot_be_set_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->page()->set('customerLabels', ['c-foreign' => 'Foreign']);
    }

    public function test_when_the_store_cannot_be_searched_the_picker_falls_back_to_app_customers(): void
    {
        $this->store->customersDown = true;
        KnownCustomer::create(['tenant_id' => $this->mine->id, 'customer_id' => 'c-sara', 'email' => 'sara@example.com', 'first_name' => 'Sara', 'last_seen_at' => now()]);
        KnownCustomer::create(['tenant_id' => $this->other->id, 'customer_id' => 'c-foreign', 'email' => 'sara@other.example', 'last_seen_at' => now()]);
        $this->device($this->mine, 'sara-phone', 'c-sara');

        $this->assertSame(['c-sara' => 'Sara <sara@example.com>'], $this->labels($this->search($this->page(), 'sara')));
    }
}
