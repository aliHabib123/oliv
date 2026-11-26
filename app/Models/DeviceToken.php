<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceToken extends Model
{
    protected $fillable = [
        'tenant_id',
        'user_id',
        'customer_id',
        'customer_token_id',
        'push_token',
        'provider',
        'device_type',
        'platform',
        'app_version',
        'metadata',
        'last_active_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'last_active_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customerToken(): BelongsTo
    {
        return $this->belongsTo(CustomerToken::class);
    }

    /**
     * Devices of signed-in shoppers whose session is still active (card 3.10).
     */
    public function scopeSignedIn(Builder $query): Builder
    {
        return $query->whereNotNull('customer_id')
            ->whereHas('customerToken', fn (Builder $token) => $token->active()
                ->whereColumn('customer_tokens.tenant_id', 'device_tokens.tenant_id')
                ->whereColumn('customer_tokens.customer_id', 'device_tokens.customer_id'));
    }

    public static function registerToken(
        int $tenantId,
        string $pushToken,
        ?int $userId = null,
        ?string $provider = 'onesignal',
        ?string $deviceType = null,
        ?string $platform = null,
        ?string $appVersion = null,
        ?array $metadata = null,
        ?CustomerToken $customerToken = null
    ): self {
        return static::updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'push_token' => $pushToken,
            ],
            [
                'user_id' => $userId,
                'customer_id' => $customerToken?->customer_id,
                'customer_token_id' => $customerToken?->id,
                'provider' => $provider,
                'device_type' => $deviceType,
                'platform' => $platform,
                'app_version' => $appVersion,
                'metadata' => $metadata,
                'last_active_at' => now(),
            ]
        );
    }
}
