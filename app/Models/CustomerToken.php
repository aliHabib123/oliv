<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A signed-in shopper's session (card 2.4). `token_hash` is the SHA-256 of the token the
 * app holds; `platform_token` is the store platform's session, encrypted. `customer_id`
 * is the platform's customer id.
 */
class CustomerToken extends Model
{
    protected $fillable = [
        'tenant_id',
        'token_hash',
        'customer_id',
        'platform_token',
        'expires_at',
        'revoked_at',
        'last_used_at',
    ];

    protected $hidden = ['token_hash', 'platform_token'];

    protected $casts = [
        'platform_token' => 'encrypted',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
