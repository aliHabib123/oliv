<?php

namespace App\Models;

use App\Enums\AppPlatform;
use App\Enums\AppStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.4: where one platform of a client's app stands. Changed only by AppStatusChanger, which
 * records an AppStatusEvent and works out the client's overall status.
 */
class AppPlatformStatus extends Model
{
    protected $fillable = [];

    protected $attributes = [
        'status' => 'setting_up',
    ];

    protected $casts = [
        'platform' => AppPlatform::class,
        'status' => AppStatus::class,
        'changed_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
