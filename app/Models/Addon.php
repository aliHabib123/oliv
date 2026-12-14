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
        'price',
        'billing_type',
        'unit',
        'priced_on_request',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'billing_type' => AddonBillingType::class,
        'unit' => AddonUnit::class,
        'priced_on_request' => 'boolean',
        'is_active' => 'boolean',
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

    public function isOneTime(): bool
    {
        return $this->billing_type === AddonBillingType::OneTime;
    }

    public function isHourly(): bool
    {
        return $this->isOneTime() && $this->unit === AddonUnit::Hour;
    }

    /** Most of this add-on bought at once: hours for an hourly extra, else one. */
    public function maxQuantity(): int
    {
        return $this->isHourly() ? self::MAX_HOURS : 1;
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
