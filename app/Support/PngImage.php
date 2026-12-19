<?php

namespace App\Support;

/**
 * Reads what the app build needs to know about a PNG from its header (card 5.1): its size and
 * whether it can be transparent (an alpha channel, or a tRNS chunk marking a transparent colour).
 * Works from the bytes, so a JPEG renamed to .png is not taken for a PNG.
 */
final class PngImage
{
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** IHDR colour types with an alpha channel: greyscale + alpha, RGBA. */
    private const ALPHA_COLOUR_TYPES = [4, 6];

    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly bool $hasTransparency,
    ) {}

    /** The PNG's details, or null when the bytes are not a PNG. */
    public static function fromBytes(string $bytes): ?self
    {
        // Signature, then IHDR first: length 13, type, width, height, bit depth, colour type.
        if (strlen($bytes) < 33 || ! str_starts_with($bytes, self::SIGNATURE) || substr($bytes, 12, 4) !== 'IHDR') {
            return null;
        }

        ['width' => $width, 'height' => $height] = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
        $colourType = ord($bytes[25]);

        if ($width < 1 || $height < 1) {
            return null;
        }

        return new self($width, $height, in_array($colourType, self::ALPHA_COLOUR_TYPES, true) || self::hasTrnsChunk($bytes));
    }

    /**
     * The PNG's details read from a stream: only the signature, IHDR and the chunk headers up to
     * the image data, never the pixels (a 5 MB icon costs a few hundred bytes).
     *
     * @param  resource  $stream
     */
    public static function fromStream($stream): ?self
    {
        $head = self::read($stream, 33);

        if ($head === null || ! str_starts_with($head, self::SIGNATURE) || substr($head, 12, 4) !== 'IHDR') {
            return null;
        }

        // Walk the chunk headers after IHDR, however many there are (skipping one is a seek); a
        // tRNS before IDAT marks a transparent colour. The end of the stream ends the walk.
        $trns = false;
        while (true) {
            $header = self::read($stream, 8);

            if ($header === null) {
                break;
            }

            $size = unpack('N', substr($header, 0, 4))[1];
            $type = substr($header, 4, 4);

            if ($type === 'tRNS') {
                $trns = true;
                break;
            }

            if ($type === 'IDAT' || $type === 'IEND' || ! self::skip($stream, $size + 4)) {
                break;
            }
        }

        // fromBytes() reads the header; the marker chunk stands in for what was found after it.
        return self::fromBytes($head.($trns ? "\0\0\0\0tRNS" : "\0\0\0\0IEND"));
    }

    /** @param  resource  $stream */
    private static function read($stream, int $length): ?string
    {
        $bytes = '';

        while (strlen($bytes) < $length && ! feof($stream)) {
            $chunk = fread($stream, $length - strlen($bytes));

            if ($chunk === false || $chunk === '') {
                break;
            }

            $bytes .= $chunk;
        }

        return strlen($bytes) === $length ? $bytes : null;
    }

    /** @param  resource  $stream */
    private static function skip($stream, int $length): bool
    {
        if (@fseek($stream, $length, SEEK_CUR) === 0) {
            return true;
        }

        // Not seekable: read past it in small pieces.
        while ($length > 0 && ! feof($stream)) {
            $read = fread($stream, min($length, 8192));

            if ($read === false || $read === '') {
                return false;
            }

            $length -= strlen($read);
        }

        return $length === 0;
    }

    public static function fromFile(string $path): ?self
    {
        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            return null;
        }

        try {
            return self::fromStream($stream);
        } finally {
            fclose($stream);
        }
    }

    public function isSquare(): bool
    {
        return $this->width === $this->height;
    }

    /** tRNS comes before the image data, so the search stops at the first IDAT. */
    private static function hasTrnsChunk(string $bytes): bool
    {
        $offset = 8;
        $length = strlen($bytes);

        while ($offset + 8 <= $length) {
            $size = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);

            if ($type === 'tRNS') {
                return true;
            }

            if ($type === 'IDAT' || $type === 'IEND') {
                return false;
            }

            $offset += 12 + $size;
        }

        return false;
    }
}
