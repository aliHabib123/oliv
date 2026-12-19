<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.6: a file on a message, on the private disk (MessageAttachments::DISK). Served only by
 * MessageAttachmentController to staff and the client's own team; never a public URL.
 */
class ClientMessageAttachment extends Model
{
    protected $fillable = ['tenant_id', 'client_message_id', 'path', 'name', 'mime', 'size'];

    protected $casts = [
        'size' => 'integer',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(ClientMessage::class, 'client_message_id');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    public function url(): string
    {
        return route('client-messages.attachment', ['attachment' => $this->id]);
    }
}
