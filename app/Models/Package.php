<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Package extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'price',
        'features',
        'is_active',
        'is_popular',
        'sort_order',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'features' => 'array',
        'is_active' => 'boolean',
        'is_popular' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Sign-up links name the plan (/subscriptions?plan=growth); a new plan gets one from its name.
        static::creating(function (Package $package) {
            if (blank($package->slug)) {
                $base = Str::slug((string) $package->name) ?: 'plan';
                $slug = $base;

                while (static::where('slug', $slug)->exists()) {
                    $slug = $base.'-'.Str::lower(Str::random(4));
                }

                $package->slug = $slug;
            }
        });
    }

    /**
     * The plan's features, one line each, in the order shown on the sign-up page.
     *
     * @return list<string>
     */
    public function featureList(): array
    {
        return array_values(array_filter(array_map('strval', $this->features ?? []), 'filled'));
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function pricing(): HasMany
    {
        return $this->hasMany(PackagePricing::class);
    }

    /**
     * This plan's active pricing in one country.
     */
    public function pricingFor(string $countryCode): ?PackagePricing
    {
        return $this->pricing()
            ->where('country_code', $countryCode)
            ->active()
            ->first();
    }
}
