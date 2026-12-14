<?php

namespace Database\Seeders;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use App\Models\Addon;
use App\Models\AddonPricing;
use App\Models\AddonPurchase;
use App\Models\Country;
use App\Models\Package;
use App\Models\PackagePricing;
use App\Models\Subscription;
use App\Models\TenantAddon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Card 7.4: the plans and add-ons sold on the sign-up page (Figma Pricing frame, AED before VAT).
 * Run on production with `php artisan db:seed --class=PlansSeeder --force`; not part of
 * DatabaseSeeder. Plans are matched on slug and add-ons on key, so a second run changes nothing.
 * Every other plan and add-on is deleted, with its subscriptions and client add-ons (purchases
 * keep their history without the add-on), and every other country and its prices are switched off.
 */
class PlansSeeder extends Seeder
{
    public const COUNTRY = 'AE';

    public const PLANS = [
        'starter' => [
            'name' => 'Starter',
            'description' => 'For stores launching their first app.',
            'features' => [
                '5,000 monthly users',
                'About 1.5 million server calls a month',
                'Up to 1.5 hours of support and updates a month',
                'iPhone and Android apps, store submission, push notifications and analytics.',
            ],
            'is_popular' => false,
            'sort_order' => 1,
            'monthly_price' => 1299,
            'yearly_price' => 14289,
            'setup_fee' => 990,
        ],
        'growth' => [
            'name' => 'Growth',
            'description' => 'For growing stores with steady monthly traffic.',
            'features' => [
                '10,000 monthly users',
                'About 3 million server calls a month',
                'Up to 2 hours of support and updates a month',
            ],
            'is_popular' => true,
            'sort_order' => 2,
            'monthly_price' => 2499,
            'yearly_price' => 27489,
            'setup_fee' => 990,
        ],
        'scale' => [
            'name' => 'Scale',
            'description' => 'For established stores with a large customer base.',
            'features' => [
                '50,000 monthly users',
                'About 15 million server calls a month',
                'Up to 3 hours of support and updates a month',
            ],
            'is_popular' => false,
            'sort_order' => 3,
            'monthly_price' => 3950,
            'yearly_price' => 43450,
            'setup_fee' => 990,
        ],
    ];

    /** One-time extras, in the design's order: key => name, unit, AE price, description. */
    public const EXTRAS = [
        'extra_work' => ['Extra work', AddonUnit::Hour, 185, 'Banners, images, texts and features made just for you.'],
        'store_accounts' => ['We open your store accounts', AddonUnit::Once, 370, 'We open your Apple and Google accounts for you. Apple and Google fees are paid by you.'],
        'store_review_round' => ['Extra store review round', AddonUnit::Hour, 185, 'Only when a store rejects your app because of your own content, such as text or images.'],
    ];

    /** Add-ons priced on request (no prices), listed after the extras: key => name. */
    public const ON_REQUEST = [
        'advanced_push' => 'Advanced push notifications',
        'watermark_removal' => 'Watermark removal',
        'whatsapp_support' => 'WhatsApp support',
        'custom_integrations' => 'Custom integrations',
        'splash_home_design' => 'Splash screen and home page design',
    ];

    /** @var list<string> */
    private array $report = [];

    public function run(): void
    {
        $this->report = [];

        DB::transaction(function () {
            $this->seedCountries();
            $this->seedPlans();
            $this->seedExtras();
            $this->seedOnRequest();
            $this->deletePlaceholders();
            $this->switchOffOtherCountries();
        });

        foreach ($this->report as $line) {
            $this->command?->line($line);
        }
    }

    /** Prices are in AED only: AE is the one active country. */
    private function seedCountries(): void
    {
        $country = Country::firstOrNew(['code' => self::COUNTRY]);

        if (! $country->exists) {
            $country->fill(['name' => 'United Arab Emirates', 'currency' => 'AED', 'symbol' => 'د.إ', 'sort_order' => 2]);
        }

        $country->is_active = true;
        $this->save($country, 'Country '.self::COUNTRY);

        foreach (Country::where('code', '!=', self::COUNTRY)->orderBy('code')->get() as $other) {
            $other->is_active = false;
            $this->save($other, "Country {$other->code}");
        }
    }

    private function seedPlans(): void
    {
        foreach (self::PLANS as $slug => $plan) {
            $package = Package::firstOrNew(['slug' => $slug]);
            $package->fill([
                'name' => $plan['name'],
                'description' => $plan['description'],
                'features' => $plan['features'],
                'is_popular' => $plan['is_popular'],
                'sort_order' => $plan['sort_order'],
                'is_active' => true,
            ]);
            $this->save($package, "Plan {$plan['name']}");

            $pricing = PackagePricing::firstOrNew(['package_id' => $package->id, 'country_code' => self::COUNTRY]);
            $pricing->fill([
                'monthly_price' => $plan['monthly_price'],
                'yearly_price' => $plan['yearly_price'],
                'setup_fee' => $plan['setup_fee'],
                'is_active' => true,
            ]);
            $this->save($pricing, "Plan {$plan['name']} ".self::COUNTRY.' price');
        }
    }

