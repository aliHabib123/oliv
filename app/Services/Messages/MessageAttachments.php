<?php

namespace App\Services\Messages;

use App\Models\ClientMessage;
use App\Models\ClientMessageAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Card 10.6: files on messages. Images (PNG, JPEG, WebP, GIF) and PDFs up to MAX_KB each, checked
 * by their contents (not their name or the browser's claim), stored on the private disk under the
 * client's folder with a random name. SVG is refused: it can carry script.
 */
final class MessageAttachments
{
    public const DISK = 'local';

    public const DIRECTORY = 'client-messages';

    public const MAX_KB = 10240;

    public const MAX_FILES = 5;

    /** Sniffed type => stored extension. */
    public const TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];

    /** The type a file's contents show, or null when it isn't one we take. */
    public static function sniff(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();

        if ($path === false || ! is_file($path)) {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;

        return isset(self::TYPES[$mime]) ? $mime : null;
    }

    /** @throws InvalidArgumentException with a message for the person uploading */
    public static function assertAcceptable(UploadedFile $file): string
    {
        $mime = self::sniff($file);

        if ($mime === null) {
            throw new InvalidArgumentException("\"{$file->getClientOriginalName()}\" isn't an image (PNG, JPEG, WebP, GIF) or a PDF.");
        }

        if ($file->getSize() > self::MAX_KB * 1024) {
            throw new InvalidArgumentException("\"{$file->getClientOriginalName()}\" is larger than 10 MB.");
        }

        return $mime;
    }

    public static function store(ClientMessage $message, UploadedFile $file): ClientMessageAttachment
    {
        $mime = self::assertAcceptable($file);
        $path = self::DIRECTORY.'/'.$message->tenant_id.'/'.Str::uuid().'.'.self::TYPES[$mime];

        Storage::disk(self::DISK)->put($path, (string) file_get_contents($file->getRealPath()));

        try {
            return self::record($message, $file, $path, $mime);
        } catch (\Throwable $e) {
            // No row, no file.
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }
    }

    private static function record(ClientMessage $message, UploadedFile $file, string $path, string $mime): ClientMessageAttachment
    {
        return ClientMessageAttachment::create([
            'tenant_id' => $message->tenant_id,
            'client_message_id' => $message->id,
            'path' => $path,
            'name' => Str::limit(basename($file->getClientOriginalName()), 200, ''),
            'mime' => $mime,
            'size' => (int) $file->getSize(),
        ]);
    }
}
