<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.12: staff reopened some Setup steps for one client after they submitted their app
 * (App\Services\Setup\SetupEditing), with a request for information or "Needs your action". Open
 * until the client answers the request or presses "Send changes to YottoCode", staff close it, or
 * the client submits again or their store is reset. Kept for the app's history.
 *
 * @property list<string> $steps
 * @property ?list<string> $changed_steps
 */
class SetupReopening extends Model
{
    /** The client answered the request it came with. */
    public const CLOSED_ANSWERED = 'answered';

    /** Staff closed the request it came with. */
    public const CLOSED_CANCELLED = 'cancelled';

    /** The client pressed "Send changes to YottoCode" on Setup. */
    public const CLOSED_SENT = 'sent';

    /** Staff closed the reopened steps on the Client page. */
    public const CLOSED_STAFF = 'staff';

    /** The client submitted their app again. */
    public const CLOSED_SUBMITTED = 'submitted';

    /** The client's store was reset: everything is open again anyway. */
    public const CLOSED_RESET = 'reset';

    /** Closed by the client: staff get a bell listing what changed. */
    public const CLOSED_BY_CLIENT = [self::CLOSED_ANSWERED, self::CLOSED_SENT];

    protected $fillable = ['tenant_id', 'client_request_id', 'steps', 'reason', 'opened_by', 'changed_steps', 'closed_at', 'closed_by', 'closed_reason'];

    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'changed_steps' => 'array',
            'closed_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<ClientRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ClientRequest::class, 'client_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
