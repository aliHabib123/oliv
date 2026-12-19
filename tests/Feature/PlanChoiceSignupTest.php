<?php

namespace Tests\Feature;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use App\Filament\Resources\Packages\Pages\CreatePackage;
use App\Filament\Resources\Packages\Pages\EditPackage;
use App\Filament\Resources\Packages\Pages\ListPackages;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\Country;
use App\Models\Package;
use App\Models\PackagePricing;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\StripeBilling;
use App\Services\CountryPricingService;
use Database\Seeders\CountriesSeeder;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Stripe\Checkout\Session as StripeSession;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 7.3: the sign-up page offers the plans (paid monthly or yearly) with the extras; links from the marketing site preselect a plan and period by name, and only a plan on
 * offer in the pricing country can be bought.
 */
class PlanChoiceSignupTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    /** @var array<string, Package> */
    private array $plans = [];

    /** @var list<array> Stripe Checkout parameters, one per payment page opened. */
    private array $checkouts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'AED', 'is_active' => true, 'sort_order' => 1]);
        Country::create(['code' => 'SA', 'name' => 'Saudi Arabia', 'currency' => 'SAR', 'symbol' => 'SAR', 'is_active' => true, 'sort_order' => 2]);

        // The Figma Pricing frame (AED, before VAT).
        foreach ([
            ['Starter', 'For stores launching their first app.', 1299, 14289, false, ['<strong class="font-semibold text-gray-900">5,000</strong> monthly users', 'About 1.5 million server calls a month', 'Up to 1.5 hours of support and updates a month', 'iPhone and Android apps, store submission, push notifications and analytics.']],
            ['Growth', 'For growing stores with steady monthly traffic.', 2499, 27489, true, ['<strong class="font-semibold text-gray-900">10,000</strong> monthly users', 'About 3 million server calls a month', 'Up to 2 hours of support and updates a month']],
            ['Scale', 'For established stores with a large customer base.', 3950, 43450, false, ['<strong class="font-semibold text-gray-900">50,000</strong> monthly users', 'About 15 million server calls a month', 'Up to 3 hours of support and updates a month']],
        ] as $i => [$name, $description, $monthly, $yearly, $popular, $features]) {
            $plan = Package::create(['name' => $name, 'description' => $description, 'features' => $features, 'is_active' => true, 'is_popular' => $popular, 'sort_order' => $i + 1]);
            PackagePricing::create(['package_id' => $plan->id, 'country_code' => 'AE', 'monthly_price' => $monthly, 'yearly_price' => $yearly, 'setup_fee' => 990, 'is_active' => true]);
            $this->plans[$plan->slug] = $plan;
        }

        $this->mock(StripeBilling::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createCheckoutSession')->andReturnUsing(function (array $params) {
                $this->checkouts[] = $params;

                return StripeSession::constructFrom(['id' => 'cs_test_'.count($this->checkouts), 'object' => 'checkout.session']);
            });
        });
    }

    public function test_plans_get_slugs_from_their_names(): void
    {
        $this->assertSame(['starter', 'growth', 'scale'], array_keys($this->plans));

        // A second plan with the same name still gets a link name of its own.
        $copy = Package::create(['name' => 'Growth', 'is_active' => false]);
        $this->assertNotSame('growth', $copy->slug);
        $this->assertStringStartsWith('growth-', $copy->slug);
    }

    public function test_the_page_offers_the_three_plans_side_by_side(): void
    {
        $response = $this->get(route('subscriptions.index'))->assertOk();

        $response->assertSee('1 month free')
            ->assertSee('Prices before VAT.');
        $this->assertSame(1, substr_count($response->getContent(), '>Most popular</span>'));

        // A card per plan, in order, Growth chosen: name, description, both prices, setup, features building on the plan before.
        $response->assertSeeInOrder([
            $this->planRadio('starter').' >',
            'Starter',
            'For stores launching their first app.',
            'AED 1,299</span> <span class="text-gray-600">/month',
            'AED 14,289</span> <span class="text-gray-600">/year',
            '1 month free',
            'Plus one-time set-up fee: <span class="font-semibold">AED 990</span>',
            'Choose Starter',
            'Starter includes',
            '<strong class="font-semibold text-gray-900">5,000</strong> monthly users',
            'iPhone and Android apps, store submission, push notifications and analytics.',
            $this->planRadio('growth').' checked>',
            'Most popular',
            'Growth',
            'For growing stores with steady monthly traffic.',
            'AED 2,499</span>',
            'AED 27,489</span>',
            'Selected',
            'Everything in Starter, plus',
            '<strong class="font-semibold text-gray-900">10,000</strong> monthly users',
            $this->planRadio('scale').' >',
            'Scale',
            'For established stores with a large customer base.',
            'AED 3,950</span>',
            'AED 43,450</span>',
            'Choose Scale',
            'Everything in Growth, plus',
            'About 15 million server calls a month',
        ], false);

        // Growth paid yearly: 12 x 2,499 = 29,988 less the yearly discount of 2,499 is 27,489, plus the 990 setup today.
        $response->assertSeeInOrder([
            '<span class="font-medium text-gray-900" id="summary-base">AED 29,988</span>',
            '<span class="font-medium text-green-600" id="discount-amount">-AED 2,499</span>',
            '<span class="font-medium text-gray-900" id="summary-setup">AED 990</span>',
            '<span id="total-amount">AED 27,489</span><span class="text-base text-gray-600" id="billing-period">/year</span>',
            '<span class="font-semibold text-gray-900" id="due-today">AED 28,479</span>',
        ], false);
    }

    public function test_the_header_has_a_back_link(): void
    {
        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSeeInOrder(['<header', 'id="back-link"', 'Back', 'yottocode-logo.svg', '</header>'], false);
    }

    /**
     * Card 10.1: plans on the left, the sign-up panel on the right and sticky on large screens; one column (plans, then sign-up) below that. The preselection holds.
     */
    public function test_the_plans_sit_left_of_a_sticky_sign_up_panel_and_the_query_still_preselects(): void
    {
        $this->get('/subscriptions?plan=scale&billing=monthly')
            ->assertOk()
            ->assertSee('alt="YottoCode" class="h-[22px] w-auto"', false)
            ->assertSee($this->billingInput('monthly'), false)
            ->assertSeeInOrder([
                '<div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_22rem] gap-8">',
                'id="billing-toggle" role="switch" aria-checked="false"',
                $this->planRadio('starter').' >',
                $this->planRadio('scale').' checked>',
                '</fieldset>',
                '<aside id="signup-panel" class="xl:sticky xl:top-20 xl:self-start xl:mt-12">',
                'Order Summary',
                '<span id="total-amount">AED 3,950</span><span class="text-base text-gray-600" id="billing-period">/month</span>',
                'id="registration-form"',
                'Complete Registration',
                '</aside>',
            ], false);
    }

    public function test_the_popular_plan_paid_yearly_is_chosen_when_none_is_asked_for(): void
    {
        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee($this->planRadio('growth').' checked>', false)
            ->assertSee($this->billingInput('yearly'), false)
            ->assertSee('role="switch" aria-checked="true"', false)
            ->assertSee('id="total-amount">AED 27,489</span>', false)
            ->assertSee('id="due-today">AED 28,479</span>', false);
    }

    public static function preselects(): array
    {
        return [
            'starter monthly' => ['starter', 'monthly', 'starter', 'monthly', 'AED 1,299', 'AED 2,289'],
            'starter yearly' => ['starter', 'yearly', 'starter', 'yearly', 'AED 14,289', 'AED 15,279'],
            'growth yearly' => ['growth', 'yearly', 'growth', 'yearly', 'AED 27,489', 'AED 28,479'],
            'scale monthly' => ['scale', 'monthly', 'scale', 'monthly', 'AED 3,950', 'AED 4,940'],
            'scale yearly, any case' => ['Scale', 'yearly', 'scale', 'yearly', 'AED 43,450', 'AED 44,440'],
            'unknown plan and period' => ['enterprise', 'weekly', 'growth', 'yearly', 'AED 27,489', 'AED 28,479'],
        ];
    }

    #[DataProvider('preselects')]
    public function test_the_query_preselects_plan_and_period(string $plan, string $billing, string $chosen, string $period, string $price, string $dueToday): void
    {
        $this->get('/subscriptions?plan='.$plan.'&billing='.$billing)
            ->assertOk()
            ->assertSee($this->planRadio($chosen).' checked>', false)
            ->assertSee($this->billingInput($period), false)
            ->assertSee('role="switch" aria-checked="'.($period === 'yearly' ? 'true' : 'false').'"', false)
            ->assertSee('<span id="total-amount">'.$price.'</span><span class="text-base text-gray-600" id="billing-period">/'.($period === 'yearly' ? 'year' : 'month').'</span>', false)
            ->assertSee('id="due-today">'.$dueToday.'</span>', false);
    }

    public function test_the_plan_id_still_preselects(): void
    {
        $this->get('/subscriptions?plan='.$this->plans['scale']->id)
            ->assertOk()
            ->assertSee($this->planRadio('scale').' checked>', false);
    }

    public function test_an_inactive_plan_or_one_not_priced_in_the_country_is_not_offered(): void
    {
        $this->plans['scale']->update(['is_active' => false]);
        $this->plans['starter']->pricingFor('AE')->update(['is_active' => false]);

        $this->get('/subscriptions?plan=scale')
            ->assertOk()
            ->assertDontSee($this->planRadio('scale'), false)
            ->assertDontSee($this->planRadio('starter'), false)
            ->assertSee($this->planRadio('growth').' checked>', false)
            ->assertDontSee('Everything in Starter, plus');
    }

    public static function checkouts(): array
    {
        return [
            'starter monthly' => ['starter', 'monthly', 129900, 'month'],
            'starter yearly' => ['starter', 'yearly', 1428900, 'year'],
            'growth monthly' => ['growth', 'monthly', 249900, 'month'],
            'growth yearly' => ['growth', 'yearly', 2748900, 'year'],
            'scale monthly' => ['scale', 'monthly', 395000, 'month'],
            'scale yearly' => ['scale', 'yearly', 4345000, 'year'],
        ];
    }

    #[DataProvider('checkouts')]
    public function test_each_plan_and_period_reaches_checkout_with_its_price(string $slug, string $period, int $amount, string $interval): void
    {
        $paymentPage = $this->post(route('subscriptions.subscribe'), $this->registration($slug, $period))
            ->assertSessionHasNoErrors()
            ->headers->get('Location');

        $this->get($paymentPage)->assertOk();

        $subscription = Subscription::sole();
        $this->assertSame($this->plans[$slug]->id, $subscription->package_id);
        $this->assertSame($period, $subscription->billing_period);

        [$plan, $setupFee] = $this->checkouts[0]['line_items'];
        $this->assertCount(2, $this->checkouts[0]['line_items']);
        $this->assertStringStartsWith($this->plans[$slug]->name, $plan['price_data']['product_data']['name']);
        $this->assertSame($amount, $plan['price_data']['unit_amount']);
        $this->assertSame('aed', $plan['price_data']['currency']);
        $this->assertSame(['interval' => $interval], $plan['price_data']['recurring']);
        $this->assertSame(99000, $setupFee['price_data']['unit_amount']);
        $this->assertArrayNotHasKey('recurring', $setupFee['price_data']);
    }

    public static function refusedPlans(): array
    {
        return [
            'inactive plan' => ['inactive'],
            'not priced in the country' => ['unpriced'],
            'pricing switched off' => ['pricing off'],
            'unknown plan' => ['unknown'],
        ];
    }

    #[DataProvider('refusedPlans')]
    public function test_subscribe_refuses_a_plan_not_on_offer(string $case): void
    {
        $packageId = match ($case) {
            'inactive' => tap($this->plans['scale'])->update(['is_active' => false])->id,
            'unpriced' => Package::create(['name' => 'Unpriced', 'is_active' => true])->id,
            'pricing off' => tap($this->plans['growth'], fn (Package $plan) => $plan->pricingFor('AE')->update(['is_active' => false]))->id,
            'unknown' => 999,
        };

        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), array_replace($this->registration('starter', 'monthly'), ['package_id' => $packageId]))
            ->assertRedirect(route('subscriptions.index'))
            ->assertSessionHasErrors(['package_id' => 'This plan isn\'t available in your region. Please choose another plan.']);

        $this->assertSame(0, Tenant::count());
        $this->assertSame(0, User::count());
        $this->assertSame(0, Subscription::count());
        $this->assertFalse(Auth::check());
    }

    public function test_subscribe_refuses_a_plan_priced_only_in_another_country(): void
    {
        PackagePricing::create(['package_id' => $this->plans['starter']->id, 'country_code' => 'SA', 'monthly_price' => 1325, 'yearly_price' => 14575, 'setup_fee' => 1010, 'is_active' => true]);

        $this->post(route('subscriptions.subscribe'), array_replace($this->registration('growth', 'monthly'), ['pricing_country' => 'SA']))
            ->assertSessionHasErrors(['package_id' => 'This plan isn\'t available in your region. Please choose another plan.']);

        $this->post(route('subscriptions.subscribe'), array_replace($this->registration('starter', 'monthly'), ['pricing_country' => 'SA']))
            ->assertSessionHasNoErrors();

        $this->assertSame('SA', Subscription::sole()->country_code);
    }

    public function test_a_refused_form_comes_back_with_the_plan_period_and_extras_chosen(): void
    {
        $extraWork = Addon::create(['name' => 'Extra work', 'subtitle' => 'Banners, images, texts and features made just for you.', 'billing_type' => AddonBillingType::OneTime, 'unit' => AddonUnit::Hour, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $extraWork->id, 'country_code' => 'AE', 'price' => 185, 'is_active' => true]);

        $this->from(route('subscriptions.index'))
            ->post(route('subscriptions.subscribe'), array_replace($this->registration('scale', 'yearly'), [
                'full_name' => '',
                'selected_addons' => [$extraWork->id => 3],
            ]))
            ->assertSessionHasErrors('full_name');

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee($this->planRadio('scale').' checked>', false)
            ->assertSee($this->billingInput('yearly'), false)
            ->assertSee('<input type="hidden" name="selected_addons['.$extraWork->id.']" value="3">', false)
            ->assertSee('id="addon-toggle-'.$extraWork->id.'" data-addon-id="'.$extraWork->id.'" aria-pressed="true"', false)
            ->assertSee('id="addon-hours-'.$extraWork->id.'" class="flex', false)
            ->assertSee('value="3" inputmode="numeric"', false)
            ->assertSee('AED 185 <span class="text-sm font-medium text-gray-500">per hour</span>', false);
    }

    public function test_one_time_extras_and_monthly_add_ons_are_offered_apart_after_the_plan(): void
    {
        $accounts = Addon::create(['name' => 'We open your store accounts', 'subtitle' => 'We open your Apple and Google accounts for you.', 'billing_type' => AddonBillingType::OneTime, 'unit' => AddonUnit::Once, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $accounts->id, 'country_code' => 'AE', 'price' => 370, 'is_active' => true]);
        $analytics = Addon::create(['name' => 'Extra analytics', 'billing_type' => AddonBillingType::Recurring, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $analytics->id, 'country_code' => 'AE', 'monthly_price' => 100, 'yearly_price' => 1100, 'is_active' => true]);
        $watermark = Addon::create(['name' => 'Watermark removal', 'billing_type' => AddonBillingType::Recurring, 'priced_on_request' => true, 'is_active' => true]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'Everything in Growth, plus',
                'id="extras"', 'Extras', 'Paid once, with your first payment.', 'We open your store accounts', 'id="addon-toggle-'.$accounts->id.'" data-addon-id="'.$accounts->id.'" aria-pressed="false"', 'AED 370 <span class="text-sm font-medium text-gray-500">one time</span>',
                'id="addons"', 'Add-ons', 'Paid with your plan, every month (or once a year on a yearly plan).', 'Extra analytics', 'id="addon-toggle-'.$analytics->id.'"', 'AED 1,100 <span class="text-sm font-medium text-gray-500">/year</span>',
                'Optional add-ons, priced on request:', 'subject=Price%20for%20Watermark%20removal', 'Watermark removal',
                'Order Summary', 'Due today', 'Your Details', 'Complete Registration',
            ], false)
            ->assertDontSee('id="addon-toggle-'.$watermark->id.'"', false);
    }

    public function test_with_only_extras_there_is_no_add_ons_section(): void
    {
        $accounts = Addon::create(['name' => 'We open your store accounts', 'billing_type' => AddonBillingType::OneTime, 'unit' => AddonUnit::Once, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $accounts->id, 'country_code' => 'AE', 'price' => 370, 'is_active' => true]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('id="extras"', false)
            ->assertDontSee('id="addons"', false);
    }

    public function test_prices_show_the_currency_code_when_the_font_lacks_the_stored_symbol(): void
    {
        // CountriesSeeder (and real databases) store the dirham as د.إ, which the page fonts can't
        // be relied on to show next to Latin digits; the page uses the currency's code instead.
        $this->seed(CountriesSeeder::class);
        $this->assertSame('د.إ', Country::where('code', 'AE')->sole()->symbol);
        $this->assertSame('AED', Country::where('code', 'AE')->sole()->priceLabel());
        $this->assertSame('$', Country::where('code', 'US')->sole()->priceLabel());

        $this->get('/subscriptions?plan=starter&billing=yearly')
            ->assertOk()
            ->assertSee('id="total-amount">AED 14,289</span>', false)
            ->assertSee('id="due-today">AED 15,279</span>', false)
            ->assertSee("const currencyLabel = 'AED'", false)
            ->assertSee('United Arab Emirates (AED)')
            ->assertDontSee('د.إ');

        $paymentPage = $this->post(route('subscriptions.subscribe'), $this->registration('starter', 'yearly'))
            ->assertSessionHasNoErrors()
            ->headers->get('Location');

        $this->get($paymentPage)
            ->assertOk()
            ->assertSee('AED 14,289')
            ->assertDontSee('د.إ');
    }

    public function test_the_yearly_saving_is_told_as_the_plan_has_it(): void
    {
        $pricing = app(CountryPricingService::class);

        $this->assertSame(1, $pricing->yearlyFreeMonths(1299, 14289));
        $this->assertSame(2, $pricing->yearlyFreeMonths(100, 1000));
        $this->assertSame(0, $pricing->yearlyFreeMonths(100, 1100.5 + 50));
        $this->assertSame(0, $pricing->yearlyFreeMonths(100, 1200));
        $this->assertSame(0, $pricing->yearlyFreeMonths(0, 0));

        // Not a whole month: the saving is given as a percentage instead.
        $this->plans['starter']->pricingFor('AE')->update(['yearly_price' => 14000]);

        // The note above "Pay Yearly": plans no longer all give one month free, so the best saving.
        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('rotate(-6deg);">Save up to 10%</span>', false)
            ->assertSee('You save 10%')
            ->assertDontSee('rotate(-6deg);">1 month free</span>', false);

        // No plan saves anything: no banner, no saving line, no discount line.
        PackagePricing::query()->update(['yearly_price' => DB::raw('monthly_price * 12')]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertDontSee('Pay yearly:')
            ->assertDontSee('month free')
            ->assertDontSee('You save')
            ->assertSee('id="yearly-discount-line" class="hidden', false);
    }

    public function test_staff_set_a_plans_link_name_badge_and_features(): void
    {
        $this->actingAs($this->makeStaff());
        $undoRepeaterFake = Repeater::fake();

        Livewire::test(CreatePackage::class)
            ->fillForm([
                'name' => 'Enterprise Plus',
                'is_popular' => true,
                // A simple repeater holds each line under its field name while editing.
                'features' => [['feature' => 'Own server'], ['feature' => 'Named contact']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = Package::where('name', 'Enterprise Plus')->sole();
        $this->assertSame('enterprise-plus', $plan->slug);
        $this->assertTrue($plan->is_popular);
        $this->assertSame(['Own server', 'Named contact'], $plan->featureList());

        Livewire::test(EditPackage::class, ['record' => $plan->id])
            ->fillForm(['slug' => 'growth'])
            ->call('save')
            ->assertHasFormErrors(['slug' => 'unique']);

        Livewire::test(EditPackage::class, ['record' => $plan->id])
            ->fillForm(['slug' => 'Enterprise'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('enterprise', $plan->refresh()->slug);
        $this->assertSame(['Own server', 'Named contact'], $plan->features);
        $undoRepeaterFake();

        Livewire::test(ListPackages::class)
            ->assertCanSeeTableRecords(Package::all())
            ->assertSee('enterprise');
    }

    private function planRadio(string $slug): string
    {
        return '<input type="radio" name="package_id" value="'.$this->plans[$slug]->id.'" form="registration-form" class="sr-only"';
    }

    private function billingInput(string $period): string
    {
        return '<input type="hidden" name="billing_period" id="billing_period_input" value="'.$period.'" form="registration-form">';
    }

    private function registration(string $slug, string $period): array
    {
        return [
            'package_id' => $this->plans[$slug]->id,
            'full_name' => 'Ali Owner',
            'email' => 'owner@acme.test',
            'country_code' => '+971',
            'phone' => '501234567',
            'company_name' => 'Acme Store',
            'website' => 'https://acme.test',
            'password' => 'secret-password',
            'billing_period' => $period,
            'selected_addons' => [],
            'pricing_country' => 'AE',
        ];
    }
}
