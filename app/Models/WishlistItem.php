<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WishlistItem extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'customer_wishlist_items';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'product_id',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
