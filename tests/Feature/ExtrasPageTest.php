<?php

namespace Tests\Feature;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use App\Filament\Pages\Extras;
use App\Filament\Resources\TenantResource;
use App\Filament\Resources\TenantResource\Pages\EditTenant;
use App\Filament\Resources\TenantResource\RelationManagers\AddonPurchasesRelationManager;
use App\Mail\ExtraReceiptEmail;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\AddonPurchase;
use App\Models\Country;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Checkout\Session as StripeSession;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\SignsStripeWebhooks;
use Tests\TestCase;

/**
 * Card 7.2: the client's Extras page buys one-time extras through Stripe Checkout (payment
 * mode); a purchase is recorded, and receipted, once Stripe confirms it, and only once.
 */
class ExtrasPageTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;
    use SignsStripeWebhooks;

    private Tenant $tenant;

    private User $owner;

    private Addon $storeAccounts;

    private Addon $extraWork;

    private Addon $loyalty;

    private Addon $onRequest;

    /** @var list<array> Stripe Checkout parameters, one per Buy. */
    private array $checkouts = [];

    /** @var array<string, array> Checkout sessions Stripe returns, by id. */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Mail::fake();
        config()->set('services.stripe.webhook_secret', 'whsec_test');
        config()->set('yottocode.support_email', 'help@yottocode.test');

        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true]);
        $package = Package::create(['name' => 'Starter', 'description' => '', 'features' => [], 'is_active' => true]);

        $this->owner = $this->makeClient();
        $this->tenant = $this->owner->tenant;
        $this->tenant->update(['name' => 'Acme Store']);
        Subscription::create(['tenant_id' => $this->tenant->id, 'package_id' => $package->id, 'billing_period' => 'monthly', 'country_code' => 'AE', 'selected_addons' => [], 'status' => 'active', 'subscribed_at' => now(), 'activated_at' => now()]);

        $this->storeAccounts = Addon::create(['name' => 'We open your store accounts', 'billing_type' => AddonBillingType::OneTime, 'unit' => AddonUnit::Once, 'is_active' => true]);
        $this->extraWork = Addon::create(['name' => 'Extra work', 'billing_type' => AddonBillingType::OneTime, 'unit' => AddonUnit::Hour, 'is_active' => true]);
        $this->loyalty = Addon::create(['name' => 'Loyalty', 'billing_type' => AddonBillingType::Recurring, 'is_active' => true]);
        $this->onRequest = Addon::create(['name' => 'Custom integration', 'billing_type' => AddonBillingType::OneTime, 'priced_on_request' => true, 'is_active' => true]);

        AddonPricing::create(['addon_id' => $this->storeAccounts->id, 'country_code' => 'AE', 'price' => 370, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $this->extraWork->id, 'country_code' => 'AE', 'price' => 185.55, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $this->loyalty->id, 'country_code' => 'AE', 'monthly_price' => 99, 'yearly_price' => 999, 'is_active' => true]);

        $this->mock(StripeBilling::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createCheckoutSession')->andReturnUsing(function (array $params) {
                $this->checkouts[] = $params;
                $id = 'cs_extra_'.count($this->checkouts);

                return StripeSession::constructFrom(['id' => $id, 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/'.$id]);
            });
            $mock->shouldReceive('checkoutSession')->andReturnUsing(
                fn (string $id) => isset($this->sessions[$id]) ? StripeSession::constructFrom($this->sessions[$id]) : throw new \RuntimeException('No such session')
            );
        });
    }

    public function test_page_offers_one_time_extras_and_asks_for_a_price_for_the_rest(): void
    {
        $this->actingAs($this->owner)->get('/admin/extras')
            ->assertOk()
            ->assertSee('We open your store accounts')
            ->assertSee('AED 370.00')
            ->assertSee('Extra work')
            ->assertSee('AED 185.55')
            ->assertSee('per hour')
            ->assertSee('id="extra-hours-'.$this->extraWork->id.'"', false)
            ->assertDontSee('id="extra-hours-'.$this->storeAccounts->id.'"', false)
            ->assertSee('Custom integration')
            ->assertSee('Ask for a price')
            ->assertSee('href="mailto:help@yottocode.test?subject=Price%20for%20Custom%20integration%20%28Acme%20Store%29"', false)
            ->assertDontSee('buy('.$this->onRequest->id.')', false)
            // Recurring add-ons come with the plan; they aren't bought here.
            ->assertDontSee('Loyalty')
            ->assertSee('You haven\'t bought any extras yet.', false);
    }

    public function test_buying_hours_opens_stripe_checkout_in_payment_mode(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Extras::class)
            ->set('hours.'.$this->extraWork->id, 4)
            ->call('buy', $this->extraWork->id)
            ->assertRedirect('https://checkout.stripe.test/cs_extra_1');

        [$checkout] = $this->checkouts;
        [$line] = $checkout['line_items'];

        $this->assertSame('payment', $checkout['mode']);
        $this->assertCount(1, $checkout['line_items']);
        $this->assertSame('Extra work (per hour)', $line['price_data']['product_data']['name']);
        $this->assertSame(18555, $line['price_data']['unit_amount']);
        $this->assertSame('aed', $line['price_data']['currency']);
        $this->assertSame(4, $line['quantity']);
        $this->assertArrayNotHasKey('recurring', $line['price_data']);
        $this->assertSame(['purpose' => 'extra_purchase', 'tenant_id' => $this->tenant->id, 'quantity' => 4, 'user_id' => $this->owner->id, 'addon_id' => (string) $this->extraWork->id, 'addon_name' => 'Extra work', 'unit' => 'hour'], $checkout['metadata']);
        $this->assertSame(Extras::getUrl().'?session_id={CHECKOUT_SESSION_ID}', $checkout['success_url']);
        $this->assertSame(Extras::getUrl().'?cancelled=1', $checkout['cancel_url']);
        $this->assertSame($this->owner->email, $checkout['customer_email']);

        // Nothing is recorded until Stripe confirms the payment.
        $this->assertSame(0, AddonPurchase::count());
    }

    public function test_an_extra_can_be_bought_again(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Extras::class)->call('buy', $this->storeAccounts->id)->assertRedirect('https://checkout.stripe.test/cs_extra_1');
        $this->completeWebhook('cs_extra_1', 37000, 1, $this->storeAccounts, 'evt_1');

        Livewire::test(Extras::class)->call('buy', $this->storeAccounts->id)->assertRedirect('https://checkout.stripe.test/cs_extra_2');
        $this->completeWebhook('cs_extra_2', 37000, 1, $this->storeAccounts, 'evt_2');

        $this->assertSame(2, AddonPurchase::where('addon_id', $this->storeAccounts->id)->count());
        Mail::assertQueued(ExtraReceiptEmail::class, 2);
    }

    public static function invalidHours(): array
    {
        return [
            'none' => [0],
            'too many' => [Addon::MAX_HOURS + 1],
            'part of an hour' => [2.5],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidHours')]
    public function test_hours_must_be_whole_and_within_limits(mixed $hours): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Extras::class)
            ->set('hours.'.$this->extraWork->id, $hours)
            ->call('buy', $this->extraWork->id)
            ->assertNotified('Choose a whole number of hours for Extra work, from 1 to '.Addon::MAX_HOURS.'.')
            ->assertNoRedirect();

        $this->assertSame([], $this->checkouts);
    }

    public function test_on_request_and_recurring_add_ons_cant_be_bought(): void
    {
        $this->actingAs($this->owner);

        Livewire::test(Extras::class)
            ->call('buy', $this->onRequest->id)
            ->assertNotified('Custom integration is priced on request; ask us for a price.')
            ->call('buy', $this->loyalty->id)
            ->assertNotified('Loyalty can\'t be bought online.')
            ->assertNoRedirect();

        $this->assertSame([], $this->checkouts);
    }

    public function test_paid_webhook_records_the_purchase_and_sends_one_receipt(): void
    {
        $this->completeWebhook('cs_extra_1', 74220, 4, $this->extraWork, 'evt_1');

        $purchase = AddonPurchase::sole();
        $this->assertSame([$this->tenant->id, $this->extraWork->id, $this->owner->id, 'Extra work', AddonUnit::Hour, 4, '742.20', 'AED', AddonPurchase::SOURCE_EXTRAS, 'cs_extra_1'], [
            $purchase->tenant_id, $purchase->addon_id, $purchase->user_id, $purchase->addon_name, $purchase->unit, $purchase->quantity, $purchase->amount, $purchase->currency, $purchase->source, $purchase->stripe_checkout_session_id,
        ]);
        $this->assertNotNull($purchase->paid_at);
        // A one-time extra isn't a client add-on subscription.
        $this->assertSame(0, TenantAddon::count());

        Mail::assertQueued(ExtraReceiptEmail::class, function (ExtraReceiptEmail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo($this->owner->email)
                && $mail->envelope()->subject === 'Your YottoCode receipt: Extra work'
                && str_contains($html, '4 hours')
                && str_contains($html, 'AED 742.20');
        });

        // Stripe retries the same event, then sends the session again in a new event: still one.
        $this->completeWebhook('cs_extra_1', 74220, 4, $this->extraWork, 'evt_1');
        $this->completeWebhook('cs_extra_1', 74220, 4, $this->extraWork, 'evt_2');

        $this->assertSame(1, AddonPurchase::count());
        Mail::assertQueued(ExtraReceiptEmail::class, 1);
    }

    public static function changesMidPayment(): array
    {
        return [
            'deleted' => [fn (Addon $addon) => $addon->delete(), null],
            'switched to recurring' => [fn (Addon $addon) => $addon->update(['billing_type' => AddonBillingType::Recurring, 'name' => 'Renamed']), 'kept'],
        ];
    }

    #[DataProvider('changesMidPayment')]
    public function test_a_paid_extra_is_recorded_whatever_staff_did_to_it_mid_payment(\Closure $change, ?string $addonKept): void
    {
        $session = $this->stripeSession('cs_extra_1', 74220, 4, $this->extraWork);
        $change($this->extraWork);

        $this->postStripeWebhook('checkout.session.completed', $session, 'evt_1')->assertOk();
        $this->postStripeWebhook('checkout.session.completed', $session, 'evt_2')->assertOk();

        $purchase = AddonPurchase::sole();
        $this->assertSame([$addonKept ? $this->extraWork->id : null, 'Extra work', AddonUnit::Hour, 4, '742.20', 'AED'], [
            $purchase->addon_id, $purchase->addon_name, $purchase->unit, $purchase->quantity, $purchase->amount, $purchase->currency,
        ]);
        Mail::assertQueued(ExtraReceiptEmail::class, 1);
        Mail::assertQueued(ExtraReceiptEmail::class, fn (ExtraReceiptEmail $mail) => str_contains($mail->render(), '4 hours'));
    }

    public function test_a_webhook_racing_the_return_page_records_a_deleted_extra_once(): void
    {
        $session = $this->stripeSession('cs_extra_1', 74220, 4, $this->extraWork);
        $this->sessions['cs_extra_1'] = $session;
        $this->extraWork->delete();

        // The return page records it between the webhook's "already recorded?" check and its insert.
        $raced = false;
        AddonPurchase::creating(function () use (&$raced): void {
            if (! $raced) {
                $raced = true;
                $this->actingAs($this->owner);
                Livewire::withQueryParams(['session_id' => 'cs_extra_1'])->test(Extras::class);
            }
        });

        $this->postStripeWebhook('checkout.session.completed', $session, 'evt_1')->assertOk();

        $this->assertSame(1, AddonPurchase::count());
        $this->assertNull(AddonPurchase::sole()->addon_id);
        $this->assertSame((string) $this->extraWork->id, AddonPurchase::sole()->addon_key);
        Mail::assertQueued(ExtraReceiptEmail::class, 1);
    }

    public function test_returning_from_stripe_records_the_purchase_before_the_webhook(): void
    {
        $this->sessions['cs_extra_1'] = $this->stripeSession('cs_extra_1', 37000, 1, $this->storeAccounts);
        $this->actingAs($this->owner);

        Livewire::withQueryParams(['session_id' => 'cs_extra_1'])
            ->test(Extras::class)
            ->assertNotified('Thank you. Your payment is received, and we\'ll be in touch to get it done.')
            ->assertSee('We open your store accounts')
            ->assertSee('AED 370.00');

        // Reloading the page and the late webhook record nothing more.
        Livewire::withQueryParams(['session_id' => 'cs_extra_1'])->test(Extras::class);
        $this->completeWebhook('cs_extra_1', 37000, 1, $this->storeAccounts, 'evt_1');

        $this->assertSame(1, AddonPurchase::count());
        Mail::assertQueued(ExtraReceiptEmail::class, 1);
    }

    public function test_abandoned_payment_records_nothing(): void
    {
        $this->actingAs($this->owner);

        Livewire::withQueryParams(['cancelled' => 1])
            ->test(Extras::class)
            ->assertNotified('Payment cancelled. Nothing was charged.');

        $this->sessions['cs_extra_1'] = $this->stripeSession('cs_extra_1', 37000, 1, $this->storeAccounts, ['status' => 'open', 'payment_status' => 'unpaid']);
        Livewire::withQueryParams(['session_id' => 'cs_extra_1'])
            ->test(Extras::class)
            ->assertNotified('Your payment isn\'t complete. Nothing was charged.');

        $this->postStripeWebhook('checkout.session.expired', $this->sessions['cs_extra_1'], 'evt_1')->assertOk();
        $this->postStripeWebhook('checkout.session.completed', $this->stripeSession('cs_extra_1', 37000, 1, $this->storeAccounts, ['payment_status' => 'unpaid']), 'evt_2')->assertOk();

        $this->assertSame(0, AddonPurchase::count());
        Mail::assertNothingQueued();
    }

    public function test_another_clients_session_is_ignored_on_return(): void
    {
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $this->sessions['cs_other'] = $this->stripeSession('cs_other', 37000, 1, $this->storeAccounts, ['metadata' => ['tenant_id' => (string) $other->id]]);
        $this->actingAs($this->owner);

        Livewire::withQueryParams(['session_id' => 'cs_other'])->test(Extras::class)->assertNotNotified();

        $this->assertSame(0, AddonPurchase::count());
    }

    public function test_owners_and_admins_buy_editors_and_staff_dont(): void
    {
        $admin = $this->makeClient($this->tenant);
        $admin->syncRoles(['admin']);
        $editor = $this->makeClient($this->tenant);
        $editor->syncRoles(['editor']);

        $this->actingAs($admin)->get('/admin/extras')->assertOk();
        // Editors don't get into the portal's billing pages at all.
        $this->actingAs($editor)->get('/admin/extras')->assertRedirect();
        $this->assertFalse(Extras::canAccess());
        $this->actingAs($this->makeStaff())->get('/admin/extras')->assertForbidden();
    }

    public function test_the_dummy_add_on_pages_are_gone(): void
    {
        $this->actingAs($this->owner);

        $this->get('/tenant-addons')->assertNotFound();
        $this->post('/tenant-addons/'.$this->storeAccounts->id.'/subscribe')->assertNotFound();
        $this->get('/admin/manage-addons')->assertNotFound();
    }

    public function test_staff_see_a_clients_purchases_on_the_client_page(): void
    {
        $this->completeWebhook('cs_extra_1', 74220, 4, $this->extraWork, 'evt_1');
        $other = Tenant::create(['name' => 'Other', 'status' => 'active']);
        $theirs = AddonPurchase::create(['tenant_id' => $other->id, 'addon_id' => $this->storeAccounts->id, 'addon_key' => (string) $this->storeAccounts->id, 'addon_name' => 'Theirs', 'unit' => 'once', 'quantity' => 1, 'amount' => 370, 'currency' => 'AED', 'source' => 'extras', 'stripe_checkout_session_id' => 'cs_theirs', 'paid_at' => now()]);

        $this->actingAs($this->makeStaff());

        $this->get(EditTenant::getUrl(['record' => $this->tenant]))->assertOk();
        $this->assertContains(AddonPurchasesRelationManager::class, TenantResource::getRelations());

        Livewire::test(AddonPurchasesRelationManager::class, ['ownerRecord' => $this->tenant, 'pageClass' => EditTenant::class])
            ->assertCanSeeTableRecords(AddonPurchase::where('tenant_id', $this->tenant->id)->get())
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertSee('4 hours')
            ->assertSee('AED 742.20')
            ->assertSee('Extras page');

        // A client's owner doesn't see it on their own Client record.
        $this->actingAs($this->owner);
        $this->assertFalse(AddonPurchasesRelationManager::canViewForRecord($this->tenant, EditTenant::class));
    }

    public function test_the_app_api_lists_the_clients_add_ons_without_a_price(): void
    {
        TenantAddon::create(['tenant_id' => $this->tenant->id, 'addon_id' => $this->loyalty->id, 'status' => 'active', 'subscribed_at' => now()]);
        $this->completeWebhook('cs_extra_1', 37000, 1, $this->storeAccounts, 'evt_1');

        $this->getJson('/api/v1/addons', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonCount(1, 'addons')
            ->assertJsonPath('addons.0.id', $this->loyalty->id)
            ->assertJsonMissingPath('addons.0.price');
    }

    public function test_the_extras_page_and_the_app_api_list_add_ons_in_staff_order(): void
    {
        // Neither by name nor by id.
        $this->storeAccounts->update(['sort_order' => 1]);
        $this->onRequest->update(['sort_order' => 2]);
        $this->extraWork->update(['sort_order' => 3]);
        $this->loyalty->update(['sort_order' => 4]);

        $this->actingAs($this->owner)->get('/admin/extras')
            ->assertOk()
            ->assertSeeInOrder(['We open your store accounts', 'Custom integration', 'Extra work']);

        TenantAddon::create(['tenant_id' => $this->tenant->id, 'addon_id' => $this->loyalty->id, 'status' => 'active', 'subscribed_at' => now()]);
        TenantAddon::create(['tenant_id' => $this->tenant->id, 'addon_id' => $this->onRequest->id, 'status' => 'active', 'subscribed_at' => now()]);

        $this->getJson('/api/v1/addons', ['X-App-Key' => $this->tenant->app_key])
            ->assertOk()
            ->assertJsonPath('addons.0.id', $this->onRequest->id)
            ->assertJsonPath('addons.1.id', $this->loyalty->id);
    }

    private function completeWebhook(string $sessionId, int $amount, int $quantity, Addon $addon, string $eventId): void
    {
        $this->postStripeWebhook('checkout.session.completed', $this->stripeSession($sessionId, $amount, $quantity, $addon), $eventId)->assertOk();
    }

    /** A Checkout session as Stripe sends it for an Extras-page purchase (metadata values are strings). */
    private function stripeSession(string $id, int $amount, int $quantity, Addon $addon, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'object' => 'checkout.session',
            'mode' => 'payment',
            'status' => 'complete',
            'payment_status' => 'paid',
            'amount_total' => $amount,
            'currency' => 'aed',
            'metadata' => [
                'purpose' => 'extra_purchase',
                'tenant_id' => (string) $this->tenant->id,
                'addon_id' => (string) $addon->id,
                'addon_name' => $addon->name,
                'unit' => $addon->unit->value,
                'quantity' => (string) $quantity,
                'user_id' => (string) $this->owner->id,
            ],
        ], $overrides);
    }
}
