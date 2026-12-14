<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Package extends Model
{
    protected $fillable = [
        'name',
        'description',
        'price',
        'features',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'features' => 'array',
        'is_active' => 'boolean',
    ];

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