    private function seedExtras(): void
    {
        foreach (array_keys(self::EXTRAS) as $i => $key) {
            [$name, $unit, $price, $description] = self::EXTRAS[$key];
            $addon = Addon::firstOrNew(['key' => $key]);
            $addon->fill([
                'name' => $name,
                'description' => $description,
                'billing_type' => AddonBillingType::OneTime,
                'unit' => $unit,
                'priced_on_request' => false,
                'is_active' => true,
                'sort_order' => $i + 1,
            ]);
            $this->save($addon, "Add-on {$name}");
            $this->dropClientAddonsIfChargingChanged($addon);

            $pricing = AddonPricing::firstOrNew(['addon_id' => $addon->id, 'country_code' => self::COUNTRY]);
            $pricing->setRelation('addon', $addon);
            $pricing->fill(['price' => $price, 'is_active' => true]);
            $this->save($pricing, "Add-on {$name} ".self::COUNTRY.' price');
        }
    }

    private function seedOnRequest(): void
    {
        foreach (array_keys(self::ON_REQUEST) as $i => $key) {
            $name = self::ON_REQUEST[$key];
            $addon = Addon::firstOrNew(['key' => $key]);
            // Not billed until a price is agreed; one-time, so the Extras page lists it to ask for one.
            $addon->fill([
                'name' => $name,
                'billing_type' => AddonBillingType::OneTime,
                'unit' => AddonUnit::Once,
                'priced_on_request' => true,
                'is_active' => true,
                'sort_order' => count(self::EXTRAS) + $i + 1,
            ]);
            $this->save($addon, "Add-on {$name} (on request)");
            $this->dropClientAddonsIfChargingChanged($addon);

            // Priced on request means no price in any country.
            $prices = $addon->countryPricing()->delete();

            if ($prices > 0) {
                $this->report[] = "Add-on {$name}: deleted {$prices} ".str('price')->plural($prices);
            }
        }
    }

    /**
     * An existing add-on now charged differently (one-time, or priced on request) loses the
     * clients that had it (test data only), as a deleted placeholder does.
     */
    private function dropClientAddonsIfChargingChanged(Addon $addon): void
    {
        if ($addon->wasRecentlyCreated || ! $addon->wasChanged(['billing_type', 'priced_on_request'])) {
            return;
        }

        $removed = TenantAddon::where('addon_id', $addon->id)->delete();
        $this->report[] = "Add-on {$addon->name}: charged differently now, removed from {$removed} ".str('client')->plural($removed);
    }

    private function deletePlaceholders(): void
    {
        foreach (Package::whereNotIn('slug', array_keys(self::PLANS))->orderBy('id')->get() as $package) {
            $subscriptions = Subscription::where('package_id', $package->id)->count();
            $package->delete();
            $this->report[] = "Plan {$package->name} ({$package->slug}): deleted, with {$subscriptions} ".str('subscription')->plural($subscriptions);
        }

        $keys = array_merge(array_keys(self::EXTRAS), array_keys(self::ON_REQUEST));

        foreach (Addon::where(fn ($query) => $query->whereNotIn('key', $keys)->orWhereNull('key'))->orderBy('id')->get() as $addon) {
            $clientAddons = TenantAddon::where('addon_id', $addon->id)->count();
            $purchases = AddonPurchase::where('addon_id', $addon->id)->count();
            $addon->delete();
            $this->report[] = "Add-on {$addon->name}: deleted, with {$clientAddons} client ".str('add-on')->plural($clientAddons)
                ."; {$purchases} ".str('purchase')->plural($purchases).' kept without it';
        }
    }

    private function switchOffOtherCountries(): void
    {
        $plans = PackagePricing::where('country_code', '!=', self::COUNTRY)->where('is_active', true)->update(['is_active' => false]);
        $addons = AddonPricing::where('country_code', '!=', self::COUNTRY)->where('is_active', true)->update(['is_active' => false]);

        if ($plans + $addons > 0) {
            $this->report[] = "Switched off {$plans} plan ".str('price')->plural($plans)." and {$addons} add-on ".str('price')->plural($addons).' outside '.self::COUNTRY;
        }
    }

    /** Saves the row and notes whether it was created, updated (with the fields) or unchanged. */
    private function save(Model $model, string $label): void
    {
        $model->save();

        $this->report[] = match (true) {
            $model->wasRecentlyCreated => "{$label}: created",
            $model->wasChanged() => "{$label}: updated (".implode(', ', array_diff(array_keys($model->getChanges()), ['updated_at'])).')',
            default => "{$label}: unchanged",
        };
    }
}
