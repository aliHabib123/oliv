<?php

namespace App\Http\Controllers;

use App\Models\ClientMessageAttachment;
use App\Models\Tenant;
use App\Services\Messages\MessageAttachments;
use App\Services\Messages\MessageThread;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Card 10.6: a message attachment, to staff and the client's own team only (MessageThread::mayUse).
 * Another client's attachment answers 404, as if it didn't exist. Served with its sniffed type and
 * nosniff; images shown inline, PDFs downloaded.
 */
class MessageAttachmentController extends Controller
{
    public function __invoke(ClientMessageAttachment $attachment): StreamedResponse
    {
        $tenant = Tenant::find($attachment->tenant_id);

        abort_unless($tenant !== null && MessageThread::mayUse(auth()->user(), $tenant), 404);
        abort_unless(Storage::disk(MessageAttachments::DISK)->exists($attachment->path), 404);

        return Storage::disk(MessageAttachments::DISK)->response(
            $attachment->path,
            $attachment->name,
            [
                'Content-Type' => $attachment->mime,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, max-age=3600',
                'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
            ],
            $attachment->isImage() ? 'inline' : 'attachment',
        );
    }
}
