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

    protected $fillable = [
        'tenant_id',
        'user_id',
        'target',
        'target_options',
        'title',
        'message',
        'customer_count',
        'device_count',
        'recipients',
        'failed_count',
        'status',
        'error',
    ];

    protected $casts = [
        'target_options' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
