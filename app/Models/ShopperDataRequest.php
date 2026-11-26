<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A privacy request from the client's store platform (card 3.14). `subject` holds the
 * shopper's identifiers until the request is handled; `export` holds a data request's
 * result for staff. `summary` has row counts only, never personal data.
 */
class ShopperDataRequest extends Model
{
    /** Send the shopper's data to the client. */
    public const TYPE_EXPORT = 'export';

    /** Erase one shopper's data. */
    public const TYPE_ERASE_CUSTOMER = 'erase_customer';

    /** Erase every shopper's data for the client (the store removed the app). */
    public const TYPE_ERASE_CLIENT = 'erase_client';

    public const STATUS_PENDING = 'pending';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** A shop/redact repeated before the client reconnected: there was nothing left to erase. */
    public const STATUS_SKIPPED = 'skipped';

    /** Without a connect time, a repeated shop/redact within this many days is skipped. */
    public const REPEAT_ERASE_CLIENT_DAYS = 30;

    protected $fillable = [
        'tenant_id',
        'type',
        'status',
        'delivery_id',
        'platform_request_id',
        'customer_hash',
        'subject',
        'summary',
        'export',
        'completed_at',
    ];

    protected $hidden = ['subject', 'export'];

    protected $casts = [
        'subject' => 'encrypted:array',
        'summary' => 'array',
        'export' => 'encrypted:array',
        'completed_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Matches a shopper across requests without storing their id in the clear.
     */
    public static function hashCustomer(int $tenantId, string $customerId): string
    {
        return hash_hmac('sha256', "{$tenantId}:{$customerId}", (string) config('app.key'));
    }
}
