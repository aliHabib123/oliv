<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Card 10.6: one message in a client's thread, from the client's team or from staff, with its
 * attachments. A staff message may ask a request (ClientRequest); a client message may answer one.
 */
class ClientMessage extends Model
{
    protected $fillable = ['tenant_id', 'user_id', 'from_staff', 'body', 'client_request_id'];

    protected $casts = [
        'from_staff' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ClientMessageAttachment::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ClientRequest::class, 'client_request_id');
    }
}
