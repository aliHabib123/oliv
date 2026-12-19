<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 8.12: how a client's shoppers sign in, one row per client.
 *
 * The store_* columns come from the store (StoreSignInCheck, on connect and nightly): whether it has
 * its own sign-in page (path 1), and the client id the client copied from it. The google_* and
 * apple_* columns are our own Google and Apple sign-in (path 2), for stores without one. The Apple
 * private key is encrypted, never serialised and never filled into a form.
 */
class SignInSettings extends Model
{
    public const PATH_STORE = 'store';

    public const PATH_OURS = 'ours';

    protected $table = 'sign_in_settings';

    protected $guarded = ['id', 'tenant_id', 'apple_private_key'];

    protected $casts = [
        'store_hosted_sign_in' => 'boolean',
        'store_sign_in_methods' => 'array',
        'store_checked_at' => 'datetime',
        'google_enabled' => 'boolean',
        'apple_enabled' => 'boolean',
        'apple_private_key' => 'encrypted',
        'saved_at' => 'datetime',
    ];

    protected $hidden = ['apple_private_key'];

    public static function for(Tenant $tenant): self
    {
        return self::where('tenant_id', $tenant->id)->first() ?? (new self)->forceFill(['tenant_id' => $tenant->id]);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Which sign-in the app uses: the store's own (PATH_STORE), ours (PATH_OURS), or null until the store is checked. */
    public function path(): ?string
    {
        return match ($this->store_hosted_sign_in) {
            true => self::PATH_STORE,
            false => self::PATH_OURS,
            null => null,
        };
    }

    public function hasApplePrivateKey(): bool
    {
        return filled($this->apple_private_key);
    }
}
