<?php

namespace Tests\Feature;

use App\Filament\Resources\PackagePricings\Pages\CreatePackagePricing;
use App\Filament\Resources\PackagePricings\Pages\ListPackagePricings;
use App\Http\Controllers\SubscriptionController;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\Country;
use App\Models\Package;
use App\Models\PackagePricing;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Billing\StripeBilling;
use App\Services\CountryPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Checkout\Session as StripeSession;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 7.1: each plan has its own price per country; Stripe Checkout charges the sign-up's own
 * plan, and the sign-up page shows the chosen plan's price.
 */
class PlanPricingTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Package $starter;

    private Package $growth;

    /** @var list<array> Stripe Checkout parameters, one per payment page opened. */
    private array $checkouts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true, 'sort_order' => 1]);
        Country::create(['code' => 'SA', 'name' => 'Saudi Arabia', 'currency' => 'SAR', 'symbol' => 'SAR', 'is_active' => true, 'sort_order' => 2]);

        $this->starter = Package::create(['name' => 'Starter', 'description' => 'First app', 'features' => [], 'is_active' => true, 'sort_order' => 1]);
        $this->growth = Package::create(['name' => 'Growth', 'description' => 'Growing stores', 'features' => [], 'is_active' => true, 'sort_order' => 2]);

        $this->price($this->starter, 'AE', 1299, 14289);
        $this->price($this->growth, 'AE', 2499, 27489);

        $this->mock(StripeBilling::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createCheckoutSession')->andReturnUsing(function (array $params) {
                $this->checkouts[] = $params;

                return StripeSession::constructFrom(['id' => 'cs_test_'.count($this->checkouts), 'object' => 'checkout.session']);
            });
        });
    }

    public static function periods(): array
    {
        return [
            'monthly' => ['monthly', 'month', 129900, 249900],
            'yearly' => ['yearly', 'year', 1428900, 2748900],
        ];
    }

    #[DataProvider('periods')]
    public function test_two_plans_in_one_country_charge_their_own_price(string $period, string $interval, int $starterAmount, int $growthAmount): void
    {
        $starterCheckout = $this->checkout($this->signUp($this->starter, $period));
        $growthCheckout = $this->checkout($this->signUp($this->growth, $period));

        foreach ([[$starterCheckout, $starterAmount, 'Starter'], [$growthCheckout, $growthAmount, 'Growth']] as [$checkout, $amount, $name]) {
            [$plan, $setupFee] = $checkout['line_items'];

            $this->assertCount(2, $checkout['line_items']);
            $this->assertStringStartsWith($name, $plan['price_data']['product_data']['name']);
            $this->assertSame($amount, $plan['price_data']['unit_amount']);
            $this->assertSame('aed', $plan['price_data']['currency']);
            $this->assertSame(['interval' => $interval], $plan['price_data']['recurring']);

            // The plan's setup fee is a one-time line: charged on the first invoice only.
            $this->assertSame(99000, $setupFee['price_data']['unit_amount']);
            $this->assertArrayNotHasKey('recurring', $setupFee['price_data']);
        }
    }

    public function test_each_plan_charges_its_own_setup_fee(): void
    {
        $this->growth->pricingFor('AE')->update(['setup_fee' => 0]);

        $this->assertCount(2, $this->checkout($this->signUp($this->starter, 'monthly'))['line_items']);
        $this->assertCount(1, $this->checkout($this->signUp($this->growth, 'monthly'))['line_items']);
    }

    public static function decimalPeriods(): array
    {
        return [
            'monthly' => ['monthly', 1999, 1799],
            'yearly' => ['yearly', 6499, 6599],
        ];
    }

    #[DataProvider('decimalPeriods')]
    public function test_decimal_prices_reach_stripe_in_exact_cents(string $period, int $planAmount, int $addonAmount): void
    {
        $plan = Package::create(['name' => 'Decimal', 'description' => '', 'features' => [], 'is_active' => true]);
        // Amounts that a cast without rounding cuts a cent off (19.99 * 100 = 1998.9999...).
        $this->price($plan, 'AE', 19.99, 64.99, 18.99);
        $addon = Addon::create(['name' => 'Loyalty', 'description' => 'Points', 'is_active' => true]);
        AddonPricing::create(['addon_id' => $addon->id, 'country_code' => 'AE', 'monthly_price' => 17.99, 'yearly_price' => 65.99, 'is_active' => true]);

        [$planLine, $addonLine, $setupFee] = $this->checkout($this->signUp($plan, $period, 'AE', [$addon->id]))['line_items'];

        $this->assertSame($planAmount, $planLine['price_data']['unit_amount']);
        $this->assertSame($addonAmount, $addonLine['price_data']['unit_amount']);
        $this->assertSame(1899, $setupFee['price_data']['unit_amount']);
    }

    public function test_the_yearly_discount_is_the_plans_own(): void
    {
        // Starter: 12 x 1,299 = 15,588 a year against 14,289 yearly, 8% off; Growth 2,499 / 27,489, 8% off.
        $this->price($this->growth, 'SA', 1000, 9000);

        $this->get(SubscriptionController::paymentUrl($this->signUp($this->starter, 'yearly')))
            ->assertOk()
            ->assertSee('Yearly discount (8%)')
            ->assertSee('AED 1,299.00')
            ->assertDontSee('30%');

        // Starter saves exactly one month; Growth in SA (12 x 1,000 against 9,000) three.
        $this->get(route('subscriptions.index', ['plan' => $this->starter->id]))
            ->assertOk()
            ->assertSee('id="discount-amount">-AED 1,299</span>', false)
            ->assertDontSee('30%');

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('1 month free')
            ->assertDontSee('30%');

        $this->withSession(['country' => 'SA'])
            ->get(route('subscriptions.index', ['plan' => $this->growth->id]))
            ->assertOk()
            ->assertSee('3 months free')
            ->assertSee('id="discount-amount">-SAR 3,000</span>', false)
            ->assertDontSee('30%');
    }

    public function test_no_discount_is_shown_when_yearly_saves_nothing(): void
    {
        $this->starter->pricingFor('AE')->update(['yearly_price' => 1299 * 12]);

        $this->get(SubscriptionController::paymentUrl($this->signUp($this->starter, 'yearly')))
            ->assertOk()
            ->assertDontSee('Yearly discount');

        // No discount line and no saving claimed for Starter; Growth still saves.
        $this->get(route('subscriptions.index', ['plan' => $this->starter->id]))
            ->assertOk()
            ->assertSee('id="total-amount">AED 16,578</span>', false)
            ->assertSee('id="yearly-discount-line" class="hidden', false)
            ->assertSee('rotate(-6deg);">Save up to 8%</span>', false)
            ->assertSee('1 month free');

        $this->growth->pricingFor('AE')->update(['yearly_price' => 2499 * 12]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('id="yearly-discount-line" class="hidden', false)
            ->assertDontSee('Pay yearly:')
            ->assertDontSee('month free');
    }

    public function test_sign_up_page_reads_plan_pricing_in_a_fixed_number_of_queries(): void
    {
        foreach (range(1, 5) as $i) {
            $this->price(Package::create(['name' => 'Plan '.$i, 'description' => '', 'features' => [], 'is_active' => true, 'sort_order' => 10 + $i]), 'AE', 100 * $i, 1000 * $i);
        }

        DB::enableQueryLog();
        $this->get(route('subscriptions.index'))->assertOk();
        $pricingQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], '"package_pricing"'));

        // One eager load gives every plan's card its prices.
        $this->assertCount(1, $pricingQueries);
    }

    public function test_a_plan_without_pricing_for_the_country_gives_the_friendly_error(): void
    {
        $subscription = $this->signUp($this->growth, 'monthly', 'SA');
        $this->price($this->starter, 'SA', 1325, 14575);

        $this->from(route('subscriptions.index'))
            ->get(SubscriptionController::paymentUrl($subscription))
            ->assertRedirect(route('subscriptions.index'))
            ->assertSessionHasErrors(['error' => 'Pricing not available for selected country']);

        $this->assertSame([], $this->checkouts);
    }

    public function test_inactive_pricing_is_not_charged(): void
    {
        $this->growth->pricingFor('AE')->update(['is_active' => false]);

        $this->assertNull($this->growth->pricingFor('AE'));
        $this->assertNull(app(CountryPricingService::class)->getPackagePricing($this->growth->id, 'AE', 'monthly'));
        $this->assertSame(1299.0, (float) app(CountryPricingService::class)->getPackagePricing($this->starter->id, 'AE', 'monthly')['price']);
    }

    public function test_the_default_pricing_country_comes_from_config(): void
    {
        $this->assertSame('AE', app(CountryPricingService::class)->getCurrentCountry());

        config()->set('yottocode.pricing_country', 'SA');
        $this->assertSame('SA', app(CountryPricingService::class)->getCurrentCountry());

        $this->withSession(['country' => 'AE']);
        $this->assertSame('AE', app(CountryPricingService::class)->getCurrentCountry());
    }

    public function test_sign_up_page_shows_the_chosen_plans_price(): void
    {
        $this->get(route('subscriptions.index', ['billing' => 'monthly']))
            ->assertOk()
            ->assertSee('id="total-amount">AED 2,289</span>', false)
            ->assertSee('<input type="radio" name="package_id" value="'.$this->starter->id.'" form="registration-form" class="sr-only" checked>', false)
            ->assertSee('id="summary-base">AED 1,299</span>', false);

        $this->get(route('subscriptions.index', ['plan' => $this->growth->id, 'billing' => 'monthly']))
            ->assertOk()
            ->assertSee('<input type="radio" name="package_id" value="'.$this->growth->id.'" form="registration-form" class="sr-only" checked>', false)
            ->assertSee('id="summary-base">AED 2,499</span>', false);
    }

    public function test_sign_up_page_offers_only_active_plans_priced_in_the_country(): void
    {
        $this->price($this->growth, 'SA', 2550, 28050);
        $hidden = Package::create(['name' => 'Retired', 'description' => '', 'features' => [], 'is_active' => false, 'sort_order' => 0]);
        $this->price($hidden, 'SA', 1, 1);

        $this->withSession(['country' => 'SA'])
            ->get(route('subscriptions.index', ['plan' => $hidden->id]))
            ->assertOk()
            ->assertSee('SAR 2,550')
            ->assertSee('<input type="radio" name="package_id" value="'.$this->growth->id.'" form="registration-form" class="sr-only" checked>', false)
            ->assertDontSee('Retired')
            ->assertDontSee('<input type="radio" name="package_id" value="'.$this->starter->id.'" form="registration-form" class="sr-only"', false);
    }

    public function test_sign_up_page_without_a_priced_plan_says_so(): void
    {
        $this->withSession(['country' => 'SA'])
            ->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('Our plans aren\'t available in this region yet.', false)
            ->assertDontSee('registration-form', false);
    }

    public function test_pricing_goes_with_its_plan(): void
    {
        $this->assertSame(1, $this->starter->pricing()->count());
        $this->assertCount(2, Country::where('code', 'AE')->sole()->packagePricing);

        $this->growth->delete();

        $this->assertSame(1, PackagePricing::count());
    }

    public function test_staff_price_a_plan_per_country(): void
    {
        $this->actingAs($this->makeStaff());

        Livewire::test(CreatePackagePricing::class)
            ->fillForm(['package_id' => $this->growth->id, 'country_code' => 'SA', 'monthly_price' => 2550, 'yearly_price' => 28050, 'setup_fee' => 1010])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(2550.0, (float) $this->growth->pricingFor('SA')->monthly_price);

        // One price per plan and country.
        Livewire::test(CreatePackagePricing::class)
            ->fillForm(['package_id' => $this->growth->id, 'country_code' => 'SA', 'monthly_price' => 1, 'yearly_price' => 1, 'setup_fee' => 0])
            ->call('create')
            ->assertHasFormErrors(['country_code' => 'unique']);

        Livewire::test(CreatePackagePricing::class)
            ->fillForm(['country_code' => 'SA', 'monthly_price' => 1, 'yearly_price' => 1, 'setup_fee' => 0])
            ->call('create')
            ->assertHasFormErrors(['package_id' => 'required']);

        Livewire::test(ListPackagePricings::class)
            ->assertCanSeeTableRecords(PackagePricing::all())
            ->assertTableColumnExists('package.name')
            ->assertSee('Growth');
    }

    private function price(Package $package, string $country, float $monthly, float $yearly, float $setupFee = 990): PackagePricing
    {
        return PackagePricing::create([
            'package_id' => $package->id,
            'country_code' => $country,
            'monthly_price' => $monthly,
            'yearly_price' => $yearly,
            'setup_fee' => $setupFee,
            'is_active' => true,
        ]);
    }

    private function signUp(Package $package, string $period, string $country = 'AE', array $addons = []): Subscription
    {
        return Subscription::create([
            'tenant_id' => Tenant::create(['name' => 'Client '.$package->name, 'email' => 'owner@client.test', 'status' => 'pending_payment'])->id,
            'package_id' => $package->id,
            'billing_period' => $period,
            'country_code' => $country,
            'selected_addons' => array_map(fn (int $id) => ['addon_id' => $id, 'quantity' => 1], $addons),
            'status' => 'pending_payment',
            'subscribed_at' => now(),
        ]);
    }

    /**
     * The Stripe Checkout parameters the payment page of $subscription sends.
     */
    private function checkout(Subscription $subscription): array
    {
        $this->get(SubscriptionController::paymentUrl($subscription))->assertOk();

        return array_pop($this->checkouts);
    }
}
