<?php

namespace App\Models;

use App\Enums\AppPlatform;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.6: staff ask the client for something: a text answer or a file. While open it holds the
 * platforms it put at Needs your action and where each stood before (App\Services\Messages\ClientRequests).
 */
class ClientRequest extends Model
{
    public const KIND_ANSWER = 'answer';

    public const KIND_FILE = 'file';

    public const OPEN = 'open';

    public const ANSWERED = 'answered';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['tenant_id', 'created_by', 'kind', 'question', 'status', 'platforms', 'previous', 'closed_by', 'closed_at'];

    protected $casts = [
        'platforms' => 'array',
        'previous' => 'array',
        'closed_at' => 'datetime',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** @return list<AppPlatform> */
    public function platformList(): array
    {
        return array_map(fn (string $value): AppPlatform => AppPlatform::from($value), $this->platforms ?? []);
    }
}
