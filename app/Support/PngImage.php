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

    public static function fromFile(string $path): ?self
    {
        $bytes = @file_get_contents($path);

        return is_string($bytes) ? self::fromBytes($bytes) : null;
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
