<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A push sent from the portal (card 3.10): who sent it, the target, and how many
 * customers and devices it went to.
 */
class PushSend extends Model
{
    public const STATUS_SENT = 'sent';

    /** Some devices failed (card 3.20: per device through FCM); failed_count devices didn't get it. */
    public const STATUS_PARTIAL = 'partial';

    /** A large send whose queued batches are still going out (card 3.20). */
    public const STATUS_SENDING = 'sending';

    public const STATUS_FAILED = 'failed';

    public const STATUS_NO_DEVICES = 'no_devices';

    /** Card 8.10: waiting for scheduled_at; `push:send-scheduled` sends it. */
    public const STATUS_SCHEDULED = 'scheduled';

    /** Card 8.10: a scheduled push the client cancelled before it went out. */
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'target',
        'target_options',
        'title',
        'message',
        'translations',
        'data',
        'customer_count',
        'device_count',
        'recipients',
        'failed_count',
        'status',
        'error',
        'scheduled_at',
        'sent_at',
    ];

    protected $casts = [
        'target_options' => 'array',
        // Card 9.4: {code: {title?, message?}} in the client's other languages; null for one language.
        'translations' => 'array',
        'data' => 'array',
        'scheduled_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    /**
     * The label the send's messages carry for Firebase's reports (fcm_options.analytics_label,
     * at most 50 of [a-zA-Z0-9-_.~%]), so its deliveries and opens can be found there.
     */
    public static function analyticsLabel(int $id): string
    {
        return 'yc-push-'.$id;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
