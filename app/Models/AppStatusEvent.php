<?php

namespace App\Models;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.4: one entry of a platform's timeline: a status change (with staff's note, the reason or
 * the test link) or a problem the client reported with a test version. Who made it, and when.
 */
class AppStatusEvent extends Model
{
    public const KIND_STATUS = 'status';

    public const KIND_PROBLEM = 'problem';

    /** Card 6.6 / 10.4: a store reset put the platform back to Setting up; the client starts again from here. */
    public const KIND_RESET = 'reset';

    protected $fillable = ['tenant_id', 'platform', 'kind', 'status', 'note', 'reason', 'test_link', 'user_id'];

    protected $casts = [
        'platform' => AppPlatform::class,
        'status' => AppStatus::class,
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
