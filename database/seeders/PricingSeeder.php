<?php

namespace Database\Seeders;

use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\Package;
use App\Models\PackagePricing;
use Illuminate\Database\Seeder;

class PricingSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Example pricing for each country, given to every active plan
        $packagePricing = [
            'US' => ['monthly' => 12.99, 'yearly' => 109.99, 'setup_fee' => 408],
            'AE' => ['monthly' => 47.65, 'yearly' => 479.99, 'setup_fee' => 1500],
            'SA' => ['monthly' => 48.70, 'yearly' => 487.00, 'setup_fee' => 1532],
            'QA' => ['monthly' => 47.30, 'yearly' => 473.00, 'setup_fee' => 1487],
            'GB' => ['monthly' => 10.25, 'yearly' => 102.50, 'setup_fee' => 304],
            'EU' => ['monthly' => 11.95, 'yearly' => 119.50, 'setup_fee' => 349],
        ];

        foreach (Package::where('is_active', true)->get() as $package) {
            foreach ($packagePricing as $countryCode => $prices) {
                PackagePricing::updateOrCreate(
                    [
                        'package_id' => $package->id,
                        'country_code' => $countryCode,
                    ],
                    [
                        'monthly_price' => $prices['monthly'],
                        'yearly_price' => $prices['yearly'],
                        'setup_fee' => $prices['setup_fee'],
                        'is_active' => true,
                    ]
                );
            }
        }

        // Addon pricing for each country; add-ons priced on request have none
        $addons = Addon::where('is_active', true)->where('priced_on_request', false)->get();

        // Example add-on prices in AED (recurring: monthly/yearly; one-time: once or per hour),
        // and each country's rate against AED
        $addonPricesAed = ['monthly' => 99, 'yearly' => 990, 'once' => 370, 'hour' => 185];
        $rates = ['US' => 0.27, 'AE' => 1.0, 'SA' => 1.02, 'QA' => 0.99, 'GB' => 0.21, 'EU' => 0.25];

        foreach ($addons as $addon) {
            foreach ($rates as $countryCode => $rate) {
                $price = fn (string $kind) => round($addonPricesAed[$kind] * $rate, 2);

                AddonPricing::updateOrCreate(
                    [
                        'addon_id' => $addon->id,
                        'country_code' => $countryCode,
                    ],
                    $addon->isOneTime()
                        ? ['price' => $price($addon->unit->value), 'is_active' => true]
                        : ['monthly_price' => $price('monthly'), 'yearly_price' => $price('yearly'), 'is_active' => true]
                );
            }
        }

        $this->command->info('Pricing data seeded successfully!');
    }
}
