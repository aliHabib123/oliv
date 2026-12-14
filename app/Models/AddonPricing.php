<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AddonPricing extends Model
{
    protected $table = 'addon_pricing';

    protected $fillable = [
        'addon_id',
        'country_code',
        'price',
        'monthly_price',
        'yearly_price',
        'stripe_monthly_price_id',
        'stripe_yearly_price_id',
        'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'monthly_price' => 'decimal:2',
        'yearly_price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // One-time add-ons have one price; recurring ones a monthly and a yearly price.
        static::saving(function (AddonPricing $pricing) {
            if ($pricing->addon?->isOneTime()) {
                $pricing->fill(['monthly_price' => null, 'yearly_price' => null, 'stripe_monthly_price_id' => null, 'stripe_yearly_price_id' => null]);
            } else {
                $pricing->price = null;
            }
        });
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }

    /**
     * Get formatted monthly price with currency symbol
     */
    public function getFormattedMonthlyPriceAttribute(): string
    {
        return $this->country->formatPrice($this->monthly_price);
    }

    /**
     * Get formatted yearly price with currency symbol
     */
    public function getFormattedYearlyPriceAttribute(): string
    {
        return $this->country->formatPrice($this->yearly_price);
    }

    /**
     * The amount charged for one unit: the one-time price, else the price for the billing period.
     */
    public function getPriceForPeriod(string $billingPeriod): ?string
    {
        if ($this->addon->isOneTime()) {
            return $this->price;
        }

        return $billingPeriod === 'yearly' ? $this->yearly_price : $this->monthly_price;
    }

    /**
     * Get Stripe price ID for specific billing period
     */
    public function getStripePriceId(string $billingPeriod): ?string
    {
        return $billingPeriod === 'yearly' ? $this->stripe_yearly_price_id : $this->stripe_monthly_price_id;
    }

    /**
     * Scope for active pricing only
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
