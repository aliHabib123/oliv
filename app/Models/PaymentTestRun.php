<?php

namespace App\Models;

use App\Enums\PaymentGatewayType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A staff "Test payment" on a sandbox gateway (card 5.2). Never a CheckoutSession or a
 * PaymentTransaction: webhooks and return pages that find one record it here and stop.
 */
class PaymentTestRun extends Model
{
    public const STATUS_CREATING = 'creating';

    public const STATUS_CREATE_FAILED = 'create_failed';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_PAID = 'paid';

    public const STATUS_DECLINED = 'declined';

    public const WEBHOOK_VERIFIED = 'verified';

    public const WEBHOOK_REJECTED = 'rejected';

    /** Polling stops after this long, whatever came back. */
    public const WATCH_MINUTES = 60;

    protected $fillable = [
        'tenant_id', 'payment_gateway_id', 'user_id', 'gateway_type', 'amount', 'currency',
        'merchant_reference', 'psp_reference', 'payment_url', 'status', 'status_message',
        'return_outcome', 'returned_at', 'checked_at', 'webhook_status', 'webhook_event', 'webhook_received_at',
    ];

    protected $casts = [
        'returned_at' => 'datetime',
        'checked_at' => 'datetime',
        'webhook_received_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $run) {
            $run->uuid ??= (string) Str::uuid();
            $run->merchant_reference ??= 'yctest_'.str_replace('-', '', (string) Str::uuid());
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    public function type(): PaymentGatewayType
    {
        return PaymentGatewayType::from($this->gateway_type);
    }

    /** Amazon Payment Services sends no webhook to YottoCode: its check is a status check when the browser returns. */
    public function expectsWebhook(): bool
    {
        return $this->type() !== PaymentGatewayType::AMAZON_PAYMENT_SERVICES;
    }

    public function hasResult(): bool
    {
        return in_array($this->status, [self::STATUS_PAID, self::STATUS_DECLINED], true);
    }

    /** Nothing more to wait for: the page stops refreshing. */
    public function isFinished(): bool
    {
        return $this->status === self::STATUS_CREATE_FAILED
            || ($this->hasResult() && (! $this->expectsWebhook() || $this->webhook_status === self::WEBHOOK_VERIFIED))
            || $this->created_at?->lt(now()->subMinutes(self::WATCH_MINUTES));
    }
}
