<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.3: a client pressed "Submit my app" (App\Services\AppSubmitter). Open until staff move the
 * app back to Setting up or to Live, or the store is reset; a client has at most one open submission.
 */
class AppSubmission extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    /** The platforms a submission is for until the client can choose (card 10.4 tracks each one). */
    public const PLATFORMS = ['ios', 'android'];

    protected $fillable = ['tenant_id', 'submitted_by', 'submitted_at', 'platforms', 'status', 'closed_at'];

    protected $casts = [
        'submitted_at' => 'datetime',
        'closed_at' => 'datetime',
        'platforms' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /** The client's open submission, if any. */
    public static function openFor(int $tenantId): ?self
    {
        return self::open()->where('tenant_id', $tenantId)->latest('submitted_at')->first();
    }

    /** Closes the client's open submission, so they can submit again. */
    public static function closeFor(int $tenantId): void
    {
        self::open()->where('tenant_id', $tenantId)->update(['status' => self::STATUS_CLOSED, 'closed_at' => now()]);
    }
}
