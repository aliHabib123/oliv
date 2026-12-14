<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Country extends Model
{
    protected $fillable = [
        'code',
        'name',
        'currency',
        'symbol',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function packagePricing(): HasMany
    {
        return $this->hasMany(PackagePricing::class, 'country_code', 'code');
    }

    public function addonPricing(): HasMany
    {
        return $this->hasMany(AddonPricing::class, 'country_code', 'code');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'country_code', 'code');
    }

    /**
     * Currency signs the portal's fonts (Inter, Manrope) can draw, by currency. The stored
     * `symbol` is often in Arabic script (AE: د.إ) and the new dirham sign (U+20C3) is in neither
     * font yet, so those currencies show their code. Add a sign here once its font is bundled.
     */
    public const SIGNS_IN_FONT = [
        'USD' => '$',
        'GBP' => '£',
        'EUR' => '€',
    ];

    /**
     * What prices are shown with on screen: the currency's sign when the font has it, else its
     * code ("AED 1,191").
     */
    public function priceLabel(): string
    {
        return self::SIGNS_IN_FONT[$this->currency] ?? $this->currency;
    }

    /**
     * A price with the on-screen currency label: "AED 1,299.00".
     */
    public function formatPrice(float $amount): string
    {
        return $this->priceLabel().' '.number_format($amount, 2);
    }

    /**
     * Scope for active countries only
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope for ordering by sort order
     */
    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
