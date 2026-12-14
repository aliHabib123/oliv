<?php

namespace Tests\Feature;

use App\Enums\AddonUnit;
use App\Filament\Resources\AddonPricings\Pages\CreateAddonPricing;
use App\Filament\Resources\Addons\Pages\ListAddons;
use App\Filament\Resources\PackagePricings\Pages\CreatePackagePricing;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\AddonPurchase;
use App\Models\Country;
use App\Models\Package;
use App\Models\PackagePricing;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantAddon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\TestCase;

/**
 * Card 7.4: PlansSeeder puts the three plans, three extras and five priced-on-request add-ons
 * of the Figma Pricing frame on production, deletes the placeholders and is safe to run again.
 */
class PlansSeederTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
    }

    private function seedPlans(): void
    {
        $this->artisan('db:seed', ['--class' => PlansSeeder::class, '--force' => true])->assertSuccessful();
    }

    /** Everything the seeder decides, without ids or timestamps. */
    private function snapshot(): array
    {
        return [
            'countries' => Country::orderBy('code')->get(['code', 'name', 'currency', 'symbol', 'is_active', 'sort_order'])->toArray(),
            'plans' => Package::orderBy('sort_order')->get()->map(fn (Package $plan) => [
                ...$plan->only(['name', 'slug', 'description', 'features', 'is_popular', 'sort_order', 'is_active']),
                'pricing' => $plan->pricing()->orderBy('country_code')->get(['country_code', 'monthly_price', 'yearly_price', 'setup_fee', 'is_active'])->toArray(),
            ])->all(),
            'addons' => Addon::orderBy('key')->get()->map(fn (Addon $addon) => [
                ...$addon->only(['key', 'name', 'description', 'priced_on_request', 'is_active', 'sort_order']),
                'billing_type' => $addon->billing_type->value,
                'unit' => $addon->unit?->value,
                'pricing' => $addon->countryPricing()->orderBy('country_code')->get(['country_code', 'price', 'monthly_price', 'yearly_price', 'is_active'])->toArray(),
            ])->all(),
        ];
    }

    private function assertSeeded(): void
    {
        $plans = Package::orderBy('sort_order')->get();
        $this->assertSame(['starter', 'growth', 'scale'], $plans->pluck('slug')->all());
        $this->assertSame(['Starter', 'Growth', 'Scale'], $plans->pluck('name')->all());
        $this->assertSame(['growth'], $plans->where('is_popular', true)->pluck('slug')->values()->all());
        $this->assertTrue($plans->every('is_active'));

        $starter = $plans[0];
        $this->assertSame('For stores launching their first app.', $starter->description);
        $this->assertSame([
            '5,000 monthly users',
            'About 1.5 million server calls a month',
            'Up to 1.5 hours of support and updates a month',
            'iPhone and Android apps, store submission, push notifications and analytics.',
        ], $starter->featureList());
        $this->assertSame(['10,000 monthly users', 'About 3 million server calls a month', 'Up to 2 hours of support and updates a month'], $plans[1]->featureList());
        $this->assertSame(['50,000 monthly users', 'About 15 million server calls a month', 'Up to 3 hours of support and updates a month'], $plans[2]->featureList());

        foreach (['starter' => [1299, 14289], 'growth' => [2499, 27489], 'scale' => [3950, 43450]] as $slug => [$monthly, $yearly]) {
            $pricing = $plans->firstWhere('slug', $slug)->pricingFor('AE');
            $this->assertSame([(float) $monthly, (float) $yearly, 990.0], [(float) $pricing->monthly_price, (float) $pricing->yearly_price, (float) $pricing->setup_fee]);
        }

        $extras = Addon::where('priced_on_request', false)->orderBy('id')->get();
        $this->assertSame(['extra_work', 'store_accounts', 'store_review_round'], $extras->pluck('key')->all());
        $this->assertTrue($extras->every(fn (Addon $addon) => $addon->isOneTime() && $addon->is_active));
        $this->assertSame([true, false, true], $extras->map->isHourly()->all());
        $this->assertSame([185.0, 370.0, 185.0], $extras->map(fn (Addon $addon) => (float) $addon->getPricingForCountry('AE')->price)->all());
        $this->assertSame('We open your Apple and Google accounts for you. Apple and Google fees are paid by you.', $extras[1]->description);

        $this->assertSame([1, 2, 3], $extras->pluck('sort_order')->all());

        $onRequest = Addon::where('priced_on_request', true)->orderBy('id')->get();
        $this->assertSame(
            ['Advanced push notifications', 'Watermark removal', 'WhatsApp support', 'Custom integrations', 'Splash screen and home page design'],
            $onRequest->pluck('name')->all(),
        );
        $this->assertSame([4, 5, 6, 7, 8], $onRequest->pluck('sort_order')->all());
        // Not billed until a price is agreed: one-time, bought once, never recurring.
        $this->assertTrue($onRequest->every(fn (Addon $addon) => $addon->isOneTime() && $addon->unit === AddonUnit::Once));

        $this->assertSame(['AE'], Country::where('is_active', true)->pluck('code')->all());
        $this->assertSame(0, AddonPricing::whereIn('addon_id', $onRequest->modelKeys())->count());
        $this->assertSame(8, Addon::count());
    }

    public function test_a_fresh_database_gets_the_plans_and_add_ons(): void
    {
        $this->artisan('db:seed', ['--class' => PlansSeeder::class, '--force' => true])
            ->expectsOutput('Country AE: created')
            ->expectsOutput('Plan Starter: created')
            ->expectsOutput('Plan Starter AE price: created')
            ->expectsOutput('Plan Growth: created')
            ->expectsOutput('Add-on Extra work: created')
            ->expectsOutput('Add-on Extra work AE price: created')
            ->expectsOutput('Add-on Watermark removal (on request): created')
            ->doesntExpectOutputToContain('deleted')
            ->doesntExpectOutputToContain('Switched off')
            ->assertSuccessful();

        $this->assertSeeded();

        $ae = Country::where('code', 'AE')->sole();
        $this->assertSame(['AED', 'د.إ', true], [$ae->currency, $ae->symbol, $ae->is_active]);
    }

    public function test_placeholders_are_deleted_with_their_test_data_and_other_countries_switched_off(): void
    {
        Country::create(['code' => 'AE', 'name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'د.إ', 'is_active' => true, 'sort_order' => 2]);
        $us = Country::create(['code' => 'US', 'name' => 'United States', 'currency' => 'USD', 'symbol' => '$', 'is_active' => true, 'sort_order' => 1]);

        // A placeholder plan with prices and a test subscription, and a real plan with an old name and a US price.
        $placeholder = Package::create(['name' => 'One price. Everything included.', 'features' => ['Native apps'], 'is_active' => true]);
        PackagePricing::create(['package_id' => $placeholder->id, 'country_code' => 'AE', 'monthly_price' => 47.65, 'yearly_price' => 479.99, 'setup_fee' => 1500, 'is_active' => true]);
        $growth = Package::create(['name' => 'Growth (old)', 'slug' => 'growth', 'features' => ['Old line'], 'is_active' => false, 'sort_order' => 9]);
        $growthUs = PackagePricing::create(['package_id' => $growth->id, 'country_code' => 'US', 'monthly_price' => 12.99, 'yearly_price' => 109.99, 'setup_fee' => 408, 'is_active' => true]);

        $tenant = Tenant::create(['name' => 'Test client', 'status' => 'active']);
        $testSubscription = Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $placeholder->id, 'billing_period' => 'monthly', 'country_code' => 'AE', 'selected_addons' => [], 'status' => 'active', 'subscribed_at' => now()]);
        $keptSubscription = Subscription::create(['tenant_id' => $tenant->id, 'package_id' => $growth->id, 'billing_period' => 'yearly', 'country_code' => 'AE', 'selected_addons' => [], 'status' => 'active', 'subscribed_at' => now()]);

        // A placeholder add-on a client has and bought, one without a key, and a real one with a US price.
        $loyalty = Addon::create(['name' => 'Loyalty program', 'key' => 'loyalty', 'is_active' => true]);
        AddonPricing::create(['addon_id' => $loyalty->id, 'country_code' => 'AE', 'monthly_price' => 99, 'yearly_price' => 990, 'is_active' => true]);
        $clientAddon = TenantAddon::create(['tenant_id' => $tenant->id, 'addon_id' => $loyalty->id, 'status' => 'active', 'subscribed_at' => now()]);
        $purchase = AddonPurchase::create(['tenant_id' => $tenant->id, 'addon_id' => $loyalty->id, 'addon_key' => (string) $loyalty->id, 'addon_name' => 'Loyalty program', 'unit' => 'once', 'quantity' => 1, 'amount' => 370, 'currency' => 'AED', 'source' => 'extras', 'stripe_checkout_session_id' => 'cs_test_1', 'paid_at' => now()]);
        Addon::create(['name' => 'No key', 'is_active' => true]);
        $extraWork = Addon::create(['name' => 'Hours', 'key' => 'extra_work', 'billing_type' => 'one_time', 'unit' => 'once', 'is_active' => true]);
        $extraWorkUs = AddonPricing::create(['addon_id' => $extraWork->id, 'country_code' => 'US', 'price' => 50, 'is_active' => true]);

        $this->artisan('db:seed', ['--class' => PlansSeeder::class, '--force' => true])
            ->expectsOutput('Country AE: unchanged')
            ->expectsOutput('Country US: updated (is_active)')
            ->expectsOutput('Plan Growth: updated (name, description, features, is_active, sort_order, is_popular)')
            ->expectsOutput('Plan Growth AE price: created')
            ->expectsOutput('Add-on Extra work: updated (name, description, unit, sort_order)')
            ->expectsOutput('Plan One price. Everything included. (one-price-everything-included): deleted, with 1 subscription')
            ->expectsOutput('Add-on Loyalty program: deleted, with 1 client add-on; 1 purchase kept without it')
            ->expectsOutput('Add-on No key: deleted, with 0 client add-ons; 0 purchases kept without it')
            ->expectsOutput('Switched off 1 plan price and 1 add-on price outside AE')
            ->assertSuccessful();

        $this->assertSeeded();

        // Real plans and add-ons keep their rows (and subscriptions); placeholders go with their test data.
        $this->assertSame($growth->id, Package::where('slug', 'growth')->value('id'));
        $this->assertSame($extraWork->id, Addon::where('key', 'extra_work')->value('id'));
        $this->assertModelExists($keptSubscription);
        $this->assertModelMissing($placeholder);
        $this->assertModelMissing($testSubscription);
        $this->assertSame(0, PackagePricing::where('package_id', $placeholder->id)->count());
        $this->assertModelMissing($loyalty);
        $this->assertModelMissing($clientAddon);
        $this->assertSame(0, AddonPricing::where('addon_id', $loyalty->id)->count());

        $purchase->refresh();
        $this->assertNull($purchase->addon_id);
        $this->assertSame(['Loyalty program', '370.00'], [$purchase->addon_name, $purchase->amount]);

        // Prices outside AE stay, switched off, and so does the US.
        $this->assertFalse($growthUs->refresh()->is_active);
        $this->assertFalse($extraWorkUs->refresh()->is_active);
        $this->assertFalse($us->refresh()->is_active);
        $this->assertSame(['United States', 'USD', '$'], [$us->name, $us->currency, $us->symbol]);
    }

    public function test_a_kept_add_on_charged_differently_now_loses_its_test_clients(): void
    {
        $tenant = Tenant::create(['name' => 'Test client', 'status' => 'active']);

        // A placeholder WhatsApp add-on billed with the plan becomes priced on request (one-time).
        $whatsapp = Addon::create(['name' => 'WhatsApp', 'key' => 'whatsapp_support', 'billing_type' => 'recurring', 'is_active' => true]);
        TenantAddon::create(['tenant_id' => $tenant->id, 'addon_id' => $whatsapp->id, 'status' => 'active', 'subscribed_at' => now()]);
        // Already a one-time extra: only its name changes, so its client keeps it.
        $storeAccounts = Addon::create(['name' => 'Accounts', 'key' => 'store_accounts', 'billing_type' => 'one_time', 'unit' => 'once', 'is_active' => true]);
        $kept = TenantAddon::create(['tenant_id' => $tenant->id, 'addon_id' => $storeAccounts->id, 'status' => 'active', 'subscribed_at' => now()]);

        $this->artisan('db:seed', ['--class' => PlansSeeder::class, '--force' => true])
            ->expectsOutput('Add-on WhatsApp support (on request): updated (name, billing_type, unit, priced_on_request, sort_order)')
            ->expectsOutput('Add-on WhatsApp support: charged differently now, removed from 1 client')
            ->doesntExpectOutputToContain('Add-on We open your store accounts: charged differently')
            ->assertSuccessful();

        $this->assertSame(0, TenantAddon::where('addon_id', $whatsapp->id)->count());
        $this->assertModelExists($kept);

        $this->getJson('/api/v1/addons', ['X-App-Key' => $tenant->app_key])
            ->assertOk()
            ->assertJsonCount(1, 'addons')
            ->assertJsonPath('addons.0.key', 'store_accounts');

        // A second run removes nothing more.
        $this->artisan('db:seed', ['--class' => PlansSeeder::class, '--force' => true])
            ->doesntExpectOutputToContain('charged differently')
            ->assertSuccessful();
        $this->assertModelExists($kept);
    }

    public function test_a_visitor_with_a_switched_off_country_in_the_session_sees_the_aed_plans(): void
    {
        Country::create(['code' => 'US', 'name' => 'United States', 'currency' => 'USD', 'symbol' => '$', 'is_active' => true, 'sort_order' => 1]);
        $this->seedPlans();

        foreach (['US', 'XX'] as $country) {
            $this->withSession(['country' => $country])
                ->get(route('subscriptions.index'))
                ->assertOk()
                ->assertSee('Prices in AED, before VAT.')
                ->assertSeeInOrder(['Starter', 'Growth', 'Scale'])
                ->assertSee('Billed AED 27,489 once a year. 1 month free.')
                ->assertSee('<input type="hidden" name="pricing_country" id="pricing_country_input" value="AE">', false);
        }
    }

    public function test_a_second_run_changes_and_deletes_nothing(): void
    {
        Country::create(['code' => 'SA', 'name' => 'Saudi Arabia', 'currency' => 'SAR', 'symbol' => 'ر.س', 'is_active' => true, 'sort_order' => 3]);
        $this->seedPlans();
        $before = $this->snapshot();
        $ids = [Package::orderBy('id')->pluck('id')->all(), Addon::orderBy('id')->pluck('id')->all(), PackagePricing::orderBy('id')->pluck('id')->all(), AddonPricing::orderBy('id')->pluck('id')->all()];

        $this->artisan('db:seed', ['--class' => PlansSeeder::class, '--force' => true])
            ->expectsOutput('Country SA: unchanged')
            ->expectsOutput('Plan Starter: unchanged')
            ->expectsOutput('Plan Scale AE price: unchanged')
            ->expectsOutput('Add-on Extra store review round AE price: unchanged')
            ->expectsOutput('Add-on Splash screen and home page design (on request): unchanged')
            ->doesntExpectOutputToContain('created')
            ->doesntExpectOutputToContain('updated')
            ->doesntExpectOutputToContain('deleted')
            ->doesntExpectOutputToContain('Switched off')
            ->assertSuccessful();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame($ids, [Package::orderBy('id')->pluck('id')->all(), Addon::orderBy('id')->pluck('id')->all(), PackagePricing::orderBy('id')->pluck('id')->all(), AddonPricing::orderBy('id')->pluck('id')->all()]);
    }

    public function test_it_is_not_part_of_the_database_seeder(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Package::count());
        $this->assertSame(0, Addon::count());
        $this->assertStringNotContainsString('PlansSeeder', file_get_contents(database_path('seeders/DatabaseSeeder.php')));
    }

    public function test_the_sign_up_page_shows_the_seeded_plans_and_extras(): void
    {
        Country::create(['code' => 'SA', 'name' => 'Saudi Arabia', 'currency' => 'SAR', 'symbol' => 'ر.س', 'is_active' => true, 'sort_order' => 3]);
        $this->seedPlans();

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSeeInOrder(['Starter', 'Most popular', 'Growth', 'Scale'])
            ->assertSee('Prices in AED, before VAT.')
            ->assertSeeInOrder([
                '<span class="yc-monthly-only"><small>AED</small> 1,299</span>',
                'Billed AED 14,289 once a year. 1 month free.',
                '<strong>+ AED 990 setup</strong><span>one time</span>',
                '<li><strong>5,000</strong> monthly users</li>',
                'Billed AED 27,489 once a year. 1 month free.',
                'Everything in Starter, plus',
                '<li><strong>10,000</strong> monthly users</li>',
                'Billed AED 43,450 once a year. 1 month free.',
                'Everything in Growth, plus',
                '<li><strong>50,000</strong> monthly users</li>',
            ], false)
            ->assertSeeInOrder(['Extra work', 'We open your store accounts', 'Extra store review round', 'Advanced push notifications', 'Splash screen and home page design'])
            ->assertDontSee('id="country-selector"', false)
            ->assertSee('<span class="yc-plan-badge">Most popular</span>', false)
            ->assertDontSee('د.إ');
    }

    public function test_add_ons_are_listed_in_staff_order(): void
    {
        $this->seedPlans();
        Addon::where('key', 'store_review_round')->update(['sort_order' => 0]);

        $this->get(route('subscriptions.index'))
            ->assertOk()
            ->assertSeeInOrder(['Extra store review round', 'Extra work', 'We open your store accounts']);

        $this->actingAs($this->makeStaff());
        Livewire::test(ListAddons::class)
            ->assertCanSeeTableRecords(Addon::ordered()->get(), inOrder: true)
            ->assertTableColumnExists('sort_order');
    }

    public function test_staff_pricing_forms_show_the_on_screen_currency_label(): void
    {
        $this->seedPlans();
        $this->actingAs($this->makeStaff());

        Livewire::test(CreatePackagePricing::class)
            ->fillForm(['country_code' => 'AE'])
            ->assertSee('AED')
            ->assertDontSee('د.إ')
            ->assertSee('The price for a whole year. The sign-up page shows the saving against 12 monthly payments.')
            ->assertDontSee('Usually 30%');

        Livewire::test(CreateAddonPricing::class)
            ->fillForm(['addon_id' => Addon::where('key', 'extra_work')->value('id'), 'country_code' => 'AE'])
            ->assertSee('AED')
            ->assertDontSee('د.إ');
    }
}
