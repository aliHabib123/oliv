<?php

namespace Tests\Feature;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use App\Filament\Resources\AddonPricings\Pages\CreateAddonPricing;
use App\Filament\Resources\AddonPricings\Pages\ListAddonPricings;
use App\Filament\Resources\Addons\Pages\CreateAddon;
use App\Filament\Resources\Addons\Pages\EditAddon;
use App\Filament\Resources\Addons\Pages\ListAddons;
use App\Http\Controllers\SubscriptionController;
use App\Mail\ExtraReceiptEmail;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\AddonPurchase;
use App\Models\Country;
use App\Models\Package;
use App\Models\PackagePricing;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAddon;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use App\Services\Billing\SubscriptionActivation;
use App\Services\CountryPricingService;
use Database\Seeders\PricingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Checkout\Session as StripeSession;
use Stripe\StripeObject;
use Stripe\Subscription as StripeSubscription;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 7.2: an add-on is recurring or a one-time extra (once or per hour), or priced on request.
 * Extras chosen at sign-up are charged once on the first invoice, hourly ones by the hour.
 */
class AddonExtrasTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Package $package;

    private Addon $storeAccounts;

    private Addon $extraWork;

    private Addon $loyalty;

    private Addon $onRequest;

    /** @var list<array> Stripe Checkout parameters, one per payment page opened. */
    private array $checkouts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
        Mail::fake();

        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true, 'sort_order' => 1]);
        Country::create(['code' => 'SA', 'name' => 'Saudi Arabia', 'currency' => 'SAR', 'symbol' => 'SAR', 'is_active' => true, 'sort_order' => 2]);

        $this->package = Package::create(['name' => 'Starter', 'description' => 'First app', 'features' => [], 'is_active' => true]);
        PackagePricing::create(['package_id' => $this->package->id, 'country_code' => 'AE', 'monthly_price' => 1299, 'yearly_price' => 14289, 'setup_fee' => 990, 'is_active' => true]);

        $this->storeAccounts = $this->addon('We open your store accounts', AddonBillingType::OneTime, AddonUnit::Once);
        $this->extraWork = $this->addon('Extra work', AddonBillingType::OneTime, AddonUnit::Hour);
        $this->loyalty = $this->addon('Loyalty', AddonBillingType::Recurring);
        $this->onRequest = $this->addon('Custom integration', AddonBillingType::OneTime, AddonUnit::Once, ['priced_on_request' => true]);

        AddonPricing::create(['addon_id' => $this->storeAccounts->id, 'country_code' => 'AE', 'price' => 370, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $this->extraWork->id, 'country_code' => 'AE', 'price' => 185.55, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $this->loyalty->id, 'country_code' => 'AE', 'monthly_price' => 99, 'yearly_price' => 999, 'is_active' => true]);

        $this->mock(StripeBilling::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createCheckoutSession')->andReturnUsing(function (array $params) {
                $this->checkouts[] = $params;

                return StripeSession::constructFrom(['id' => 'cs_test_'.count($this->checkouts), 'object' => 'checkout.session']);
            });
        });
    }

    public function test_extras_reach_checkout_once_and_by_the_hour_in_exact_cents(): void
    {
        $checkout = $this->checkout($this->signUp('monthly', [$this->storeAccounts->id => 1, $this->extraWork->id => 3]));

        [$plan, $storeAccounts, $extraWork, $setupFee] = $checkout['line_items'];

        $this->assertSame('subscription', $checkout['mode']);
        $this->assertSame(['interval' => 'month'], $plan['price_data']['recurring']);

        $this->assertSame('We open your store accounts', $storeAccounts['price_data']['product_data']['name']);
        $this->assertSame(37000, $storeAccounts['price_data']['unit_amount']);
        $this->assertSame(1, $storeAccounts['quantity']);
        $this->assertArrayNotHasKey('recurring', $storeAccounts['price_data']);

        // 3 hours × AED 185.55: the hourly price in exact cents, the hours as the quantity.
        $this->assertSame('Extra work (per hour)', $extraWork['price_data']['product_data']['name']);
        $this->assertSame(18555, $extraWork['price_data']['unit_amount']);
        $this->assertSame(3, $extraWork['quantity']);
        $this->assertSame(55665, $extraWork['price_data']['unit_amount'] * $extraWork['quantity']);
        $this->assertArrayNotHasKey('recurring', $extraWork['price_data']);

        $this->assertSame(99000, $setupFee['price_data']['unit_amount']);
    }

    public function test_extras_cost_the_same_on_a_yearly_plan(): void
    {
        [, $extraWork] = $this->checkout($this->signUp('yearly', [$this->extraWork->id => 2]))['line_items'];

        $this->assertSame('Extra work (per hour)', $extraWork['price_data']['product_data']['name']);
        $this->assertSame(18555, $extraWork['price_data']['unit_amount']);
        $this->assertSame(2, $extraWork['quantity']);
        $this->assertArrayNotHasKey('recurring', $extraWork['price_data']);
    }

    public static function periods(): array
    {
        return [
            'monthly' => ['monthly', 'month', 9900, 'Loyalty'],
            'yearly' => ['yearly', 'year', 99900, 'Loyalty (Annual)'],
        ];
    }

    #[DataProvider('periods')]
    public function test_a_recurring_add_on_bills_with_the_plan(string $period, string $interval, int $amount, string $name): void
    {
        [, $loyalty] = $this->checkout($this->signUp($period, [$this->loyalty->id => 1]))['line_items'];

        $this->assertSame($name, $loyalty['price_data']['product_data']['name']);
        $this->assertSame($amount, $loyalty['price_data']['unit_amount']);
        $this->assertSame(['interval' => $interval], $loyalty['price_data']['recurring']);
        $this->assertSame(1, $loyalty['quantity']);
    }

    public function test_payment_page_total_includes_the_extras_and_set_up_fee(): void
    {
        $this->get(SubscriptionController::paymentUrl($this->signUp('monthly', [$this->loyalty->id => 1, $this->extraWork->id => 2])))
            ->assertOk()
            ->assertSee('Extra work (2 hours), one time:')
            ->assertSee('AED 371.10')
            // One total: 1,299 + 99 for the month, the 990 set-up fee and 2 × 185.55 of extra work.
            ->assertDontSee('/month')
            ->assertDontSee('Due today')
            ->assertSee('AED 2,759');
    }

    public function test_sign_up_stores_each_add_on_with_its_quantity(): void
    {
        $this->post(route('subscriptions.subscribe'), $this->registration([
            'selected_addons' => [$this->loyalty->id => 1, $this->storeAccounts->id => 1, $this->extraWork->id => 12],
        ]))->assertRedirect();

        $this->assertSame([
            ['addon_id' => $this->loyalty->id, 'quantity' => 1],
            ['addon_id' => $this->storeAccounts->id, 'quantity' => 1],
            ['addon_id' => $this->extraWork->id, 'quantity' => 12],
        ], Subscription::sole()->selected_addons);
    }

    public static function invalidHours(): array
    {
        return [
            'none' => [0],
            'negative' => [-2],
            'too many' => [Addon::MAX_HOURS + 1],
            'part of an hour' => [1.5],
            'not a number' => ['three'],
        ];
    }

    #[DataProvider('invalidHours')]
    public function test_hours_must_be_whole_and_within_limits(mixed $hours): void
    {
        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), $this->registration(['selected_addons' => [$this->extraWork->id => $hours]]))
            ->assertSessionHasErrors('selected_addons.'.$this->extraWork->id);

        $this->assertSame(0, Tenant::count());
    }

    public function test_the_most_hours_are_accepted(): void
    {
        $this->post(route('subscriptions.subscribe'), $this->registration(['selected_addons' => [$this->extraWork->id => Addon::MAX_HOURS]]))
            ->assertSessionHasNoErrors();

        $this->assertSame([$this->extraWork->id => Addon::MAX_HOURS], Subscription::sole()->selectedAddonQuantities());
    }

    public function test_only_hourly_extras_take_more_than_one(): void
    {
        foreach ([$this->storeAccounts, $this->loyalty] as $addon) {
            $this->from(route('subscriptions.index'))
                ->post(route('subscriptions.subscribe'), $this->registration(['selected_addons' => [$addon->id => 2]]))
                ->assertSessionHasErrors(['selected_addons.'.$addon->id => "{$addon->name} can only be chosen once."]);
        }

        $this->assertSame(0, Tenant::count());
    }

    public static function unavailableAddons(): array
    {
        return [
            'priced on request' => ['onRequest', 'Custom integration is priced on request; ask us for a price.'],
            'not priced in the country' => ['unpriced', 'This add-on is not available.'],
            'inactive' => ['inactive', 'This add-on is not available.'],
            'unknown' => ['unknown', 'This add-on is not available.'],
        ];
    }

    #[DataProvider('unavailableAddons')]
    public function test_an_add_on_that_cant_be_bought_is_refused(string $which, string $message): void
    {
        $addonId = match ($which) {
            'onRequest' => $this->onRequest->id,
            'unpriced' => $this->addon('Not in AE', AddonBillingType::OneTime)->id,
            'inactive' => tap($this->storeAccounts)->update(['is_active' => false])->id,
            'unknown' => 999,
        };
        // A stray price row doesn't make an on-request add-on buyable.
        AddonPricing::create(['addon_id' => $this->onRequest->id, 'country_code' => 'AE', 'price' => 1, 'is_active' => true]);

        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), $this->registration(['selected_addons' => [$addonId => 1]]))
            ->assertSessionHasErrors(['selected_addons.'.$addonId => $message]);

        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::count());
    }

    public function test_an_on_request_add_on_has_no_price(): void
    {
        AddonPricing::create(['addon_id' => $this->onRequest->id, 'country_code' => 'AE', 'price' => 1, 'is_active' => true]);
        $pricing = app(CountryPricingService::class);

        $this->assertNull($pricing->getAddonPricing($this->onRequest->id, 'AE', 'monthly'));
        $this->assertSame(370.0, (float) $pricing->getAddonPricing($this->storeAccounts->id, 'AE', 'monthly')['price']);
        $this->assertNull($pricing->getAddonPricing($this->storeAccounts->id, 'SA', 'monthly'));
    }

    public function test_sign_up_page_offers_extras_and_shows_on_request_add_ons_without_a_toggle(): void
    {
        $this->addon('Not in AE', AddonBillingType::OneTime);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('AED 370 <span class="text-sm font-medium text-gray-500">one time</span>', false)
            ->assertSee('AED 185.55 <span class="text-sm font-medium text-gray-500">per hour</span>', false)
            ->assertSee('AED 99 <span class="text-sm font-medium text-gray-500">/month</span>', false)
            ->assertSee('id="addon-hours-input-'.$this->extraWork->id.'"', false)
            ->assertDontSee('id="addon-hours-input-'.$this->storeAccounts->id.'"', false)
            ->assertSee('Custom integration')
            ->assertSee('Ask for a price')
            ->assertSee('href="mailto:'.config('yottocode.support_email').'?subject=Price%20for%20Custom%20integration"', false)
            ->assertDontSee('id="addon-toggle-'.$this->onRequest->id.'"', false)
            ->assertSee('id="addon-toggle-'.$this->storeAccounts->id.'"', false)
            ->assertDontSee('Not in AE')
            ->assertSee('id="total-amount"', false)
            ->assertDontSee('Due today');
    }

    #[DataProvider('periods')]
    public function test_activation_links_recurring_add_ons_to_their_stripe_items(string $period): void
    {
        $subscription = $this->signUp($period, [$this->loyalty->id => 1]);
        // Checkout names a yearly add-on "Loyalty (Annual)"; it is matched by its addon_id instead.
        $lines = $this->checkout($subscription)['line_items'];
        $product = $lines[1]['price_data']['product_data'];
        $productName = $product['name'];
        $this->assertSame(['addon_id' => (string) $this->loyalty->id, 'addon_name' => 'Loyalty'], $product['metadata']);

        $this->mock(StripeBilling::class, function (MockInterface $mock) use ($productName, $lines): void {
            $mock->shouldReceive('subscription')->with('sub_1')->andReturn(StripeSubscription::constructFrom([
                'id' => 'sub_1',
                'items' => ['data' => [
                    ['id' => 'si_plan', 'price' => ['product' => ['id' => 'prod_plan', 'name' => 'Starter', 'metadata' => []]]],
                    ['id' => 'si_loyalty', 'price' => ['product' => ['id' => 'prod_loyalty', 'name' => $productName, 'metadata' => ['addon_id' => (string) $this->loyalty->id]]]],
                ]],
            ]));
            $mock->shouldReceive('checkoutLineItems')->with('cs_signup')->andReturn($this->lineItems($lines));
        });

        $this->assertTrue(app(SubscriptionActivation::class)->activate($this->paidSignUpSession($subscription)));

        $this->assertSame([$this->loyalty->id => 'si_loyalty'], TenantAddon::pluck('stripe_subscription_item_id', 'addon_id')->all());
        $this->assertSame(0, AddonPurchase::count());
    }

    public function test_sign_up_extras_are_recorded_as_purchases_once(): void
    {
        $subscription = $this->signUp('monthly', [$this->loyalty->id => 1, $this->extraWork->id => 3, $this->storeAccounts->id => 1]);
        $lines = $this->checkout($subscription)['line_items'];

        $this->mock(StripeBilling::class, function (MockInterface $mock) use ($lines): void {
            $mock->shouldReceive('subscription')->andReturn(StripeSubscription::constructFrom(['id' => 'sub_1', 'items' => ['data' => []]]));
            $mock->shouldReceive('checkoutLineItems')->with('cs_signup')->andReturn($this->lineItems($lines));
        });

        $activation = app(SubscriptionActivation::class);
        $this->assertTrue($activation->activate($this->paidSignUpSession($subscription)));
        $this->assertFalse($activation->activate($this->paidSignUpSession($subscription)));

        $purchases = AddonPurchase::orderBy('addon_id')->get();
        $this->assertCount(2, $purchases);
        [$storeAccounts, $extraWork] = $purchases->sortBy(fn (AddonPurchase $purchase) => $purchase->addon_name === 'Extra work')->values();

        $this->assertSame([$this->storeAccounts->id, 1, '370.00', 'AED', AddonPurchase::SOURCE_SIGN_UP, 'cs_signup'], [$storeAccounts->addon_id, $storeAccounts->quantity, $storeAccounts->amount, $storeAccounts->currency, $storeAccounts->source, $storeAccounts->stripe_checkout_session_id]);
        $this->assertSame([$this->extraWork->id, 3, '556.65', '3 hours'], [$extraWork->addon_id, $extraWork->quantity, $extraWork->amount, $extraWork->quantityLabel()]);
        $this->assertSame($subscription->tenant_id, $extraWork->tenant_id);
        // The first invoice's receipt covers sign-up extras; no separate email.
        Mail::assertNotQueued(ExtraReceiptEmail::class);
    }

    public function test_staff_make_add_ons_recurring_one_time_or_priced_on_request(): void
    {
        $this->actingAs($this->makeStaff());

        Livewire::test(CreateAddon::class)
            ->fillForm(['name' => 'Extra store review round', 'key' => 'extra_review', 'billing_type' => 'one_time', 'unit' => 'hour'])
            ->call('create')
            ->assertHasNoFormErrors();

        $review = Addon::where('key', 'extra_review')->sole();
        $this->assertSame(AddonBillingType::OneTime, $review->billing_type);
        $this->assertSame(AddonUnit::Hour, $review->unit);
        $this->assertFalse($review->priced_on_request);

        Livewire::test(CreateAddon::class)
            ->fillForm(['name' => 'Custom design', 'key' => 'custom_design', 'billing_type' => 'one_time', 'unit' => 'once', 'priced_on_request' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertTrue(Addon::where('key', 'custom_design')->sole()->priced_on_request);

        // Switched to recurring, the unit is dropped.
        Livewire::test(EditAddon::class, ['record' => $review->getRouteKey()])
            ->assertFormSet(['billing_type' => 'one_time', 'unit' => 'hour'])
            ->fillForm(['billing_type' => 'recurring'])
            ->assertFormFieldIsHidden('unit')
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(AddonBillingType::Recurring, $review->fresh()->billing_type);
        $this->assertNull($review->fresh()->unit);

        Livewire::test(ListAddons::class)
            ->assertCanSeeTableRecords(Addon::all())
            ->assertSee('Per hour')
            ->assertSee('On request');
    }

    public function test_staff_price_a_one_time_add_on_once_per_country(): void
    {
        $this->actingAs($this->makeStaff());

        Livewire::test(CreateAddonPricing::class)
            ->fillForm(['addon_id' => $this->extraWork->id, 'country_code' => 'SA'])
            ->assertFormFieldIsVisible('price')
            ->assertFormFieldIsHidden('monthly_price')
            ->assertFormFieldIsHidden('yearly_price')
            ->fillForm(['price' => 189.5])
            ->call('create')
            ->assertHasNoFormErrors();

        $pricing = AddonPricing::where('addon_id', $this->extraWork->id)->where('country_code', 'SA')->sole();
        $this->assertSame('189.50', $pricing->price);
        $this->assertNull($pricing->monthly_price);
        $this->assertNull($pricing->yearly_price);

        Livewire::test(CreateAddonPricing::class)
            ->fillForm(['addon_id' => $this->extraWork->id, 'country_code' => 'SA'])
            ->call('create')
            ->assertHasFormErrors(['price' => 'required']);

        // A recurring add-on keeps its monthly and yearly prices.
        Livewire::test(CreateAddonPricing::class)
            ->fillForm(['addon_id' => $this->loyalty->id, 'country_code' => 'SA'])
            ->assertFormFieldIsHidden('price')
            ->call('create')
            ->assertHasFormErrors(['monthly_price' => 'required', 'yearly_price' => 'required']);

        Livewire::test(ListAddonPricings::class)
            ->assertCanSeeTableRecords(AddonPricing::all())
            ->assertTableColumnExists('price')
            ->assertSee('Per hour');
    }

    public function test_pricing_seeder_gives_extras_one_price_and_on_request_add_ons_none(): void
    {
        foreach (['US', 'QA', 'GB', 'EU'] as $code) {
            Country::create(['code' => $code, 'name' => $code, 'currency' => 'USD', 'symbol' => '$', 'is_active' => true]);
        }
        $this->seed(PricingSeeder::class);

        $pricing = $this->storeAccounts->getPricingForCountry('SA');
        $this->assertSame('377.40', $pricing->price);
        $this->assertNull($pricing->monthly_price);
        $this->assertNotNull($this->loyalty->getPricingForCountry('SA')->monthly_price);
        $this->assertSame(0, $this->onRequest->countryPricing()->count());
    }

    private function addon(string $name, AddonBillingType $type, ?AddonUnit $unit = null, array $attributes = []): Addon
    {
        return Addon::create([
            'name' => $name,
            'description' => $name.' description',
            'billing_type' => $type,
            'unit' => $unit,
            'is_active' => true,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<int, int>  $addons  addon id => quantity
     */
    private function signUp(string $period, array $addons): Subscription
    {
        return Subscription::create([
            'tenant_id' => Tenant::create(['name' => 'Client', 'email' => 'owner@client.test', 'status' => 'pending_payment'])->id,
            'package_id' => $this->package->id,
            'billing_period' => $period,
            'country_code' => 'AE',
            'selected_addons' => collect($addons)->map(fn (int $quantity, int $id) => ['addon_id' => $id, 'quantity' => $quantity])->values()->all(),
            'status' => 'pending_payment',
            'subscribed_at' => now(),
        ]);
    }

    public function test_sign_up_extras_are_recorded_as_charged_whatever_staff_did_since(): void
    {
        $subscription = $this->signUp('monthly', [$this->extraWork->id => 3, $this->storeAccounts->id => 1]);
        $lines = $this->checkout($subscription)['line_items'];

        // Paid, then staff switch one extra to recurring and delete the other before activation.
        $this->extraWork->update(['billing_type' => AddonBillingType::Recurring, 'name' => 'Renamed']);
        $this->storeAccounts->delete();

        $this->mock(StripeBilling::class, function (MockInterface $mock) use ($lines): void {
            $mock->shouldReceive('subscription')->andReturn(StripeSubscription::constructFrom(['id' => 'sub_1', 'items' => ['data' => []]]));
            $mock->shouldReceive('checkoutLineItems')->with('cs_signup')->andReturn($this->lineItems($lines));
        });

        $this->assertTrue(app(SubscriptionActivation::class)->activate($this->paidSignUpSession($subscription)));

        $purchases = AddonPurchase::orderBy('id')->get();
        $this->assertSame([
            [$this->extraWork->id, 'Extra work', AddonUnit::Hour, 3, '556.65'],
            [null, 'We open your store accounts', AddonUnit::Once, 1, '370.00'],
        ], $purchases->map(fn (AddonPurchase $purchase) => [$purchase->addon_id, $purchase->addon_name, $purchase->unit, $purchase->quantity, $purchase->amount])->all());
        // Now recurring, it isn't subscribed to: it was charged once.
        $this->assertSame(0, TenantAddon::count());
    }

    public function test_add_ons_left_off_the_payment_are_neither_subscribed_nor_purchased(): void
    {
        $subscription = $this->signUp('monthly', [$this->loyalty->id => 1, $this->storeAccounts->id => 1]);
        // Both were switched off before the payment page, so Checkout charged the plan only.
        $this->loyalty->update(['is_active' => false]);
        $this->storeAccounts->update(['is_active' => false]);
        $lines = $this->checkout($subscription)['line_items'];
        $this->assertCount(2, $lines);

        $this->mock(StripeBilling::class, function (MockInterface $mock) use ($lines): void {
            $mock->shouldReceive('subscription')->andReturn(StripeSubscription::constructFrom(['id' => 'sub_1', 'items' => ['data' => [
                ['id' => 'si_plan', 'price' => ['product' => ['metadata' => []]]],
            ]]]));
            $mock->shouldReceive('checkoutLineItems')->andReturn($this->lineItems($lines));
        });

        $this->assertTrue(app(SubscriptionActivation::class)->activate($this->paidSignUpSession($subscription)));

        $this->assertSame(0, TenantAddon::count());
        $this->assertSame(0, AddonPurchase::count());
    }

    public function test_a_recurring_add_on_made_one_time_since_sign_up_stays_subscribed(): void
    {
        $subscription = $this->signUp('monthly', [$this->loyalty->id => 1]);
        $lines = $this->checkout($subscription)['line_items'];
        $this->loyalty->update(['billing_type' => AddonBillingType::OneTime]);

        $this->mock(StripeBilling::class, function (MockInterface $mock) use ($lines): void {
            $mock->shouldReceive('subscription')->andReturn(StripeSubscription::constructFrom(['id' => 'sub_1', 'items' => ['data' => [
                ['id' => 'si_loyalty', 'price' => ['product' => ['metadata' => ['addon_id' => (string) $this->loyalty->id]]]],
            ]]]));
            $mock->shouldReceive('checkoutLineItems')->andReturn($this->lineItems($lines));
        });

        $this->assertTrue(app(SubscriptionActivation::class)->activate($this->paidSignUpSession($subscription)));

        $this->assertSame([$this->loyalty->id => 'si_loyalty'], TenantAddon::pluck('stripe_subscription_item_id', 'addon_id')->all());
        $this->assertSame(0, AddonPurchase::count());
    }

    /**
     * Stripe's line items for the Checkout lines we sent: what was charged, with each price's
     * recurring and each product's metadata.
     *
     * @return list<StripeObject>
     */
    private function lineItems(array $lines): array
    {
        return array_map(fn (array $line) => StripeObject::constructFrom([
            'description' => $line['price_data']['product_data']['name'],
            'quantity' => $line['quantity'],
            'amount_total' => $line['price_data']['unit_amount'] * $line['quantity'],
            'currency' => $line['price_data']['currency'],
            'price' => [
                'recurring' => $line['price_data']['recurring'] ?? null,
                'product' => ['metadata' => $line['price_data']['product_data']['metadata'] ?? []],
            ],
        ]), $lines);
    }

    private function paidSignUpSession(Subscription $subscription): object
    {
        return (object) [
            'id' => 'cs_signup',
            'mode' => 'subscription',
            'payment_status' => 'paid',
            'status' => 'complete',
            'subscription' => 'sub_1',
            'metadata' => (object) ['subscription_id' => $subscription->id, 'tenant_id' => $subscription->tenant_id],
        ];
    }

    private function checkout(Subscription $subscription): array
    {
        $this->get(SubscriptionController::paymentUrl($subscription))->assertOk();

        return array_pop($this->checkouts);
    }

    private function registration(array $overrides = []): array
    {
        return array_merge([
            'package_id' => $this->package->id,
            'full_name' => 'Acme Owner',
            'email' => 'owner@acme.test',
            'country_code' => '+971',
            'phone' => '501234567',
            'company_name' => 'Acme Store',
            'website' => 'https://acme.test',
            'password' => 'secret-password',
            'billing_period' => 'monthly',
            'pricing_country' => 'AE',
        ], $overrides);
    }
}
