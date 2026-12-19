<?php

namespace App\Models;

use App\Services\Countries\ClientCountries;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 9.1: a client's countries, one row per client.
 *
 * The store_* columns come from the store (StoreMarketsCheck, on connect and nightly): the countries
 * it sells to, [{code, name: {language: name}, currency, currency_symbol}] in the store's order, and
 * its default country. offered_countries (codes) and default_country are the client's choice on
 * Store details > Countries; null offers every store country with the store's default.
 */
class CountrySettings extends Model
{
    protected $table = 'country_settings';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'store_countries' => 'array',
        'store_checked_at' => 'datetime',
        'offered_countries' => 'array',
    ];

    protected static function booted(): void
    {
        static::saved(fn (self $settings) => ClientCountries::forget($settings->tenant_id));
        static::deleted(fn (self $settings) => ClientCountries::forget($settings->tenant_id));
    }

    public static function for(Tenant $tenant): self
    {
        return self::where('tenant_id', $tenant->id)->first() ?? (new self)->forceFill(['tenant_id' => $tenant->id]);
    }

    /**
     * Saves these values on the client's row, creating it when there is none. Two first saves at once
     * end with one row (the second updates it) instead of a unique-key error.
     */
    public static function saveFor(Tenant $tenant, array $values): self
    {
        return static::unguarded(fn () => static::updateOrCreate(['tenant_id' => $tenant->id], $values));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
