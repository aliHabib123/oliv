<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.6: a client's one message thread with YottoCode: how far each side (the client's team,
 * staff) has read, and how far each side has been emailed (App\Jobs\SendMessageDigest).
 */
class ClientThread extends Model
{
    public const CLIENT = 'client';

    public const STAFF = 'staff';

    protected $fillable = ['tenant_id'];

    protected $casts = [
        'client_read_up_to' => 'integer',
        'staff_read_up_to' => 'integer',
        'client_emailed_up_to' => 'integer',
        'staff_emailed_up_to' => 'integer',
    ];

    public static function for(int $tenantId): self
    {
        return self::firstOrCreate(['tenant_id' => $tenantId]);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Messages from the other side that this side hasn't read. */
    public function unreadFor(string $side): int
    {
        return ClientMessage::where('tenant_id', $this->tenant_id)
            ->where('from_staff', $side === self::CLIENT)
            ->where('id', '>', $this->getAttribute("{$side}_read_up_to"))
            ->count();
    }

    /** This side has seen every message up to the latest one. */
    public function markRead(string $side): void
    {
        $latest = (int) ClientMessage::where('tenant_id', $this->tenant_id)->max('id');

        // Never backwards, also when two tabs mark at once.
        self::whereKey($this->id)->where("{$side}_read_up_to", '<', $latest)->update(["{$side}_read_up_to" => $latest]);
        $this->setAttribute("{$side}_read_up_to", max($latest, (int) $this->getAttribute("{$side}_read_up_to")));
    }
}
