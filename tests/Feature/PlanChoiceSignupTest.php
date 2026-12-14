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
 * Card 7.3: the sign-up page offers the plans side by side (Pay monthly / Pay yearly), with the
 * extras; links from the marketing site preselect a plan and period by name, and only a plan on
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
            ['Starter', 'For stores launching their first app.', 1299, 14289, false, ['5,000 monthly users', 'About 1.5 million server calls a month', 'Up to 1.5 hours of support and updates a month', 'iPhone and Android apps, store submission, push notifications and analytics.']],
            ['Growth', 'For growing stores with steady monthly traffic.', 2499, 27489, true, ['10,000 monthly users', 'About 3 million server calls a month', 'Up to 2 hours of support and updates a month']],
            ['Scale', 'For established stores with a large customer base.', 3950, 43450, false, ['50,000 monthly users', 'About 15 million server calls a month', 'Up to 3 hours of support and updates a month']],
        ] as $i => [$name, $description, $monthly, $yearly, $popular, $features]) {
            $plan = Package::create(['name' => $name, 'description' => $description, 'price' => 0, 'features' => $features, 'is_active' => true, 'is_popular' => $popular, 'sort_order' => $i + 1]);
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
        $copy = Package::create(['name' => 'Growth', 'price' => 0, 'is_active' => false]);
        $this->assertNotSame('growth', $copy->slug);
        $this->assertStringStartsWith('growth-', $copy->slug);
    }

    public function test_the_page_shows_the_three_plans_as_designed(): void
    {
        $response = $this->get(route('subscriptions.index'))->assertOk();

        $response->assertSeeInOrder(['Starter', 'For stores launching their first app.', 'Most popular', 'Growth', 'For growing stores with steady monthly traffic.', 'Scale', 'For established stores with a large customer base.'])
            ->assertSeeInOrder(['Pay Monthly', 'Pay Yearly', '1 month free'])
            ->assertSee('Prices in AED, before VAT.')
            ->assertDontSee('Chosen');

        // Starter, both periods: monthly 1,299; yearly 14,289 / 12 = 1,191 a month, monthly struck through above.
        $response->assertSeeInOrder([
            '<s class="yc-plan-was">AED 1,299</s>',
            '<span class="yc-monthly-only"><small>AED</small> 1,299</span>',
            '<span class="yc-yearly-only"><small>AED</small> 1,191</span>',
            'Billed AED 14,289 once a year. 1 month free.',
            '<strong>+ AED 990 setup</strong><span>one time</span>',
            'Choose Starter',
            'Starter includes',
            '<strong>5,000</strong> monthly users',
            'First year in total:',
            '<strong class="yc-monthly-only">AED 16,578</strong>',
            '<strong class="yc-yearly-only">AED 15,279</strong>',
        ], false);

        // Growth: 27,489 / 12 = 2,290.75, shown as 2,291; Scale: 43,450 / 12 = 3,620.83, shown as 3,621.
        $response->assertSee('<small>AED</small> 2,291', false)
            ->assertSee('Billed AED 27,489 once a year. 1 month free.')
            ->assertSee('AED 28,479')
            ->assertSee('<small>AED</small> 3,621', false)
            ->assertSee('Billed AED 43,450 once a year. 1 month free.')
            ->assertSee('AED 44,440');

        // Features from the plan, each later plan building on the one before.
        // A leading number is bold; other lines stay as written.
        $response->assertSeeInOrder([
            '<li><strong>5,000</strong> monthly users</li>',
            '<li>About 1.5 million server calls a month</li>',
            '<li>iPhone and Android apps, store submission, push notifications and analytics.</li>',
            'Everything in Starter, plus',
            '<li><strong>10,000</strong> monthly users</li>',
            'Everything in Growth, plus',
            '<li>About 15 million server calls a month</li>',
        ], false);

        $this->assertSame(1, substr_count($response->getContent(), '<span class="yc-plan-badge">Most popular</span>'));
    }

    public function test_the_popular_plan_paid_yearly_is_chosen_when_none_is_asked_for(): void
    {
        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('data-billing="yearly"', false)
            ->assertSee($this->planRadio('growth').' checked', false)
            ->assertSee($this->billingInput('yearly'), false)
            ->assertSee('id="billing-switch" class="yc-billing-switch" aria-checked="true"', false)
            ->assertSee('<span id="summary-base">AED 27,489</span>', false)
            ->assertSee('<strong id="due-today">AED 28,479</strong>', false);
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
    public function test_the_query_preselects_plan_and_period(string $plan, string $billing, string $chosen, string $period, string $base, string $dueToday): void
    {
        $this->get('/subscriptions?plan='.$plan.'&billing='.$billing)
            ->assertOk()
            ->assertSee('data-billing="'.$period.'"', false)
            ->assertSee($this->planRadio($chosen).' checked', false)
            ->assertSee($this->billingInput($period), false)
            ->assertSee('id="billing-switch" class="yc-billing-switch" aria-checked="'.($period === 'yearly' ? 'true' : 'false').'"', false)
            ->assertSee('<span id="summary-base">'.$base.'</span>', false)
            ->assertSee('<strong id="due-today">'.$dueToday.'</strong>', false)
            ->assertSee('Then '.$base.' '.($period === 'yearly' ? 'a year' : 'a month').'.');
    }

    public function test_the_plan_id_still_preselects(): void
    {
        $this->get('/subscriptions?plan='.$this->plans['scale']->id)
            ->assertOk()
            ->assertSee($this->planRadio('scale').' checked', false);
    }

    public function test_an_inactive_plan_or_one_not_priced_in_the_country_is_not_offered(): void
    {
        $this->plans['scale']->update(['is_active' => false]);
        $this->plans['starter']->pricingFor('AE')->update(['is_active' => false]);

        $this->get('/subscriptions?plan=scale')
            ->assertOk()
            ->assertDontSee($this->planRadio('scale'), false)
            ->assertDontSee($this->planRadio('starter'), false)
            ->assertSee($this->planRadio('growth').' checked', false)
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
            'unpriced' => Package::create(['name' => 'Unpriced', 'price' => 0, 'is_active' => true])->id,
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
            ->assertSee($this->planRadio('scale').' checked', false)
            ->assertSee('data-billing="yearly"', false)
            ->assertSee('<input type="hidden" name="selected_addons['.$extraWork->id.']" value="3">', false)
            ->assertSee('id="addon-toggle-'.$extraWork->id.'" data-addon-id="'.$extraWork->id.'" aria-pressed="true"', false)
            ->assertSee('value="3" inputmode="numeric"', false)
            ->assertSee('<strong>AED 185</strong> <span>per hour</span>', false);
    }

    public function test_the_extras_and_on_request_add_ons_are_offered_after_the_plans(): void
    {
        $accounts = Addon::create(['name' => 'We open your store accounts', 'subtitle' => 'We open your Apple and Google accounts for you.', 'billing_type' => AddonBillingType::OneTime, 'unit' => AddonUnit::Once, 'is_active' => true]);
        AddonPricing::create(['addon_id' => $accounts->id, 'country_code' => 'AE', 'price' => 370, 'is_active' => true]);
        Addon::create(['name' => 'Watermark removal', 'billing_type' => AddonBillingType::OneTime, 'priced_on_request' => true, 'is_active' => true]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSeeInOrder(['Everything in Growth, plus', 'Extras', 'Anything not in your package is an extra.', 'We open your store accounts', '<strong>AED 370</strong> <span>one time</span>', 'id="addon-toggle-'.$accounts->id.'" data-addon-id="'.$accounts->id.'" aria-pressed="false"', 'Optional add ons, priced on request:', 'Ask for a price: </span>Watermark removal', 'Your order', 'Due today', 'Your details', 'Continue to payment'], false);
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
            ->assertSee('<small>AED</small> 1,191', false)
            ->assertSee('Billed AED 14,289 once a year. 1 month free.')
            ->assertSee('<strong id="due-today">AED 15,279</strong>', false)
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

        // The note by Pay Yearly: plans no longer all give one month free, so the best saving.
        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSee('Billed AED 14,000 once a year. You save 10%.')
            ->assertSeeInOrder(['Pay Yearly', 'Save up to 10%'])
            ->assertDontSee('1 month free</span>', false);

        // No plan saves anything: no note.
        PackagePricing::query()->update(['yearly_price' => DB::raw('monthly_price * 12')]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertDontSee('yc-billing-note', false)
            ->assertDontSee('yc-plan-was', false);
    }

    public function test_staff_set_a_plans_link_name_badge_and_features(): void
    {
        $this->actingAs($this->makeStaff());
        $undoRepeaterFake = Repeater::fake();

        Livewire::test(CreatePackage::class)
            ->fillForm([
                'name' => 'Enterprise Plus',
                'price' => 0,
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
