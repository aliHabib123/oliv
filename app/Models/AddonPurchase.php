<?php

namespace App\Models;

use App\Enums\AddonUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 7.2: a one-time extra a client paid for, recorded once Stripe confirms the payment.
 */
class AddonPurchase extends Model
{
    public const SOURCE_SIGN_UP = 'sign_up';

    public const SOURCE_EXTRAS = 'extras';

    protected $fillable = [
        'tenant_id',
        'addon_id',
        'addon_key',
        'user_id',
        'addon_name',
        'unit',
        'quantity',
        'amount',
        'currency',
        'source',
        'stripe_checkout_session_id',
        'paid_at',
    ];

    protected $casts = [
        'unit' => AddonUnit::class,
        'quantity' => 'integer',
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(Addon::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** "3 hours", or "Once". */
    public function quantityLabel(): string
    {
        return $this->unit === AddonUnit::Hour ? $this->quantity.' '.str('hour')->plural($this->quantity) : 'Once';
    }

    public function formattedAmount(): string
    {
        return strtoupper($this->currency).' '.number_format((float) $this->amount, 2);
    }
}
