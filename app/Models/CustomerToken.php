<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A signed-in shopper's session (card 2.4). `token_hash` is the SHA-256 of the token the
 * app holds; `platform_token` is the store platform's session, encrypted, and null once the
 * session is revoked or replaced (card 8.12). `customer_id`
 * is the platform's customer id. Card 8.12: `sign_in` is how the shopper signed in (SIGN_IN_*).
 */
class CustomerToken extends Model
{
    public const SIGN_IN_PASSWORD = 'password';

    public const SIGN_IN_STORE = 'store';

    public const SIGN_IN_GOOGLE = 'google';

    public const SIGN_IN_APPLE = 'apple';

    protected $fillable = [
        'tenant_id',
        'token_hash',
        'customer_id',
        'sign_in',
        'platform_token',
        'expires_at',
        'revoked_at',
        'last_used_at',
    ];

    protected $hidden = ['token_hash', 'platform_token'];

    /** Card 8.12: set for this request when the store's credentials were just refreshed. */
    public bool $platformTokenRefreshed = false;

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

    /** Only an email-and-password session can change the password or the email. */
    public function usesPassword(): bool
    {
        return $this->sign_in === self::SIGN_IN_PASSWORD;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
