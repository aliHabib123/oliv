<?php

namespace App\Models;

use App\Enums\AddonBillingType;
use App\Enums\AddonUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Addon extends Model
{
    /** Most hours of an hourly extra bought at once. */
    public const MAX_HOURS = 100;

    protected $fillable = [
        'name',
        'subtitle',
        'key',
        'description',
        'image',
        'video',
        'billing_type',
        'unit',
        'priced_on_request',
        'is_active',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'billing_type' => AddonBillingType::class,
        'unit' => AddonUnit::class,
        'priced_on_request' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $attributes = [
        'billing_type' => 'recurring',
    ];

    protected static function booted(): void
    {
        // A unit belongs to one-time add-ons only; a one-time add-on without one is bought once.
        static::saving(function (Addon $addon) {
            $addon->unit = $addon->isOneTime() ? ($addon->unit ?? AddonUnit::Once) : null;
        });
    }

    /** In the order staff set (sort_order), as listed on the sign-up and Extras pages. */
    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function isOneTime(): bool
    {
        return $this->billing_type === AddonBillingType::OneTime;
    }

    public function isHourly(): bool
    {
        return $this->isOneTime() && $this->unit === AddonUnit::Hour;
    }

    /**
     * Why $quantity can't be bought, or null when it can: a whole number of hours from 1 to
     * MAX_HOURS for an hourly extra, else exactly one.
     */
    public function quantityError(mixed $quantity): ?string
    {
        $whole = filter_var($quantity, FILTER_VALIDATE_INT);

        if ($this->isHourly()) {
            return $whole === false || $whole < 1 || $whole > self::MAX_HOURS
                ? 'Choose a whole number of hours for '.$this->name.', from 1 to '.self::MAX_HOURS.'.'
                : null;
        }

        return $whole === 1 ? null : $this->name.' can only be chosen once.';
    }

    /** How it is charged, in staff words: "Monthly/yearly", "Once", "Per hour", "On request". */
    public function chargeLabel(): string
    {
        if ($this->priced_on_request) {
            return 'On request';
        }

        return $this->isOneTime() ? ($this->unit ?? AddonUnit::Once)->label() : 'Monthly/yearly';
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(AddonPurchase::class);
    }

    public function tenantAddons(): HasMany
    {
        return $this->hasMany(TenantAddon::class);
    }

    public function countryPricing(): HasMany
    {
        return $this->hasMany(AddonPricing::class);
    }

    /**
     * Get pricing for specific country
     */
    public function getPricingForCountry(string $countryCode): ?AddonPricing
    {
        return $this->countryPricing()
            ->where('country_code', $countryCode)
            ->where('is_active', true)
            ->first();
    }
}
