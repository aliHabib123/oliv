<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    protected $fillable = [
        'tenant_id',
        'package_id',
        'billing_period',
        'country_code',
        'selected_addons',
        'status',
        'stripe_subscription_id',
        'activated_at',
        'subscribed_at',
        'expires_at',
    ];

    protected $casts = [
        'selected_addons' => 'array',
        'subscribed_at' => 'datetime',
        'activated_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /**
     * The add-ons chosen at sign-up with how many of each (hours for an hourly extra).
     *
     * @return array<int, int> addon id => quantity
     */
    public function selectedAddonQuantities(): array
    {
        return collect($this->selected_addons ?? [])
            ->mapWithKeys(fn (array $item) => [(int) $item['addon_id'] => (int) ($item['quantity'] ?? 1)])
            ->all();
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }
}
